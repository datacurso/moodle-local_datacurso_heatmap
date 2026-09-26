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
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle. If not, see <http://www.gnu.org/licenses/>.

namespace local_datcursoheatmap;

use local_datcursoheatmap\local\report;

/**
 * Report aggregation and access tests.
 *
 * @package local_datcursoheatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datcursoheatmap\local\report
 */
final class report_test extends \advanced_testcase {
    /** Date filters use an exclusive end and reject invalid input. */
    public function test_date_filters(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $filters = report::date_filters('2026-01-01', '2026-01-01');
        $this->assertSame(86400, $filters['end'] - $filters['start']);
        $this->expectException(\moodle_exception::class);
        report::date_filters('2026-02-30', '2026-03-01');
    }

    /** Date filters reject backwards and excessive windows. */
    public function test_date_range_limit(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->expectException(\moodle_exception::class);
        report::date_filters('2024-01-01', '2026-01-01');
    }

    /** An end before the beginning is invalid. */
    public function test_reversed_date_filters(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->expectException(\moodle_exception::class);
        report::date_filters('2026-09-02', '2026-09-01');
    }

    /** Groups from another course can never be used as a filter. */
    public function test_foreign_course_group_is_rejected(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $other = $this->getDataGenerator()->create_course();
        $group = $this->getDataGenerator()->create_group(['courseid' => $other->id]);
        $this->expectException(\moodle_exception::class);
        report::get_data($course, time() - 60, time() + 60, $group->id);
    }

    /** Reports isolate courses and keep page metrics separate from modules. */
    public function test_aggregates_and_course_isolation(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $other = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $this->insert_log($course->id, $user->id, $activity->cmid, 'click', 1);
        $this->insert_log($course->id, $user->id, $activity->cmid, 'time', 12);
        $this->insert_log($course->id, $user->id, null, 'scroll', 80);
        $this->insert_log($course->id, $user->id, null, 'scroll', 50);
        $this->insert_log($other->id, $user->id, null, 'scroll', 100);
        $data = report::get_data($course, time() - 60, time() + 60);
        $this->assertCount(1, $data['modules']);
        $this->assertSame(1, $data['modules'][0]['clicks']);
        $this->assertSame(12.0, $data['modules'][0]['seconds']);
        $this->assertSame(80.0, $data['page']['scroll']);
        $this->assertArrayNotHasKey('userid', $data['modules'][0]);
    }

    /** Separate groups never expose all users to a restricted teacher. */
    public function test_separate_groups_restrict_teacher(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['groupmode' => SEPARATEGROUPS]);
        $teacher = $this->getDataGenerator()->create_user();
        $student = $this->getDataGenerator()->create_user();
        $otherstudent = $this->getDataGenerator()->create_user();
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'teacher'], MUST_EXIST);
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, $roleid);
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $this->getDataGenerator()->enrol_user($otherstudent->id, $course->id, 'student');
        $context = \context_course::instance($course->id);
        assign_capability('local/datcursoheatmap:viewreport', CAP_ALLOW, $roleid, $context->id);
        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $roleid, $context->id);
        $first = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $second = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $this->assertTrue($this->getDataGenerator()->create_group_member([
            'groupid' => $first->id, 'userid' => $teacher->id,
        ]));
        $this->assertTrue($this->getDataGenerator()->create_group_member([
            'groupid' => $first->id, 'userid' => $student->id,
        ]));
        $this->assertTrue($this->getDataGenerator()->create_group_member([
            'groupid' => $second->id, 'userid' => $otherstudent->id,
        ]));
        $this->insert_log($course->id, $student->id, null, 'time', 10);
        $this->insert_log($course->id, $otherstudent->id, null, 'time', 50);
        $this->setUser($teacher);
        $data = report::get_data($course, time() - 60, time() + 60);
        $this->assertSame(10.0, $data['page']['seconds']);
        $this->expectException(\moodle_exception::class);
        report::get_data($course, time() - 60, time() + 60, $second->id);
    }

    /** A restricted teacher without groups gets no rows. */
    public function test_separate_groups_without_membership_returns_empty(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['groupmode' => SEPARATEGROUPS]);
        $teacher = $this->getDataGenerator()->create_user();
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'teacher'], MUST_EXIST);
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, $roleid);
        $context = \context_course::instance($course->id);
        assign_capability('local/datcursoheatmap:viewreport', CAP_ALLOW, $roleid, $context->id);
        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $roleid, $context->id);
        $this->insert_log($course->id, $teacher->id, null, 'time', 30);
        $this->setUser($teacher);
        $data = report::get_data($course, time() - 60, time() + 60);
        $this->assertSame(0.0, $data['page']['seconds']);
        $this->assertSame([], $data['modules']);
    }

    /**
     * Insert a valid telemetry record for the report tests.
     *
     * @param int $courseid Course ID.
     * @param int $userid User ID.
     * @param int|null $cmid Module ID.
     * @param string $type Event type.
     * @param float $value Event value.
     */
    private function insert_log(int $courseid, int $userid, ?int $cmid, string $type, float $value): void {
        global $DB;
        $DB->insert_record('local_datcursoheatmap_logs', (object) [
            'courseid' => $courseid,
            'userid' => $userid,
            'cmid' => $cmid,
            'event_type' => $type,
            'element_selector' => $cmid ? '#module-' . $cmid : 'body',
            'value' => $value,
            'timecreated' => time(),
            'eventid' => bin2hex(random_bytes(16)),
        ]);
    }
}
