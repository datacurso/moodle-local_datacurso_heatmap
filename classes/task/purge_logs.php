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

namespace local_datcursoheatmap\task;

/**
 * Delete interaction events after their automatic retention period.
 *
 * @package local_datcursoheatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class purge_logs extends \core\task\scheduled_task {
    /** @var int Default retention without requiring administrator configuration. */
    public const RETENTION_DAYS = 90;

    /** @var int Maximum IDs selected/deleted per statement. */
    private const DELETE_BATCH_SIZE = 1000;

    /**
     * Return the localized name shown in Moodle's scheduled task list.
     *
     * @return string Task name.
     */
    public function get_name(): string {
        return get_string('task:purge_logs', 'local_datcursoheatmap');
    }

    /**
     * Remove data older than 90 days, using the site's normal cron.
     *
     * @return void
     */
    public function execute(): void {
        $this->purge_before(time() - self::RETENTION_DAYS * DAYSECS);
    }

    /**
     * Purge strictly older records in cross-database, bounded batches.
     *
     * Selection uses the timecreated index. Deletion uses primary keys and does not rely on
     * database-specific DELETE LIMIT syntax. The cutoff remains fixed throughout the run.
     *
     * @param int $cutoff Records at or after this timestamp are retained.
     * @return int Number of selected records; concurrent privacy erasures may reduce actual deletions.
     */
    public function purge_before(int $cutoff): int {
        global $DB;
        $deleted = 0;
        do {
            $records = $DB->get_records_select('local_datcursoheatmap_logs',
                'timecreated < :cutoff', ['cutoff' => $cutoff],
                'timecreated ASC, id ASC', 'id', 0, self::DELETE_BATCH_SIZE);
            if (!$records) {
                break;
            }
            $DB->delete_records_list('local_datcursoheatmap_logs', 'id', array_keys($records));
            $deleted += count($records);
        } while (count($records) === self::DELETE_BATCH_SIZE);
        return $deleted;
    }
}
