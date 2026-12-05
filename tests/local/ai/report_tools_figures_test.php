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

use local_datacurso_heatmap\local\report;

/**
 * The figures the AI gives are the figures of the report: the reach of a group is the report's reach for that group, a
 * group that does not exist is never answered as the whole course without saying so, and a period without any
 * activity says "no data" instead of showing 0 %.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\ai\report_tools
 * @covers \local_datacurso_heatmap\local\ai\response
 * @covers \local_datacurso_heatmap\local\ai\map_tool
 * @covers \local_datacurso_heatmap\local\ai\calendar_tool
 * @covers \local_datacurso_heatmap\local\ai\compare_tool
 */
final class report_tools_figures_test extends \advanced_testcase {
    use \local_datacurso_heatmap\ai_fixtures;

    /**
     * Two groups of six students: every student of the first group opens the first page, five of the second do.
     *
     * @return array The fixture plus the two groups.
     */
    private function two_groups(): array {
        $fixture = $this->ai_course(12);
        $generator = $this->getDataGenerator();
        $a = $generator->create_group(['courseid' => $fixture['course']->id, 'name' => 'Group A']);
        $b = $generator->create_group(['courseid' => $fixture['course']->id, 'name' => 'Group B']);
        foreach ($fixture['students'] as $index => $student) {
            groups_add_member($index < 6 ? $a->id : $b->id, $student->id);
        }
        // The fixture already made every student open the first page: keep the rows of 11 students only.
        global $DB;
        $DB->delete_records('local_datacurso_heatmap_daily', ['courseid' => $fixture['course']->id, 'cmid' => $fixture['cmids'][0],
            'userid' => $fixture['students'][11]->id]);
        report::reset_request_cache();
        $this->setUser($fixture['teacher']);
        return $fixture + ['a' => $a, 'b' => $b];
    }

    /**
     * The row of one activity of a course map answer.
     *
     * @param array $answer Course map answer.
     * @param int $cmid Course module id.
     * @return array
     */
    private function row(array $answer, int $cmid): array {
        foreach ($answer['activities'] as $activity) {
            if ($activity['cmid'] === $cmid) {
                return $activity;
            }
        }
        $this->fail('The activity is not in the answer.');
    }

    public function test_the_reach_of_a_group_is_the_reach_the_report_shows_for_that_group(): void {
        $fixture = $this->two_groups();
        $courseid = (int) $fixture['course']->id;
        $cmid = $fixture['cmids'][0];
        $dates = \local_datacurso_heatmap\local\view_state::from_array($fixture['course'], [])->tab('map')['dates'];

        foreach (['a' => [6, 100], 'b' => [5, 83]] as $key => [$count, $pct]) {
            $group = $fixture[$key];
            $answer = report_tools::course_map($courseid, ['groupid' => $group->id]);
            $matrix = report::matrix($fixture['course'], $dates['start'], $dates['end'], (int) $group->id);
            $reportreach = (int) $matrix['metrics'][$cmid]['reach'];
            $reportpct = (int) round(report::reach_share($reportreach, (int) $matrix['population']));

            $row = $this->row($answer, $cmid);
            $this->assertSame((int) $group->id, $answer['meta']['groupid']);
            $this->assertSame(6, $answer['meta']['population']);
            $this->assertSame($count, $row['reachcount']);
            $this->assertSame($pct, $row['reachpct']);
            $this->assertSame($reportreach, $row['reachcount'], 'The tool and the report count the same students.');
            $this->assertSame($reportpct, $row['reachpct'], 'The tool and the report show the same percentage.');
        }
        $course = report_tools::course_map($courseid, []);
        $this->assertSame(92, $this->row($course, $cmid)['reachpct'], 'The whole course is another figure.');
    }

    public function test_a_group_that_does_not_exist_is_not_answered_as_the_group_asked(): void {
        $fixture = $this->two_groups();

        $answer = report_tools::course_map((int) $fixture['course']->id, ['groupid' => 987654]);

        $this->assertContains('invalidgroup', $answer['meta']['notices']);
        $this->assertNotSame('', $answer['meta']['message'], 'The answer says the group was not found.');
        $this->assertSame(0, $answer['meta']['groupid']);
    }

    public function test_a_period_without_activity_says_there_is_no_data(): void {
        $fixture = $this->ai_course();
        $this->setUser($fixture['teacher']);
        $courseid = (int) $fixture['course']->id;
        $empty = ['from' => '2020-01-01', 'to' => '2020-01-31'];

        $map = report_tools::course_map($courseid, $empty);

        $this->assertTrue($map['meta']['nodata']);
        $this->assertContains('nodata', $map['meta']['notices']);
        $this->assertNotSame('', $map['meta']['message']);
        $this->assertSame([], $map['activities'], 'No 0 % for activities of a period without any activity.');
        $this->assertFalse($map['meta']['pending']);
        $this->assertFalse($map['meta']['suppressed']);

        $calendar = report_tools::activity_calendar($courseid, $empty);
        $this->assertTrue($calendar['meta']['nodata']);
        $this->assertSame([], $calendar['hours']);
        $this->assertSame([], $calendar['weekdays']);
    }

    public function test_a_period_without_activity_says_no_student_was_active(): void {
        $fixture = $this->ai_course();
        $this->setUser($fixture['teacher']);
        $courseid = (int) $fixture['course']->id;
        $empty = ['from' => '2020-01-01', 'to' => '2020-01-31'];

        $map = report_tools::course_map($courseid, $empty);
        $calendar = report_tools::activity_calendar($courseid, $empty);
        $compare = report_tools::compare_periods($courseid, ['from' => '2020-02-01', 'to' => '2020-02-28',
            'comparefrom' => '2020-01-01', 'compareto' => '2020-01-31']);

        foreach ([$map, $calendar, $compare] as $answer) {
            $this->assertTrue($answer['meta']['nodata']);
            $this->assertSame(0, $answer['meta']['activestudents'], 'Nobody took part: say 0, never the population.');
            $this->assertSame(6, $answer['meta']['population'], 'The students the report counts stay, named as such.');
            $this->assertStringContainsString('No student had any activity', $answer['meta']['message']);
        }
    }

    public function test_a_period_with_activity_does_not_claim_a_count_of_active_students_in_the_meta(): void {
        $fixture = $this->ai_course();
        $this->setUser($fixture['teacher']);

        $answer = report_tools::course_map((int) $fixture['course']->id, []);

        $this->assertNull($answer['meta']['activestudents']);
    }

    public function test_the_overview_gives_the_students_who_took_part_in_each_group(): void {
        $fixture = $this->two_groups();
        $courseid = (int) $fixture['course']->id;

        $expected = ['a' => [6, 6, 100], 'b' => [6, 5, 83]];
        foreach ($expected as $key => [$students, $active, $pct]) {
            $answer = report_tools::overview($courseid, ['groupid' => $fixture[$key]->id]);
            $this->assertSame($students, $answer['studentscounted']);
            $this->assertSame($active, $answer['activestudents']);
            $this->assertSame($pct, $answer['activepercent']);
            $this->assert_no_student_data($answer, $fixture['students']);
        }
        $course = report_tools::overview($courseid, []);
        $this->assertSame(12, $course['studentscounted']);
        $this->assertSame(11, $course['activestudents']);
        $this->assertSame(92, $course['activepercent']);
    }

    public function test_the_overview_of_a_period_without_activity_gives_zero_percent_active(): void {
        $fixture = $this->two_groups();

        $answer = report_tools::overview((int) $fixture['course']->id, ['from' => '2020-01-01', 'to' => '2020-01-31',
            'groupid' => $fixture['a']->id]);

        $this->assertSame(6, $answer['studentscounted']);
        $this->assertSame(0, $answer['activestudents']);
        $this->assertSame(0, $answer['activepercent']);
    }

    public function test_the_overview_never_gives_the_activity_of_a_group_under_the_minimum_size(): void {
        $fixture = $this->ai_course(4);
        $this->setUser($fixture['teacher']);

        $answer = report_tools::overview((int) $fixture['course']->id, []);

        $this->assertTrue($answer['meta']['suppressed']);
        $this->assertSame(0, $answer['studentscounted']);
        $this->assertNull($answer['activestudents']);
        $this->assertNull($answer['activepercent']);
    }

    public function test_a_comparison_of_two_empty_periods_says_there_is_no_data(): void {
        $fixture = $this->ai_course();
        $this->setUser($fixture['teacher']);

        $answer = report_tools::compare_periods((int) $fixture['course']->id, ['from' => '2020-02-01', 'to' => '2020-02-28',
            'comparefrom' => '2020-01-01', 'compareto' => '2020-01-31']);

        $this->assertTrue($answer['meta']['nodata']);
        $this->assertSame([], $answer['activities']);
    }

    public function test_a_period_with_activity_is_not_marked_as_without_data(): void {
        $fixture = $this->ai_course();
        $this->setUser($fixture['teacher']);

        $answer = report_tools::course_map((int) $fixture['course']->id, []);

        $this->assertFalse($answer['meta']['nodata']);
        $this->assertNotContains('nodata', $answer['meta']['notices']);
        $this->assertSame('', $answer['meta']['message']);
        $this->assertNotEmpty($answer['activities']);
    }

    public function test_the_no_data_flag_reaches_the_assistant(): void {
        $fixture = $this->ai_course();
        $this->setUser($fixture['teacher']);

        $answer = tool_catalog::run('heatmap_get_course_map', ['courseid' => (int) $fixture['course']->id,
            'from' => '2020-01-01', 'to' => '2020-01-31']);

        $this->assertTrue($answer['meta']['nodata']);
    }
}
