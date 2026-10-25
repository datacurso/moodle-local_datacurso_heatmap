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

use local_datacurso_heatmap\local\config;
use local_datacurso_heatmap\local\consent;
use local_datacurso_heatmap\local\population;
use local_datacurso_heatmap\local\userdata;

/**
 * One-time purge of data collected before the consent gate was turned on, queued only by
 * the admin's explicit "delete" choice on the Privacidad tab.
 *
 * Set-based per COURSE, never per user: one DELETE per table and course removes every row whose
 * user the consent filter rejects. Courses are walked in ascending id order within a time budget;
 * when it runs out, the task queues a copy that resumes after the last finished course (custom data
 * `{after}`). After the last course it records `consentlegacydone`, which makes every later run a
 * no-op.
 *
 * Every run re-checks that the gate is on, the choice is still "delete" and the policy resolves
 * ({@see consent::policy_state()} is ok): an unusable policy in required mode would otherwise
 * reject everyone and erase everything. While the gate or the policy is not usable the confirmed
 * deletion stays pending: the run queues a copy that tries again an hour later, and saving
 * "Delete" again on the Privacy tab brings it forward.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class consent_legacy_purge_adhoc extends \core\task\adhoc_task {
    /** @var int Default time budget per run, in seconds. */
    private const TIMELIMIT = 60;

    /** @var int Delay before a deferred deletion tries again, in seconds. */
    private const RETRYDELAY = HOURSECS;

    /** @var int Time budget of this run, in seconds. */
    private int $timelimit = self::TIMELIMIT;

    /**
     * Task name shown in the admin task log.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task:consentlegacypurge', 'local_datacurso_heatmap');
    }

    /**
     * Override the time budget (tests); at least one course is always processed per run.
     *
     * @param int $seconds Budget in seconds.
     * @return void
     */
    public function set_timelimit(int $seconds): void {
        $this->timelimit = max(0, $seconds);
    }

    /**
     * Purge course by course until done or out of time.
     *
     * @return void
     */
    public function execute(): void {
        consent::reset_cache();
        population::reset_cache();
        if (config::consent_legacy() !== 'delete' || config::consent_legacy_done() > 0) {
            return;
        }
        $data = (object) $this->get_custom_data();
        $after = (int) ($data->after ?? 0);
        if (!consent::is_active() || consent::policy_state() !== 'ok') {
            $this->defer($after);
            return;
        }
        $deadline = time() + $this->timelimit;

        $courseids = userdata::courses_with_data($after);
        foreach ($courseids as $index => $courseid) {
            userdata::delete_not_consented_in_course($courseid);
            $remaining = $index < count($courseids) - 1;
            if ($remaining && time() >= $deadline) {
                $next = new consent_legacy_purge_adhoc();
                $next->set_custom_data(['after' => $courseid]);
                \core\task\manager::queue_adhoc_task($next, true);
                return;
            }
        }
        set_config('consentlegacydone', time(), 'local_datacurso_heatmap');
    }

    /**
     * Keep a confirmed deletion pending while the gate or the policy is not usable: queue a copy
     * that tries again later (saving "Delete" again brings it forward).
     *
     * @param int $after Last fully purged course id, 0 to start from the first course.
     * @return void
     */
    private function defer(int $after): void {
        $next = new consent_legacy_purge_adhoc();
        if ($after > 0) {
            $next->set_custom_data(['after' => $after]);
        }
        $next->set_next_run_time(time() + self::RETRYDELAY);
        // Plain queue: a reschedule would match this very run's record, which is deleted on completion.
        \core\task\manager::queue_adhoc_task($next);
    }
}
