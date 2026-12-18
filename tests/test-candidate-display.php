<?php

class Test_Candidate_Display extends WP_UnitTestCase {

    public function test_dashboard_star_fill_matches_the_displayed_average() {
        $cases = [
            [13 / 3, '4.3', [100, 100, 100, 100, 30]],
            [14 / 3, '4.7', [100, 100, 100, 100, 70]],
            [4.9, '4.9', [100, 100, 100, 100, 90]],
            [2.5, '2.5', [100, 100, 50, 0, 0]],
            [5, '5.0', [100, 100, 100, 100, 100]],
            [null, 'Not rated yet', [0, 0, 0, 0, 0]],
        ];

        foreach ($cases as [$average, $label, $expected_fill]) {
            $html = minc_hiring_rating($average, $average === null ? 0 : 3);
            $this->assertStringContainsString('>' . $label . '</span>', $html);
            preg_match_all('/--star-fill:\s*(\d+)%/', $html, $matches);
            $this->assertSame($expected_fill, array_map('intval', $matches[1]), $label);
        }
    }

    public function test_all_applicant_links_use_the_globe_icon() {
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $_GET['demo'] = '1';
        $_GET['application'] = 'sample-daniel';
        $html = do_blocks('<!-- wp:minc-hiring/candidate-detail /-->');
        unset($_GET['demo'], $_GET['application']);

        $this->assertStringContainsString('href="https://www.linkedin.com/in/danielreyes"', $html);
        $this->assertStringContainsString('href="https://github.com/danielreyes"', $html);
        $this->assertStringContainsString('href="https://danielreyes.com"', $html);
        $this->assertSame(3, substr_count($html, trim(minc_hiring_icon('globe'))));
    }
}
