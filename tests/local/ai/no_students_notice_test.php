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
 * A selection with nobody in it is never answered as "no student had activity": a course or group without
 * students says it has no students, and a grade level without anybody says that level is empty.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\ai\response
 * @covers \local_datacurso_heatmap\local\ai\map_tool
 * @covers \local_datacurso_heatmap\local\ai\calendar_tool
 * @covers \local_datacurso_heatmap\local\ai\compare_tool
 * @covers \local_datacurso_heatmap\local\ai\findings_tool
 * @covers \local_datacurso_heatmap\local\ai\overview_tool
 * @covers \local_datacurso_heatmap\local\ai\story_tool
 */
final class no_students_notice_test extends \advanced_testcase {
    use \local_datacurso_heatmap\ai_fixtures;

    /**
     * Assert an answer says the course has no students and never that nobody was active.
     *
     * @param array $answer Tool answer.
     * @return void
     */
    private function assert_no_students(array $answer): void {
        $this->assertContains('nostudents', $answer['meta']['notices']);
        $this->assertNotContains('nodata', $answer['meta']['notices']);
        $this->assertFalse($answer['meta']['nodata']);
        $this->assertNull($answer['meta']['activestudents'], 'No count of active students when there are no students.');
        $this->assertStringContainsString('No students are counted', $answer['meta']['message']);
    }

    public function test_a_course_without_students_says_it_has_no_students(): void {
        $fixture = $this->ai_course(0);
        $this->setUser($fixture['teacher']);
        $courseid = (int) $fixture['course']->id;

        $this->assert_no_students(report_tools::course_map($courseid, []));
        $this->assert_no_students(report_tools::activity_calendar($courseid, []));
        $this->assert_no_students(report_tools::compare_periods($courseid, [
            'from' => '2020-02-01', 'to' => '2020-02-28', 'comparefrom' => '2020-01-01', 'compareto' => '2020-01-31',
        ]));
    }

    public function test_the_findings_of_a_course_without_students_say_it_has_no_students(): void {
        $fixture = $this->ai_course(0);
        $this->setUser($fixture['teacher']);

        $answer = report_tools::findings((int) $fixture['course']->id, []);

        $this->assert_no_students($answer);
        $this->assertSame([], $answer['findings']);
    }

    public function test_the_overview_of_a_course_without_students_says_it_has_no_students(): void {
        $fixture = $this->ai_course(0);
        $this->setUser($fixture['teacher']);

        $answer = report_tools::overview((int) $fixture['course']->id, []);

        $this->assert_no_students($answer);
        $this->assertSame(0, $answer['studentscounted']);
        $this->assertNull($answer['activepercent']);
    }

    public function test_the_story_of_a_course_without_students_says_it_has_no_students(): void {
        $fixture = $this->ai_course(0);
        $this->setUser($fixture['teacher']);

        $answer = story_tool::run((int) $fixture['course']->id, [], 'pdf');

        $this->assert_no_students($answer);
        $this->assertSame([], $answer['summary']['stars']);
        $this->assertSame([], $answer['summary']['nudges']);
        $this->assertSame(0, $answer['summary']['views']);
        $this->assertNull($answer['summary']['changepct']);
    }

    public function test_a_grade_level_without_anybody_says_the_level_is_empty(): void {
        $fixture = $this->ai_course();
        $this->setUser($fixture['teacher']);
        $courseid = (int) $fixture['course']->id;

        $map = report_tools::course_map($courseid, ['cohort' => 'risk']);

        $this->assertContains('emptycohort', $map['meta']['notices']);
        $this->assertNotContains('nodata', $map['meta']['notices']);
        $this->assertNotContains('nostudents', $map['meta']['notices']);
        $this->assertFalse($map['meta']['nodata']);
        $this->assertStringContainsString('grade level', $map['meta']['message']);
    }

    public function test_the_findings_of_an_empty_grade_level_say_the_level_is_empty(): void {
        $fixture = $this->ai_course();
        $this->setUser($fixture['teacher']);

        $answer = report_tools::findings((int) $fixture['course']->id, ['cohort' => 'high']);

        $this->assertContains('emptycohort', $answer['meta']['notices']);
        $this->assertNotContains('nodata', $answer['meta']['notices']);
    }

    public function test_a_period_without_activity_still_says_no_student_was_active(): void {
        $fixture = $this->ai_course();
        $this->setUser($fixture['teacher']);

        $map = report_tools::course_map((int) $fixture['course']->id, ['from' => '2020-01-01', 'to' => '2020-01-31']);

        $this->assertContains('nodata', $map['meta']['notices']);
        $this->assertNotContains('nostudents', $map['meta']['notices']);
        $this->assertNotContains('emptycohort', $map['meta']['notices']);
    }
}
