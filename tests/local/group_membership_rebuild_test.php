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

use local_datacurso_heatmap\output\report_page;
use local_datacurso_heatmap\task\snapshot_build_adhoc;

/**
 * A group's prepared views after its members change: served as "updating in the background"
 * while they are rebuilt, then counted, and hidden or shown, with the current members.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\observer
 * @covers \local_datacurso_heatmap\local\snapshot
 * @covers \local_datacurso_heatmap\task\snapshot_build_adhoc
 * @covers \local_datacurso_heatmap\output\report_page
 */
final class group_membership_rebuild_test extends \advanced_testcase {
    /**
     * Reset the per-request caches: plain statics survive resetAfterTest() and course ids repeat.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->reset_request();
    }

    /**
     * Forget everything memoized by the previous "request", as a new page load would.
     *
     * @return void
     */
    private function reset_request(): void {
        snapshot::reset_request_state();
        course_revision::reset_cache();
        population::reset_cache();
        report::reset_request_cache();
    }

    /**
     * The map of a group over the last 30 days, as the report page reads it.
     *
     * @param \stdClass $course Course record.
     * @param int $groupid Group ID.
     * @return array{population: int, suppressed: bool, metrics: array}
     */
    private function group_map(\stdClass $course, int $groupid): array {
        $window = viewkey::window($course, 'last30', \core_date::get_user_timezone_object());
        return report::matrix($course, $window['start'], $window['end'], $groupid);
    }

    /**
     * Record one day of activity on a page for a student, as the aggregation would have merged it.
     *
     * @param \stdClass $course Course record.
     * @param int $cmid Course module ID.
     * @param \stdClass $student Student record.
     * @return void
     */
    private function record_activity(\stdClass $course, int $cmid, \stdClass $student): void {
        global $DB;
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $course->id, 'cmid' => $cmid, 'userid' => $student->id,
            'day' => intdiv(time(), DAYSECS) * DAYSECS, 'seconds' => 60, 'maxscroll' => 50, 'views' => 1,
        ]);
        course_revision::bump([(int) $course->id]);
    }

    /**
     * While a group's view is rebuilt after a student joins, the page still shows the old view
     * flagged "updating in the background"; the rebuilt view counts the new member although no
     * new activity arrived.
     *
     * Case: MDL-INT-059.
     */
    public function test_group_view_is_served_as_updating_then_counts_the_current_members(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        state::set('lastrun', time());
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['groupmode' => SEPARATEGROUPS]);
        $page = $generator->create_module('page', ['course' => $course->id]);
        $group = $generator->create_group(['courseid' => $course->id]);
        $member = $generator->create_and_enrol($course, 'student');
        $newcomer = $generator->create_and_enrol($course, 'student');
        $generator->create_group_member(['groupid' => $group->id, 'userid' => $member->id]);
        $this->record_activity($course, $page->cmid, $member);
        $this->record_activity($course, $page->cmid, $newcomer);
        $this->assertSame(1, $this->group_map($course, (int) $group->id)['population']);
        $this->assertFalse(report_page::freshness()['freshnessstale']);

        $this->assertTrue(groups_add_member($group, $newcomer));
        $this->reset_request();
        $served = $this->group_map($course, (int) $group->id);

        $this->assertSame(1, $served['population'], 'The old view is shown while it is rebuilt.');
        $this->assertTrue(report_page::freshness()['freshnessstale']);
        $this->assertNotEmpty(\core\task\manager::get_adhoc_tasks(snapshot_build_adhoc::class));

        $this->runAdhocTasks(snapshot_build_adhoc::class);
        $this->reset_request();
        $rebuilt = $this->group_map($course, (int) $group->id);

        $this->assertSame(2, $rebuilt['population']);
        $this->assertSame(2, $rebuilt['metrics'][$page->cmid]['reach']);
        $this->assertFalse(report_page::freshness()['freshnessstale']);
    }

    /**
     * When a student moves between groups, the minimum group size applies to the current
     * members once the views are rebuilt: the group that fell below it hides its figures, the
     * one that reached it shows them.
     *
     * Case: MDL-INT-059.
     */
    public function test_minimum_group_size_applies_to_the_current_members_after_rebuild(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('mincohortsize', 2, 'local_datacurso_heatmap');
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['groupmode' => SEPARATEGROUPS]);
        $page = $generator->create_module('page', ['course' => $course->id]);
        $shrinking = $generator->create_group(['courseid' => $course->id]);
        $growing = $generator->create_group(['courseid' => $course->id]);
        $stayer = $generator->create_and_enrol($course, 'student');
        $mover = $generator->create_and_enrol($course, 'student');
        $waiting = $generator->create_and_enrol($course, 'student');
        $generator->create_group_member(['groupid' => $shrinking->id, 'userid' => $stayer->id]);
        $generator->create_group_member(['groupid' => $shrinking->id, 'userid' => $mover->id]);
        $generator->create_group_member(['groupid' => $growing->id, 'userid' => $waiting->id]);
        foreach ([$stayer, $mover, $waiting] as $student) {
            $this->record_activity($course, $page->cmid, $student);
        }
        $before = [$this->group_map($course, (int) $shrinking->id), $this->group_map($course, (int) $growing->id)];
        $this->assertFalse($before[0]['suppressed']);
        $this->assertArrayHasKey($page->cmid, $before[0]['metrics']);
        $this->assertTrue($before[1]['suppressed']);

        $this->assertTrue(groups_remove_member($shrinking, $mover));
        $this->assertTrue(groups_add_member($growing, $mover));
        // The next page load queues the rebuild of both stale views; cron then runs it.
        $this->reset_request();
        $this->group_map($course, (int) $shrinking->id);
        $this->group_map($course, (int) $growing->id);
        $this->runAdhocTasks(snapshot_build_adhoc::class);
        $this->reset_request();

        $fell = $this->group_map($course, (int) $shrinking->id);
        $this->assertTrue($fell['suppressed']);
        $this->assertSame(1, $fell['population']);
        $this->assertSame([], $fell['metrics']);
        $reached = $this->group_map($course, (int) $growing->id);
        $this->assertFalse($reached['suppressed']);
        $this->assertSame(2, $reached['population']);
        $this->assertSame(2, $reached['metrics'][$page->cmid]['reach']);
    }
}
