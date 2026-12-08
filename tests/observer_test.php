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

use local_datacurso_heatmap\task\course_data_purge_adhoc;

/**
 * Verify that course deletion cannot orphan personal interaction data.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\observer
 * @covers \local_datacurso_heatmap\task\course_data_purge_adhoc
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
        return $DB->insert_record('local_datacurso_heatmap_logs', (object) [
            'courseid' => $courseid,
            'userid' => $userid,
            'cmid' => null,
            'visitid' => sprintf('00000000-0000-4000-8000-%012d', $courseid),
            'maxscroll' => 25,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * Seed one daily aggregate row for a course and user.
     *
     * @param int $courseid Course whose data is tracked.
     * @param int $userid User owning the row.
     * @return void
     */
    private function create_daily(int $courseid, int $userid): void {
        global $DB;
        $day = time() - (time() % DAYSECS);
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $courseid,
            'cmid' => 0,
            'userid' => $userid,
            'day' => $day,
            'clicks' => 1,
            'seconds' => 30,
            'maxscroll' => 50,
            'views' => 1,
            'rageclicks' => 0,
            'deadclicks' => 0,
            'timemodified' => time(),
        ]);
    }

    /**
     * Seed one hourly aggregate row for a course.
     *
     * @param int $courseid Course whose data is tracked.
     * @return void
     */
    private function create_hourly(int $courseid): void {
        global $DB;
        $hour = time() - (time() % HOURSECS);
        $DB->insert_record('local_datacurso_heatmap_hourly', (object) [
            'courseid' => $courseid,
            'groupid' => 0,
            'hourstart' => $hour,
            'activeusers' => 1,
        ]);
    }

    /**
     * Course deletion cascades to daily and hourly aggregates, scoped to that course only, once the
     * background purge has run.
     *
     * Case: MDL-INT-037.
     */
    public function test_course_deleted_cascades_to_daily_and_hourly(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $student = $generator->create_user();
        $course = $generator->create_course();
        $othercourse = $generator->create_course();
        $this->create_daily($course->id, $student->id);
        $this->create_hourly($course->id);
        $this->create_daily($othercourse->id, $student->id);
        $this->create_hourly($othercourse->id);
        $event = \core\event\course_deleted::create([
            'objectid' => $course->id,
            'courseid' => $course->id,
            'context' => \context_course::instance($course->id),
            'other' => ['fullname' => $course->fullname],
        ]);
        $this->assertTrue(delete_course($course, false));

        observer::course_deleted($event);
        $this->runAdhocTasks(course_data_purge_adhoc::class);

        $this->assertEquals(0, $DB->count_records('local_datacurso_heatmap_daily', ['courseid' => $course->id]));
        $this->assertEquals(0, $DB->count_records('local_datacurso_heatmap_hourly', ['courseid' => $course->id]));
        $this->assertEquals(1, $DB->count_records('local_datacurso_heatmap_daily', ['courseid' => $othercourse->id]));
        $this->assertEquals(1, $DB->count_records('local_datacurso_heatmap_hourly', ['courseid' => $othercourse->id]));
    }

    /**
     * Real course deletion dispatches the registered observer and preserves other courses.
     *
     * Case: MDL-INT-037.
     */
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
        $this->runAdhocTasks(course_data_purge_adhoc::class);

        $this->assertFalse($DB->record_exists('context', ['id' => $contextid]));
        $this->assertFalse($DB->record_exists('local_datacurso_heatmap_logs', ['courseid' => $course->id]));
        $this->assertTrue($DB->record_exists('local_datacurso_heatmap_logs', ['id' => $kept]));
        $this->assertEquals(1, $DB->count_records('local_datacurso_heatmap_logs'));
    }

    /**
     * The observer remains safe to retry without a live course/context lookup.
     */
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
        $this->assertSame(1, $DB->count_records('task_adhoc', ['classname' => '\\' . course_data_purge_adhoc::class]));
        $this->runAdhocTasks(course_data_purge_adhoc::class);

        $this->assertFalse($DB->record_exists('local_datacurso_heatmap_logs', ['courseid' => $course->id]));
        $this->assertTrue($DB->record_exists('local_datacurso_heatmap_logs', ['id' => $kept]));
    }

    /**
     * Deleting a course never deletes its visits and daily rows inside the deletion itself: the
     * observer only queues the background purge, so the deletion page does not wait for it and no
     * single statement holds the tables locked.
     *
     * Case: MDL-INT-037.
     */
    public function test_course_deleted_defers_the_bulk_purge(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $student = $generator->create_user();
        $course = $generator->create_course();
        $this->create_log($course->id, $student->id);
        $this->create_daily($course->id, $student->id);

        $this->assertTrue(delete_course($course, false));

        $this->assertTrue($DB->record_exists('local_datacurso_heatmap_logs', ['courseid' => $course->id]));
        $this->assertTrue($DB->record_exists('local_datacurso_heatmap_daily', ['courseid' => $course->id]));
        $tasks = \core\task\manager::get_adhoc_tasks(course_data_purge_adhoc::class);
        $this->assertCount(1, $tasks);
        $this->assertEquals($course->id, reset($tasks)->get_custom_data()->courseid);
    }

    /**
     * The purge deletes by bounded batches and stops at its deadline; the task queues itself
     * again until nothing of the course is left.
     *
     * Case: MDL-INT-037.
     */
    public function test_purge_runs_in_batches_until_done(): void {
        global $DB;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $other = $generator->create_course();
        for ($i = 0; $i < 5; $i++) {
            $this->create_daily($course->id, (int) $generator->create_user()->id);
        }
        $this->create_daily($other->id, (int) $generator->create_user()->id);

        // A deadline already passed still deletes one batch, then reports that work is left.
        $this->assertFalse(course_data_purge_adhoc::purge((int) $course->id, time() - 1, 2));
        $this->assertSame(3, $DB->count_records('local_datacurso_heatmap_daily', ['courseid' => $course->id]));
        $this->assertTrue(course_data_purge_adhoc::purge((int) $course->id, time() + 60, 2));
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_daily', ['courseid' => $course->id]));
        $this->assertSame(1, $DB->count_records('local_datacurso_heatmap_daily', ['courseid' => $other->id]));

        // The task requeues itself while work is left: the visits go in the first batch, the
        // daily row is left for the next run.
        $this->create_log((int) $course->id, (int) $generator->create_user()->id);
        $this->create_daily($course->id, (int) $generator->create_user()->id);
        $task = new course_data_purge_adhoc();
        $task->set_custom_data(['courseid' => (int) $course->id, 'deadline' => -1]);
        $task->execute();
        $this->assertCount(1, \core\task\manager::get_adhoc_tasks(course_data_purge_adhoc::class));
    }

    /**
     * Seed one snapshot row for a course.
     *
     * @param int $courseid Course the row belongs to.
     * @return void
     */
    private function create_snapshot(int $courseid): void {
        global $DB;
        $DB->insert_record('local_datacurso_heatmap_snap', (object) [
            'courseid' => $courseid, 'groupid' => 0, 'viewkey' => 'matrix:last30', 'variant' => 'UTC',
            'windowstart' => 0, 'windowend' => 1, 'datarev' => 1, 'cacherev' => 0, 'settingshash' => 'x',
            'payload' => '{"v":1,"data":[]}', 'builtat' => time(),
        ]);
    }

    /**
     * Report-snapshots: course deletion also removes its snapshot and revision rows, only its own.
     */
    public function test_course_deleted_cascades_to_snapshots_and_revision(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $othercourse = $generator->create_course();
        $this->create_snapshot($course->id);
        $this->create_snapshot($othercourse->id);
        \local_datacurso_heatmap\local\course_revision::bump([$course->id, $othercourse->id]);
        $event = \core\event\course_deleted::create([
            'objectid' => $course->id,
            'courseid' => $course->id,
            'context' => \context_course::instance($course->id),
            'other' => ['fullname' => $course->fullname],
        ]);
        $this->assertTrue(delete_course($course, false));

        observer::course_deleted($event);

        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $course->id]));
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_crev', ['courseid' => $course->id]));
        $this->assertSame(1, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $othercourse->id]));
        $this->assertSame(1, $DB->count_records('local_datacurso_heatmap_crev', ['courseid' => $othercourse->id]));
    }

    /**
     * A course with two groups, a student in neither yet, and one current snapshot row for each
     * group and for the whole course.
     *
     * @return array{0: \stdClass, 1: \stdClass, 2: \stdClass, 3: \stdClass} Course, group A, group B, student.
     */
    private function course_with_group_snapshots(): array {
        global $DB;
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['groupmode' => SEPARATEGROUPS]);
        $groupa = $generator->create_group(['courseid' => $course->id]);
        $groupb = $generator->create_group(['courseid' => $course->id]);
        $student = $generator->create_and_enrol($course, 'student');
        \local_datacurso_heatmap\local\course_revision::bump([$course->id]);
        $datarev = (int) \local_datacurso_heatmap\local\course_revision::get($course->id)->datarev;
        foreach ([0, $groupa->id, $groupb->id] as $groupid) {
            $DB->insert_record('local_datacurso_heatmap_snap', (object) [
                'courseid' => $course->id, 'groupid' => $groupid, 'viewkey' => 'matrix:last30', 'variant' => 'UTC',
                'windowstart' => 0, 'windowend' => 1, 'datarev' => $datarev, 'cacherev' => 0, 'settingshash' => 'x',
                'payload' => '{"v":1,"data":[]}', 'builtat' => time(),
            ]);
        }
        return [$course, $groupa, $groupb, $student];
    }

    /**
     * Snapshot rows of a course that still match its data revision, as group id => true.
     *
     * @param int $courseid Course id.
     * @return array<int,bool> Group id => whether its row is current.
     */
    private function current_group_rows(int $courseid): array {
        global $DB;
        \local_datacurso_heatmap\local\course_revision::reset_cache();
        $datarev = (int) \local_datacurso_heatmap\local\course_revision::get($courseid)->datarev;
        $rows = [];
        foreach ($DB->get_records('local_datacurso_heatmap_snap', ['courseid' => $courseid]) as $row) {
            $rows[(int) $row->groupid] = (int) $row->datarev === $datarev;
        }
        ksort($rows);
        return $rows;
    }

    /**
     * Adding a student to a group marks only that group's prepared views for rebuild; the
     * whole-course and other group views stay current.
     *
     * Case: MDL-INT-059.
     */
    public function test_group_member_added_marks_that_group_views_for_rebuild(): void {
        $this->resetAfterTest();
        [$course, $groupa, $groupb, $student] = $this->course_with_group_snapshots();

        $this->assertTrue(groups_add_member($groupa, $student));

        $this->assertSame(
            [0 => true, (int) $groupa->id => false, (int) $groupb->id => true],
            $this->current_group_rows($course->id)
        );
    }

    /**
     * Removing a student from a group marks only that group's prepared views for rebuild.
     *
     * Case: MDL-INT-059.
     */
    public function test_group_member_removed_marks_that_group_views_for_rebuild(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $groupa, $groupb, $student] = $this->course_with_group_snapshots();
        groups_add_member($groupb, $student);
        // The group's views were rebuilt after the student joined.
        $datarev = (int) \local_datacurso_heatmap\local\course_revision::get($course->id)->datarev;
        $DB->set_field('local_datacurso_heatmap_snap', 'datarev', $datarev, ['courseid' => $course->id]);

        groups_remove_member($groupb, $student);

        $this->assertSame(
            [0 => true, (int) $groupa->id => true, (int) $groupb->id => false],
            $this->current_group_rows($course->id)
        );
    }

    /**
     * Findings 1 and 2: enrolling a student drops the course's stored views and bumps its data
     * revision, so the next view is computed with the new population.
     */
    public function test_finding_1_2_user_enrolment_created_invalidates_the_course_views(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, , , ] = $this->course_with_group_snapshots();
        $before = (int) \local_datacurso_heatmap\local\course_revision::get($course->id)->datarev;

        $this->getDataGenerator()->create_and_enrol($course, 'student');

        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $course->id]));
        \local_datacurso_heatmap\local\course_revision::reset_cache();
        $this->assertGreaterThan($before, (int) \local_datacurso_heatmap\local\course_revision::get($course->id)->datarev);
    }

    /**
     * Findings 1 and 2: an unenrolment and a role change at course level also invalidate the
     * stored views.
     */
    public function test_finding_1_2_unenrolment_and_course_role_changes_invalidate_the_course_views(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, , , $student] = $this->course_with_group_snapshots();
        $context = \context_course::instance($course->id);
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'student']);
        $rows = function () use ($DB, $course): array {
            return array_values($DB->get_records('local_datacurso_heatmap_snap', ['courseid' => $course->id]));
        };
        $rewind = function () use ($DB, $course): void {
            $DB->insert_record('local_datacurso_heatmap_snap', (object) [
                'courseid' => $course->id, 'groupid' => 0, 'viewkey' => 'matrix:last30', 'variant' => 'UTC',
                'windowstart' => 0, 'windowend' => 1, 'datarev' => 1, 'cacherev' => 0, 'settingshash' => 'x',
                'payload' => '{"v":1,"data":[]}', 'builtat' => time(),
            ]);
        };

        $other = $this->getDataGenerator()->create_user();
        role_assign($roleid, $other->id, $context->id);
        $this->assertSame([], $rows());
        $rewind();
        role_unassign($roleid, $other->id, $context->id);
        $this->assertSame([], $rows());
        $rewind();
        $enrol = enrol_get_plugin('manual');
        $instance = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        $enrol->unenrol_user($instance, $student->id);
        $this->assertSame([], $rows());
    }

    /**
     * Enrolling a teacher (a role the plugin does not track) cannot change the population, so
     * the stored views stay.
     */
    public function test_finding_1_2_enrolling_a_teacher_leaves_the_course_views_alone(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, , , ] = $this->course_with_group_snapshots();

        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'teacher', 'manual', 0, time() + DAYSECS);

        $this->assertSame(3, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $course->id]));
    }

    /**
     * Changing the enrolment of a tracked student (status or end date) still drops the views.
     */
    public function test_finding_1_2_updating_a_student_enrolment_invalidates_the_course_views(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, , , $student] = $this->course_with_group_snapshots();
        $instance = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        enrol_get_plugin('manual')->update_user_enrol($instance, $student->id, ENROL_USER_SUSPENDED);

        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $course->id]));
    }

    /**
     * A role assigned outside the course context (here the system context) does not touch the
     * course's stored views.
     */
    public function test_finding_1_2_a_role_assigned_outside_a_course_leaves_the_views_alone(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, , , $student] = $this->course_with_group_snapshots();
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'manager']);

        role_assign($roleid, $student->id, \context_system::instance()->id);

        $this->assertSame(3, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $course->id]));
    }

    /**
     * A deleted group's prepared views are dropped: nobody can open them any more.
     *
     * Case: MDL-INT-059.
     */
    public function test_group_deleted_drops_its_views(): void {
        $this->resetAfterTest();
        [$course, $groupa, $groupb] = $this->course_with_group_snapshots();

        groups_delete_group($groupa);

        $this->assertSame([0 => true, (int) $groupb->id => true], $this->current_group_rows($course->id));
    }

    /**
     * Recreate a plugin table from db/install.xml after a test intentionally dropped it.
     *
     * @param string $tablename Table name, without prefix.
     */
    private function restore_table_from_install_xml(string $tablename): void {
        global $DB;
        $dbman = $DB->get_manager();
        $table = new \xmldb_table($tablename);
        if ($dbman->table_exists($table)) {
            return;
        }
        $xmldbfile = new \xmldb_file(\core_component::get_component_directory('local_datacurso_heatmap') . '/db/install.xml');
        $xmldbfile->loadXMLStructure();
        $dbman->create_table($xmldbfile->getStructure()->getTable($tablename));
    }
}
