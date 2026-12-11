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
use local_datacurso_heatmap\reportbuilder\local\systemreports\course_activities;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/course_rows.php');

/**
 * The course map's activities table as a Report Builder system report: one row per activity in the
 * order of the course, sortable and paged, nothing under the minimum group size, and the capability
 * and group access checked again on every load.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\reportbuilder\local\systemreports\course_activities
 * @covers \local_datacurso_heatmap\reportbuilder\local\entities\course_activity
 * @covers \local_datacurso_heatmap\local\activity_rows
 */
final class course_activities_test extends \advanced_testcase {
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
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');
        set_config('mincohortsize', $mincohort, 'local_datacurso_heatmap');
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['numsections' => 2]);
        $users = [];
        for ($i = 0; $i < $students; $i++) {
            $users[] = $generator->create_user();
            $generator->enrol_user(end($users)->id, $course->id, 'student');
        }
        $cmids = [];
        for ($i = 1; $i <= $pages; $i++) {
            $cmids[] = (int) $generator->create_module('page', [
                'course' => $course->id, 'name' => sprintf('Page %02d', $i), 'section' => $i <= 2 ? 1 : 2,
            ])->cmid;
        }
        $DB->set_field('course_sections', 'name', 'Week A', ['course' => $course->id, 'section' => 1]);
        $DB->set_field('course_sections', 'name', 'Week B', ['course' => $course->id, 'section' => 2]);
        rebuild_course_cache($course->id, true);
        return [$course, $users, $cmids];
    }

    /**
     * One visit of a student, a number of days ago.
     *
     * @param \stdClass $course Course.
     * @param int $cmid Activity.
     * @param \stdClass $student Student.
     * @param int $seconds Active seconds.
     * @param int $maxscroll Deepest scroll, in percent.
     * @param int $views Views.
     */
    private function visit(
        \stdClass $course,
        int $cmid,
        \stdClass $student,
        int $seconds = 10,
        int $maxscroll = 0,
        int $views = 1
    ): void {
        global $DB;
        $day = (int) (floor(time() / DAYSECS) * DAYSECS) - 2 * DAYSECS;
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $course->id, 'cmid' => $cmid, 'userid' => $student->id, 'day' => $day,
            'seconds' => $seconds, 'maxscroll' => $maxscroll, 'views' => $views, 'rageclicks' => 0, 'deadclicks' => 0,
            'timemodified' => time(),
        ]);
    }

    /**
     * The report parameters of the last ten days.
     *
     * @param \stdClass $course Course.
     * @return array
     */
    private function parameters(\stdClass $course): array {
        $today = new \DateTimeImmutable('today', \core_date::get_user_timezone_object());
        $state = view_state::from_array($course, [
            'mapfrom' => $today->modify('-9 days')->format('Y-m-d'),
            'mapto' => $today->format('Y-m-d'),
        ]);
        return course_activities::parameters($state);
    }

    /**
     * Three pages: Page 01 read by 3 of 4 students, Page 02 by 2 without time capture, Page 03 by nobody.
     *
     * @return array{0: \stdClass, 1: int[]} Course, cmids.
     */
    private function three_pages(): array {
        [$course, $users, $cmids] = $this->course(4, 3);
        foreach ([0, 1, 2] as $i) {
            $this->visit($course, $cmids[0], $users[$i], 90, 80, 2);
        }
        foreach ([0, 1] as $i) {
            $this->visit($course, $cmids[1], $users[$i], 0, 0, 1);
        }
        return [$course, $cmids];
    }

    /**
     * Each activity is one row with its section, type, reach, views, average time and reading.
     */
    public function test_rows_have_the_figures_of_each_activity_in_course_order(): void {
        [$course] = $this->three_pages();
        $parameters = $this->parameters($course);
        $report = $this->create_course_report(course_activities::class, $course, $parameters);

        $result = $this->course_report_rows($report, $parameters);

        $this->assertSame(3, $result['total']);
        $this->assertSame(
            ['Page 01', 'Page 02', 'Page 03'],
            array_map(fn(array $row): string => strip_tags($row['activity']), $result['rows'])
        );
        $first = $result['rows'][0];
        $this->assertSame(
            ['section', 'activity', 'type', 'reached', 'reachpct', 'views', 'avgtime', 'reading'],
            array_keys($first)
        );
        $this->assertSame(get_string('modulename', 'page'), $first['type']);
        $this->assertSame('3', $first['reached']);
        $this->assertSame('75%', $first['reachpct']);
        $this->assertSame('6', $first['views']);
        $this->assertSame('1 min 30 s', $first['avgtime']);
        $this->assertSame('80%', $first['reading']);
        // Nothing measured says so, never "0 min" or a lone dash.
        $nodata = get_string('nodata', 'local_datacurso_heatmap');
        $this->assertSame($nodata, $result['rows'][1]['avgtime']);
        $this->assertSame($nodata, $result['rows'][1]['reading']);
        $this->assertSame($nodata, $result['rows'][2]['avgtime']);
        $this->assertSame('0', $result['rows'][2]['reached']);
    }

    /**
     * Whatever the column, the table can be sorted by it.
     */
    public function test_every_column_sorts_the_rows(): void {
        [$course] = $this->three_pages();
        $parameters = $this->parameters($course);
        $report = $this->create_course_report(course_activities::class, $course, $parameters);

        $byviews = $this->course_report_rows($report, $parameters, [], '', 25, 0, ['views' => SORT_DESC]);
        $this->assertSame(
            ['Page 01', 'Page 02', 'Page 03'],
            array_map(fn(array $row): string => strip_tags($row['activity']), $byviews['rows'])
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
        [$course] = $this->course(4, 27);
        $parameters = $this->parameters($course);
        $report = $this->create_course_report(course_activities::class, $course, $parameters);

        $first = $this->course_report_rows($report, $parameters);
        $last = $this->course_report_rows($report, $parameters, [], '', 25, 1);

        $this->assertSame(27, $first['total']);
        $this->assertCount(25, $first['rows']);
        $this->assertCount(2, $last['rows']);
    }

    /**
     * The name, section and type filters narrow the list.
     */
    public function test_the_filters_narrow_the_rows(): void {
        [$course] = $this->three_pages();
        $parameters = $this->parameters($course);
        $report = $this->create_course_report(course_activities::class, $course, $parameters);

        $byname = $this->course_report_rows($report, $parameters, [
            'course_activity:activity_operator' => \core_reportbuilder\local\filters\text::CONTAINS,
            'course_activity:activity_value' => 'Page 02',
        ]);
        $this->assertSame(1, $byname['total']);
        $this->assertSame('Page 02', strip_tags($byname['rows'][0]['activity']));

        $bytype = $this->course_report_rows($report, $parameters, [
            'course_activity:type_operator' => \core_reportbuilder\local\filters\text::CONTAINS,
            'course_activity:type_value' => 'no such type',
        ]);
        $this->assertSame(0, $bytype['total']);

        $bysection = $this->course_report_rows($report, $parameters, [
            'course_activity:section_operator' => \core_reportbuilder\local\filters\text::CONTAINS,
            'course_activity:section_value' => 'Week B',
        ]);
        $this->assertSame(1, $bysection['total']);
    }

    /**
     * Under the current minimum group size no figure reaches the table.
     */
    public function test_figures_only_at_the_current_minimum_group_size(): void {
        [$course] = $this->three_pages();
        set_config('mincohortsize', 5, 'local_datacurso_heatmap');
        report::reset_request_cache();
        $parameters = $this->parameters($course);
        $report = $this->create_course_report(course_activities::class, $course, $parameters);

        $this->assertSame(0, $this->course_report_rows($report, $parameters)['total']);
    }

    /**
     * The capability is checked again on every load.
     */
    public function test_can_view_needs_the_capability(): void {
        [$course] = $this->three_pages();
        $parameters = $this->parameters($course);
        $report = $this->create_course_report(course_activities::class, $course, $parameters);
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
        $report = $this->create_course_report(course_activities::class, $course, $parameters);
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
        $report = $this->create_course_report(course_activities::class, $course, $parameters);

        $this->assertSame(0, $this->course_report_rows($report, $parameters)['total']);
    }

    /**
     * Report Builder writes real column headers, and each activity is a button that opens its detail.
     */
    public function test_the_markup_has_real_column_headers_and_activity_buttons(): void {
        [$course] = $this->three_pages();
        $parameters = $this->parameters($course);
        $report = $this->create_course_report(course_activities::class, $course, $parameters);

        $html = $report->output();

        $this->assertSame(8, preg_match_all('/<th[^>]*scope="col"/', $html));
        $this->assertSame(3, substr_count($html, 'data-action="compare-open-activity"'));
        $this->assertStringContainsString('data-report-parameters', $html);
    }

    /**
     * The download writes plain text.
     */
    public function test_download_cells_are_plain_text(): void {
        [$course] = $this->three_pages();
        $parameters = $this->parameters($course);
        $report = $this->create_course_report(course_activities::class, $course, $parameters);

        $rows = $this->course_report_rows($report, $parameters, [], 'csv')['rows'];

        $this->assertSame(['Page 01', 'Page 02', 'Page 03'], array_column($rows, 'activity'));
        foreach ($rows as $row) {
            foreach ($row as $name => $value) {
                $this->assertSame(strip_tags((string) $value), (string) $value, $name);
            }
        }
    }
}
