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
 */
class BotProtection {
    /** Name of the hidden honeypot field in the form. */
    const HONEYPOT_FIELD = 'website';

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

        return null;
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
