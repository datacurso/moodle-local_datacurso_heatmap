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

/**
 * Shared fixture for the AI data tests: a course with students, activities and daily rows.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait ai_fixtures {
    /**
     * A course with students, three pages and a teacher, with the AI analysis enabled for
     * courses. The first page is opened by every student, the second by one, the third by none.
     *
     * @param int $students Number of students.
     * @param array $courseoptions Extra course fields.
     * @return array{course: \stdClass, teacher: \stdClass, students: \stdClass[], cmids: int[]}
     */
    protected function ai_course(int $students = 6, array $courseoptions = []): array {
        $this->resetAfterTest();
        population::reset_cache();
        report::reset_request_cache();
        set_config('aicourseenabled', 1, 'local_datacurso_heatmap');
        set_config('mincohortsize', 5, 'local_datacurso_heatmap');
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['startdate' => time() - 20 * DAYSECS] + $courseoptions);
        $teacher = $generator->create_and_enrol($course, 'editingteacher');
        $cmids = [];
        foreach (['Unit 1 reading', 'Unit 2 video', 'Unit 3 extra'] as $name) {
            $cmids[] = (int) $generator->create_module('page', ['course' => $course->id, 'name' => $name])->cmid;
        }
        $enrolled = [];
        for ($i = 0; $i < $students; $i++) {
            $enrolled[] = $generator->create_and_enrol($course, 'student');
        }
        $this->ai_views($course, $cmids[0], $enrolled, 0);
        $this->ai_views($course, $cmids[1], array_slice($enrolled, 0, 1), 0);
        return ['course' => $course, 'teacher' => $teacher, 'students' => $enrolled, 'cmids' => $cmids];
    }

    /**
     * Insert one daily row per student for an activity on a day.
     *
     * @param \stdClass $course Course.
     * @param int $cmid Course module id.
     * @param \stdClass[] $students Students.
     * @param int $daysago Days before today.
     * @return void
     */
    protected function ai_views(\stdClass $course, int $cmid, array $students, int $daysago): void {
        global $DB;
        $now = time();
        $day = $now - ($now % DAYSECS) - $daysago * DAYSECS;
        foreach ($students as $student) {
            $DB->insert_record('local_datacurso_heatmap_daily', (object) [
                'courseid' => $course->id, 'cmid' => $cmid, 'userid' => $student->id,
                'day' => $day, 'clicks' => 2, 'seconds' => 120, 'maxscroll' => 80,
                'views' => 3, 'rageclicks' => 0, 'deadclicks' => 0, 'timemodified' => $now,
            ]);
        }
    }

    /**
     * Every key and string of a nested answer, to look for anything that identifies a student.
     *
     * @param mixed $value Answer.
     * @param string $path Path so far.
     * @return array<string, mixed> Path => leaf value, plus a "#key" entry per key.
     */
    protected function ai_leaves($value, string $path = ''): array {
        if (!is_array($value)) {
            return [$path => $value];
        }
        $leaves = [];
        foreach ($value as $key => $child) {
            $leaves[$path . '#' . $key] = $key;
            $leaves += $this->ai_leaves($child, $path . '/' . $key);
        }
        return $leaves;
    }

    /**
     * Assert that an answer holds no key or value that identifies a student.
     *
     * @param array $answer Answer.
     * @param \stdClass[] $students Students of the course.
     * @return void
     */
    protected function assert_no_student_data(array $answer, array $students): void {
        $forbidden = ['userid', 'userids', 'email', 'fullname', 'username', 'firstname', 'lastname', 'idnumber',
            'recipients', 'students', 'text'];
        $values = [];
        foreach ($this->ai_leaves($answer) as $path => $leaf) {
            if (str_contains($path, '#')) {
                $key = substr($path, strrpos($path, '#') + 1);
                $this->assertNotContains((string) $key, $forbidden, "Forbidden key at $path");
                continue;
            }
            $values[] = (string) $leaf;
        }
        foreach ($students as $student) {
            $this->assertNotContains((string) $student->email, $values);
            $this->assertNotContains(fullname($student), $values);
            $this->assertNotContains((string) $student->username, $values);
        }
    }
}
