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

namespace local_datcursoheatmap;

/**
 * Verify that course deletion cannot orphan personal interaction data.
 *
 * @package local_datcursoheatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datcursoheatmap\observer
 */
final class observer_test extends \advanced_testcase {
    /**
     * Seed one course-page interaction for a course and user.
     *
     * @param int $courseid Course whose data is tracked.
     * @param int $userid User owning the interaction.
     * @return int Inserted log identifier.
     */
    private function create_log(int $courseid, int $userid): int {
        global $DB;
        return $DB->insert_record('local_datcursoheatmap_logs', (object) [
            'courseid' => $courseid,
            'userid' => $userid,
            'cmid' => null,
            'eventid' => sprintf('00000000-0000-4000-8000-%012d', $courseid),
            'event_type' => 'scroll',
            'element_selector' => 'course-content',
            'value' => 25,
            'timecreated' => time(),
        ]);
    }

    /** Real course deletion dispatches the registered observer and preserves other courses. */
    public function test_delete_course_removes_only_its_interactions(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $student = $generator->create_user();
        $otherstudent = $generator->create_user();
        $course = $generator->create_course();
        $othercourse = $generator->create_course();
        $this->create_log($course->id, $student->id);
        $this->create_log($course->id, $otherstudent->id);
        $kept = $this->create_log($othercourse->id, $student->id);
        $contextid = \context_course::instance($course->id)->id;

        $this->assertTrue(delete_course($course, false));

        $this->assertFalse($DB->record_exists('context', ['id' => $contextid]));
        $this->assertFalse($DB->record_exists('local_datcursoheatmap_logs', ['courseid' => $course->id]));
        $this->assertTrue($DB->record_exists('local_datcursoheatmap_logs', ['id' => $kept]));
        $this->assertEquals(1, $DB->count_records('local_datcursoheatmap_logs'));
    }

    /** The observer remains safe to retry without a live course/context lookup. */
    public function test_course_deleted_observer_is_idempotent_after_context_removal(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $student = $generator->create_user();
        $course = $generator->create_course();
        $othercourse = $generator->create_course();
        $this->create_log($course->id, $student->id);
        $kept = $this->create_log($othercourse->id, $student->id);
        $event = \core\event\course_deleted::create([
            'objectid' => $course->id,
            'courseid' => $course->id,
            'context' => \context_course::instance($course->id),
            'other' => ['fullname' => $course->fullname],
        ]);
        $this->assertTrue(delete_course($course, false));

        observer::course_deleted($event);
        observer::course_deleted($event);

        $this->assertFalse($DB->record_exists('local_datcursoheatmap_logs', ['courseid' => $course->id]));
        $this->assertTrue($DB->record_exists('local_datcursoheatmap_logs', ['id' => $kept]));
    }
}
