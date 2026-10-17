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

/**
 * Delete a deleted course's visits and aggregates in bounded batches, in the background.
 *
 * Queued (deduplicated) by {@see \local_datacurso_heatmap\observer::course_deleted()}, so deleting
 * a course with a lot of activity neither waits for these deletions nor runs them as one long
 * statement inside the course deletion: each batch is its own short statement. When the time
 * budget runs out the task queues itself again and continues on the next cron run.
 *
 * Custom data: `{courseid}`. Ad hoc tasks need no entry in db/tasks.php.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class course_data_purge_adhoc extends \core\task\adhoc_task {
    /** @var int Rows deleted per statement. */
    public const BATCH_SIZE = 5000;

    /** @var int Seconds one run may spend before it queues itself again. */
    public const TIME_LIMIT = 60;

    /**
     * @var string[] Tables purged here, visits first: once they are gone the aggregation can no
     *      longer write new daily rows for the course.
     */
    private const TABLES = [
        'local_datacurso_heatmap_logs',
        'local_datacurso_heatmap_daily',
        'local_datacurso_heatmap_hourly',
    ];

    /**
     * Queue the purge of one course, unless it is already queued.
     *
     * @param int $courseid Deleted course id.
     * @return void
     */
    public static function queue(int $courseid): void {
        $task = new self();
        $task->set_custom_data(['courseid' => $courseid]);
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * Purge one batch after another until the course has no rows left or the time is up.
     *
     * @return void
     */
    public function execute(): void {
        $data = $this->get_custom_data();
        $courseid = (int) ($data->courseid ?? 0);
        if ($courseid <= 0) {
            return;
        }
        // Test seam: a relative deadline in seconds, negative meaning already past.
        $deadline = time() + (isset($data->deadline) ? (int) $data->deadline : self::TIME_LIMIT);
        if (!self::purge($courseid, $deadline)) {
            // Not deduplicated: this very task is still queued while it runs.
            $next = new self();
            $next->set_custom_data(['courseid' => $courseid]);
            \core\task\manager::queue_adhoc_task($next);
        }
    }

    /**
     * Delete the course's rows in batches of ids, one table after another.
     *
     * At least one batch is always deleted, even with a deadline already past.
     *
     * @param int $courseid Deleted course id.
     * @param int $deadline Unix timestamp after which no new batch starts.
     * @param int $batchsize Rows per statement.
     * @return bool True once no row of the course is left in these tables.
     */
    public static function purge(int $courseid, int $deadline, int $batchsize = self::BATCH_SIZE): bool {
        global $DB;
        $deleted = false;
        foreach (self::TABLES as $table) {
            do {
                $ids = array_keys($DB->get_records($table, ['courseid' => $courseid], 'id', 'id', 0, $batchsize));
                if (!$ids) {
                    break;
                }
                if ($deleted && time() >= $deadline) {
                    return false;
                }
                $DB->delete_records_list($table, 'id', $ids);
                $deleted = true;
            } while (count($ids) === $batchsize);
        }
        return true;
    }
}
