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

namespace local_datacurso_heatmap\local;

defined('MOODLE_INTERNAL') || die();

/**
 * Grade-based high/at-risk cohorts.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\cohorts
 */
final class cohorts_test extends \advanced_testcase {
    /**
     * Reset the process-lifetime static cache before each test.
     *
     * @see population_test — same process-lifetime static cache concern.
     */
    protected function setUp(): void {
        parent::setUp();
        population::reset_cache();
        // Report-snapshots: the snapshot layer's per-request statics (memo, crev memo) survive
        // resetAfterTest() and course ids repeat across tests; clear them like population's.
        report::reset_request_cache();
    }

    /**
     * Enrol $n students and set each one's course-total finalgrade via the course grade item.
     *
     * @param \stdClass $course Course record.
     * @param int $n Number of graded students to create.
     * @param float $grade Course total percentage (0-100) to assign each of them.
     * @return \stdClass[] The created user records.
     */
    private function enrol_graded_students(\stdClass $course, int $n, float $grade): array {
        $courseitem = \grade_item::fetch_course_item($course->id);
        $students = [];
        for ($i = 0; $i < $n; $i++) {
            $student = $this->getDataGenerator()->create_user();
            $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
            $courseitem->update_final_grade($student->id, $grade, 'test');
            $students[] = $student;
        }
        return $students;
    }

    /**
     * A student with no final grade for the course is excluded from both cohorts.
     */
    public function test_no_final_grade_excluded_from_both_cohorts(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $high = $this->enrol_graded_students($course, 5, 90);
        $ungraded = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($ungraded->id, $course->id, 'student');

        $result = cohorts::compute($course->id);

        $this->assertTrue($result['available']);
        $this->assertSame(5, $result['high']['count']);
        foreach ($high as $student) {
            $this->assertContains((int) $student->id, $result['high']['userids']);
        }
        $this->assertNotContains((int) $ungraded->id, $result['high']['userids']);
        $this->assertNotContains((int) $ungraded->id, $result['risk']['userids']);
    }

    /**
     * A cohort below the k-anonymity floor is suppressed, not shown as partial data.
     */
    public function test_cohort_below_minimum_size_is_suppressed(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->enrol_graded_students($course, 3, 90);

        $result = cohorts::compute($course->id);

        $this->assertSame(3, $result['high']['count']);
        $this->assertTrue($result['high']['suppressed']);
        $this->assertSame([], $result['high']['userids']);
    }

    /**
     * A gradebook pending recalculation surfaces a warning via the needsupdate flag.
     */
    public function test_needsupdate_flag_surfaces(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->enrol_graded_students($course, 5, 90);
        $DB->set_field('grade_items', 'needsupdate', 1, ['courseid' => $course->id, 'itemtype' => 'course']);

        $result = cohorts::compute($course->id);

        $this->assertTrue($result['needsupdate']);
    }

    /**
     * With no course grade item at all, the selector is disabled rather than erroring.
     */
    public function test_no_course_grade_item_disables_selector(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $DB->delete_records('grade_items', ['courseid' => $course->id, 'itemtype' => 'course']);

        $result = cohorts::compute($course->id);

        $this->assertFalse($result['available']);
        $this->assertSame([], $result['high']['userids']);
        $this->assertSame([], $result['risk']['userids']);
    }

    /**
     * A student below the risk threshold falls in the "at risk" bucket, not "high".
     */
    public function test_low_grade_student_falls_in_risk_cohort(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $risk = $this->enrol_graded_students($course, 5, 30);

        $result = cohorts::compute($course->id);

        $this->assertSame(5, $result['risk']['count']);
        $this->assertSame(0, $result['high']['count']);
        foreach ($risk as $student) {
            $this->assertContains((int) $student->id, $result['risk']['userids']);
        }
    }
}
