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

use local_datacurso_heatmap\task\aggregate_now_adhoc;

/**
 * "Actualizar ahora" request handling: capability gate and per-course throttle.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\refresh
 */
final class refresh_test extends \advanced_testcase {
    /**
     * A request within the throttle window queues the global adhoc aggregation.
     *
     * Case: MDL-INT-019.
     */
    public function test_refresh_within_limit_is_queued(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->enrol_teacher($course);
        $this->setUser($teacher);

        $result = refresh::request($course->id);

        $this->assertTrue($result['queued']);
        $this->assertSame(0, $result['retryafter']);
        $this->assertNotEmpty(\core\task\manager::get_adhoc_tasks(aggregate_now_adhoc::class));
    }

    /**
     * A second request inside the throttle window is rejected with a retry time.
     *
     * Case: MDL-INT-019.
     */
    public function test_refresh_throttled(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->enrol_teacher($course);
        $this->setUser($teacher);

        refresh::request($course->id);
        $before = \core\task\manager::get_adhoc_tasks(aggregate_now_adhoc::class);

        $result = refresh::request($course->id);

        $this->assertFalse($result['queued']);
        $this->assertGreaterThan(0, $result['retryafter']);
        $this->assertLessThanOrEqual(300, $result['retryafter']);
        // No second task was queued: the count of pending adhoc tasks is unchanged.
        $this->assertCount(count($before), \core\task\manager::get_adhoc_tasks(aggregate_now_adhoc::class));
    }

    /**
     * The throttle is per-course: a second course is never blocked by the first's request.
     *
     * Case: MDL-INT-019.
     */
    public function test_refresh_throttle_is_per_course(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $other = $this->getDataGenerator()->create_course();
        $teacher = $this->enrol_teacher($course);
        $otherteacher = $this->enrol_teacher($other);

        $this->setUser($teacher);
        refresh::request($course->id);

        $this->setUser($otherteacher);
        $result = refresh::request($other->id);

        $this->assertTrue($result['queued']);
    }

    /**
     * Report-snapshots: an accepted refresh marks the course dirty without faking a data change.
     *
     * Case: MDL-INT-019.
     */
    public function test_refresh_marks_course_dirty_without_bumping_datarev(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        \local_datacurso_heatmap\local\course_revision::bump([$course->id]);
        $DB->set_field('local_datacurso_heatmap_crev', 'dirty', 0, ['courseid' => $course->id]);
        $this->setUser($this->enrol_teacher($course));

        refresh::request($course->id);

        $row = $DB->get_record('local_datacurso_heatmap_crev', ['courseid' => $course->id]);
        $this->assertSame(1, (int) $row->dirty);
        $this->assertSame(1, (int) $row->datarev);
    }

    /**
     * A throttled refresh does not even touch the dirty flag (same throttle, reused).
     *
     * Case: MDL-INT-019.
     */
    public function test_throttled_refresh_does_not_mark_dirty(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->setUser($this->enrol_teacher($course));
        refresh::request($course->id);
        $DB->set_field('local_datacurso_heatmap_crev', 'dirty', 0, ['courseid' => $course->id]);

        $result = refresh::request($course->id);

        $this->assertFalse($result['queued']);
        $this->assertSame(0, (int) $DB->get_field('local_datacurso_heatmap_crev', 'dirty', ['courseid' => $course->id]));
    }

    /**
     * A disabled course's refresh request is rejected and nothing is queued.
     *
     * Case: MDL-INT-012.
     * Case: MDL-INT-019.
     */
    public function test_refresh_rejected_for_disabled_course(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->enrol_teacher($course);
        $this->setUser($teacher);
        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', (string) $course->id, 'local_datacurso_heatmap');
        \local_datacurso_heatmap\local\availability::reset_cache();

        $this->expectException(\moodle_exception::class);
        try {
            refresh::request($course->id);
        } finally {
            $this->assertEmpty(\core\task\manager::get_adhoc_tasks(aggregate_now_adhoc::class));
        }
    }

    /**
     * Without the capability, the request is rejected and nothing is queued.
     *
     * Case: MDL-INT-019.
     */
    public function test_capability_required(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $this->setUser($student);

        $this->expectException(\required_capability_exception::class);
        try {
            refresh::request($course->id);
        } finally {
            $this->assertEmpty(\core\task\manager::get_adhoc_tasks(aggregate_now_adhoc::class));
        }
    }

    /**
     * The data token changes when an aggregation run ends or the course's views are prepared
     * again, so the report knows when to show the new data by itself; the status endpoint returns
     * it to the report's teachers only.
     *
     * Case: MDL-E2E-012.
     */
    public function test_data_token_changes_with_new_data(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->setUser($this->enrol_teacher($course));
        state::set('lastrun', 1000);
        $before = refresh::data_token($course->id);

        state::set('lastrun', 2000);
        $afterrun = refresh::data_token($course->id);
        $this->assertNotSame($before, $afterrun);

        course_revision::touch_viewed((int) $course->id);
        $DB->set_field('local_datacurso_heatmap_crev', 'lastbuilt', 3000, ['courseid' => $course->id]);
        course_revision::reset_cache();
        $this->assertNotSame($afterrun, refresh::data_token($course->id));

        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $this->setUser($student);
        $this->expectException(\required_capability_exception::class);
        refresh::data_token($course->id);
    }

    /**
     * A teacher limited to one group sees that group's views, which only queued rebuilds prepare
     * (never the course-wide build): the token of the page changes once one of them is rebuilt,
     * and a group outside the teacher's scope is refused.
     */
    public function test_data_token_follows_the_rebuilt_views_of_the_teacher_group(): void {
        global $DB;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $own = $generator->create_group(['courseid' => $course->id]);
        $other = $generator->create_group(['courseid' => $course->id]);
        $teacher = $generator->create_and_enrol($course, 'teacher');
        $generator->create_group_member(['groupid' => $own->id, 'userid' => $teacher->id]);
        $this->setUser($teacher);
        state::set('lastrun', 1000);
        $row = (object) [
            'courseid' => $course->id, 'groupid' => $own->id, 'viewkey' => 'matrix:last30', 'variant' => 'UTC',
            'windowstart' => 0, 'windowend' => 1, 'datarev' => 0, 'cacherev' => 0, 'settingshash' => 'x',
            'payload' => '{"v":1,"data":[]}', 'builtat' => 1000,
        ];
        $row->id = $DB->insert_record('local_datacurso_heatmap_snap', $row);
        $before = refresh::data_token($course->id, [(int) $own->id]);

        $DB->set_field('local_datacurso_heatmap_snap', 'builtat', 2000, ['id' => $row->id]);

        $this->assertNotSame($before, refresh::data_token($course->id, [(int) $own->id]));
        $this->expectException(\moodle_exception::class);
        refresh::data_token($course->id, [(int) $other->id]);
    }

    /**
     * Enrol a fresh user as a teacher (holder of `viewreport`, per db/access.php archetypes).
     *
     * @param \stdClass $course Course to enrol into.
     * @return \stdClass The enrolled teacher.
     */
    private function enrol_teacher(\stdClass $course): \stdClass {
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        return $teacher;
    }
}
