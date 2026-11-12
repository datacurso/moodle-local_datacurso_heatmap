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
 * Two-tier retention: a visit row is purged only once BOTH the aggregator's visit watermark
 * (`wm_rawts`/`wm_rawid`, by last update) and its hourly watermark (`wm_hour`) confirm the row
 * has already been merged, so a visit that has not yet reached `_daily` or `_hourly` is never
 * deleted purely because it is old by clock time. Retention counts from the visit's last update.
 * Daily/hourly aggregates are purged separately, by {@see config::aggretentiondays()}, since they
 * summarize data and are kept far longer than the visits they were built from.
 *
 * The same retention applies to follow-up messages and their recipients. Snapshots, course
 * revisions and category rollups of courses or categories that no longer exist are deleted, and so
 * is the revision row of a course nobody viewed for twice the snapshot lifetime once the course
 * has no snapshot left.
 *
 * A run has a time budget (the purgetimelimit setting, {@see config::purge_timelimit()}), checked
 * between deletion batches:
 * once it is spent, the run stops and leaves the rest of each table for the next run, so a large
 * backlog is worked off over several runs instead of holding the cron for a long time.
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

    /** @var int Default seconds one run may spend deleting before it leaves the rest for the next run. */
    public const TIME_BUDGET_SECONDS = config::DEFAULT_PURGE_TIMELIMIT;

    /** @var ?int Time budget of this run, in seconds; null reads the purgetimelimit setting. */
    private ?int $timebudget = null;

    /** @var ?float Time at which this run stops starting new batches; null outside execute(). */
    private ?float $deadline = null;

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
        $now = time();
        $this->deadline = microtime(true) + $this->get_time_budget();
        $deleted = $this->purge_before($now - config::retention_days() * DAYSECS);

        $aggcutoff = $now - config::aggretentiondays() * DAYSECS;
        $dailydeleted = $this->purge_table_before('local_datacurso_heatmap_daily', 'day', $aggcutoff);
        $deleted += $dailydeleted;
        // Report-snapshots: findings' prior window
        // reaches 360 days back, so with a shorter aggregate retention, deleting daily rows
        // changes persisted snapshot content for every course -- invalidate them all at once.
        if ($dailydeleted > 0 && config::aggretentiondays() < self::SNAPSHOT_SAFE_RETENTION_DAYS) {
            course_revision::bump_all();
        }
        $deleted += $this->purge_table_before('local_datacurso_heatmap_hourly', 'hourstart', $aggcutoff);
        $deleted += $this->purge_followups_before($aggcutoff);
        $deleted += $this->purge_orphans();
        $deleted += $this->purge_inactive_revisions($now - 2 * config::snapshot_keepdays() * DAYSECS);

        state::set('lastpurge', $now);
        state::set('lastpurgerows', $deleted);
        $this->deadline = null;
    }

    /**
     * The time budget of a run: the purgetimelimit setting, unless {@see self::set_time_budget()}
     * overrode it.
     *
     * @return int Seconds.
     */
    public function get_time_budget(): int {
        return $this->timebudget ?? config::purge_timelimit();
    }

    /**
     * Override the time budget of the next execute(), below the setting's own minimum if needed
     * (tests use a budget of 0: one batch per table).
     *
     * @param int $seconds Seconds a run may spend deleting.
     * @return void
     */
    public function set_time_budget(int $seconds): void {
        $this->timebudget = max(0, $seconds);
    }

    /**
     * Whether the run must stop before its next batch of a table, because its time budget is
     * spent. When it stops, it logs how many rows of the table are left for the next run.
     *
     * @param string $table Table name, without the Moodle prefix.
     * @param string $where Condition of the rows still to delete.
     * @param array $params Parameters of the condition.
     * @return bool True when the run must stop deleting from this table.
     */
    private function out_of_time(string $table, string $where, array $params): bool {
        global $DB;
        if ($this->deadline === null || microtime(true) < $this->deadline) {
            return false;
        }
        $left = $DB->count_records_select($table, $where, $params);
        mtrace("Time budget of {$this->get_time_budget()} s spent: $left rows of $table left for the next run.");
        return true;
    }

    /**
     * Purge visit rows last updated strictly before the cutoff, gated by the aggregator's
     * watermarks so nothing unaggregated is ever deleted.
     *
     * Selection uses the timemodified index. Deletion uses primary keys and does not rely on
     * database-specific DELETE LIMIT syntax. The cutoff remains fixed throughout the run.
     *
     * @param int $cutoff Records at or after this timestamp are retained.
     * @return int Number of selected records; concurrent privacy erasures may reduce actual deletions.
     */
    public function purge_before(int $cutoff): int {
        global $DB;

        $wmrawts = state::get('wm_rawts', 0);
        $wmrawid = state::get('wm_rawid', 0);
        $wmhour = state::get('wm_hour', 0);
        if ($wmrawts <= 0 || $wmhour <= 0) {
            // The aggregator has not confirmed anything merged yet (visit and/or hourly stage never
            // ran): nothing is safe to delete regardless of how old it looks by the clock.
            return 0;
        }
        $safecutoff = min($cutoff, $wmhour);

        // Merged means at or before the visit watermark: an earlier update time, or the same
        // second with an id the watermark already passed.
        $where = 'timemodified < :cutoff AND (timemodified < :wmts1 OR (timemodified = :wmts2 AND id <= :wmid))';
        $params = ['cutoff' => $safecutoff, 'wmts1' => $wmrawts, 'wmts2' => $wmrawts, 'wmid' => $wmrawid];
        $deleted = 0;
        do {
            $records = $DB->get_records_select(
                'local_datacurso_heatmap_logs',
                $where,
                $params,
                'timemodified ASC, id ASC',
                'id',
                0,
                self::DELETE_BATCH_SIZE
            );
            if (!$records) {
                break;
            }
            $DB->delete_records_list('local_datacurso_heatmap_logs', 'id', array_keys($records));
            $deleted += count($records);
        } while (
            count($records) === self::DELETE_BATCH_SIZE &&
            !$this->out_of_time('local_datacurso_heatmap_logs', $where, $params)
        );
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
        } while (
            count($records) === self::DELETE_BATCH_SIZE &&
            !$this->out_of_time($table, "$column < :cutoff", ['cutoff' => $cutoff])
        );
        return $deleted;
    }

    /**
     * Delete follow-up messages sent before the cutoff, with their recipient rows.
     *
     * @param int $cutoff Messages sent at or after this timestamp are retained.
     * @return int Number of deleted messages.
     */
    private function purge_followups_before(int $cutoff): int {
        global $DB;
        $deleted = 0;
        do {
            $ids = array_keys($DB->get_records_select(
                'local_datacurso_heatmap_interventions',
                'timecreated < :cutoff',
                ['cutoff' => $cutoff],
                'id ASC',
                'id',
                0,
                self::DELETE_BATCH_SIZE
            ));
            if (!$ids) {
                break;
            }
            $DB->delete_records_list('local_datacurso_heatmap_intrecip', 'interventionid', $ids);
            $DB->delete_records_list('local_datacurso_heatmap_interventions', 'id', $ids);
            $deleted += count($ids);
        } while (
            count($ids) === self::DELETE_BATCH_SIZE &&
            !$this->out_of_time('local_datacurso_heatmap_interventions', 'timecreated < :cutoff', ['cutoff' => $cutoff])
        );
        return $deleted;
    }

    /**
     * Delete snapshots and course revisions of deleted courses, and rollups of deleted categories.
     *
     * Course deletion and the institutional build already remove them; this catches what they
     * could not, such as a revision bumped by an aggregation run after the course was deleted.
     *
     * @return int Number of deleted rows.
     */
    private function purge_orphans(): int {
        global $DB;
        $deleted = 0;
        foreach (['local_datacurso_heatmap_snap', 'local_datacurso_heatmap_crev'] as $table) {
            $ids = $DB->get_fieldset_sql(
                "SELECT t.id FROM {{$table}} t LEFT JOIN {course} c ON c.id = t.courseid WHERE c.id IS NULL"
            );
            $deleted += $this->delete_ids($table, $ids);
        }
        $ids = $DB->get_fieldset_sql(
            'SELECT t.id
               FROM {local_datacurso_heatmap_catsnap} t
          LEFT JOIN {course_categories} cc ON cc.id = t.categoryid
              WHERE cc.id IS NULL'
        );
        return $deleted + $this->delete_ids('local_datacurso_heatmap_catsnap', $ids);
    }

    /**
     * Delete the revision rows of courses not viewed since the floor that have no snapshot left.
     *
     * A revision only versions the course's snapshots, so with no snapshot it holds nothing worth
     * keeping; the next report view or aggregation creates it again.
     *
     * @param int $floor Courses viewed at or after this timestamp keep their revision.
     * @return int Number of deleted rows.
     */
    private function purge_inactive_revisions(int $floor): int {
        global $DB;
        $ids = $DB->get_fieldset_sql(
            'SELECT r.id
               FROM {local_datacurso_heatmap_crev} r
          LEFT JOIN {local_datacurso_heatmap_snap} s ON s.courseid = r.courseid
              WHERE r.lastviewed < :floor AND s.id IS NULL',
            ['floor' => $floor]
        );
        return $this->delete_ids('local_datacurso_heatmap_crev', $ids);
    }

    /**
     * Delete rows by id, in bounded batches.
     *
     * @param string $table Table name, without prefix.
     * @param array $ids Row ids.
     * @return int Number of deleted rows.
     */
    private function delete_ids(string $table, array $ids): int {
        global $DB;
        foreach (array_chunk($ids, self::DELETE_BATCH_SIZE) as $chunk) {
            $DB->delete_records_list($table, 'id', $chunk);
        }
        return count($ids);
    }
}
