<?php
namespace MassINC;

defined('ABSPATH') || exit;

/**
 * Spam and bot checks for the public application form
 * (POST /massinc/v1/applications). They run in this order, before anything
 * is saved or emailed:
 *
 * 1. Honeypot: a hidden field people never see. If it has a value, a bot
 *    filled it in; the bot gets a reply that looks like success, but nothing
 *    is saved or sent.
 * 2. Rate limit: at most 5 attempts per IP address per hour (filterable).
 *    Every attempt that gets this far counts, even one later rejected.
 */
class BotProtection {
    /** Name of the hidden honeypot field in the form. */
    const HONEYPOT_FIELD = 'website';

    const RATE_LIMIT_MAX    = 5;
    const RATE_LIMIT_WINDOW = 3600; // seconds

    const RATE_LIMIT_PREFIX = 'minc_rate_';

    /**
     * Run every check for a submission.
     *
     * @return \WP_REST_Response|\WP_Error|null A response to send back right
     *         away, or null if the submission may go ahead.
     */
    public static function screen(\WP_REST_Request $request) {
        if (self::honeypot_filled($request)) {
            self::blocked('honeypot', $request);
            return self::fake_success();
        }

        $limited = self::check_rate_limit();
        if ($limited) {
            self::blocked('rate_limit', $request);
            return $limited;
        }

        return null;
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
         * @param int $max Default 5.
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
