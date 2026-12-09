<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace local_datacurso_heatmap;

use local_datacurso_heatmap\local\population;
use local_datacurso_heatmap\local\report;
use local_datacurso_heatmap\local\snapshot;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/endpoint_runner.php');

/**
 * The compare tab of the real view.php: the "Compare with" choice decides which range is used,
 * and a comparison that cannot run says why in the tab itself, not only in the filter card.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\view_state
 * @covers \local_datacurso_heatmap\local\tab_data
 * @covers \local_datacurso_heatmap\output\report_page
 */
final class compare_view_test extends \advanced_testcase {
    use endpoint_runner;

    /** @var \stdClass Course fixture. */
    private \stdClass $course;

    /**
     * Course with one activity and an editing teacher, who is the current user.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        population::reset_cache();
        report::reset_request_cache();
        snapshot::reset_request_state();

        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course(['startdate' => time() - 60 * DAYSECS]);
        $generator->create_module('page', ['course' => $this->course->id]);
        $teacher = $generator->create_user();
        $generator->enrol_user($teacher->id, $this->course->id, 'editingteacher');
        $this->setUser($teacher);
    }

    /**
     * Restore the request method other tests may rely on.
     */
    protected function tearDown(): void {
        unset($_SERVER['REQUEST_METHOD']);
        snapshot::reset_request_state();
        parent::tearDown();
    }

    /**
     * Today, shifted, as Y-m-d in the user's timezone.
     *
     * @param int $days Offset in days (negative = past).
     * @return string
     */
    private function day(int $days): string {
        $today = new \DateTimeImmutable('today', \core_date::get_user_timezone_object());
        if ($days >= 0) {
            return $today->modify('+' . $days . ' days')->format('Y-m-d');
        }
        return $today->modify($days . ' days')->format('Y-m-d');
    }

    /**
     * Render view.php with the given compare tab params.
     *
     * @param array $params Request params besides the course id.
     * @return string Raw page output.
     */
    private function view(array $params): string {
        $response = $this->run_endpoint('view.php', ['courseid' => $this->course->id] + $params, 'GET', false);
        return $response['raw'];
    }

    /**
     * The middle panel of the compare tab (the section rendered by templates/compare.mustache).
     *
     * @param string $raw Raw page output.
     * @return string
     */
    private function compare_panel(string $raw): string {
        $start = strpos($raw, 'data-region="compare"');
        $this->assertNotFalse($start, 'The compare panel is rendered.');
        $end = strpos($raw, '</section>', $start);
        $this->assertNotFalse($end);
        return substr($raw, $start, $end - $start);
    }

    /**
     * The "Compare with" choice that is selected: the option marked selected in that select only,
     * since the other views have selects of their own.
     *
     * @param string $raw Raw page output.
     * @return string The option value, or an empty string when none is selected.
     */
    private function selected_compare_preset(string $raw): string {
        $found = preg_match('/<select[^>]*name="cmpcomparepreset".*?<\/select>/s', $raw, $select);
        $this->assertSame(1, $found, 'The compare tab has its "Compare with" select.');
        preg_match('/<option value="([^"]*)"[^>]*\sselected\b/', $select[0], $option);
        return $option[1] ?? '';
    }

    /**
     * After a new period is chosen with "Previous period" selected, the old previous-period dates
     * the form still sends are ignored: no error, the comparison (or "Calculating…") shows, and the
     * choice stays.
     *
     * Case: MDL-UNIT-013.
     * Case: MDL-E2E-008.
     */
    public function test_previous_period_survives_a_new_current_period(): void {
        $raw = $this->view([
            'cmpfrom' => $this->day(-59), 'cmpto' => $this->day(0),
            'comparefrom' => $this->day(-29), 'compareto' => $this->day(-1),
            'cmpcomparepreset' => 'previous',
        ]);
        $error = get_string('invalidcomparerange', 'local_datacurso_heatmap');

        $this->assertStringNotContainsString($error, $raw);
        // The panel shows the comparison, the welcome of an empty tab, or "Calculating…" while one of the two ranges is prepared.
        $panel = $this->compare_panel($raw);
        $nodata = get_string('compare:nodata', 'local_datacurso_heatmap');
        $shown = str_contains($panel, $nodata) || str_contains($panel, 'data-region="snapshot-pending"')
            || str_contains($panel, 'data-region="empty-state"');
        $this->assertTrue($shown, 'The compare panel is not empty.');
        $this->assertSame('previous', $this->selected_compare_preset($raw));

        $expected = report::default_compare_range($this->day(-59), $this->day(0), report::MAX_COMPARE_RANGE_DAYS);
        $this->assertMatchesRegularExpression('/name="comparefrom"\s+value="' . $expected['from'] . '"/', $raw);
        $this->assertMatchesRegularExpression('/name="compareto"\s+value="' . $expected['to'] . '"/', $raw);
    }

    /**
     * A custom range that overlaps the current period shows the error in the compare tab itself.
     *
     * Case: MDL-UNIT-013.
     */
    public function test_overlapping_custom_range_shows_the_error_in_the_panel(): void {
        $error = get_string('invalidcomparerange', 'local_datacurso_heatmap');
        $custom = $this->view([
            'cmpfrom' => $this->day(-9), 'cmpto' => $this->day(0),
            'comparefrom' => $this->day(-5), 'compareto' => $this->day(-1),
            'cmpcomparepreset' => 'custom',
        ]);
        $this->assertStringContainsString($error, $this->compare_panel($custom));
        $this->assertSame('custom', $this->selected_compare_preset($custom));

        // An old link without the choice is still a custom range, with the same message.
        $legacy = $this->view([
            'cmpfrom' => $this->day(-9), 'cmpto' => $this->day(0),
            'comparefrom' => $this->day(-5), 'compareto' => $this->day(-1),
        ]);
        $this->assertStringContainsString($error, $this->compare_panel($legacy));
    }
}
