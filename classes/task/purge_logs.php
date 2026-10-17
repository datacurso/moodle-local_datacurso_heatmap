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
use local_datacurso_heatmap\local\course_revision;
use local_datacurso_heatmap\local\state;

/**
 * Delete interaction events and daily/hourly aggregates after their automatic retention periods.
 *
 * Two-tier retention: raw events are purged only once BOTH the aggregator's raw
 * watermark (`wm_rawid`) and its hourly watermark (`wm_hour`) confirm a row has already been
 * merged, so a row that has not yet reached `_daily` or `_hourly` is never deleted purely because
 * it is old by clock time. Daily/hourly aggregates are purged separately, by
 * {@see config::aggretentiondays()}, since they summarize data and are kept far longer than the
 * raw events they were built from.
 *
 * Every new-schema code path here checks `table_exists()` first: this task is bind-mounted into
 * the live, shared site and runs on cron TONIGHT, before the aggregation schema (`_state`, `_daily`,
 * `_hourly`) exists there. Without these guards, an ordinary cron tick would fatal.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class purge_logs extends \core\task\scheduled_task {
    /**
     * @var int Default retention window, kept only for backwards-compatible reference; the
     *      scheduled task itself reads {@see config::retention_days()}.
     */
    public const RETENTION_DAYS = 90;

    /** @var int Maximum IDs selected/deleted per statement. */
    private const DELETE_BATCH_SIZE = 1000;

    /**
     * @var int Aggregate retention (days) at or above which purging old daily rows can never
     *      change a persisted snapshot (findings' prior window reaches back 360 days).
     */
    private const SNAPSHOT_SAFE_RETENTION_DAYS = 362;

    /**
     * Return the localized name shown in Moodle's scheduled task list.
     *
     * @return string Task name.
     */
    public function get_name(): string {
        return get_string('task:purge_logs', 'local_datacurso_heatmap');
    }

    /**
     * Remove raw data past its retention window, and daily/hourly aggregates past their own,
     * longer retention window, using the site's normal cron.
     *
     * @return void
     */
    public function execute(): void {
        global $DB;

        $now = time();
        $deleted = $this->purge_before($now - config::retention_days() * DAYSECS);

        $aggcutoff = null;
        if ($DB->get_manager()->table_exists('local_datacurso_heatmap_daily')) {
            $aggcutoff = $now - config::aggretentiondays() * DAYSECS;
            $dailydeleted = $this->purge_table_before('local_datacurso_heatmap_daily', 'day', $aggcutoff);
            $deleted += $dailydeleted;
            // Report-snapshots: findings' prior window
            // reaches 360 days back, so with a shorter aggregate retention, deleting daily rows
            // changes persisted snapshot content for every course -- invalidate them all at once.
            if ($dailydeleted > 0 && config::aggretentiondays() < self::SNAPSHOT_SAFE_RETENTION_DAYS) {
                course_revision::bump_all();
            }
        }
        if ($DB->get_manager()->table_exists('local_datacurso_heatmap_hourly')) {
            $aggcutoff ??= $now - config::aggretentiondays() * DAYSECS;
            $deleted += $this->purge_table_before('local_datacurso_heatmap_hourly', 'hourstart', $aggcutoff);
        }
        if ($DB->get_manager()->table_exists('local_datacurso_heatmap_frustkind')) {
            $aggcutoff ??= $now - config::aggretentiondays() * DAYSECS;
            $deleted += $this->purge_table_before('local_datacurso_heatmap_frustkind', 'day', $aggcutoff);
        }

        if ($DB->get_manager()->table_exists('local_datacurso_heatmap_state')) {
            state::set('lastpurge', $now);
            state::set('lastpurgerows', $deleted);
        }
    }

    /**
     * Purge strictly older raw records, gated by the aggregator's watermarks so nothing
     * unaggregated is ever deleted.
     *
     * On a site where the watermark schema does not exist yet, falls back to
     * The original unconditional time-based purge, unchanged, so tonight's
     * cron keeps working exactly as it did.
     *
     * Selection uses the timecreated index. Deletion uses primary keys and does not rely on
     * database-specific DELETE LIMIT syntax. The cutoff remains fixed throughout the run.
     *
     * @param int $cutoff Records at or after this timestamp are retained.
     * @return int Number of selected records; concurrent privacy erasures may reduce actual deletions.
     */
    public function purge_before(int $cutoff): int {
        global $DB;

        if (!$DB->get_manager()->table_exists('local_datacurso_heatmap_state')) {
            return $this->purge_table_before('local_datacurso_heatmap_logs', 'timecreated', $cutoff);
        }

        $wmrawid = state::get('wm_rawid', 0);
        $wmhour = state::get('wm_hour', 0);
        if ($wmrawid <= 0 || $wmhour <= 0) {
            // The aggregator has not confirmed anything merged yet (raw and/or hourly stage never
            // ran): nothing is safe to delete regardless of how old it looks by the clock.
            return 0;
        }
        $safecutoff = min($cutoff, $wmhour);

        $deleted = 0;
        do {
            $records = $DB->get_records_select(
                'local_datacurso_heatmap_logs',
                'timecreated < :cutoff AND id <= :wmrawid',
                ['cutoff' => $safecutoff, 'wmrawid' => $wmrawid],
                'timecreated ASC, id ASC',
                'id',
                0,
                self::DELETE_BATCH_SIZE
            );
            if (!$records) {
                break;
            }
            $DB->delete_records_list('local_datacurso_heatmap_logs', 'id', array_keys($records));
            $deleted += count($records);
        } while (count($records) === self::DELETE_BATCH_SIZE);
        return $deleted;
    }

    /**
     * Purge rows of any table strictly older than a cutoff, by a given time column, in
     * cross-database, bounded batches. Used both as the raw-purge fallback (pre-schema) and for
     * the daily/hourly aggregate tables, which have no "not yet merged" concept of their own.
     *
     * @param string $table Table name, without the Moodle prefix.
     * @param string $column Time column to filter and order by.
     * @param int $cutoff Records at or after this timestamp are retained.
     * @return int Number of deleted records.
     */
    private function purge_table_before(string $table, string $column, int $cutoff): int {
        global $DB;
        $deleted = 0;
        do {
            $records = $DB->get_records_select(
                $table,
                "$column < :cutoff",
                ['cutoff' => $cutoff],
                "$column ASC, id ASC",
                'id',
                0,
                self::DELETE_BATCH_SIZE
            );
            if (!$records) {
                break;
            }
            $DB->delete_records_list($table, 'id', array_keys($records));
            $deleted += count($records);
        } while (count($records) === self::DELETE_BATCH_SIZE);
        return $deleted;
    }
}
