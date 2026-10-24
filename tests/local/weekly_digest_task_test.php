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

use local_datacurso_heatmap\task\digest_collect_adhoc;
use local_datacurso_heatmap\task\weekly_digest_task;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/digest_fixtures.php');

/**
 * Weekly digest scheduling: guards, bounded collection and continuation.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\task\weekly_digest_task
 * @covers \local_datacurso_heatmap\task\digest_collect_adhoc
 * @covers \local_datacurso_heatmap\local\digest
 */
final class weekly_digest_task_test extends \advanced_testcase {
    use digest_fixtures;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->reset_digest_statics();
    }

    protected function tearDown(): void {
        $this->reset_digest_statics();
        parent::tearDown();
    }

    /**
     * Number of queued adhoc tasks of one class.
     *
     * @param string $classname Short task class name.
     * @return int
     */
    private function queued(string $classname): int {
        return count(\core\task\manager::get_adhoc_tasks('\\local_datacurso_heatmap\\task\\' . $classname));
    }

    /**
     * The scheduled task has a localized name.
     */
    public function test_name(): void {
        $this->assertSame(get_string('task:weeklydigest', 'local_datacurso_heatmap'), (new weekly_digest_task())->get_name());
        $this->assertSame(get_string('task:digestcollect', 'local_datacurso_heatmap'), (new digest_collect_adhoc())->get_name());
        $send = new \local_datacurso_heatmap\task\digest_send_adhoc();
        $this->assertSame(get_string('task:digestsend', 'local_datacurso_heatmap'), $send->get_name());
    }

    /**
     * A normal run queues one send per teacher and records the week as collected.
     *
     * Case: MDL-INT-035.
     * Case: MDL-E2E-011.
     */
    public function test_run_queues_sends_and_marks_week(): void {
        $course = $this->create_active_course();
        $this->create_enrolled([$course]);
        $this->create_enrolled([$course]);

        (new weekly_digest_task())->execute();

        $this->assertSame(2, $this->queued('digest_send_adhoc'));
        $this->assertSame(0, $this->queued('digest_collect_adhoc'));
        $this->assertSame(digest::week_number(digest::week_key()), state::get(digest::STATE_WEEK));
    }

    /**
     * digestenabled=0 stops all work: nothing queued, week not marked.
     *
     * Case: MDL-INT-035.
     */
    public function test_setting_off_does_nothing(): void {
        $course = $this->create_active_course();
        $this->create_enrolled([$course]);
        set_config('digestenabled', 0, 'local_datacurso_heatmap');

        (new weekly_digest_task())->execute();

        $this->assertSame(0, $this->queued('digest_send_adhoc'));
        $this->assertSame(0, state::get(digest::STATE_WEEK));
    }

    /**
     * The core provider switched off (`_disable`) stops the task too.
     *
     * Case: MDL-INT-035.
     */
    public function test_core_provider_disabled_does_nothing(): void {
        $course = $this->create_active_course();
        $this->create_enrolled([$course]);
        set_config('local_datacurso_heatmap_weeklydigest_disable', 1, 'message');

        (new weekly_digest_task())->execute();

        $this->assertSame(0, $this->queued('digest_send_adhoc'));
    }

    /**
     * A week already collected is not collected again.
     *
     * Case: MDL-UNIT-038.
     */
    public function test_week_already_collected_does_nothing(): void {
        $course = $this->create_active_course();
        $this->create_enrolled([$course]);
        state::set(digest::STATE_WEEK, digest::week_number(digest::week_key()));

        (new weekly_digest_task())->execute();

        $this->assertSame(0, $this->queued('digest_send_adhoc'));
    }

    /**
     * An unfinished collection queues a continuation from the cursor, which then finishes the week.
     *
     * Case: MDL-INT-035.
     */
    public function test_deadline_queues_continuation_that_finishes(): void {
        $c1 = $this->create_active_course();
        $c2 = $this->create_active_course();
        $this->create_enrolled([$c1]);
        $this->create_enrolled([$c2]);
        $week = digest::week_key();

        digest::advance($week, 0, time() - 1);

        $this->assertSame(1, $this->queued('digest_send_adhoc'));
        $continuations = \core\task\manager::get_adhoc_tasks('\\local_datacurso_heatmap\\task\\digest_collect_adhoc');
        $this->assertCount(1, $continuations);
        $data = reset($continuations)->get_custom_data();
        $this->assertSame($week, $data->week);
        $this->assertSame((int) $c1->id, (int) $data->after);
        $this->assertSame(0, state::get(digest::STATE_WEEK));

        $task = new digest_collect_adhoc();
        $task->set_custom_data(['week' => $week, 'after' => (int) $c1->id]);
        $task->execute();

        $this->assertSame(2, $this->queued('digest_send_adhoc'));
        $this->assertSame(digest::week_number($week), state::get(digest::STATE_WEEK));
    }

    /**
     * A continuation left over from an earlier week is dropped.
     */
    public function test_stale_week_continuation_is_dropped(): void {
        $course = $this->create_active_course();
        $this->create_enrolled([$course]);
        $task = new digest_collect_adhoc();
        $task->set_custom_data(['week' => '2001-W01', 'after' => 0]);

        $task->execute();

        $this->assertSame(0, $this->queued('digest_send_adhoc'));
    }
}
