<?php
namespace MassINC\Hiring;

defined('ABSPATH') || exit;

/**
 * Spam and bot checks for the public application form
 * (POST /massinc/v1/applications). They run in this order, before anything
 * is saved or emailed:
 *
 * 1. Honeypot: a hidden field people never see. If it has a value, a bot
 *    filled it in; the bot gets a reply that looks like success, but nothing
 *    is saved or sent.
 * 2. Rate limit: at most 20 attempts per IP address per hour (filterable).
 *    Every attempt that gets this far counts, even one later rejected.
 * 3. Cloudflare Turnstile, only when both MASSINC_TURNSTILE_SITE_KEY and
 *    MASSINC_TURNSTILE_SECRET_KEY are set (constant or env var). The form
 *    shows the widget and sends its token; we check the token with
 *    Cloudflare and reject the submission if Cloudflare can't be reached.
 */
class BotProtection {
    /**
     * Name of the hidden honeypot field in the form. Deliberately not a name
     * like "website" or "url" that browser autofill or password managers
     * recognize and fill in for real people.
     */
    const HONEYPOT_FIELD = 'minc_contact_pref';

    /** Whether the "only one Turnstile key is set" warning was logged this request. */
    private static $warned_one_turnstile_key = false;

    const RATE_LIMIT_MAX    = 20;
    const RATE_LIMIT_WINDOW = 3600; // seconds

    const RATE_LIMIT_PREFIX = 'minc_rate_';

    const TURNSTILE_SCRIPT_URL = 'https://challenges.cloudflare.com/turnstile/v0/api.js';
    const TURNSTILE_VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
    /** Form field the Turnstile widget puts its token in. */
    const TURNSTILE_FIELD = 'cf-turnstile-response';

    /**
     * Run every check for a submission.
     *
     * @return \WP_REST_Response|\WP_Error|null A response to send back right
     *         away, or null if the submission may go ahead.
     */
    public static function screen(\WP_REST_Request $request) {
        if (self::honeypot_filled($request)) {
            self::blocked('honeypot', $request);
            self::log_honeypot_hit($request);
            return self::fake_success();
        }

        $limited = self::check_rate_limit();
        if ($limited) {
            self::blocked('rate_limit', $request);
            return $limited;
        }

        $turnstile = self::verify_turnstile($request->get_param(self::TURNSTILE_FIELD));
        if (is_wp_error($turnstile)) {
            self::blocked('turnstile', $request);
            return $turnstile;
        }

        return null;
    }

    public static function turnstile_site_key() {
        /**
         * Turnstile site key (public, shown in the page).
         *
         * @param string $key Default: MASSINC_TURNSTILE_SITE_KEY constant or env var.
         */
        return trim((string) apply_filters(
            'massinc_turnstile_site_key',
            Notifications::get_env('MASSINC_TURNSTILE_SITE_KEY', '')
        ));
    }

    public static function turnstile_secret_key() {
        /**
         * Turnstile secret key (private, used to check tokens).
         *
         * @param string $key Default: MASSINC_TURNSTILE_SECRET_KEY constant or env var.
         */
        return trim((string) apply_filters(
            'massinc_turnstile_secret_key',
            Notifications::get_env('MASSINC_TURNSTILE_SECRET_KEY', '')
        ));
    }

    /**
     * Turnstile is on only when both keys are set. With just one, the form
     * would either show a widget nobody checks or demand a token it can't
     * get, so it stays off and the mistake is logged.
     */
    public static function turnstile_enabled() {
        $site   = self::turnstile_site_key() !== '';
        $secret = self::turnstile_secret_key() !== '';
        // Logged once per request, not on every call (e.g. every page view).
        if ($site !== $secret && !self::$warned_one_turnstile_key) {
            self::$warned_one_turnstile_key = true;
            self::log(sprintf(
                'Turnstile is OFF: %s is set but %s is not. Set both to turn it on.',
                $site ? 'MASSINC_TURNSTILE_SITE_KEY' : 'MASSINC_TURNSTILE_SECRET_KEY',
                $site ? 'MASSINC_TURNSTILE_SECRET_KEY' : 'MASSINC_TURNSTILE_SITE_KEY'
            ));
        }
        return $site && $secret;
    }

    /**
     * Check a Turnstile token with Cloudflare. Tokens work only once.
     *
     * @param mixed $token The form's cf-turnstile-response value.
     * @return true|\WP_Error True if Turnstile is off or the token is good.
     */
    public static function verify_turnstile($token) {
        if (!self::turnstile_enabled()) {
            return true;
        }

        $token = is_string($token) ? trim($token) : '';
        // Cloudflare tokens are at most 2048 characters.
        if ($token === '' || strlen($token) > 2048) {
            return self::turnstile_error();
        }

        $body = [
            'secret'   => self::turnstile_secret_key(),
            'response' => $token,
        ];
        $ip = self::client_ip();
        if ($ip !== '') {
            $body['remoteip'] = $ip;
        }

        $response = wp_remote_post(self::TURNSTILE_VERIFY_URL, [
            'timeout' => 5,
            'body'    => $body,
        ]);

        // Fail closed: if we can't get an answer, the submission doesn't go through.
        if (is_wp_error($response)) {
            self::log('Turnstile check failed, could not reach Cloudflare: ' . $response->get_error_message());
            return self::turnstile_unavailable();
        }
        $status = (int) wp_remote_retrieve_response_code($response);
        $result = json_decode((string) wp_remote_retrieve_body($response), true);
        if ($status !== 200 || !is_array($result) || !isset($result['success'])) {
            self::log(sprintf('Turnstile check failed, unexpected reply from Cloudflare (HTTP %d).', $status));
            return self::turnstile_unavailable();
        }

        if ($result['success'] === true) {
            return true;
        }

        $codes = isset($result['error-codes']) && is_array($result['error-codes']) ? $result['error-codes'] : [];
        // These mean our setup is wrong or Cloudflare had a problem, not the visitor.
        if (array_intersect($codes, ['missing-input-secret', 'invalid-input-secret', 'internal-error'])) {
            self::log('Turnstile check failed, Cloudflare error: ' . implode(', ', $codes));
            return self::turnstile_unavailable();
        }

        return self::turnstile_error();
    }

    private static function turnstile_error() {
        return new \WP_Error(
            'massinc_turnstile_failed',
            "We couldn't confirm you're not a robot. Please complete the security check and submit again.",
            ['status' => 400]
        );
    }

    private static function turnstile_unavailable() {
        return new \WP_Error(
            'massinc_turnstile_unavailable',
            "We couldn't run the security check just now. Please wait a minute and submit again.",
            ['status' => 503]
        );
    }

    /**
     * One error-log line per honeypot hit, so staff can find a real person
     * whose browser filled in the hidden field. Includes the email they
     * entered, but never the IP address.
     */
    private static function log_honeypot_hit(\WP_REST_Request $request) {
        $email = strtolower(sanitize_email((string) $request->get_param('applicant_email')));
        self::log(sprintf(
            'Blocked application submission [reason=honeypot, time=%s, email=%s]',
            gmdate('Y-m-d\TH:i:s\Z'),
            $email !== '' ? $email : '(none)'
        ));
    }

    private static function log($message) {
        error_log('[MassINC Hiring Portal] ' . $message);
    }

    /**
     * Count this attempt against the visitor's IP address.
     *
     * Transients aren't atomic, so a burst of simultaneous requests can get a
     * few past the limit; that's acceptable for slowing down spam.
     *
     * @return \WP_REST_Response|null A 429 response once over the limit.
     */
    public static function check_rate_limit() {
        /**
         * Most submissions allowed from one IP address per window. 0 turns
         * the limit off.
         *
         * @param int $max Default 20.
         */
        $max = (int) apply_filters('massinc_application_rate_limit', self::RATE_LIMIT_MAX);
        /**
         * Length of the rate-limit window, in seconds.
         *
         * @param int $window Default 3600 (one hour).
         */
        $window = max(1, (int) apply_filters('massinc_application_rate_window', self::RATE_LIMIT_WINDOW));

        if ($max <= 0) {
            return null;
        }

        $key = self::rate_limit_key(self::client_ip());
        $now = time();
        $entry = get_transient($key);
        if (!is_array($entry) || empty($entry['reset']) || (int) $entry['reset'] <= $now) {
            $entry = ['count' => 0, 'reset' => $now + $window];
        }

        $wait = max(1, (int) $entry['reset'] - $now);
        if ((int) $entry['count'] >= $max) {
            $minutes = (int) ceil($wait / 60);
            $response = new \WP_REST_Response([
                'code'    => 'massinc_rate_limited',
                'message' => sprintf(
                    "You've sent several applications in a short time. Please wait %s and try again.",
                    $minutes <= 1 ? 'a minute' : $minutes . ' minutes'
                ),
                'data'    => ['status' => 429],
            ], 429);
            $response->header('Retry-After', (string) $wait);
            return $response;
        }

        $entry['count'] = (int) $entry['count'] + 1;
        set_transient($key, $entry, $wait);
        return null;
    }

    /**
     * Transient name for an IP. The IP is hashed with the site's secret salt
     * so raw addresses never end up in the database.
     */
    public static function rate_limit_key($ip) {
        $bucket = $ip;
        // One IPv6 user usually controls a whole /64, so count the /64.
        if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $bucket = inet_ntop(substr(inet_pton($ip), 0, 8) . str_repeat("\0", 8)) . '/64';
        }
        if ($bucket === '') {
            $bucket = 'unknown';
        }
        return self::RATE_LIMIT_PREFIX . substr(hash_hmac('sha256', $bucket, wp_salt('nonce')), 0, 40);
    }

    /**
     * The visitor's IP address, or '' if there isn't a valid one.
     *
     * Uses REMOTE_ADDR, the address that actually connected. Behind a proxy or
     * CDN that is the proxy's address, so production can name a header the
     * proxy sets (e.g. define('MASSINC_TRUSTED_IP_HEADER', 'HTTP_CF_CONNECTING_IP')
     * for Cloudflare). Only do that when every request really comes through
     * that proxy: otherwise anyone can send the header and pick their own IP.
     */
    public static function client_ip() {
        $ip = self::valid_ip($_SERVER['REMOTE_ADDR'] ?? '');

        /**
         * $_SERVER key of a header holding the real visitor IP, set by a
         * trusted proxy, e.g. 'HTTP_CF_CONNECTING_IP'. Empty (the default)
         * means REMOTE_ADDR is used.
         *
         * @param string $header Default: the MASSINC_TRUSTED_IP_HEADER constant or env var.
         */
        $header = (string) apply_filters(
            'massinc_trusted_ip_header',
            Notifications::get_env('MASSINC_TRUSTED_IP_HEADER', '')
        );
        $header = strtoupper(trim($header));

        if ($header !== '' && preg_match('/^HTTP_[A-Z0-9_]+$/', $header) && !empty($_SERVER[$header])) {
            // A list such as X-Forwarded-For: the last entry is the one our
            // own proxy added; earlier entries can be made up by the client.
            $parts = array_map('trim', explode(',', (string) wp_unslash($_SERVER[$header])));
            $from_header = self::valid_ip(end($parts));
            if ($from_header !== '') {
                $ip = $from_header;
            }
        }

        /**
         * The IP address used for rate limiting and sent to Turnstile.
         *
         * @param string $ip
         */
        return (string) apply_filters('massinc_client_ip', $ip);
    }

    private static function valid_ip($value) {
        $value = is_string($value) ? trim($value) : '';
        return filter_var($value, FILTER_VALIDATE_IP) ? $value : '';
    }

    public static function honeypot_filled(\WP_REST_Request $request) {
        $value = $request->get_param(self::HONEYPOT_FIELD);
        return is_scalar($value) && trim((string) $value) !== '';
    }

    /**
     * Looks like a normal successful submission, so a bot has no reason to
     * try again with different input.
     */
    private static function fake_success() {
        return new \WP_REST_Response([
            'status'         => 'submitted',
            'application_id' => wp_rand(1000, 99999),
        ], 201);
    }

    /**
     * Lets other code log or count blocked submissions.
     *
     * @param string $reason 'honeypot', 'rate_limit' or 'turnstile'.
     */
    private static function blocked($reason, \WP_REST_Request $request) {
        /**
         * Fires when the application form blocks a submission as spam.
         *
         * @param string           $reason  Which check blocked it.
         * @param \WP_REST_Request $request The submission.
         */
        do_action('massinc_application_blocked', $reason, $request);
    }
}
