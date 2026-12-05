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
 * The findings for the AI narrowed to a grade level: the population is the grade level's inside
 * the group, and the findings computed over every student are marked as such.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\ai\findings_tool
 * @covers \local_datacurso_heatmap\local\ai\finding_rows
 * @covers \local_datacurso_heatmap\local\ai\response
 */
final class findings_cohort_test extends \advanced_testcase {
    use \local_datacurso_heatmap\ai_fixtures;

    /** @var float Course total of an at-risk student. */
    private const RISK_GRADE = 10.0;

    /** @var float Course total of a high-grade student. */
    private const HIGH_GRADE = 95.0;

    /** @var float Course total of a student in neither grade level. */
    private const MID_GRADE = 70.0;

    public function test_grade_level_under_the_minimum_inside_the_group_is_suppressed(): void {
        $setup = $this->group_course(4, 10, 6);

        $answer = report_tools::findings($setup['courseid'], ['groupid' => $setup['groupid'], 'cohort' => 'risk']);

        $this->assertSame('risk', $answer['meta']['cohort']);
        $this->assertTrue($answer['meta']['suppressed']);
        $this->assertSame(0, $answer['meta']['population'], 'The true count is never given.');
        $this->assertContains('suppressed', $answer['meta']['notices']);
        $this->assertNotSame('', $answer['meta']['message']);
        $this->assertSame([], $answer['findings']);
    }

    public function test_grade_level_without_students_returns_no_findings(): void {
        $setup = $this->group_course(0, 14, 6);

        $answer = report_tools::findings($setup['courseid'], ['groupid' => $setup['groupid'], 'cohort' => 'risk']);

        $this->assertSame(0, $answer['meta']['population']);
        $this->assertSame([], $answer['findings']);
    }

    public function test_grade_level_keeps_its_findings_and_marks_those_of_every_student(): void {
        $setup = $this->group_course(6, 10, 4);

        $risk = report_tools::findings($setup['courseid'], ['groupid' => $setup['groupid'], 'cohort' => 'risk']);

        $this->assertFalse($risk['meta']['suppressed']);
        $this->assertSame(6, $risk['meta']['population']);
        $this->assertContains('allstudentsfindings', $risk['meta']['notices']);
        $types = array_column($risk['findings'], 'type');
        $this->assertContains('cohortgap', $types);
        $this->assertContains('coldactivity', $types);
        foreach ($risk['findings'] as $row) {
            $this->assertSame($this->expected_scope($row), $row['scope'], $row['type']);
            $this->assertContains($row['cohort'], ['', 'risk']);
        }

        $high = report_tools::findings($setup['courseid'], ['groupid' => $setup['groupid'], 'cohort' => 'high']);

        $this->assertSame(10, $high['meta']['population']);
        $this->assertNotContains('cohortgap', array_column($high['findings'], 'type'));
        $this->assertContains('allstudentsfindings', $high['meta']['notices']);
        $this->assert_no_student_data($risk, $setup['students']);
    }

    public function test_every_student_answer_keeps_the_group_population_and_every_finding(): void {
        $setup = $this->group_course(4, 10, 6);

        $answer = report_tools::findings($setup['courseid'], ['groupid' => $setup['groupid']]);

        $this->assertSame('all', $answer['meta']['cohort']);
        $this->assertFalse($answer['meta']['suppressed']);
        $this->assertSame(20, $answer['meta']['population']);
        $this->assertNotContains('allstudentsfindings', $answer['meta']['notices']);
        $this->assertContains('coldactivity', array_column($answer['findings'], 'type'));
        foreach ($answer['findings'] as $row) {
            $this->assertSame($this->expected_scope($row), $row['scope'], $row['type']);
        }
    }

    /**
     * The scope a finding row must carry: a grade level's own finding names it.
     *
     * @param array $row Finding row.
     * @return string
     */
    private function expected_scope(array $row): string {
        if ($row['cohort'] === '') {
            return 'allstudents';
        }
        return 'gradelevel';
    }

    /**
     * A course with a group of twenty graded students and three at-risk students outside it, so
     * the course has enough at-risk students but the group may not. The third page is read for a
     * short time by the group's at-risk students and for long by its high-grade ones.
     *
     * @param int $risk At-risk students in the group.
     * @param int $high High-grade students in the group.
     * @param int $mid Students in the group in neither grade level.
     * @return array{courseid: int, groupid: int, students: \stdClass[]}
     */
    private function group_course(int $risk, int $high, int $mid): array {
        $fixture = $this->ai_course($risk + $high + $mid + 3, ['groupmode' => VISIBLEGROUPS]);
        $course = $fixture['course'];
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id, 'name' => 'Group A']);
        $levels = [
            'risk' => array_slice($fixture['students'], 0, $risk),
            'high' => array_slice($fixture['students'], $risk, $high),
            'mid' => array_slice($fixture['students'], $risk + $high, $mid),
        ];
        $outside = array_slice($fixture['students'], $risk + $high + $mid);
        $grades = ['risk' => self::RISK_GRADE, 'high' => self::HIGH_GRADE, 'mid' => self::MID_GRADE];
        foreach ($levels as $level => $students) {
            $this->join_group((int) $group->id, $students);
            $this->set_grades((int) $course->id, $students, $grades[$level]);
        }
        $this->set_grades((int) $course->id, $outside, self::RISK_GRADE);
        $this->timed_views($course, $fixture['cmids'][2], $levels['risk'], 10);
        $this->timed_views($course, $fixture['cmids'][2], $levels['high'], 600);
        $this->setUser($fixture['teacher']);
        return ['courseid' => (int) $course->id, 'groupid' => (int) $group->id, 'students' => $fixture['students']];
    }

    /**
     * Add students to a group.
     *
     * @param int $groupid Group id.
     * @param \stdClass[] $students Students.
     * @return void
     */
    private function join_group(int $groupid, array $students): void {
        foreach ($students as $student) {
            groups_add_member($groupid, $student->id);
        }
    }

    /**
     * Set the course total of students.
     *
     * @param int $courseid Course id.
     * @param \stdClass[] $students Students.
     * @param float $grade Course total, 0 to 100.
     * @return void
     */
    private function set_grades(int $courseid, array $students, float $grade): void {
        $item = \grade_item::fetch_course_item($courseid);
        foreach ($students as $student) {
            $item->update_final_grade($student->id, $grade, 'test');
        }
    }

    /**
     * Insert one daily row per student for an activity today, with a given active time.
     *
     * @param \stdClass $course Course.
     * @param int $cmid Course module id.
     * @param \stdClass[] $students Students.
     * @param int $seconds Active seconds.
     * @return void
     */
    private function timed_views(\stdClass $course, int $cmid, array $students, int $seconds): void {
        global $DB;
        $now = time();
        foreach ($students as $student) {
            $DB->insert_record('local_datacurso_heatmap_daily', (object) [
                'courseid' => $course->id, 'cmid' => $cmid, 'userid' => $student->id,
                'day' => $now - ($now % DAYSECS), 'clicks' => 2, 'seconds' => $seconds, 'maxscroll' => 80,
                'views' => 1, 'rageclicks' => 0, 'deadclicks' => 0, 'timemodified' => $now,
            ]);
        }
    }
}
