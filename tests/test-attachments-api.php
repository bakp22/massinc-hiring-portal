<?php
use MassINC\Hiring\Attachments;
use MassINC\Hiring\Models\Attachment;
use MassINC\Hiring\Models\Candidate;
use MassINC\Hiring\Models\Job;

/**
 * Covers attachments on POST /massinc/v1/applications,
 * GET /massinc/v1/attachments/{id}/download, and
 * GET /massinc/v1/attachments/{id}/preview.
 */
class Test_Attachments_API extends WP_UnitTestCase {

    private $job_id;

    public function set_up() {
        parent::set_up();
        $this->job_id = Job::create([
            'title'           => 'Test Job',
            'description'     => 'A test job description.',
            'location'        => 'Remote',
            'employment_type' => 'full-time',
            'status'          => 'open',
        ]);
    }

    public function tear_down() {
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

    private function upload($name = 'resume.pdf', $contents = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n") {
        $tmp = wp_tempnam($name);
        file_put_contents($tmp, $contents);
        return [
            'name'     => $name,
            'type'     => 'application/octet-stream',
            'tmp_name' => $tmp,
            'error'    => UPLOAD_ERR_OK,
            'size'     => filesize($tmp),
        ];
    }

    private function docx_upload($name = 'cover.docx') {
        $tmp = wp_tempnam($name);
        $zip = new ZipArchive();
        $zip->open($tmp, ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<Types/>');
        $zip->addFromString('word/document.xml', '<document/>');
        $zip->close();
        return [
            'name'     => $name,
            'type'     => 'application/octet-stream',
            'tmp_name' => $tmp,
            'error'    => UPLOAD_ERR_OK,
            'size'     => filesize($tmp),
        ];
    }

    private function submit(array $files, array $extra = []) {
        $request = new WP_REST_Request('POST', '/massinc/v1/applications');
        foreach (array_merge([
            'first_name'      => 'Jane',
            'last_name'       => 'Doe',
            'applicant_email' => 'jane@example.com',
            'confirm_email'   => 'jane@example.com',
            'job_id'          => $this->job_id,
        ], $extra) as $key => $value) {
            $request->set_param($key, $value);
        }
        $request->set_file_params($files);
        return rest_get_server()->dispatch($request);
    }

    private function count_rows($table) {
        global $wpdb;
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}{$table}");
    }

    private function download($attachment_id) {
        return rest_get_server()->dispatch(
            new WP_REST_Request('GET', "/massinc/v1/attachments/{$attachment_id}/download")
        );
    }

    private function preview($attachment_id) {
        return rest_get_server()->dispatch(
            new WP_REST_Request('GET', "/massinc/v1/attachments/{$attachment_id}/preview")
        );
    }

    public function test_files_and_links_are_stored_privately() {
        $response = $this->submit(
            [
                'resume'          => $this->upload(),
                'cover_letter'    => $this->docx_upload(),
                'writing_samples' => [
                    'name'     => ['a.pdf', 'b.pdf'],
                    'type'     => ['', ''],
                    'tmp_name' => [$this->upload('a.pdf')['tmp_name'], $this->upload('b.pdf')['tmp_name']],
                    'error'    => [UPLOAD_ERR_OK, UPLOAD_ERR_OK],
                    'size'     => [20, 20],
                ],
            ],
            ['sample_urls' => ['https://example.com/one', ' ', 'https://example.com/two']]
        );

        $this->assertSame(201, $response->get_status());
        $attachments = Attachment::get_for_application($response->get_data()['application_id']);
        $kinds = array_map(function ($a) { return $a->get_kind(); }, $attachments);
        $this->assertSame(
            ['resume', 'cover_letter', 'writing_sample', 'writing_sample', 'link', 'link'],
            $kinds
        );

        $resume = $attachments[0];
        $this->assertSame('resume.pdf', $resume->get('original_name'));
        $this->assertSame('application/pdf', $resume->get('mime_type'));
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}\.pdf$/', $resume->get('stored_name'));
        $this->assertFileExists(Attachments::path_for($resume->get('stored_name')));
        $this->assertSame('https://example.com/one', $attachments[4]->get('url'));
    }

    public function test_storage_folder_denies_direct_access() {
        $dir = Attachments::directory();
        $this->assertFileExists($dir . '/index.php');
        $this->assertStringContainsString('Require all denied', file_get_contents($dir . '/.htaccess'));
    }

    public function test_resume_is_required_and_nothing_is_created() {
        $response = $this->submit([]);

        $this->assertSame(400, $response->get_status());
        $this->assertArrayHasKey('resume', $response->as_error()->get_error_data()['params']);
        $this->assertNull(Candidate::get_by_email('jane@example.com'));
        $this->assertSame(0, $this->count_rows('massinc_applications'));
    }

    public function test_rejects_unsupported_extension() {
        $response = $this->submit(['resume' => $this->upload('resume.exe', 'MZ binary')]);
        $this->assertSame(400, $response->get_status());
        $this->assertArrayHasKey('resume', $response->as_error()->get_error_data()['params']);
    }

    public function test_rejects_legacy_doc_files() {
        $response = $this->submit(['resume' => $this->upload('resume.doc', "\xD0\xCF\x11\xE0")]);
        $this->assertSame(400, $response->get_status());
    }

    public function test_rejects_file_whose_contents_do_not_match_its_extension() {
        $response = $this->submit(['resume' => $this->upload('resume.pdf', '<?php echo "not a pdf";')]);
        $this->assertSame(400, $response->get_status());
        $this->assertSame(0, $this->count_rows('massinc_applications'));

        $fake_docx = $this->submit(['resume' => $this->upload('resume.docx', 'PK just text')]);
        $this->assertSame(400, $fake_docx->get_status());
    }

    public function test_rejects_oversized_and_empty_files() {
        $big = $this->upload('big.pdf', '%PDF-' . str_repeat('a', Attachments::MAX_BYTES));
        $this->assertSame(400, $this->submit(['resume' => $big])->get_status());

        $this->assertSame(400, $this->submit(['resume' => $this->upload('empty.pdf', '')])->get_status());
    }

    public function test_rejects_php_upload_size_errors() {
        $file = $this->upload();
        $file['error'] = UPLOAD_ERR_INI_SIZE;
        $response = $this->submit(['resume' => $file]);

        $this->assertSame(400, $response->get_status());
        $this->assertStringContainsString('10 MB', $response->as_error()->get_error_message());
    }

    public function test_limits_writing_samples_to_three() {
        $names = ['1.pdf', '2.pdf', '3.pdf', '4.pdf'];
        $response = $this->submit([
            'resume'          => $this->upload(),
            'writing_samples' => [
                'name'     => $names,
                'type'     => array_fill(0, 4, ''),
                'tmp_name' => array_map(function ($n) { return $this->upload($n)['tmp_name']; }, $names),
                'error'    => array_fill(0, 4, UPLOAD_ERR_OK),
                'size'     => array_fill(0, 4, 20),
            ],
        ]);

        $this->assertSame(400, $response->get_status());
        $this->assertArrayHasKey('writing_samples', $response->as_error()->get_error_data()['params']);
    }

    public function test_rejects_invalid_links() {
        foreach (['not a url', 'javascript:alert(1)', 'ftp://example.com/file'] as $bad) {
            $response = $this->submit(['resume' => $this->upload()], ['sample_urls' => [$bad]]);
            $this->assertSame(400, $response->get_status(), $bad);
            $this->assertArrayHasKey('sample_url', $response->as_error()->get_error_data()['params']);
        }
    }

    public function test_limits_links_to_five() {
        $links = array_map(function ($i) { return "https://example.com/{$i}"; }, range(1, 6));
        $response = $this->submit(['resume' => $this->upload()], ['sample_urls' => $links]);
        $this->assertSame(400, $response->get_status());
    }

    public function test_download_requires_login_and_permission() {
        $response = $this->submit(['resume' => $this->upload()]);
        $attachment = Attachment::get_for_application($response->get_data()['application_id'])[0];

        wp_set_current_user(0);
        $this->assertSame(401, $this->download($attachment->get_id())->get_status());

        wp_set_current_user(self::factory()->user->create(['role' => 'subscriber']));
        $this->assertSame(403, $this->download($attachment->get_id())->get_status());

        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $this->assertSame(200, $this->download($attachment->get_id())->get_status());
    }

    public function test_download_returns_404_for_missing_files_and_links() {
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $this->assertSame(404, $this->download(999999)->get_status());

        $response = $this->submit(['resume' => $this->upload()], ['sample_urls' => ['https://example.com/x']]);
        $link = Attachment::get_for_application($response->get_data()['application_id'])[1];
        $this->assertSame(404, $this->download($link->get_id())->get_status());
    }

    public function test_path_for_rejects_names_we_did_not_generate() {
        $this->assertSame('', Attachments::path_for('../../wp-config.php'));
        $this->assertSame('', Attachments::path_for('resume.pdf'));
    }

    public function test_applying_to_a_second_position_keeps_each_applications_files() {
        $second_job_id = Job::create([
            'title'           => 'Second Job',
            'description'     => 'Another open job.',
            'location'        => 'Boston, MA',
            'employment_type' => 'full-time',
            'status'          => 'open',
        ]);

        $first_response = $this->submit(
            ['resume' => $this->upload('old_resume.pdf')],
            ['sample_urls' => ['https://example.com/old-portfolio']]
        );
        $this->assertSame(201, $first_response->get_status());
        $first_app_id = $first_response->get_data()['application_id'];

        $old_attachments = Attachment::get_for_application($first_app_id);
        $old_stored_path = Attachments::path_for($old_attachments[0]->get('stored_name'));
        $this->assertFileExists($old_stored_path);

        $second_response = $this->submit(
            [
                'resume'       => $this->upload('new_resume.pdf'),
                'cover_letter' => $this->docx_upload('new_cover.docx'),
            ],
            [
                'job_id'      => $second_job_id,
                'sample_urls' => ['https://example.com/new-portfolio'],
            ]
        );
        $this->assertSame(201, $second_response->get_status());
        $second_app_id = $second_response->get_data()['application_id'];
        $this->assertNotSame($first_app_id, $second_app_id);

        $first_attachments = Attachment::get_for_application($first_app_id);
        $this->assertCount(2, $first_attachments, 'The first position keeps only what was sent for it.');
        $this->assertSame('old_resume.pdf', $first_attachments[0]->get('original_name'));
        $this->assertSame('https://example.com/old-portfolio', $first_attachments[1]->get('url'));
        $this->assertFileExists($old_stored_path, 'The first application\'s resume must stay on disk.');

        $second_attachments = Attachment::get_for_application($second_app_id);
        $this->assertCount(3, $second_attachments);
        $this->assertSame('new_resume.pdf', $second_attachments[0]->get('original_name'));
        $this->assertSame('new_cover.docx', $second_attachments[1]->get('original_name'));
        $this->assertSame('https://example.com/new-portfolio', $second_attachments[2]->get('url'));
    }

    public function test_preview_requires_login_and_permission() {
        minc_hiring_register_roles();
        $response = $this->submit(['resume' => $this->upload()]);
        $attachment = Attachment::get_for_application($response->get_data()['application_id'])[0];

        wp_set_current_user(0);
        $this->assertSame(401, $this->preview($attachment->get_id())->get_status());

        wp_set_current_user(self::factory()->user->create(['role' => 'subscriber']));
        $this->assertSame(403, $this->preview($attachment->get_id())->get_status());

        wp_set_current_user(self::factory()->user->create(['role' => 'minc_hiring_staff']));
        $this->assertSame(200, $this->preview($attachment->get_id())->get_status());

        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $this->assertSame(200, $this->preview($attachment->get_id())->get_status());
    }

    public function test_preview_returns_404_for_missing_files_and_links() {
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $this->assertSame(404, $this->preview(999999)->get_status());

        $response = $this->submit(['resume' => $this->upload()], ['sample_urls' => ['https://example.com/x']]);
        $link = Attachment::get_for_application($response->get_data()['application_id'])[1];
        $this->assertSame(404, $this->preview($link->get_id())->get_status());
    }

    public function test_preview_serves_pdf_inline_with_security_headers() {
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $response = $this->submit(['resume' => $this->upload('my-resume.pdf')]);
        $attachment = Attachment::get_for_application($response->get_data()['application_id'])[0];

        $preview = $this->preview($attachment->get_id());
        $headers = $preview->get_headers();

        $this->assertSame(200, $preview->get_status());
        $this->assertSame('application/pdf', $headers['Content-Type']);
        $this->assertStringStartsWith('inline; filename="my-resume.pdf"', $headers['Content-Disposition']);
        $this->assertSame('SAMEORIGIN', $headers['X-Frame-Options']);
        $this->assertSame("frame-ancestors 'self'", $headers['Content-Security-Policy']);
        $this->assertSame('nosniff', $headers['X-Content-Type-Options']);
        $this->assertSame('private, no-store', $headers['Cache-Control']);
    }

    public function test_preview_serves_docx_as_sandboxed_html() {
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $response = $this->submit(['resume' => $this->docx_upload('candidate-cv.docx')]);
        $attachment = Attachment::get_for_application($response->get_data()['application_id'])[0];

        $preview = $this->preview($attachment->get_id());
        $headers = $preview->get_headers();

        $this->assertSame(200, $preview->get_status());
        $this->assertSame('text/html; charset=UTF-8', $headers['Content-Type']);
        $this->assertSame('inline', $headers['Content-Disposition']);
        $this->assertSame('SAMEORIGIN', $headers['X-Frame-Options']);
        $this->assertStringContainsString("default-src 'none'", $headers['Content-Security-Policy']);
        $this->assertStringContainsString("frame-ancestors 'self'", $headers['Content-Security-Policy']);
        $this->assertSame('private, no-store', $headers['Cache-Control']);
    }

    public function test_render_docx_preview_formats_content_and_escapes_untrusted_markup() {
        $tmp = wp_tempnam('rich.docx');
        $zip = new ZipArchive();
        $zip->open($tmp, ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<Types/>');
        $zip->addFromString(
            'word/_rels/document.xml.rels',
            '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rIdSafe" Target="https://example.com/portfolio"/>'
            . '<Relationship Id="rIdBad" Target="javascript:alert(1)"/>'
            . '</Relationships>'
        );
        $zip->addFromString(
            'word/document.xml',
            '<?xml version="1.0" encoding="UTF-8"?>'
            . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<w:body>'
            . '<w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>Jane Doe</w:t></w:r></w:p>'
            . '<w:p><w:r><w:rPr><w:b/></w:rPr><w:t>Experience</w:t></w:r><w:r><w:t> &lt;script&gt;alert(1)&lt;/script&gt;</w:t></w:r></w:p>'
            . '<w:p><w:pPr><w:numPr><w:ilvl w:val="0"/></w:numPr></w:pPr><w:r><w:t>Policy research</w:t></w:r></w:p>'
            . '<w:p><w:hyperlink r:id="rIdSafe"><w:r><w:t>Portfolio</w:t></w:r></w:hyperlink></w:p>'
            . '<w:p><w:hyperlink r:id="rIdBad"><w:r><w:t>Blocked</w:t></w:r></w:hyperlink></w:p>'
            . '<w:tbl><w:tr><w:tc><w:p><w:r><w:t>Skill</w:t></w:r></w:p></w:tc></w:tr></w:tbl>'
            . '</w:body></w:document>'
        );
        $zip->close();

        $html = Attachments::render_docx_preview($tmp, 'rich.docx');
        unlink($tmp);

        $this->assertStringContainsString('<h1>Jane Doe</h1>', $html);
        $this->assertStringContainsString('<strong>Experience</strong>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('<ul><li>Policy research</li></ul>', $html);
        $this->assertStringContainsString('href="https://example.com/portfolio"', $html);
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringContainsString('<td><p>Skill</p></td>', $html);
    }

    public function test_candidate_detail_and_admin_pages_expose_preview_controls() {
        minc_hiring_register_roles();
        $response = $this->submit(['resume' => $this->upload('preview-me.pdf')]);
        $app_id = $response->get_data()['application_id'];
        $attachment = Attachment::get_for_application($app_id)[0];

        wp_set_current_user(self::factory()->user->create(['role' => 'minc_hiring_staff']));
        $_GET['application'] = (string) $app_id;
        $detail_html = render_block(['blockName' => 'minc-hiring/candidate-detail', 'attrs' => []]);
        unset($_GET['application']);

        $this->assertStringContainsString('data-preview-trigger', $detail_html);
        $this->assertStringContainsString('data-preview-modal', $detail_html);
        $this->assertStringContainsString('/massinc/v1/attachments/' . $attachment->get_id() . '/preview', urldecode($detail_html));
        $this->assertStringContainsString('/massinc/v1/attachments/' . $attachment->get_id() . '/download', urldecode($detail_html));

        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        ob_start();
        minc_hiring_admin_applications_page();
        $admin_html = ob_get_clean();

        $this->assertStringContainsString('/massinc/v1/attachments/' . $attachment->get_id() . '/preview', urldecode($admin_html));
        $this->assertStringContainsString('/massinc/v1/attachments/' . $attachment->get_id() . '/download', urldecode($admin_html));
    }
}
