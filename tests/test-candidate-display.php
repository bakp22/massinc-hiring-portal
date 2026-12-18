<?php

class Test_Candidate_Display extends WP_UnitTestCase {

    public function test_dashboard_shows_one_half_star_for_any_displayed_fraction() {
        $four_and_a_half = ['full', 'full', 'full', 'full', 'half'];
        $cases = [
            [4.1, '4.1', $four_and_a_half],
            [13 / 3, '4.3', $four_and_a_half],
            [14 / 3, '4.7', $four_and_a_half],
            [4.9, '4.9', $four_and_a_half],
            [2.5, '2.5', ['full', 'full', 'half', 'empty', 'empty']],
            [4.04, '4.0', ['full', 'full', 'full', 'full', 'empty']],
            [5, '5.0', ['full', 'full', 'full', 'full', 'full']],
            [null, 'Not rated yet', ['empty', 'empty', 'empty', 'empty', 'empty']],
        ];

        foreach ($cases as [$average, $label, $expected_fill]) {
            $html = minc_hiring_rating($average, $average === null ? 0 : 3);
            $this->assertStringContainsString('>' . $label . '</span>', $html);
            preg_match_all('/massinc-star is-(full|half|empty)/', $html, $matches);
            $this->assertSame($expected_fill, $matches[1], $label);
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
