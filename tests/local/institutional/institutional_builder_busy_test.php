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

namespace local_datacurso_heatmap\local\institutional;

use local_datacurso_heatmap\task\institutional_build_adhoc;

/**
 * Courses skipped because another calculation held their lock are retried by a follow-up task.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\institutional\builder
 * @covers \local_datacurso_heatmap\task\institutional_build_adhoc
 */
final class institutional_builder_busy_test extends \advanced_testcase {
    /** @var string Adhoc class as stored in task_adhoc. */
    private const ADHOC = '\\local_datacurso_heatmap\\task\\institutional_build_adhoc';

    protected function setUp(): void {
        parent::setUp();
        builder::reset();
    }

    /**
     * A course whose lock is held is left out and one follow-up carries only it, one attempt later.
     */
    public function test_a_busy_course_queues_a_follow_up_with_only_that_course(): void {
        global $DB;
        $this->resetAfterTest();
        [$category, $busy, $free] = $this->scenario();
        $lock = $this->hold($busy);

        builder::advance((int) $category->id, 0, time() + 60);

        $this->assertSame(0, $this->inst_rows($busy));
        $this->assertSame(2, $this->inst_rows($free));
        $tasks = $DB->get_records('task_adhoc', ['classname' => self::ADHOC]);
        $this->assertCount(1, $tasks);
        $task = reset($tasks);
        $data = json_decode($task->customdata);
        $this->assertSame([$busy], $data->retry);
        $this->assertSame(1, $data->attempt);
        $this->assertEqualsWithDelta(time() + 60, (int) $task->nextruntime, 5);
        $lock->release();
    }

    /**
     * Running the follow-up with the lock free builds the course, refolds and queues nothing more.
     */
    public function test_the_follow_up_builds_the_course_and_refolds(): void {
        global $DB;
        $this->resetAfterTest();
        [$category, $busy] = $this->scenario();
        $lock = $this->hold($busy);
        builder::advance((int) $category->id, 0, time() + 60);
        $lock->release();
        $DB->delete_records(rollup::TABLE);
        $DB->delete_records('task_adhoc');

        $task = new institutional_build_adhoc();
        $task->set_custom_data(['categoryid' => (int) $category->id, 'after' => 0, 'retry' => [$busy], 'attempt' => 1]);
        $task->execute();

        $this->assertSame(2, $this->inst_rows($busy));
        $this->assertTrue($DB->record_exists(rollup::TABLE, ['categoryid' => $category->id]));
        $this->assertSame(0, $DB->count_records('task_adhoc', ['classname' => self::ADHOC]));
    }

    /**
     * Nothing busy means no follow-up.
     */
    public function test_nothing_busy_queues_no_follow_up(): void {
        global $DB;
        $this->resetAfterTest();
        [$category] = $this->scenario();

        builder::advance((int) $category->id, 0, time() + 60);

        $this->assertSame(0, $DB->count_records('task_adhoc', ['classname' => self::ADHOC]));
    }

    /**
     * A course that was skipped only because it is fresh is not retried.
     */
    public function test_a_fresh_course_is_not_retried(): void {
        global $DB;
        $this->resetAfterTest();
        [$category] = $this->scenario();
        builder::advance((int) $category->id, 0, time() + 60);
        builder::reset();

        builder::advance((int) $category->id, 0, time() + 60);

        $this->assertSame(0, $DB->count_records('task_adhoc', ['classname' => self::ADHOC]));
    }

    /**
     * Still busy on the last allowed attempt: the course is left for the next full run.
     */
    public function test_still_busy_at_the_last_attempt_stops_retrying(): void {
        global $DB;
        $this->resetAfterTest();
        [$category, $busy] = $this->scenario();
        $lock = $this->hold($busy);

        $this->expectOutputRegex('/still busy/');
        builder::advance((int) $category->id, 0, time() + 60, builder::MAX_ATTEMPTS, [$busy]);

        $this->assertSame(0, $DB->count_records('task_adhoc', ['classname' => self::ADHOC]));
        $lock->release();
    }

    /**
     * A retry that finds no free compute slot queues the same course again, one attempt later.
     */
    public function test_a_retry_without_a_free_slot_is_queued_again(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('computeslots', 1, 'local_datacurso_heatmap');
        [$category, $busy] = $this->scenario();
        $slot = $this->hold(0, 'computeslot_0');

        builder::advance((int) $category->id, 0, time() + 60, 1, [$busy]);

        $slot->release();
        $this->assertSame(0, $this->inst_rows($busy));
        $tasks = $DB->get_records('task_adhoc', ['classname' => self::ADHOC]);
        $this->assertCount(1, $tasks);
        $data = json_decode(reset($tasks)->customdata);
        $this->assertSame([$busy], $data->retry);
        $this->assertSame(2, $data->attempt);
    }

    /**
     * A category with one course that will be busy and one that is free, both with data.
     *
     * @return array [category, busy courseid, free courseid]
     */
    private function scenario(): array {
        global $DB;
        $gen = $this->getDataGenerator();
        $category = $gen->create_category();
        $busy = (int) $gen->create_course(['category' => $category->id])->id;
        $free = (int) $gen->create_course(['category' => $category->id])->id;
        $day = intdiv(time(), DAYSECS) * DAYSECS - 2 * DAYSECS;
        foreach ([$busy, $free] as $courseid) {
            $DB->insert_record('local_datacurso_heatmap_daily', (object) [
                'courseid' => $courseid, 'cmid' => 0, 'userid' => 2, 'day' => $day, 'views' => 1, 'timemodified' => time(),
            ]);
        }
        return [$category, $busy, $free];
    }

    /**
     * Hold a course's single-flight lock, as a concurrent calculation would.
     *
     * @param int $courseid Course id.
     * @param string $name Lock name, the course single-flight lock by default.
     * @return \core\lock\lock
     */
    private function hold(int $courseid, string $name = ''): \core\lock\lock {
        global $CFG;
        // GET_LOCK() is reentrant per connection, so a record lock is needed to simulate another process.
        $CFG->lock_factory = '\\core\\lock\\db_record_lock_factory';
        $lock = \core\lock\lock_config::get_lock_factory('local_datacurso_heatmap')->get_lock($name ?: 'instc_' . $courseid, 0);
        $this->assertNotFalse($lock);
        return $lock;
    }

    /**
     * Count one course's inst rows.
     *
     * @param int $courseid Course id.
     * @return int
     */
    private function inst_rows(int $courseid): int {
        global $DB;
        return $DB->count_records_select(
            'local_datacurso_heatmap_snap',
            'courseid = :c AND ' . $DB->sql_like('viewkey', ':p'),
            ['c' => $courseid, 'p' => 'inst:%']
        );
    }
}
