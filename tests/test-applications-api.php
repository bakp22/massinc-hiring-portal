<?php
use MassINC\Hiring\Models\Application;
use MassINC\Hiring\Models\Candidate;
use MassINC\Hiring\Models\Job;

/**
 * Covers POST /massinc/v1/applications.
 */
class Test_Applications_API extends WP_UnitTestCase {

    private function create_open_job(array $overrides = []) {
        return Job::create(array_merge([
            'title'           => 'Test Job',
            'description'     => 'A test job description.',
            'location'        => 'Remote',
            'employment_type' => 'full-time',
            'status'          => 'open',
        ], $overrides));
    }

    /**
     * A resume is required, so attach a minimal valid one unless the caller
     * passes its own $files.
     */
    private function dispatch_application(array $params, ?array $files = null) {
        $request = new WP_REST_Request('POST', '/massinc/v1/applications');
        foreach ($params as $key => $value) {
            $request->set_param($key, $value);
        }
        $request->set_file_params($files ?? ['resume' => $this->make_upload()]);
        return rest_get_server()->dispatch($request);
    }

    private function make_upload($name = 'resume.pdf', $contents = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n") {
        $tmp = wp_tempnam($name);
        file_put_contents($tmp, $contents);
        return [
            'name'     => $name,
            'type'     => 'application/pdf',
            'tmp_name' => $tmp,
            'error'    => UPLOAD_ERR_OK,
            'size'     => filesize($tmp),
        ];
    }

    public function test_valid_submission_persists_all_submitted_fields() {
        $job_id = $this->create_open_job();

        $response = $this->dispatch_application([
            'first_name'      => 'Jane',
            'last_name'       => 'Doe',
            'applicant_email' => 'jane@example.com',
            'confirm_email'   => 'jane@example.com',
            'phone'           => '111-222-3333',
            'job_id'          => $job_id,
        ]);

        $this->assertSame(201, $response->get_status());
        $data = $response->get_data();
        $this->assertSame('submitted', $data['status']);
        $this->assertArrayHasKey('application_id', $data);

        $candidate = Candidate::get_by_email('jane@example.com');
        $this->assertNotNull($candidate, 'Candidate was not created.');
        $this->assertSame('Jane', $candidate->get('first_name'));
        $this->assertSame('Doe', $candidate->get('last_name'));
        $this->assertSame('jane@example.com', $candidate->get('email'));
        $this->assertSame('1112223333', $candidate->get('phone'));

        $application = Application::get_by_id($data['application_id']);
        $this->assertNotNull($application, 'Application was not created.');
        $this->assertSame($job_id, $application->get_job_id());
        $this->assertSame($candidate->get_id(), $application->get_candidate_id());
    }

    public function test_names_and_phone_are_sanitized() {
        $job_id = $this->create_open_job();

        $this->dispatch_application([
            'first_name'      => '  <b>Jane</b>  ',
            'last_name'       => "Doe\n\n",
            'applicant_email' => 'sanitize@example.com',
            'confirm_email'   => 'sanitize@example.com',
            'phone'           => '(111) 222-3333',
            'job_id'          => $job_id,
        ]);

        $candidate = Candidate::get_by_email('sanitize@example.com');
        $this->assertNotNull($candidate);
        $this->assertSame('Jane', $candidate->get('first_name'), 'HTML tags/whitespace should be stripped.');
        $this->assertSame('Doe', $candidate->get('last_name'), 'Line breaks/whitespace should be stripped.');
        $this->assertSame('1112223333', $candidate->get('phone'), 'Phone should be normalized to digits only.');
    }

    public function test_names_are_normalized_to_title_case() {
        $job_id = $this->create_open_job();

        $this->dispatch_application([
            'first_name'      => 'JOHN',
            'last_name'       => 'smith-jones',
            'applicant_email' => 'titlecase@example.com',
            'confirm_email'   => 'titlecase@example.com',
            'job_id'          => $job_id,
        ]);

        $candidate = Candidate::get_by_email('titlecase@example.com');
        $this->assertSame('John', $candidate->get('first_name'));
        $this->assertSame('Smith-Jones', $candidate->get('last_name'));
    }

    public function test_email_confirmation_ignores_case_and_surrounding_spaces() {
        $job_id = $this->create_open_job();

        $response = $this->dispatch_application([
            'first_name'      => 'Jane',
            'last_name'       => 'Doe',
            'applicant_email' => '  MixedCase@EXAMPLE.com ',
            'confirm_email'   => ' mixedcase@example.com  ',
            'job_id'          => $job_id,
        ]);

        $this->assertSame(201, $response->get_status());
        $this->assertNotNull(Candidate::get_by_email('mixedcase@example.com'), 'Email should be stored lowercase.');
    }

    public function test_email_confirmation_errors_are_returned_before_saving() {
        $job_id = $this->create_open_job();
        $params = [
            'first_name'      => 'Jane',
            'last_name'       => 'Doe',
            'applicant_email' => 'jane@example.com',
            'job_id'          => $job_id,
        ];

        foreach ([
            '   ' => 'Please confirm your email address.',
            'jane@example.org' => "Email addresses don't match.",
            'ja ne@example.com' => "Email addresses don't match.",
        ] as $confirm_email => $message) {
            $response = $this->dispatch_application($params + ['confirm_email' => $confirm_email], []);

            $this->assertSame(400, $response->get_status());
            $this->assertSame(['confirm_email' => $message], $response->get_data()['data']['params']);
            $this->assertNull(Candidate::get_by_email('jane@example.com'));
        }
    }

    public function test_missing_required_fields_return_400() {
        $job_id = $this->create_open_job();

        $base = [
            'first_name'      => 'Jane',
            'last_name'       => 'Doe',
            'applicant_email' => 'required-fields@example.com',
            'confirm_email'   => 'required-fields@example.com',
            'job_id'          => $job_id,
        ];

        foreach (['first_name', 'last_name', 'applicant_email', 'confirm_email', 'job_id'] as $missing_field) {
            $params = $base;
            unset($params[$missing_field]);

            $response = $this->dispatch_application($params);
            $this->assertSame(400, $response->get_status(), "Missing {$missing_field} should return 400.");
        }
    }

    public function test_whitespace_only_name_returns_400() {
        $job_id = $this->create_open_job();

        $response = $this->dispatch_application([
            'first_name'      => '   ',
            'last_name'       => 'Doe',
            'applicant_email' => 'whitespace-name@example.com',
            'confirm_email'   => 'whitespace-name@example.com',
            'job_id'          => $job_id,
        ]);

        $this->assertSame(400, $response->get_status(), 'A present-but-empty/whitespace name should be rejected, not just a missing one.');
    }

    public function test_invalid_phone_is_rejected_even_when_optional() {
        $params = [
            'first_name'      => 'Jane',
            'last_name'       => 'Doe',
            'applicant_email' => 'invalidphone@example.com',
            'confirm_email'   => 'invalidphone@example.com',
            'job_id'          => $this->create_open_job(['required_fields' => ['resume' => false]]),
        ];

        foreach (['111-111-111', '123456789012', 'abc-not-a-number', '6175550100x', '---'] as $phone) {
            $response = $this->dispatch_application($params + ['phone' => $phone], []);
            $this->assertSame(400, $response->get_status(), $phone);
            $this->assertSame('Please enter a phone number with 10 or 11 digits.', $response->get_data()['data']['params']['phone']);
            $this->assertNull(Candidate::get_by_email($params['applicant_email']));
        }
    }

    public static function formatted_phone_numbers() {
        return [
            ['111-111-1111', '1111111111'],
            ['012.345.6789', '0123456789'],
            ['+1 (617) 555-0142', '16175550142'],
        ];
    }

    /** @dataProvider formatted_phone_numbers */
    public function test_phone_is_stored_as_digits_including_country_code($phone, $expected) {
        $response = $this->dispatch_application([
            'first_name'      => 'Jane',
            'last_name'       => 'Doe',
            'applicant_email' => 'phone@example.com',
            'confirm_email'   => 'phone@example.com',
            'phone'           => $phone,
            'job_id'          => $this->create_open_job(['required_fields' => ['phone' => true, 'resume' => false]]),
        ], []);

        $this->assertSame(201, $response->get_status());
        $this->assertSame($expected, Candidate::get_by_email('phone@example.com')->get('phone'));
    }

    public function test_phone_is_optional() {
        $job_id = $this->create_open_job();

        $response = $this->dispatch_application([
            'first_name'      => 'Jane',
            'last_name'       => 'Doe',
            'applicant_email' => 'nophone@example.com',
            'confirm_email'   => 'nophone@example.com',
            'job_id'          => $job_id,
        ]);

        $this->assertSame(201, $response->get_status(), 'Missing phone should NOT be rejected.');
    }

    public function test_invalid_email_returns_400() {
        $job_id = $this->create_open_job();

        $response = $this->dispatch_application([
            'first_name'      => 'Jane',
            'last_name'       => 'Doe',
            'applicant_email' => 'not-an-email',
            'confirm_email'   => 'not-an-email',
            'job_id'          => $job_id,
        ]);

        $this->assertSame(400, $response->get_status());
    }

    public function test_non_integer_job_id_returns_400() {
        $response = $this->dispatch_application([
            'first_name'      => 'Jane',
            'last_name'       => 'Doe',
            'applicant_email' => 'badjobid@example.com',
            'confirm_email'   => 'badjobid@example.com',
            'job_id'          => '5.5',
        ]);

        $this->assertSame(400, $response->get_status(), 'A non-integer job_id should be rejected by validation, not silently truncated.');
    }

    public function test_closed_job_returns_400() {
        $closed_job_id = $this->create_open_job(['status' => 'closed']);

        $response = $this->dispatch_application([
            'first_name'      => 'Jane',
            'last_name'       => 'Doe',
            'applicant_email' => 'closedjob@example.com',
            'confirm_email'   => 'closedjob@example.com',
            'job_id'          => $closed_job_id,
        ]);

        $this->assertSame(400, $response->get_status());
    }

    public function test_nonexistent_job_id_returns_400() {
        $response = $this->dispatch_application([
            'first_name'      => 'Jane',
            'last_name'       => 'Doe',
            'applicant_email' => 'nosuchjob@example.com',
            'confirm_email'   => 'nosuchjob@example.com',
            'job_id'          => 999999,
        ]);

        $this->assertSame(400, $response->get_status(), 'A job_id with no matching job at all should 400, independent of the closed-job check.');
    }

    public function test_zero_job_id_returns_400() {
        $response = $this->dispatch_application([
            'first_name'      => 'Jane',
            'last_name'       => 'Doe',
            'applicant_email' => 'zerojobid@example.com',
            'confirm_email'   => 'zerojobid@example.com',
            'job_id'          => '0',
        ]);

        $this->assertSame(400, $response->get_status(), 'job_id=0 passes ctype_digit but must fail the > 0 check.');
    }

    public function test_reapplying_with_same_email_updates_existing_candidate() {
        $job_id_1 = $this->create_open_job(['title' => 'Job One']);
        $job_id_2 = $this->create_open_job(['title' => 'Job Two']);

        $this->dispatch_application([
            'first_name'      => 'Jane',
            'last_name'       => 'Doe',
            'applicant_email' => 'reapply@example.com',
            'confirm_email'   => 'reapply@example.com',
            'phone'           => '111-222-3333',
            'job_id'          => $job_id_1,
        ]);
        $first_candidate = Candidate::get_by_email('reapply@example.com');

        $response = $this->dispatch_application([
            'first_name'      => 'Janet',
            'last_name'       => 'Doe-Smith',
            'applicant_email' => 'reapply@example.com',
            'confirm_email'   => 'reapply@example.com',
            'phone'           => '999-888-7777',
            'job_id'          => $job_id_2,
        ]);
        $this->assertSame(201, $response->get_status());

        $updated_candidate = Candidate::get_by_email('reapply@example.com');
        $this->assertSame(
            $first_candidate->get_id(),
            $updated_candidate->get_id(),
            'Reapplying should reuse the existing candidate, not create a second one.'
        );
        $this->assertSame('Janet', $updated_candidate->get('first_name'));
        $this->assertSame('Doe-Smith', $updated_candidate->get('last_name'));
        $this->assertSame('9998887777', $updated_candidate->get('phone'));
    }

    public function test_reapplying_with_same_name_updates_existing_candidate() {
        $job_id_1 = $this->create_open_job(['title' => 'Job One']);
        $job_id_2 = $this->create_open_job(['title' => 'Job Two']);

        $this->dispatch_application([
            'first_name'      => 'Alex',
            'last_name'       => 'Rivera',
            'applicant_email' => 'alex.old@example.com',
            'confirm_email'   => 'alex.old@example.com',
            'phone'           => '111-222-3333',
            'job_id'          => $job_id_1,
        ]);
        $first_candidate = Candidate::get_by_email('alex.old@example.com');

        $response = $this->dispatch_application([
            'first_name'      => 'alex',
            'last_name'       => 'RIVERA',
            'applicant_email' => 'alex.new@example.com',
            'confirm_email'   => 'alex.new@example.com',
            'phone'           => '444-555-6666',
            'job_id'          => $job_id_2,
        ]);
        $this->assertSame(201, $response->get_status());

        $updated_candidate = Candidate::get_by_id($first_candidate->get_id());
        $this->assertNotNull($updated_candidate);
        $this->assertSame('Alex', $updated_candidate->get('first_name'));
        $this->assertSame('Rivera', $updated_candidate->get('last_name'));
        $this->assertSame('alex.new@example.com', $updated_candidate->get('email'), 'Past email should be updated with new email.');
        $this->assertSame('4445556666', $updated_candidate->get('phone'), 'Past phone should be updated with new phone.');
    }

    public function test_applying_to_same_job_twice_returns_409() {
        $job_id = $this->create_open_job(['title' => 'Job One']);
        $payload = [
            'first_name'      => 'Jane',
            'last_name'       => 'Doe',
            'applicant_email' => 'dupe@example.com',
            'confirm_email'   => 'dupe@example.com',
            'phone'           => '111-222-3333',
            'job_id'          => $job_id,
        ];

        $this->assertSame(201, $this->dispatch_application($payload)->get_status());

        $payload['first_name'] = 'Janet';
        $response = $this->dispatch_application($payload);
        $this->assertSame(409, $response->get_status());

        $candidate = Candidate::get_by_email('dupe@example.com');
        $this->assertSame('Jane', $candidate->get('first_name'), 'A rejected duplicate must not update the candidate.');
    }
}
