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

namespace local_datacurso_heatmap\reportbuilder;

use local_datacurso_heatmap\local\population;
use local_datacurso_heatmap\local\report;
use local_datacurso_heatmap\local\view_state;
use local_datacurso_heatmap\reportbuilder\local\systemreports\compare_activities;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/course_rows.php');

/**
 * The Before / after table as a Report Builder system report: one row per activity with the two
 * periods in separate columns, biggest drop first, sortable and paged, nothing under the minimum
 * group size, and the capability and group access checked again on every load.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\reportbuilder\local\systemreports\compare_activities
 * @covers \local_datacurso_heatmap\reportbuilder\local\entities\compare_row
 * @covers \local_datacurso_heatmap\local\compare_rows
 */
final class compare_activities_test extends \advanced_testcase {
    use course_rows;

    /**
     * Clear the per-request caches that survive between tests.
     */
    protected function setUp(): void {
        parent::setUp();
        population::reset_cache();
        report::reset_request_cache();
    }

    /**
     * Course with students and pages.
     *
     * @param int $students Number of students.
     * @param int $pages Number of pages.
     * @param int $mincohort Minimum group size.
     * @return array{0: \stdClass, 1: \stdClass[], 2: int[]} Course, students, page cmids.
     */
    private function course(int $students, int $pages, int $mincohort = 2): array {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');
        set_config('mincohortsize', $mincohort, 'local_datacurso_heatmap');
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $users = [];
        for ($i = 0; $i < $students; $i++) {
            $users[] = $generator->create_user();
            $generator->enrol_user(end($users)->id, $course->id, 'student');
        }
        $cmids = [];
        for ($i = 1; $i <= $pages; $i++) {
            $cmids[] = (int) $generator->create_module('page', ['course' => $course->id, 'name' => sprintf('Page %02d', $i)])->cmid;
        }
        return [$course, $users, $cmids];
    }

    /**
     * One visit of a student, a number of days ago.
     *
     * @param \stdClass $course Course.
     * @param int $cmid Activity.
     * @param \stdClass $student Student.
     * @param int $daysago Days before today.
     * @param int $seconds Active seconds.
     */
    private function visit(\stdClass $course, int $cmid, \stdClass $student, int $daysago, int $seconds = 10): void {
        global $DB;
        $day = (int) (floor(time() / DAYSECS) * DAYSECS) - $daysago * DAYSECS;
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $course->id, 'cmid' => $cmid, 'userid' => $student->id, 'day' => $day,
            'seconds' => $seconds, 'maxscroll' => 0, 'views' => 1, 'rageclicks' => 0, 'deadclicks' => 0,
            'timemodified' => time(),
        ]);
    }

    /**
     * The report parameters of the last ten days against the ten days before.
     *
     * @param \stdClass $course Course.
     * @param array $extra Raw view state values to add or replace.
     * @return array
     */
    private function parameters(\stdClass $course, array $extra = []): array {
        $today = new \DateTimeImmutable('today', \core_date::get_user_timezone_object());
        $state = view_state::from_array($course, $extra + [
            'cmpfrom' => $today->modify('-9 days')->format('Y-m-d'),
            'cmpto' => $today->format('Y-m-d'),
            'cmpcomparepreset' => 'custom',
            'comparefrom' => $today->modify('-19 days')->format('Y-m-d'),
            'compareto' => $today->modify('-10 days')->format('Y-m-d'),
        ]);
        return compare_activities::parameters($state);
    }

    /**
     * Three pages: reach falls 50 points, stays and rises 50 points between the two periods.
     *
     * @return array{0: \stdClass, 1: int[]} Course, cmids.
     */
    private function three_pages(): array {
        [$course, $users, $cmids] = $this->course(4, 3);
        // Page 01: 3 of 4 before (270 s in all), 1 now. Page 02: 2 and 2. Page 03: 1 and 3, time never measured before.
        foreach ([0, 1, 2] as $i) {
            $this->visit($course, $cmids[0], $users[$i], 15, 90);
        }
        $this->visit($course, $cmids[0], $users[0], 2);
        foreach ([0, 1] as $i) {
            $this->visit($course, $cmids[1], $users[$i], 14);
            $this->visit($course, $cmids[1], $users[$i], 1);
        }
        $this->visit($course, $cmids[2], $users[0], 16, 0);
        foreach ([0, 1, 2] as $i) {
            $this->visit($course, $cmids[2], $users[$i], 3);
        }
        return [$course, $cmids];
    }

    /**
     * Each activity is one row with both periods in their own columns, the biggest drop first.
     */
    public function test_rows_have_both_periods_in_separate_columns_and_open_with_the_biggest_drop(): void {
        [$course] = $this->three_pages();
        $parameters = $this->parameters($course);
        $report = $this->create_course_report(compare_activities::class, $course, $parameters);

        $result = $this->course_report_rows($report, $parameters);

        $this->assertSame(3, $result['total']);
        $names = array_map(fn(array $row): string => strip_tags($row['activity']), $result['rows']);
        $this->assertSame(['Page 01', 'Page 02', 'Page 03'], $names);
        $first = $result['rows'][0];
        $this->assertSame(
            ['activity', 'section', 'reachbefore', 'reachafter', 'change', 'viewsbefore', 'viewsafter', 'timebefore',
                'timeafter', 'meaning'],
            array_keys($first)
        );
        $this->assertSame('75%', $first['reachbefore']);
        $this->assertSame('25%', $first['reachafter']);
        $this->assertSame('down 50 points', strip_tags($first['change']));
        $this->assertSame('3', $first['viewsbefore']);
        $this->assertSame('1', $first['viewsafter']);
        $this->assertSame('1 min 30 s', $first['timebefore']);
        $this->assertSame('10 s', $first['timeafter']);
        $this->assertSame('Many fewer students entered; check whether it is still visible or useful', $first['meaning']);
        // Time nobody measured says so, never "0 min".
        $this->assertSame(get_string('nodata', 'local_datacurso_heatmap'), $result['rows'][2]['timebefore']);
        foreach ($result['rows'] as $row) {
            $this->assertDoesNotMatchRegularExpression('/[→▲▼↑↓]/u', implode(' ', $row));
        }
    }

    /**
     * Activity only in the later period: the earlier columns read "No data" and no change is given, so
     * there is no fake rise from 0 %.
     */
    public function test_a_period_without_data_reads_no_data_and_has_no_change(): void {
        [$course, $users, $cmids] = $this->course(4, 2);
        $this->visit($course, $cmids[0], $users[0], 2, 60);
        $this->visit($course, $cmids[0], $users[1], 3, 60);
        $this->visit($course, $cmids[1], $users[0], 1, 30);
        $parameters = $this->parameters($course);
        $report = $this->create_course_report(compare_activities::class, $course, $parameters);

        $result = $this->course_report_rows($report, $parameters);

        $this->assertSame(2, $result['total']);
        $nodata = get_string('nodata', 'local_datacurso_heatmap');
        foreach ($result['rows'] as $row) {
            foreach (['reachbefore', 'viewsbefore', 'timebefore'] as $column) {
                $this->assertSame($nodata, $row[$column], $column);
            }
            $this->assertSame($nodata, strip_tags($row['change']));
            $this->assertNotSame($nodata, $row['reachafter']);
            $this->assertNotSame($nodata, $row['timeafter']);
        }
        $this->assertSame('50%', $result['rows'][0]['reachafter']);
    }

    /**
     * The mirror image: activity only in the earlier period.
     */
    public function test_the_later_period_without_data_reads_no_data_too(): void {
        [$course, $users, $cmids] = $this->course(4, 1);
        $this->visit($course, $cmids[0], $users[0], 15, 60);
        $parameters = $this->parameters($course);
        $report = $this->create_course_report(compare_activities::class, $course, $parameters);

        $result = $this->course_report_rows($report, $parameters);

        $nodata = get_string('nodata', 'local_datacurso_heatmap');
        $this->assertSame(1, $result['total']);
        $row = $result['rows'][0];
        $this->assertSame('25%', $row['reachbefore']);
        foreach (['reachafter', 'viewsafter', 'timeafter'] as $column) {
            $this->assertSame($nodata, $row[$column], $column);
        }
        $this->assertSame($nodata, strip_tags($row['change']));
    }

    /**
     * Whatever the column, the table can be sorted by it, and ties keep the activity order.
     */
    public function test_every_column_sorts_the_rows(): void {
        [$course] = $this->three_pages();
        $parameters = $this->parameters($course);
        $report = $this->create_course_report(compare_activities::class, $course, $parameters);

        $byafter = $this->course_report_rows($report, $parameters, [], '', 25, 0, ['reachafter' => SORT_DESC]);
        $this->assertSame(
            ['Page 03', 'Page 02', 'Page 01'],
            array_map(fn(array $row): string => strip_tags($row['activity']), $byafter['rows'])
        );
        $byname = $this->course_report_rows($report, $parameters, [], '', 25, 0, ['activity' => SORT_DESC]);
        $this->assertSame(
            ['Page 03', 'Page 02', 'Page 01'],
            array_map(fn(array $row): string => strip_tags($row['activity']), $byname['rows'])
        );
        foreach ($report->get_active_columns() as $column) {
            $this->assertTrue($column->get_is_sortable(), $column->get_name());
        }
    }

    /**
     * The table pages by 25.
     */
    public function test_the_table_has_pages_of_25(): void {
        [$course, $users, $cmids] = $this->course(4, 27);
        // Every activity needs students in one of the periods to be listed.
        foreach ($cmids as $cmid) {
            $this->visit($course, $cmid, $users[0], 2);
            $this->visit($course, $cmid, $users[1], 2);
        }
        // A period without any data is not compared, so the first activity was visited before too.
        $this->visit($course, $cmids[0], $users[2], 15);
        $parameters = $this->parameters($course);
        $report = $this->create_course_report(compare_activities::class, $course, $parameters);

        $first = $this->course_report_rows($report, $parameters);
        $last = $this->course_report_rows($report, $parameters, [], '', 25, 1);

        $this->assertSame(27, $first['total']);
        $this->assertCount(25, $first['rows']);
        $this->assertCount(2, $last['rows']);
    }

    /**
     * The activity name filter narrows the list.
     */
    public function test_the_activity_name_filter_narrows_the_rows(): void {
        [$course] = $this->three_pages();
        $parameters = $this->parameters($course);
        $report = $this->create_course_report(compare_activities::class, $course, $parameters);

        $result = $this->course_report_rows($report, $parameters, [
            'compare_row:activity_operator' => \core_reportbuilder\local\filters\text::CONTAINS,
            'compare_row:activity_value' => 'Page 02',
        ]);

        $this->assertSame(1, $result['total']);
        $this->assertSame('Page 02', strip_tags($result['rows'][0]['activity']));
    }

    /**
     * Under the current minimum group size no figure reaches the table.
     */
    public function test_figures_only_at_the_current_minimum_group_size(): void {
        [$course] = $this->three_pages();
        set_config('mincohortsize', 5, 'local_datacurso_heatmap');
        report::reset_request_cache();
        $parameters = $this->parameters($course);
        $report = $this->create_course_report(compare_activities::class, $course, $parameters);

        $result = $this->course_report_rows($report, $parameters);

        $this->assertSame(0, $result['total']);
        $this->assertSame([], $result['rows']);
    }

    /**
     * The capability is checked again on every load.
     */
    public function test_can_view_needs_the_capability(): void {
        [$course] = $this->three_pages();
        $parameters = $this->parameters($course);
        $report = $this->create_course_report(compare_activities::class, $course, $parameters);
        $report->require_can_view();

        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'student'));
        $this->expectException(\core_reportbuilder\exception\report_access_exception::class);
        $report->require_can_view();
    }

    /**
     * The capability alone is not enough: like the report page, the table needs access to the course.
     */
    public function test_can_view_needs_access_to_the_course(): void {
        [$course] = $this->three_pages();
        $parameters = $this->parameters($course);
        $report = $this->create_course_report(compare_activities::class, $course, $parameters);
        $roleid = $this->getDataGenerator()->create_role();
        $categorycontext = \context_coursecat::instance((int) $course->category);
        assign_capability('local/datacurso_heatmap:viewreport', CAP_ALLOW, $roleid, $categorycontext->id);
        $user = $this->getDataGenerator()->create_user();
        role_assign($roleid, $user->id, $categorycontext->id);
        $this->setUser($user);
        $this->assertTrue(has_capability('local/datacurso_heatmap:viewreport', \context_course::instance((int) $course->id)));

        $this->expectException(\core_reportbuilder\exception\report_access_exception::class);
        $report->require_can_view();
    }

    /**
     * A teacher with separate groups who belongs to none fetches nothing.
     */
    public function test_a_viewer_in_no_group_sees_no_rows(): void {
        global $DB;
        [$course] = $this->three_pages();
        $course->groupmode = SEPARATEGROUPS;
        $course->groupmodeforce = 1;
        $DB->update_record('course', $course);
        $course = get_course($course->id);
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'teacher');
        $this->setUser($teacher);
        $parameters = $this->parameters($course);
        $report = $this->create_course_report(compare_activities::class, $course, $parameters);

        $this->assertSame(0, $this->course_report_rows($report, $parameters)['total']);
    }

    /**
     * Report Builder writes real column headers: every header is a `<th scope="col">` and the
     * sortable ones are links Report Builder writes itself.
     */
    public function test_the_markup_has_real_column_headers(): void {
        [$course] = $this->three_pages();
        $parameters = $this->parameters($course);
        $report = $this->create_course_report(compare_activities::class, $course, $parameters);

        $html = $report->output();

        $this->assertSame(10, preg_match_all('/<th[^>]*scope="col"/', $html));
        // The sortable headers are links Report Builder (flexible_table) writes itself.
        $this->assertMatchesRegularExpression('/<th[^>]*scope="col"[^>]*>\s*<a[^>]*data-sortable|<a[^>]*data-sortable/', $html);
        $this->assertStringContainsString('data-action="compare-open-activity"', $html);
        $this->assertStringContainsString('data-report-parameters', $html);
    }

    /**
     * The download writes plain text, in the table's default order.
     */
    public function test_download_cells_are_plain_text(): void {
        [$course] = $this->three_pages();
        $parameters = $this->parameters($course);
        $report = $this->create_course_report(compare_activities::class, $course, $parameters);

        $rows = $this->course_report_rows($report, $parameters, [], 'csv')['rows'];

        $this->assertSame(['Page 01', 'Page 02', 'Page 03'], array_column($rows, 'activity'));
        foreach ($rows as $row) {
            foreach ($row as $name => $value) {
                $this->assertSame(strip_tags((string) $value), (string) $value, $name);
            }
        }
        $this->assertSame('down 50 points', $rows[0]['change']);
    }

    /**
     * A section name is text: an ampersand in it reaches the HTML escaped, never raw.
     */
    public function test_section_names_are_escaped(): void {
        global $DB;
        [$course] = $this->three_pages();
        $DB->set_field('course_sections', 'name', 'Unit 1 & 2', ['course' => $course->id, 'section' => 0]);
        rebuild_course_cache($course->id, true);
        $parameters = $this->parameters($course);
        $report = $this->create_course_report(compare_activities::class, $course, $parameters);

        $rows = $this->course_report_rows($report, $parameters)['rows'];

        $this->assertSame('Unit 1 &amp; 2', $rows[0]['section']);
    }

    /**
     * With no time measured in either period, the average time card says "No data", not "0 min".
     */
    public function test_average_time_card_says_no_data_without_measured_time(): void {
        [$course, $users, $cmids] = $this->course(4, 1);
        foreach ([0, 1, 2] as $i) {
            $this->visit($course, $cmids[0], $users[$i], 15, 0);
            $this->visit($course, $cmids[0], $users[$i], 2, 0);
        }
        $raw = array_diff_key($this->parameters($course), ['courseid' => 0]);
        $state = view_state::from_array($course, $raw);
        $data = \local_datacurso_heatmap\local\tab_data::load($state, 'compare', time());
        $page = new \local_datacurso_heatmap\output\report_page($course, 'alcance', 'all', 0, []);

        $kpi = $page->compare_context($data['raw']['compare'])['kpi'];

        $this->assertSame(get_string('nodata', 'local_datacurso_heatmap'), $kpi['avgtimetext']);
    }
}
