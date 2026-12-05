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

namespace local_datacurso_heatmap\task;

use local_datacurso_heatmap\local\availability;
use local_datacurso_heatmap\local\course_revision;
use local_datacurso_heatmap\local\snapshot;

/**
 * Off-request snapshot rebuild task (design: snapshot_build_adhoc.php).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\task\snapshot_build_adhoc
 */
final class snapshot_build_adhoc_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        snapshot::reset_request_state();
        course_revision::reset_cache();
    }

    /**
     * A missing course is a clean no-op: no fatal, nothing written.
     */
    public function test_missing_course_is_a_noop(): void {
        global $DB;
        $this->resetAfterTest();

        $task = new snapshot_build_adhoc();
        $task->set_custom_data(['courseid' => 999999, 'groupid' => 0, 'tz' => 'UTC', 'lang' => 'en', 'mode' => 'bundle']);
        $task->execute();

        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_snap'));
    }

    /**
     * Availability: a queued build for a since-disabled course no-ops instead of building or requeuing.
     */
    public function test_bundle_mode_noops_for_disabled_course(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', (string) $course->id, 'local_datacurso_heatmap');
        availability::reset_cache();

        $task = new snapshot_build_adhoc();
        $task->set_custom_data(['courseid' => $course->id, 'groupid' => 0, 'tz' => 'UTC', 'lang' => 'en', 'mode' => 'bundle']);
        $task->execute();

        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $course->id]));
        $this->assertEmpty(\core\task\manager::get_adhoc_tasks(snapshot_build_adhoc::class));
    }

    /**
     * Bundle mode rebuilds the whole standard groupid=0 bundle via snapshot_builder.
     */
    public function test_bundle_mode_builds_the_whole_bundle(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();

        $task = new snapshot_build_adhoc();
        $task->set_custom_data(['courseid' => $course->id, 'groupid' => 0, 'tz' => 'UTC', 'lang' => 'en', 'mode' => 'bundle']);
        $task->execute();

        $this->assertSame(10, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $course->id]));
    }

    /**
     * Custom mode rebuilds and persists exactly the one requested key, nothing more.
     */
    public function test_custom_mode_persists_exactly_one_key(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();

        $task = new snapshot_build_adhoc();
        $task->set_custom_data([
            'courseid' => $course->id, 'groupid' => 0, 'tz' => 'UTC', 'lang' => 'en',
            'mode' => 'custom', 'viewkey' => 'matrix:c:20260101-20260110',
        ]);
        $task->execute();

        $rows = $DB->get_records('local_datacurso_heatmap_snap', ['courseid' => $course->id]);
        $this->assertCount(1, $rows);
        $row = reset($rows);
        $this->assertSame('matrix:c:20260101-20260110', $row->viewkey);
    }

    /**
     * Custom mode persists the WHOLE matrix bundle, the same shape snapshot::fetch() reads back.
     */
    public function test_custom_mode_matrix_persists_the_cohort_bundle(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();

        $task = new snapshot_build_adhoc();
        $task->set_custom_data([
            'courseid' => $course->id, 'groupid' => 0, 'tz' => 'UTC', 'lang' => 'en',
            'mode' => 'custom', 'viewkey' => 'matrix:c:20260101-20260110',
        ]);
        $task->execute();

        $row = $DB->get_record('local_datacurso_heatmap_snap', ['courseid' => $course->id]);
        $data = json_decode($row->payload, true)['data'];
        $this->assertSame(['all', 'high', 'risk'], array_keys($data));
        $this->assertSame('UTC', $row->variant);
    }

    /**
     * One cron process runs many tasks: a build never counts a group's members from a list an
     * earlier task of the same process memoized before the membership changed.
     *
     * Case: MDL-INT-059.
     */
    public function test_build_reads_the_current_group_members(): void {
        global $DB;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['groupmode' => SEPARATEGROUPS]);
        $group = $generator->create_group(['courseid' => $course->id]);
        $first = $generator->create_and_enrol($course, 'student');
        $second = $generator->create_and_enrol($course, 'student');
        $generator->create_group_member(['groupid' => $group->id, 'userid' => $first->id]);
        // An earlier task of this process memoized the group with one member; the second joins
        // from another process, so this one sees no event.
        $this->assertCount(1, \local_datacurso_heatmap\local\population::trackable_userids($course->id, $group->id));
        $DB->insert_record('groups_members', (object) ['groupid' => $group->id, 'userid' => $second->id, 'timeadded' => time()]);

        $task = new snapshot_build_adhoc();
        $task->set_custom_data([
            'courseid' => $course->id, 'groupid' => $group->id, 'tz' => 'UTC', 'lang' => 'en',
            'mode' => 'custom', 'viewkey' => 'matrix:c:20260101-20260110',
        ]);
        $task->execute();

        $row = $DB->get_record('local_datacurso_heatmap_snap', ['courseid' => $course->id, 'groupid' => $group->id]);
        $this->assertSame(2, json_decode($row->payload, true)['data']['all']['population']);
    }

    /**
     * The window-less cohortmeta key is rebuilt as `cohortmeta:-` with a 0/0 window.
     */
    public function test_custom_mode_cohortmeta_uses_the_windowless_key(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();

        $task = new snapshot_build_adhoc();
        $task->set_custom_data([
            'courseid' => $course->id, 'groupid' => 0, 'tz' => 'UTC', 'lang' => 'en',
            'mode' => 'custom', 'viewkey' => 'cohortmeta:-',
        ]);
        $task->execute();

        $row = $DB->get_record('local_datacurso_heatmap_snap', ['courseid' => $course->id, 'viewkey' => 'cohortmeta:-']);
        $this->assertNotFalse($row);
        $this->assertSame(0, (int) $row->windowstart);
        $this->assertSame(0, (int) $row->windowend);
        $this->assertArrayNotHasKey('userids', json_decode($row->payload, true)['data']['high']);
    }

    /**
     * Findings are built in the QUEUED language, and stored under that `tz|lang` variant.
     */
    public function test_custom_mode_findings_uses_the_queued_language_variant(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();

        $task = new snapshot_build_adhoc();
        $task->set_custom_data([
            'courseid' => $course->id, 'groupid' => 0, 'tz' => 'UTC', 'lang' => 'en',
            'mode' => 'custom', 'viewkey' => 'findings:c:20260101-20260110',
        ]);
        $task->execute();

        $row = $DB->get_record('local_datacurso_heatmap_snap', ['courseid' => $course->id]);
        $this->assertSame('UTC|en', $row->variant);
    }

    /**
     * With every compute slot busy, the build re-queues itself (attempt 1) instead of vanishing.
     */
    public function test_slots_busy_requeues_with_attempt_counter(): void {
        global $DB, $CFG;
        $this->resetAfterTest();
        set_config('computeslots', 1, 'local_datacurso_heatmap');
        // The mysql/mariadb lock factory's GET_LOCK() is reentrant for the SAME connection: a fresh
        // factory instance (compute_guard's own) would silently re-acquire a slot THIS test already
        // holds. Force the row-based factory so the simulated busy slot is a real mutex.
        $CFG->lock_factory = '\core\lock\db_record_lock_factory';
        $course = $this->getDataGenerator()->create_course();
        $held = \core\lock\lock_config::get_lock_factory('local_datacurso_heatmap')->get_lock('computeslot_0', 0);
        $this->assertNotFalse($held);

        try {
            $task = new snapshot_build_adhoc();
            $task->set_custom_data(['courseid' => $course->id, 'groupid' => 0, 'tz' => 'UTC', 'lang' => 'en', 'mode' => 'bundle']);
            $task->execute();
        } finally {
            $held->release();
        }

        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $course->id]));
        $queued = $DB->get_records('task_adhoc', ['classname' => '\\local_datacurso_heatmap\\task\\snapshot_build_adhoc']);
        $this->assertCount(1, $queued);
        $this->assertSame(1, (int) json_decode(reset($queued)->customdata)->attempt);
    }

    /**
     * With the kill switch off, a task queued earlier is a clean no-op.
     */
    public function test_kill_switch_makes_task_a_noop(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');
        snapshot::reset_request_state();
        $course = $this->getDataGenerator()->create_course();

        $task = new snapshot_build_adhoc();
        $task->set_custom_data(['courseid' => $course->id, 'groupid' => 0, 'tz' => 'UTC', 'lang' => 'en', 'mode' => 'bundle']);
        $task->execute();

        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_snap'));
    }

    /**
     * A malformed/missing viewkey in custom mode is a no-op, never a fatal.
     */
    public function test_custom_mode_without_viewkey_is_a_noop(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();

        $task = new snapshot_build_adhoc();
        $task->set_custom_data(['courseid' => $course->id, 'groupid' => 0, 'tz' => 'UTC', 'lang' => 'en', 'mode' => 'custom']);
        $task->execute();

        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $course->id]));
    }
}
