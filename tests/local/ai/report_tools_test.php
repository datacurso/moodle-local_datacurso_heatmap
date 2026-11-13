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

namespace local_datacurso_heatmap\local\ai;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/datacurso_heatmap/tests/fixtures/ai_fixtures.php');

/**
 * The report data for the AI: course map, findings and overview, with the report's own rules.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\ai\report_tools
 * @covers \local_datacurso_heatmap\local\ai\course_request
 * @covers \local_datacurso_heatmap\local\ai\response
 * @covers \local_datacurso_heatmap\local\ai\map_tool
 * @covers \local_datacurso_heatmap\local\ai\findings_tool
 * @covers \local_datacurso_heatmap\local\ai\overview_tool
 * @covers \local_datacurso_heatmap\local\ai\activity_metrics
 * @covers \local_datacurso_heatmap\local\ai\activity_catalog
 */
final class report_tools_test extends \advanced_testcase {
    use \local_datacurso_heatmap\ai_fixtures;

    public function test_course_map_lists_every_activity_worst_reach_first(): void {
        $fixture = $this->ai_course();
        $this->setUser($fixture['teacher']);

        $answer = report_tools::course_map((int) $fixture['course']->id, []);

        $this->assertSame(6, $answer['meta']['population']);
        $this->assertFalse($answer['meta']['suppressed']);
        $this->assertSame('reach', $answer['metric']);
        $names = array_column($answer['activities'], 'name');
        $this->assertSame(['Unit 3 extra', 'Unit 2 video', 'Unit 1 reading'], $names);
        $first = $answer['activities'][2];
        $this->assertSame($fixture['cmids'][0], $first['cmid']);
        $this->assertSame('page', $first['type']);
        $this->assertSame(6, $first['reachcount']);
        $this->assertSame(100, $first['reachpct']);
        $this->assertSame(18, $first['views']);
        $this->assertSame(120, $first['avgtimeseconds']);
        $this->assertSame(80, $first['scrollpct']);
        $this->assertNull($first['frustration']);
        $cold = $answer['activities'][0];
        $this->assertSame(0, $cold['reachcount']);
        $this->assertNull($cold['avgtimeseconds'], 'Nobody measured: no data, never 0.');
        $this->assertNull($cold['scrollpct']);
        $this->assertSame(17, $answer['activities'][1]['reachpct']);
        $this->assert_no_student_data($answer, $fixture['students']);
    }

    public function test_course_map_orders_by_the_requested_metric_and_reports_unknown_ones(): void {
        $fixture = $this->ai_course();
        $this->setUser($fixture['teacher']);

        $answer = report_tools::course_map((int) $fixture['course']->id, ['metric' => 'time']);
        $this->assertSame('time', $answer['metric']);
        $this->assertSame('Unit 3 extra', $answer['activities'][0]['name']);

        $answer = report_tools::course_map((int) $fixture['course']->id, ['metric' => 'alcance']);
        $this->assertSame('reach', $answer['metric']);

        $answer = report_tools::course_map((int) $fixture['course']->id, ['metric' => 'grades']);
        $this->assertSame('reach', $answer['metric']);
        $this->assertContains('invalidmetric', $answer['meta']['notices']);
    }

    public function test_course_map_is_cut_to_the_limit(): void {
        $fixture = $this->ai_course();
        $this->setUser($fixture['teacher']);

        $answer = report_tools::course_map((int) $fixture['course']->id, [], 2);

        $this->assertCount(2, $answer['activities']);
        $this->assertTrue($answer['meta']['truncated']);
        $this->assertContains('truncated', $answer['meta']['notices']);
        $this->assertSame(50, report_tools::limit(0));
        $this->assertSame(200, report_tools::limit(1000));
        $this->assertSame(7, report_tools::limit(7));
    }

    public function test_figures_under_the_minimum_group_size_are_never_returned(): void {
        $fixture = $this->ai_course(4);
        $this->setUser($fixture['teacher']);
        $courseid = (int) $fixture['course']->id;

        $map = report_tools::course_map($courseid, []);
        $findings = report_tools::findings($courseid, []);
        $overview = report_tools::overview($courseid, []);

        foreach ([$map, $findings, $overview] as $answer) {
            $this->assertTrue($answer['meta']['suppressed']);
            $this->assertSame(0, $answer['meta']['population'], 'The true count is never given.');
            $this->assertSame(5, $answer['meta']['minsize']);
            $this->assertContains('suppressed', $answer['meta']['notices']);
            $this->assertNotSame('', $answer['meta']['message']);
        }
        $this->assertSame([], $map['activities']);
        $this->assertSame([], $findings['findings']);
        $this->assertFalse($overview['levels']['high']);
    }

    public function test_separate_groups_without_membership_get_nothing(): void {
        $fixture = $this->ai_course(6, ['groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $generator = $this->getDataGenerator();
        $group = $generator->create_group(['courseid' => $fixture['course']->id]);
        $teacher = $generator->create_and_enrol($fixture['course'], 'teacher');
        $this->setUser($teacher);

        $answer = report_tools::course_map((int) $fixture['course']->id, []);

        $this->assertContains('noaccess', $answer['meta']['notices']);
        $this->assertSame([], $answer['activities']);
        $this->assertSame(0, $answer['meta']['population']);
        $this->assertNotEmpty($group->id);
    }

    public function test_separate_groups_teacher_reads_only_their_group(): void {
        $fixture = $this->ai_course(6, ['groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $generator = $this->getDataGenerator();
        $mine = $generator->create_group(['courseid' => $fixture['course']->id, 'name' => 'Mine']);
        $other = $generator->create_group(['courseid' => $fixture['course']->id, 'name' => 'Other']);
        $teacher = $generator->create_and_enrol($fixture['course'], 'teacher');
        groups_add_member($mine->id, $teacher->id);
        foreach ($fixture['students'] as $student) {
            groups_add_member($mine->id, $student->id);
        }
        $this->setUser($teacher);
        $courseid = (int) $fixture['course']->id;

        $answer = report_tools::course_map($courseid, ['groupid' => $other->id]);
        $this->assertSame((int) $mine->id, $answer['meta']['groupid']);
        $this->assertSame('Mine', $answer['meta']['groupname']);
        $this->assertContains('invalidgroup', $answer['meta']['notices']);

        $overview = report_tools::overview($courseid, []);
        $this->assertSame([['id' => (int) $mine->id, 'name' => 'Mine']], $overview['groups']);
        $this->assertTrue($overview['separategroups']);
    }

    public function test_access_is_checked_without_trusting_the_caller(): void {
        $fixture = $this->ai_course();
        $courseid = (int) $fixture['course']->id;

        $this->setUser($fixture['students'][0]);
        try {
            report_tools::course_map($courseid, []);
            $this->fail('A student must not read the report.');
        } catch (\required_capability_exception $exception) {
            $this->assertSame('nopermissions', $exception->errorcode);
        }

        $this->setUser($fixture['teacher']);
        set_config('aicourseenabled', 0, 'local_datacurso_heatmap');
        try {
            report_tools::findings($courseid, []);
            $this->fail('The AI setting is off.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('ai:disabled', $exception->errorcode);
        }

        set_config('aicourseenabled', 1, 'local_datacurso_heatmap');
        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', (string) $courseid, 'local_datacurso_heatmap');
        \local_datacurso_heatmap\local\availability::reset_cache();
        $this->expectExceptionMessage(get_string('errornotavailable', 'local_datacurso_heatmap'));
        report_tools::overview($courseid, []);
    }

    public function test_invalid_dates_fall_back_and_say_so(): void {
        $fixture = $this->ai_course();
        $this->setUser($fixture['teacher']);

        $answer = report_tools::course_map((int) $fixture['course']->id, ['from' => '2026-13-45', 'to' => 'tomorrow']);

        $this->assertContains('invaliddates', $answer['meta']['notices']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $answer['meta']['from']);
        $this->assertNotEmpty($answer['activities']);
    }

    public function test_findings_are_data_without_their_paragraph(): void {
        $fixture = $this->ai_course(10);
        $this->setUser($fixture['teacher']);

        $answer = report_tools::findings((int) $fixture['course']->id, []);

        $this->assertNotEmpty($answer['findings']);
        $cold = array_values(array_filter($answer['findings'], fn(array $row): bool => $row['type'] === 'coldactivity'));
        $this->assertNotEmpty($cold);
        $this->assertSame(get_string('finding:type:coldactivity', 'local_datacurso_heatmap'), $cold[0]['label']);
        $this->assertContains($cold[0]['activity'], ['Unit 2 video', 'Unit 3 extra']);
        $this->assertSame('alcance', $cold[0]['metric']);
        $this->assertIsFloat($cold[0]['value']);
        foreach ($answer['findings'] as $row) {
            $this->assertArrayNotHasKey('text', $row);
            foreach ($row['causes'] as $cause) {
                $this->assertLessThanOrEqual(80, \core_text::strlen($cause));
            }
        }
        $this->assert_no_student_data($answer, $fixture['students']);
    }

    public function test_overview_gives_the_period_population_and_tab_limits(): void {
        $fixture = $this->ai_course();
        $this->setUser($fixture['teacher']);

        $answer = report_tools::overview((int) $fixture['course']->id, ['from' => date('Y-m-d', time() - 7 * DAYSECS)]);

        $this->assertSame(6, $answer['meta']['population']);
        $this->assertSame((int) $fixture['course']->id, $answer['meta']['courseid']);
        $this->assertSame([], $answer['groups']);
        $this->assertFalse($answer['separategroups']);
        $this->assertSame(['map' => 180, 'findings' => 180, 'compare' => 90, 'calendar' => 31], $answer['maxdays']);
        $this->assertNotSame('', $answer['meta']['freshness']);
        $this->assert_no_student_data($answer, $fixture['students']);
    }
}
