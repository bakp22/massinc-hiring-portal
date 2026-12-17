<?php
namespace MassINC\Hiring\Models;

defined('ABSPATH') || exit;

class Application extends Model {
    /**
     * The hiring stages staff see, and the status each one is stored as.
     * (Reading goes the other way, see minc_hiring_stage_for_status(), where
     * the older "hired" status also shows as Offer.)
     */
    const STAGE_STATUSES = [
        'applied'   => 'submitted',
        'reviewing' => 'screening',
        'interview' => 'interview',
        'offer'     => 'offer',
        'rejected'  => 'rejected',
    ];

    /**
     * @param string $stage One of the keys of STAGE_STATUSES.
     * @return string|null The status to store, or null for an unknown stage.
     */
    public static function status_for_stage($stage) {
        return self::STAGE_STATUSES[$stage] ?? null;
    }

    /**
     * Change an application's status.
     *
     * @param int    $id
     * @param string $status
     * @return bool Whether the update ran (true even if the status was already that).
     */
    public static function update_status($id, $status) {
        global $wpdb;
        $id = absint($id);
        if (!$id || !in_array($status, self::STAGE_STATUSES, true)) {
            return false;
        }

        $result = $wpdb->update(
            $wpdb->prefix . 'massinc_applications',
            ['status' => $status, 'updated_at' => current_time('mysql')],
            ['id' => $id],
            ['%s', '%s'],
            ['%d']
        );

        return $result !== false;
    }

    public function get_status() {
        return (string) $this->get('status', 'submitted');
    }

    public function get_job_id() {
        return (int) $this->get('job_id', 0);
    }

    public function get_candidate_id() {
        return (int) $this->get('candidate_id', 0);
    }

    /**
     * Retrieve an application by ID.
     *
     * @param int $id
     * @return Application|null
     */
    public static function get_by_id($id) {
        global $wpdb;
        $id = absint($id);
        if (!$id) {
            return null;
        }

        $table = $wpdb->prefix . 'massinc_applications';
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE id = %d",
                $id
            ),
            ARRAY_A
        );

        return $row ? new self($row) : null;
    }

    /**
     * Whether a candidate has already applied to a given job.
     *
     * @param int $job_id
     * @param int $candidate_id
     * @return bool
     */
    public static function exists_for($job_id, $candidate_id) {
        global $wpdb;
        $job_id = absint($job_id);
        $candidate_id = absint($candidate_id);
        if (!$job_id || !$candidate_id) {
            return false;
        }

        $table = $wpdb->prefix . 'massinc_applications';
        return (bool) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT id FROM {$table} WHERE job_id = %d AND candidate_id = %d LIMIT 1",
                $job_id,
                $candidate_id
            )
        );
    }

    /**
     * Retrieve all application IDs belonging to a candidate.
     *
     * @param int $candidate_id
     * @return int[]
     */
    public static function get_ids_for_candidate($candidate_id) {
        global $wpdb;
        $candidate_id = absint($candidate_id);
        if (!$candidate_id) {
            return [];
        }

        $table = $wpdb->prefix . 'massinc_applications';
        $ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT id FROM {$table} WHERE candidate_id = %d ORDER BY id ASC",
                $candidate_id
            )
        );

        return array_map('intval', $ids ?: []);
    }

    /**
     * Insert application record into wp_massinc_applications mapping job_id and candidate_id.
     *
     * @param array $data
     * @return int|false Inserted ID on success, false on failure.
     */
    public static function create($data) {
        global $wpdb;
        $table = $wpdb->prefix . 'massinc_applications';

        $now = current_time('mysql');

        $job_id = absint($data['job_id'] ?? 0);
        $candidate_id = absint($data['candidate_id'] ?? 0);

        if (!$job_id || !$candidate_id) {
            return false;
        }

        $insert_data = [
            'job_id'           => $job_id,
            'candidate_id'     => $candidate_id,
            'resume_url'       => esc_url_raw($data['resume_url'] ?? ''),
            'cover_letter'     => isset($data['cover_letter']) ? wp_kses_post($data['cover_letter']) : null,
            'cover_letter_url' => esc_url_raw($data['cover_letter_url'] ?? ''),
            'status'           => sanitize_text_field($data['status'] ?? 'submitted'),
            'notes'            => isset($data['notes']) ? sanitize_textarea_field($data['notes']) : null,
            'created_at'       => $data['created_at'] ?? $now,
            'updated_at'       => $data['updated_at'] ?? $now,
        ];

        $format = ['%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s'];

        if (!empty($data['assigned_to'])) {
            $insert_data['assigned_to'] = absint($data['assigned_to']);
            $format[] = '%d';
        }

        $result = $wpdb->insert($table, $insert_data, $format);

        if ($result === false) {
            return false;
        }

        // No `massinc_application_submitted` here: the submission isn't
        // complete until its attachments are saved too. See announce_submitted().
        return (int) $wpdb->insert_id;
    }

    /**
     * Announce a fully saved submission (application row and its attachments),
     * which sends the applicant and staff emails. Call it only once nothing
     * else about the submission can fail, so no email goes out for an
     * application that is then rolled back.
     *
     * @param int $id
     * @return bool False if the application doesn't exist.
     */
    public static function announce_submitted($id) {
        $application = self::get_by_id($id);
        if (!$application) {
            return false;
        }

        /**
         * Fires once a new application and all its attachments are saved.
         *
         * @param int   $id   The application ID.
         * @param array $data The application row as stored in the database.
         */
        do_action('massinc_application_submitted', $application->get_id(), $application->to_array());
        return true;
    }

    /**
     * Delete an application row (used to roll back a failed submission).
     *
     * @param int $id
     * @return bool
     */
    public static function delete($id) {
        global $wpdb;
        $id = absint($id);
        if (!$id) {
            return false;
        }

        return (bool) $wpdb->delete($wpdb->prefix . 'massinc_applications', ['id' => $id], ['%d']);
    }
}
