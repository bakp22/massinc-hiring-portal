<?php
use MassINC\Hiring\Attachments;
use MassINC\Hiring\BotProtection;
use MassINC\Hiring\Models\Job;

/**
 * Covers the spam and bot checks on POST /massinc/v1/applications
 * (honeypot, per-IP rate limit, Cloudflare Turnstile) and that submission
 * emails go out only once everything is saved.
 *
 * "No email" is checked two ways: massinc_application_submitted (the hook
 * that sends the emails) never fired, and no email was written to the
 * notifications log.
 */
class Test_Bot_Protection extends WP_UnitTestCase {

    const IP = '203.0.113.10';

    /** Submissions allowed per IP per hour when nothing changes the limit. */
    const DEFAULT_LIMIT = 20;

    // Cloudflare's published test keys.
    const SITE_KEY   = '1x00000000000000000000AA';
    const SECRET_KEY = '1x0000000000000000000000000000000AA';

    private $job_id;
    private $announced = [];
    private $original_server = [];
    private $submission_count = 0;

    public function set_up() {
        parent::set_up();

        $this->job_id = Job::create([
            'title'           => 'Test Job',
            'description'     => 'A test job description.',
            'location'        => 'Remote',
            'employment_type' => 'full-time',
            'status'          => 'open',
        ]);

        $this->original_server = $_SERVER;
        $_SERVER['REMOTE_ADDR'] = self::IP;
        unset($_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_CF_CONNECTING_IP']);

        // Test the real limit, not the raised one from tests/bootstrap.php.
        remove_filter('massinc_application_rate_limit', '_minc_test_rate_limit');
        delete_transient(BotProtection::rate_limit_key(self::IP));

        $GLOBALS['minc_test_http_requests'] = [];
        $GLOBALS['minc_test_siteverify_requests'] = [];
        $GLOBALS['minc_test_siteverify_reply'] = null;

        // The one-key Turnstile warning is logged once per request (PHP
        // process); reset that so each test starts fresh.
        $warned = new ReflectionProperty(BotProtection::class, 'warned_one_turnstile_key');
        $warned->setAccessible(true);
        $warned->setValue(null, false);

        $this->announced = [];
        add_action('massinc_application_submitted', function ($application_id) {
            $this->announced[] = $application_id;
        });
    }

    public function tear_down() {
        $_SERVER = $this->original_server;
        $GLOBALS['minc_test_siteverify_reply'] = null;

        // Uploaded files live on disk, outside the test transaction.
        global $wpdb;
        $table = $wpdb->prefix . 'massinc_application_attachments';
        foreach ($wpdb->get_col("SELECT stored_name FROM {$table} WHERE stored_name != ''") as $stored) {
            $path = Attachments::path_for($stored);
            if ($path && file_exists($path)) {
                unlink($path);
            }
        }
        parent::tear_down();
    }

    // ----------------------------------------------------------------- helpers

    private function make_upload() {
        $tmp = wp_tempnam('resume.pdf');
        file_put_contents($tmp, "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n");
        return [
            'name'     => 'resume.pdf',
            'type'     => 'application/pdf',
            'tmp_name' => $tmp,
            'error'    => UPLOAD_ERR_OK,
            'size'     => filesize($tmp),
        ];
    }

    /** Submit a valid application; each call is a different applicant. */
    private function submit(array $extra = []) {
        $n = ++$this->submission_count;
        $request = new WP_REST_Request('POST', '/massinc/v1/applications');
        $params = array_merge([
            'first_name'      => 'Applicant',
            'last_name'       => 'Number' . $n,
            'applicant_email' => "applicant{$n}@example.com",
            'job_id'          => $this->job_id,
        ], $extra);
        // confirm_email is required since #18; mirror applicant_email unless the test sets it.
        if (!array_key_exists('confirm_email', $params)) {
            $params['confirm_email'] = $params['applicant_email'];
        }
        foreach ($params as $key => $value) {
            $request->set_param($key, $value);
        }
        $request->set_file_params(['resume' => $this->make_upload()]);
        return rest_get_server()->dispatch($request);
    }

    private function count_rows($table) {
        global $wpdb;
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}{$table}");
    }

    private function assert_nothing_saved_or_sent() {
        $this->assertSame(0, $this->count_rows('massinc_applications'), 'No application should be saved.');
        $this->assertSame(0, $this->count_rows('massinc_candidates'), 'No candidate should be saved.');
        $this->assert_no_email_sent();
    }

    private function assert_no_email_sent() {
        $this->assertSame([], $this->announced, 'massinc_application_submitted should not fire.');
        $this->assertSame(0, $this->count_rows('massinc_notifications'), 'No email should be queued or sent.');
        $this->assertSame([], $GLOBALS['minc_test_http_requests'], 'Resend should not be called.');
    }

    /**
     * Run $callback and return the lines it wrote to the PHP error log.
     */
    private function capture_error_log(callable $callback) {
        $file = wp_tempnam('minc-error-log');
        $previous = ini_set('error_log', $file);
        try {
            $callback();
        } finally {
            ini_set('error_log', (string) $previous);
        }
        $lines = array_values(array_filter(array_map('trim', file($file) ?: [])));
        unlink($file);
        return $lines;
    }

    private function turn_on_turnstile() {
        // Priority 20 runs after tests/bootstrap.php's "keep it off" filters.
        add_filter('massinc_turnstile_site_key', function () {
            return self::SITE_KEY;
        }, 20);
        add_filter('massinc_turnstile_secret_key', function () {
            return self::SECRET_KEY;
        }, 20);
    }

    private function siteverify_replies($code, array $body) {
        $GLOBALS['minc_test_siteverify_reply'] = [
            'headers'  => [],
            'body'     => wp_json_encode($body),
            'response' => ['code' => $code, 'message' => ''],
            'cookies'  => [],
            'filename' => null,
        ];
    }

    // --------------------------------------------------------------- honeypot

    public function test_filled_honeypot_looks_like_success_but_saves_and_sends_nothing() {
        $blocked = [];
        add_action('massinc_application_blocked', function ($reason) use (&$blocked) {
            $blocked[] = $reason;
        });

        $response = $this->submit([BotProtection::HONEYPOT_FIELD => 'http://spam.example']);

        $this->assertSame(201, $response->get_status());
        $this->assertSame('submitted', $response->get_data()['status']);
        $this->assertIsInt($response->get_data()['application_id']);
        $this->assert_nothing_saved_or_sent();
        $this->assertSame(['honeypot'], $blocked);
    }

    public function test_honeypot_hit_logs_one_line_with_email_but_not_ip() {
        $lines = $this->capture_error_log(function () {
            $this->submit([
                BotProtection::HONEYPOT_FIELD => 'spam',
                'applicant_email'             => 'Real.Person@Example.com',
            ]);
        });

        $this->assertCount(1, $lines);
        $this->assertStringContainsString('reason=honeypot', $lines[0]);
        $this->assertStringContainsString('email=real.person@example.com', $lines[0]);
        $this->assertMatchesRegularExpression('/time=\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z/', $lines[0]);
        $this->assertStringNotContainsString(self::IP, $lines[0]);
    }

    public function test_form_renders_honeypot_with_autofill_safe_name() {
        $html = render_block([
            'blockName'    => 'minc-hiring/application-form',
            'attrs'        => ['jobId' => $this->job_id],
            'innerBlocks'  => [],
            'innerHTML'    => '',
            'innerContent' => [],
        ]);

        $this->assertSame('minc_contact_pref', BotProtection::HONEYPOT_FIELD);
        $this->assertMatchesRegularExpression('/<input[^>]*name="minc_contact_pref"[^>]*>/', $html);
        preg_match('/<input[^>]*name="minc_contact_pref"[^>]*>/', $html, $input);
        $this->assertStringContainsString('autocomplete="off"', $input[0]);
        $this->assertStringContainsString('tabindex="-1"', $input[0]);
        $this->assertStringNotContainsString('name="website"', $html);
    }

    public function test_empty_honeypot_is_accepted() {
        $response = $this->submit([BotProtection::HONEYPOT_FIELD => '']);

        $this->assertSame(201, $response->get_status());
        $this->assertSame(1, $this->count_rows('massinc_applications'));
    }

    // ------------------------------------------------------------- rate limit

    public function test_21st_submission_from_one_ip_in_an_hour_gets_429() {
        for ($i = 1; $i <= self::DEFAULT_LIMIT; $i++) {
            $this->assertSame(201, $this->submit()->get_status(), "Submission {$i} should be accepted.");
        }
        $this->announced = [];

        $response = $this->submit();

        $this->assertSame(429, $response->get_status());
        $this->assertSame('massinc_rate_limited', $response->get_data()['code']);
        $this->assertStringContainsString('try again', $response->get_data()['message']);
        $this->assertGreaterThan(0, (int) $response->get_headers()['Retry-After']);
        $this->assertSame(self::DEFAULT_LIMIT, $this->count_rows('massinc_applications'));
        $this->assertSame([], $this->announced);
    }

    public function test_rate_limit_is_per_ip() {
        for ($i = 1; $i <= self::DEFAULT_LIMIT; $i++) {
            $this->submit();
        }
        $this->assertSame(429, $this->submit()->get_status());

        $_SERVER['REMOTE_ADDR'] = '198.51.100.20';
        $this->assertSame(201, $this->submit()->get_status());
    }

    public function test_limit_and_window_are_filterable() {
        add_filter('massinc_application_rate_limit', function () {
            return 2;
        });
        add_filter('massinc_application_rate_window', function () {
            return 600;
        });

        $this->assertSame(201, $this->submit()->get_status());
        $this->assertSame(201, $this->submit()->get_status());
        $response = $this->submit();

        $this->assertSame(429, $response->get_status());
        $this->assertLessThanOrEqual(600, (int) $response->get_headers()['Retry-After']);
    }

    public function test_forwarded_for_header_is_ignored_by_default() {
        for ($i = 1; $i <= self::DEFAULT_LIMIT; $i++) {
            // A bot can send any X-Forwarded-For it likes.
            $_SERVER['HTTP_X_FORWARDED_FOR'] = "192.0.2.{$i}";
            $this->submit();
        }
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '192.0.2.99';

        $this->assertSame(self::IP, BotProtection::client_ip());
        $this->assertSame(429, $this->submit()->get_status());
    }

    public function test_trusted_ip_header_is_used_when_configured() {
        add_filter('massinc_trusted_ip_header', function () {
            return 'HTTP_CF_CONNECTING_IP';
        });

        $_SERVER['HTTP_CF_CONNECTING_IP'] = '192.0.2.50';
        $this->assertSame('192.0.2.50', BotProtection::client_ip());

        // A missing or junk header falls back to REMOTE_ADDR.
        $_SERVER['HTTP_CF_CONNECTING_IP'] = 'not-an-ip';
        $this->assertSame(self::IP, BotProtection::client_ip());
    }

    // -------------------------------------------------------------- Turnstile

    public function test_turnstile_is_skipped_when_keys_are_not_set() {
        $this->assertFalse(BotProtection::turnstile_enabled());

        $response = $this->submit();

        $this->assertSame(201, $response->get_status());
        $this->assertSame([], $GLOBALS['minc_test_siteverify_requests']);
    }

    public function test_turnstile_stays_off_with_only_one_key() {
        add_filter('massinc_turnstile_site_key', function () {
            return self::SITE_KEY;
        }, 20);

        $this->assertFalse(BotProtection::turnstile_enabled());
        $this->assertSame(201, $this->submit()->get_status());
        $this->assertSame([], $GLOBALS['minc_test_siteverify_requests']);
    }

    public function test_one_key_warning_is_logged_once_per_request() {
        add_filter('massinc_turnstile_site_key', function () {
            return self::SITE_KEY;
        }, 20);

        $lines = $this->capture_error_log(function () {
            for ($i = 0; $i < 3; $i++) {
                BotProtection::turnstile_enabled();
            }
        });

        $this->assertCount(1, $lines);
        $this->assertStringContainsString('Turnstile is OFF', $lines[0]);
    }

    public function test_turnstile_on_rejects_missing_token_without_asking_cloudflare() {
        $this->turn_on_turnstile();

        $response = $this->submit();

        $this->assertSame(400, $response->get_status());
        $this->assertSame('massinc_turnstile_failed', $response->get_data()['code']);
        $this->assertSame([], $GLOBALS['minc_test_siteverify_requests']);
        $this->assert_nothing_saved_or_sent();
    }

    public function test_turnstile_on_accepts_token_cloudflare_accepts() {
        $this->turn_on_turnstile();
        $this->siteverify_replies(200, ['success' => true, 'error-codes' => []]);

        $response = $this->submit(['cf-turnstile-response' => 'good-token']);

        $this->assertSame(201, $response->get_status());
        $this->assertSame(1, $this->count_rows('massinc_applications'));
        $this->assertSame([$response->get_data()['application_id']], $this->announced);
        $this->assertGreaterThan(0, $this->count_rows('massinc_notifications'));

        // What we sent Cloudflare.
        $this->assertCount(1, $GLOBALS['minc_test_siteverify_requests']);
        $sent = $GLOBALS['minc_test_siteverify_requests'][0];
        $this->assertSame(BotProtection::TURNSTILE_VERIFY_URL, $sent['url']);
        $this->assertSame('POST', $sent['args']['method']);
        $this->assertSame(5, $sent['args']['timeout']);
        $this->assertSame([
            'secret'   => self::SECRET_KEY,
            'response' => 'good-token',
            'remoteip' => self::IP,
        ], $sent['args']['body']);
    }

    public function test_turnstile_on_rejects_token_cloudflare_rejects() {
        $this->turn_on_turnstile();
        $this->siteverify_replies(200, ['success' => false, 'error-codes' => ['invalid-input-response']]);

        $response = $this->submit(['cf-turnstile-response' => 'bad-token']);

        $this->assertSame(400, $response->get_status());
        $this->assertSame('massinc_turnstile_failed', $response->get_data()['code']);
        $this->assertCount(1, $GLOBALS['minc_test_siteverify_requests']);
        $this->assert_nothing_saved_or_sent();
    }

    public function test_turnstile_fails_closed_when_cloudflare_is_unreachable() {
        $this->turn_on_turnstile();
        $GLOBALS['minc_test_siteverify_reply'] = new WP_Error('http_request_failed', 'cURL error 28: Operation timed out');

        $response = $this->submit(['cf-turnstile-response' => 'any-token']);

        $this->assertSame(503, $response->get_status());
        $this->assertSame('massinc_turnstile_unavailable', $response->get_data()['code']);
        $this->assert_nothing_saved_or_sent();
    }

    public function test_turnstile_fails_closed_on_cloudflare_error_responses() {
        $this->turn_on_turnstile();
        $replies = [
            'server error'   => [500, ['success' => true]],
            'not json'       => [200, null],
            'bad our secret' => [200, ['success' => false, 'error-codes' => ['invalid-input-secret']]],
        ];

        foreach ($replies as $label => [$code, $body]) {
            if ($body === null) {
                $this->siteverify_replies($code, []);
                $GLOBALS['minc_test_siteverify_reply']['body'] = '<html>Bad gateway</html>';
            } else {
                $this->siteverify_replies($code, $body);
            }

            $response = $this->submit(['cf-turnstile-response' => 'any-token']);

            $this->assertSame(503, $response->get_status(), $label);
        }
        $this->assert_nothing_saved_or_sent();
    }

    public function test_checks_run_honeypot_then_rate_limit_then_turnstile() {
        $this->turn_on_turnstile();
        $this->siteverify_replies(200, ['success' => true]);
        for ($i = 1; $i <= self::DEFAULT_LIMIT; $i++) {
            $this->submit(['cf-turnstile-response' => 'token']);
        }
        $GLOBALS['minc_test_siteverify_requests'] = [];

        // Over the limit: a honeypot hit still gets the fake success...
        $this->assertSame(201, $this->submit([BotProtection::HONEYPOT_FIELD => 'spam'])->get_status());
        // ...and a normal attempt is stopped before Cloudflare is asked.
        $this->assertSame(429, $this->submit(['cf-turnstile-response' => 'token'])->get_status());
        $this->assertSame([], $GLOBALS['minc_test_siteverify_requests']);
    }

    // ------------------------------------------------------------ email timing

    public function test_no_submission_email_when_saving_attachments_fails() {
        // Make every insert into the attachments table fail.
        $fail_attachment_inserts = function ($query) {
            global $wpdb;
            $is_insert = stripos(ltrim($query), 'INSERT') === 0;
            return $is_insert && strpos($query, $wpdb->prefix . 'massinc_application_attachments') !== false ? '' : $query;
        };
        add_filter('query', $fail_attachment_inserts);

        $response = $this->submit();

        remove_filter('query', $fail_attachment_inserts);
        $this->assertSame(500, $response->get_status());
        $this->assertSame('massinc_attachment_failed', $response->get_data()['code']);
        $this->assertSame(0, $this->count_rows('massinc_applications'), 'The application should be rolled back.');
        $this->assert_no_email_sent();
    }
}
