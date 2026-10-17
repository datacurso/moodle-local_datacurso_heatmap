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

/**
 * Aggregation health, for the `moodle/site:config` admin page.
 *
 * Returns plain, pre-digested data (never rendered strings), so it stays unit-testable without a
 * string manager assumption: {@see \local_datacurso_heatmap\local\health::summary()}'s `warnings`
 * entries are stable identifiers (e.g. `'stalelag'`), and the `health.php` page is the only place
 * that turns them into localized text.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class health {
    /**
     * @var int Seconds since the last confirmed merge (wm_rawts) beyond which the panel warns
     *      that data is stale. The task's own default schedule is every 15 minutes; 30 minutes
     *      gives two missed ticks of slack before surfacing a warning.
     */
    private const STALE_LAG_SECONDS = 1800;

    /**
     * @var int The aggregation task's own configured interval in seconds (db/tasks.php:
     *      'minute' => '*\/15'). Used only to decide task health; the
     *      panel never re-derives this from the cron fields themselves.
     */
    private const AGGREGATE_TASK_INTERVAL_SECONDS = 15 * MINSECS;

    /**
     * @var int Multiplier applied to {@see self::AGGREGATE_TASK_INTERVAL_SECONDS} before the
     *      aggregation task itself is considered "not running" (item d).
     */
    private const AGGREGATE_TASK_STALE_MULTIPLIER = 2;

    /**
     * Build the full health summary.
     *
     * @return array{
     *   available: bool, rawrows: int, dailyrows: int, hourlyrows: int,
     *   lastrun: int, lastrunduration: int, rawlag: ?int, loglag: ?int,
     *   backfilldone: bool, backfillinprogress: bool, backfillpercent: int,
     *   logstoreenabled: bool, loglifetimedays: int,
     *   lastpurge: int, lastpurgerows: int,
     *   retentiondays: int, aggretentiondays: int, retentionrecommendation: ?string,
     *   rawtsnonewevents: ?int, warnings: string[]
     * }
     */
    public static function summary(): array {
        global $DB;

        if (!$DB->get_manager()->table_exists('local_datacurso_heatmap_state')) {
            // Pre-upgrade site: the schema this panel reports on has not landed yet.
            return [
                'available' => false,
                'rawrows' => 0, 'dailyrows' => 0, 'hourlyrows' => 0,
                'lastrun' => 0, 'lastrunduration' => 0, 'rawlag' => null, 'loglag' => null,
                'backfilldone' => false, 'backfillinprogress' => false, 'backfillpercent' => 0,
                'logstoreenabled' => logstore::is_enabled(), 'loglifetimedays' => logstore::loglifetime_days(),
                'lastpurge' => 0, 'lastpurgerows' => 0,
                'retentiondays' => config::retention_days(), 'aggretentiondays' => config::aggretentiondays(),
                'retentionrecommendation' => null,
                'rawtsnonewevents' => null,
                'warnings' => ['schemapending'],
            ];
        }

        $now = time();
        $wmrawts = state::get('wm_rawts', 0);
        $wmlogts = state::get('wm_logts', 0);
        // Only a lag while raw events wait to be merged; with nothing pending the data is current.
        $rawpending = $DB->record_exists_select('local_datacurso_heatmap_logs', 'id > :id', ['id' => state::get('wm_rawid', 0)]);
        $rawlag = $wmrawts > 0 ? ($rawpending ? max(0, $now - $wmrawts) : 0) : null;
        $loglag = $wmlogts > 0 ? max(0, $now - $wmlogts) : null;

        $logstoreenabled = logstore::is_enabled();

        $backfilldone = (bool) state::get('backfilldone', 0);
        [$backfillinprogress, $backfillpercent] = self::backfill_progress($backfilldone);

        $retentiondays = config::retention_days();
        $aggretentiondays = config::aggretentiondays();
        $recommendedretentiondays = config::DEFAULT_RETENTION_DAYS;
        $retentionrecommendation = $retentiondays > $recommendedretentiondays ? (string) $recommendedretentiondays : null;

        // The old rule fired the SEVERE "task not running" warning purely
        // from $rawlag (time since the last confirmed MERGE) -- which also goes stale simply
        // because no new raw events arrived, even while cron faithfully runs the aggregation task
        // every 15 minutes (nothing new to merge is not the same as "the task is broken"). This
        // splits the two: `stalelag` now means the task itself is not executing on schedule
        // (checked against core's own task_scheduled record, not this plugin's data watermark);
        // a task that IS running on schedule but simply has no new data to merge instead gets the
        // milder, informational `nonewevents` notice (surfaced by health_panel.php).
        $tasknotrunning = self::aggregate_task_not_running();

        $warnings = [];
        if ($tasknotrunning) {
            $warnings[] = 'stalelag';
        }
        if (!$logstoreenabled) {
            $warnings[] = 'nologstore';
        }

        return [
            'available' => true,
            'rawrows' => self::estimate_rows('local_datacurso_heatmap_logs'),
            'dailyrows' => self::estimate_rows('local_datacurso_heatmap_daily'),
            'hourlyrows' => self::estimate_rows('local_datacurso_heatmap_hourly'),
            'lastrun' => state::get('lastrun', 0),
            'lastrunduration' => state::get('lastrunduration', 0),
            'rawlag' => $rawlag,
            'loglag' => $loglag,
            'backfilldone' => $backfilldone,
            'backfillinprogress' => $backfillinprogress,
            'backfillpercent' => $backfillpercent,
            'logstoreenabled' => $logstoreenabled,
            'loglifetimedays' => logstore::loglifetime_days(),
            'lastpurge' => state::get('lastpurge', 0),
            'lastpurgerows' => state::get('lastpurgerows', 0),
            'retentiondays' => $retentiondays,
            'aggretentiondays' => $aggretentiondays,
            'retentionrecommendation' => $retentionrecommendation,
            // Only meaningful (non-null) when the task itself is healthy but there is
            // simply nothing new to report -- health_panel.php turns this into the "Sin eventos
            // nuevos desde {fecha}" informational notice, never a warning.
            'rawtsnonewevents' => (!$tasknotrunning && $wmrawts > 0 && !$rawpending && $now - $wmrawts > self::STALE_LAG_SECONDS)
                ? $wmrawts : null,
            'warnings' => $warnings,
        ];
    }

    /**
     * Approximate row count of a table from its id range: one indexed MIN/MAX read instead of a
     * full COUNT(*), which is costly on a table with millions of rows (R21). Ids freed by deletes
     * inside the range still count, so the figure is an upper bound.
     *
     * @param string $table Table name without prefix.
     * @return int
     */
    private static function estimate_rows(string $table): int {
        global $DB;
        $range = $DB->get_record_sql('SELECT MIN(id) AS minid, MAX(id) AS maxid FROM {' . $table . '}');
        return $range && $range->maxid !== null ? (int) $range->maxid - (int) $range->minid + 1 : 0;
    }

    /**
     * Whether the aggregation task is failing to execute on its own configured schedule (item d):
     * true when it has never run while enabled, or its last run is more than
     * {@see self::AGGREGATE_TASK_STALE_MULTIPLIER} times its own configured interval in the past.
     * An admin-disabled task is deliberately never flagged here -- that is an explicit choice, not
     * a broken cron.
     *
     * @return bool True when the task appears to not be running on schedule.
     */
    private static function aggregate_task_not_running(): bool {
        $task = \core\task\manager::get_scheduled_task(\local_datacurso_heatmap\task\aggregate_task::class);
        if ($task === false || $task->get_disabled()) {
            return false;
        }
        $lastrun = $task->get_last_run_time();
        if ($lastrun <= 0) {
            return true;
        }
        return (time() - $lastrun) > (self::AGGREGATE_TASK_STALE_MULTIPLIER * self::AGGREGATE_TASK_INTERVAL_SECONDS);
    }

    /**
     * Estimate backfill completion as (watermark - min id) / (max id - min id), per design.
     *
     * @param bool $backfilldone Whether the aggregator itself already declared backfill complete.
     * @return array{0: bool, 1: int} [in-progress flag, percent complete 0-100].
     */
    private static function backfill_progress(bool $backfilldone): array {
        global $DB;
        if ($backfilldone) {
            return [false, 100];
        }
        $minid = (int) ($DB->get_field_sql('SELECT MIN(id) FROM {local_datacurso_heatmap_logs}') ?: 0);
        $maxid = (int) ($DB->get_field_sql('SELECT MAX(id) FROM {local_datacurso_heatmap_logs}') ?: 0);
        if ($maxid <= $minid) {
            // Nothing to backfill (empty or single-row table).
            return [false, 100];
        }
        $wmrawid = state::get('wm_rawid', 0);
        $percent = (int) round((($wmrawid - $minid) / ($maxid - $minid)) * 100);
        $percent = max(0, min(100, $percent));
        return [$percent < 100, $percent];
    }
}
