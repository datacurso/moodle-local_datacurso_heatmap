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
 * Merges stored visits and standard-logstore views into the daily aggregate table.
 *
 * Both the scheduled task and the "actualizar ahora" ad-hoc task call {@see self::run()}.
 *
 * A visit row is updated in place while the visit goes on, so the visit stage
 * ({@see self::stage_raw()}) walks rows by last update (`wm_rawts`, then `wm_rawid` for rows
 * updated in the same second) and folds only what each row gained since it was last merged: the
 * row keeps its merged counters (`mergedseconds`, `mergedrage`, `mergeddead`). Rerunning over a
 * merged row adds nothing, and an update after the merge moves the row past the watermark again.
 * The logstore stage is watermark-driven by id (`wm_logid`). Every merge and its watermark advance
 * happen inside the same delegated transaction, so an interrupted run never double counts.
 *
 * Both stages feed {@see self::stage_hourly()}, which folds into the 7x24 calendar without ever
 * storing per-user rows: only distinct trackable-active-user counts per (course, group, closed
 * hour). Intervention follow-up (`close_interventions()`) is a separate stage.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class aggregator {
    /** @var string Lock resource name shared by the scheduled task and the ad-hoc refresh. */
    private const LOCK_RESOURCE = 'aggregate';

    /**
     * @var int Seconds of safety margin: rows newer than (now - this) are never merged yet, so a
     *      row whose id was allocated but not yet committed at read time cannot be skipped past.
     */
    private const SAFETY_MARGIN_SECONDS = 300;

    /** @var int Maximum number of closed hours merged by {@see self::stage_hourly()} in one run. */
    private const HOURLY_MAX_PER_RUN = 168;

    /** @var int Follow-up window length, in seconds, before an open intervention closes. */
    private const INTERVENTION_FOLLOWUP_SECONDS = 7 * DAYSECS;

    /** @var int Rows read or written per statement by the batch merge. */
    private const CHUNK = 500;

    /** @var string[] Daily columns a merge adds to. */
    private const DAILY_SUMS = ['clicks', 'seconds', 'views', 'rageclicks', 'deadclicks'];

    /** @var string[] Activities whose active time comes from Moodle's own durations, not the browser. */
    public const DURATION_MODULES = ['quiz', 'lesson', 'h5pactivity'];

    /** @var int Longest active time one quiz attempt, lesson or H5P attempt contributes. */
    private const MAX_DURATION_SECONDS = DAYSECS;

    /**
     * Run one aggregation cycle: merge raw-log and logstore deltas until there is nothing left to
     * merge before the safety margin, or the deadline is reached, whichever comes first.
     *
     * A non-blocking lock acquisition means two overlapping runs (the scheduled task and an
     * "actualizar ahora" ad-hoc task both firing around the same time) never merge the
     * same range concurrently: the second caller simply no-ops instead of waiting.
     *
     * @param int $deadline Unix timestamp; the run stops starting new batches at or after this.
     * @return bool True if at least one batch was merged, false if the lock was busy or there was
     *              nothing new to merge.
     */
    public static function run(int $deadline): bool {
        global $DB;

        $factory = \core\lock\lock_config::get_lock_factory('local_datacurso_heatmap');
        $lock = $factory->get_lock(self::LOCK_RESOURCE, 0);
        if (!$lock) {
            // Another run already holds the lock: no-op exit, never block waiting for it.
            return false;
        }

        try {
            availability::reset_cache();
            consent::reset_cache();
            $start = time();
            $safe = $start - self::SAFETY_MARGIN_SECONDS;
            // Report-snapshots: keep part of the budget for the snapshot prebuild stage below
            // (reserve = min(30s, 25% of the budget)), only when it will run.
            $snapshots = snapshot::available();
            $reserve = $snapshots ? max(0, min(30, intdiv(max(0, $deadline - $start), 4))) : 0;
            $mergedeadline = $deadline - $reserve;
            $merged = false;
            do {
                $progress = self::stage_raw($safe) || self::stage_log($safe);
                $merged = $merged || $progress;
            } while ($progress && time() < $mergedeadline);

            // The loop above only exits early (before the deadline) once a pass finds nothing left
            // to merge before the safety margin: that is precisely "caught up", i.e. backfill (or
            // steady-state catch-up) reached the present as far as the safety margin allows.
            $caughtup = !$progress;

            $merged = self::stage_durations($safe) || $merged;

            $hourlyprogress = self::stage_hourly($safe, $mergedeadline);
            $merged = $merged || $hourlyprogress;
            population::reset_cache();

            self::close_interventions($safe);

            if ($merged) {
                state::increment('aggrevision', 1);
            }
            state::set_many([
                'backfilldone' => $caughtup ? 1 : 0,
                'lastrun' => time(),
                'lastrunduration' => time() - $start,
            ]);

            if ($snapshots) {
                // Prebuild snapshots for recently viewed, dirty courses in whatever budget is left.
                // A builder failure must never undo or block the aggregation that just committed.
                try {
                    snapshot_builder::run_stage($deadline);
                } catch (\Throwable $exception) {
                    debugging(
                        'local_datacurso_heatmap: snapshot prebuild stage failed: ' . $exception->getMessage(),
                        DEBUG_DEVELOPER
                    );
                }
            }

            return $merged;
        } finally {
            $lock->release();
        }
    }

    /**
     * Merge closed hours into `local_datacurso_heatmap_hourly`, one bounded pass per run.
     *
     * An hour is "closed" once its end is at or before the same safety margin used by the raw and
     * logstore stages (`hourstart + 3600 <= $safe`): this keeps the three stages consistent about
     * how far "now" is trusted. Unlike stage_raw()/stage_log(), the watermark here (`wm_hour`) is
     * time-based, not id-based: `activeusers` is a COUNT DISTINCT, which is not additive across
     * batches the way summed counters are, so each closed hour must be computed whole, in one
     * pass, exactly once.
     *
     * @param int $safe Hours ending at or before this instant are eligible.
     * @param int $deadline Unix timestamp; stop starting new hours at or after this.
     * @return bool True if at least one closed hour was merged.
     */
    private static function stage_hourly(int $safe, int $deadline): bool {
        global $DB;

        population::reset_cache();
        self::seed_hourly_backfill_once($safe);
        $hour = state::get('wm_hour', 0);
        if ($hour === 0) {
            // No prior watermark (a fresh install from install.xml): start from the current
            // closed-hour boundary rather than backfilling from the epoch — hourly is a going-forward calendar feed, not a
            // fully backfilled table like daily.
            $hour = $safe - ($safe % HOURSECS);
        }

        $processed = 0;
        $progressed = false;
        while ($processed < self::HOURLY_MAX_PER_RUN && time() < $deadline && ($hour + HOURSECS) <= $safe) {
            $transaction = $DB->start_delegated_transaction();
            try {
                self::merge_hour($hour, $hour + HOURSECS);
                $hour += HOURSECS;
                state::set('wm_hour', $hour);
                $transaction->allow_commit();
            } catch (\Throwable $exception) {
                $transaction->rollback($exception);
            }
            $processed++;
            $progressed = true;
        }
        return $progressed;
    }

    /**
     * One-time correction for a live-site seeding bug: the original upgrade step seeded `wm_hour`
     * to the CURRENT closed hour, on the theory that hourly is a "going-forward calendar feed, not
     * a fully backfilled table like daily" (see the comment just above in
     * {@see self::stage_hourly()}). That reasoning only holds for a brand-new install with no raw
     * history yet — on a site that already had weeks of raw logs sitting in
     * `local_datacurso_heatmap_logs` at upgrade time, it silently orphaned that entire history from
     * the hourly table forever (confirmed live: daily had 2610 rows, hourly had 0), which starves
     * the 7x24 calendar of everything older than the upgrade moment.
     *
     * Fixing this with a new upgrade step was not an option (the buggy step already ran on the
     * live site), so the correction lives here instead, gated by a one-time
     * `hourly_backfill_seeded` flag in {@see state}: the first time this stage ever runs after this
     * fix ships, and only then, it rewinds `wm_hour` back to the
     * floored hour of the oldest still-in-retention raw log row (never further back than the
     * current raw retention window, since anything older is due for purge regardless). From then
     * on {@see self::stage_hourly()}'s existing per-run cap ({@see self::HOURLY_MAX_PER_RUN})
     * bounds progress exactly like the raw/logstore stages — this method only ever touches the
     * watermark once, it does not itself loop over hours.
     *
     * @param int $safe Same safety-margin instant the caller uses for closed-hour eligibility.
     * @return void
     */
    private static function seed_hourly_backfill_once(int $safe): void {
        global $DB;

        if (state::get('hourly_backfill_seeded', 0)) {
            return;
        }

        $retentionfloor = $safe - (config::retention_days() * DAYSECS);
        $minraw = $DB->get_field_sql(
            'SELECT MIN(timecreated) FROM {local_datacurso_heatmap_logs} WHERE timecreated >= :floor',
            ['floor' => $retentionfloor]
        );
        // No raw rows within retention (empty/new site): nothing to backfill, start from now —
        // identical to the pre-fix behaviour for that case.
        $earliest = $minraw !== false && $minraw !== null ? max((int) $minraw, $retentionfloor) : $safe;
        $flooredhour = $earliest - ($earliest % HOURSECS);

        $current = state::get('wm_hour', 0);
        if ($current === 0 || $flooredhour < $current) {
            state::set('wm_hour', $flooredhour);
        }
        // Set unconditionally and first, even if the branch above did not fire (e.g. $current was
        // already earlier than $flooredhour): this correction is meant to run exactly once ever,
        // not once per "did it actually move the watermark" outcome.
        state::set('hourly_backfill_seeded', 1);
    }

    /**
     * Merge one closed hour: per-course active trackable users, then one row for the whole course
     * (groupid 0) plus one row per group the active users belong to.
     *
     * "Active" means either a visit that overlaps the hour (started before its end and was last
     * updated after its start) or a genuine logstore course-module view in the window. Runs
     * inside the caller's transaction (the same one that advances `wm_hour`), so the "one pass,
     * exactly once" guarantee for `activeusers` holds even across a crash.
     *
     * @param int $hourstart Inclusive start of the hour (unix ts, UTC-aligned).
     * @param int $hourend Exclusive end of the hour.
     * @return void
     */
    private static function merge_hour(int $hourstart, int $hourend): void {
        global $DB;

        $rawsql = "SELECT DISTINCT courseid, userid
                     FROM {local_datacurso_heatmap_logs}
                    WHERE timemodified >= :start1 AND timecreated < :end1";
        $activity = [];
        $rawrecordset = $DB->get_recordset_sql($rawsql, ['start1' => $hourstart, 'end1' => $hourend]);
        foreach ($rawrecordset as $row) {
            $activity[(int) $row->courseid][(int) $row->userid] = true;
        }
        $rawrecordset->close();

        if (logstore::is_enabled()) {
            // Availability: same rule as stage_log(), only the logstore half of this hour's
            // activity is filtered -- $rawsql above (this plugin's own raw interaction rows) is
            // untouched.
            [$avsql, $avparams] = availability::sql_filter('courseid', 'dchmavh');
            $viewsql = "SELECT courseid, userid
                          FROM {logstore_standard_log}
                         WHERE timecreated >= :start2 AND timecreated < :end2
                               AND contextlevel = :contextlevel AND crud = :crud
                               AND target = :target AND action = :action
                               AND anonymous = 0 AND userid > 0 AND realuserid IS NULL
                               AND courseid > 1
                               AND $avsql
                      GROUP BY courseid, userid";
            $viewparams = [
                'start2' => $hourstart,
                'end2' => $hourend,
                'contextlevel' => CONTEXT_MODULE,
                'crud' => 'r',
                'target' => 'course_module',
                'action' => 'viewed',
            ] + $avparams;
            $viewrecordset = $DB->get_recordset_sql($viewsql, $viewparams);
            foreach ($viewrecordset as $row) {
                $courseid = (int) $row->courseid;
                $userid = (int) $row->userid;
                $activity[$courseid][$userid] = true;
            }
            $viewrecordset->close();
        }

        foreach ($activity as $courseid => $users) {
            self::merge_hour_course($courseid, $hourstart, $users);
        }
    }

    /**
     * Merge one course's hour: delete any existing rows for (courseid, hourstart), then insert a
     * fresh whole-course row and one row per group with at least one trackable active member.
     *
     * @param int $courseid Course ID.
     * @param int $hourstart Hour boundary (matches the row key, not the merge window).
     * @param array $users Active userids this hour (as keys), unfiltered.
     *      Shape: array<int,true>.
     * @return void
     */
    private static function merge_hour_course(int $courseid, int $hourstart, array $users): void {
        global $DB;

        // A courseid from raw/logstore history can outlive the course itself (deletion never
        // retroactively cleans old rows, and the hourly-backfill fix above means this stage now
        // reaches years-old rows). {@see population::trackable_userids()} already tolerates this
        // for its own context_course::instance() call, but `groups_get_all_groups()` below makes
        // its OWN context_course::instance() call internally (via core_group\visibility) and is
        // not this plugin's code to defend the same way, so the guard belongs here: skip the
        // whole course/group split for a course that no longer exists rather than let that throw
        // and, via the caller's transaction rollback, permanently stall `wm_hour` on this one hour.
        if (!$DB->record_exists('course', ['id' => $courseid])) {
            return;
        }

        $DB->delete_records('local_datacurso_heatmap_hourly', ['courseid' => $courseid, 'hourstart' => $hourstart]);

        $trackable = array_flip(population::trackable_userids($courseid, 0));
        self::insert_hourly_row($courseid, 0, $hourstart, array_intersect_key($users, $trackable));

        foreach (groups_get_all_groups($courseid) as $group) {
            $grouptrackable = array_flip(population::trackable_userids($courseid, (int) $group->id));
            $groupactive = array_intersect_key($users, $grouptrackable);
            if ($groupactive) {
                self::insert_hourly_row($courseid, (int) $group->id, $hourstart, $groupactive);
            }
        }
        // Report-snapshots: same transaction as the hourly rewrite (merge_hour()'s caller), so a
        // rolled-back hour never leaves a bumped datarev behind, and only THIS course is touched.
        course_revision::bump([$courseid]);
    }

    /**
     * Distinct course ids of a batch of merge deltas: exactly the courses whose data the batch
     * changes, so another course's snapshots stay fresh.
     *
     * @param \stdClass[] $deltas Rows carrying a `courseid`.
     * @return int[]
     */
    private static function courseids_of(array $deltas): array {
        $ids = [];
        foreach ($deltas as $delta) {
            $ids[(int) $delta->courseid] = true;
        }
        return array_keys($ids);
    }

    /**
     * Insert one hourly row from an already course/group-filtered active-user map, or write
     * nothing at all when there is no trackable activity (an absent row means "no data", never a
     * false zero).
     *
     * @param int $courseid Course ID.
     * @param int $groupid Group ID, 0 for the whole course.
     * @param int $hourstart Hour boundary.
     * @param array $active Trackable active userids (as keys) for this course/group/hour.
     *      Shape: array<int,true>.
     * @return void
     */
    private static function insert_hourly_row(int $courseid, int $groupid, int $hourstart, array $active): void {
        global $DB;
        if (!$active) {
            return;
        }
        $DB->insert_record('local_datacurso_heatmap_hourly', (object) [
            'courseid' => $courseid,
            'groupid' => $groupid,
            'hourstart' => $hourstart,
            'activeusers' => count($active),
        ]);
    }

    /**
     * Intervention follow-up: mark returns for still-open recipients, then close (write
     * `returnedcount`, purge `intrecip`) every intervention whose 7-day window has fully elapsed
     * against the data actually ingested so far -- never against the wall clock alone, so a window
     * is never closed before its own follow-up activity has actually been processed (see
     * {@see self::mark_returns()} and {@see self::close_expired_interventions()}).
     *
     * @param int $safe Same safety-margin instant every other stage in this run uses.
     * @return void
     */
    private static function close_interventions(int $safe): void {
        self::mark_returns($safe);
        self::close_expired_interventions($safe);
    }

    /**
     * Mark `returnedat` for every still-open recipient who has an interaction (this plugin's own
     * raw log, or, when enabled, a genuine `course_module_viewed` logstore row) on the
     * intervention's own activity (anywhere in the course when the intervention is not tied to
     * one activity), after the intervention's own `timecreated` and within its 7-day follow-up
     * window, up to the same safety margin the rest of this run uses.
     *
     * Deliberately not folded into {@see self::stage_raw()}/{@see self::stage_log()}'s own
     * id-watermark batches: the set of "still open" recipients only ever spans a rolling 7-day
     * window (never the full raw-log history those stages walk), so a direct, small, per-recipient
     * existence check here is both simpler and cheaper than threading a second concern through the
     * id-batched merge pipeline.
     *
     * @param int $safe Activity after an intervention's `timecreated` and at/before this instant
     *      counts as a return.
     * @return void
     */
    private static function mark_returns(int $safe): void {
        global $DB;

        $sql = "SELECT ir.id, ir.userid, iv.courseid, iv.cmid, iv.timecreated
                  FROM {local_datacurso_heatmap_intrecip} ir
                  JOIN {local_datacurso_heatmap_interventions} iv ON iv.id = ir.interventionid
                 WHERE ir.returnedat IS NULL";
        $open = $DB->get_records_sql($sql);
        if (!$open) {
            return;
        }

        $logstoreenabled = logstore::is_enabled();
        foreach ($open as $row) {
            // An intervention about one activity counts a return only on that activity; one not
            // tied to a single activity (cmid 0) keeps counting any activity in the course.
            $cmid = (int) $row->cmid;
            // Only returns within the 7 days after the message count, however late this run is.
            $until = min($safe, (int) $row->timecreated + self::INTERVENTION_FOLLOWUP_SECONDS);
            $rawwhere = 'courseid = :courseid AND userid = :userid AND timemodified > :sent AND timemodified <= :safe';
            $rawparams = ['courseid' => $row->courseid, 'userid' => $row->userid, 'sent' => $row->timecreated, 'safe' => $until];
            if ($cmid > 0) {
                $rawwhere .= ' AND cmid = :cmid';
                $rawparams['cmid'] = $cmid;
            }
            $hasraw = $DB->record_exists_select('local_datacurso_heatmap_logs', $rawwhere, $rawparams);
            $hasview = false;
            if (!$hasraw && $logstoreenabled) {
                $viewwhere = 'courseid = :courseid AND userid = :userid AND timecreated > :sent AND timecreated <= :safe
                     AND contextlevel = :contextlevel AND crud = :crud AND target = :target AND action = :action
                     AND anonymous = 0 AND realuserid IS NULL';
                $viewparams = [
                    'courseid' => $row->courseid, 'userid' => $row->userid,
                    'sent' => $row->timecreated, 'safe' => $until,
                    'contextlevel' => CONTEXT_MODULE, 'crud' => 'r',
                    'target' => 'course_module', 'action' => 'viewed',
                ];
                if ($cmid > 0) {
                    $viewwhere .= ' AND contextinstanceid = :cmid';
                    $viewparams['cmid'] = $cmid;
                }
                $hasview = $DB->record_exists_select('logstore_standard_log', $viewwhere, $viewparams);
            }
            if ($hasraw || $hasview) {
                $DB->set_field('local_datacurso_heatmap_intrecip', 'returnedat', $until, ['id' => $row->id]);
            }
        }
    }

    /**
     * Close every intervention whose 7-day follow-up window has fully elapsed AGAINST INGESTED
     * DATA, not the wall clock: both raw and (when enabled) logstore watermarks must have already
     * reached `timecreated + 7 days`, so a return that happened inside the window but has not been
     * merged yet is never missed. Writes the final `returnedcount` and purges every `intrecip` row
     * for that intervention, one intervention per delegated transaction -- symmetrical with every
     * other per-key merge in this class, and small in volume (interventions are, by nature, an
     * infrequent teacher action).
     *
     * @param int $safe Same safety-margin instant every other stage in this run uses (used only as
     *      the fallback closedat/ingested-watermark ceiling when logstore is disabled).
     * @return void
     */
    private static function close_expired_interventions(int $safe): void {
        global $DB;

        $ingesteduntil = min($safe, state::get('wm_rawts', 0) ?: $safe);
        if (logstore::is_enabled()) {
            $logts = state::get('wm_logts', 0);
            // A watermark of 0 means the logstore stage has not merged anything yet (e.g. freshly
            // enabled): treat that as "no logstore coverage yet", never as "caught up to epoch",
            // which would otherwise let every intervention close immediately.
            $ingesteduntil = $logts > 0 ? min($ingesteduntil, $logts) : 0;
        }
        if ($ingesteduntil <= 0) {
            return;
        }

        $cutoff = $ingesteduntil - self::INTERVENTION_FOLLOWUP_SECONDS;
        if ($cutoff <= 0) {
            return;
        }

        $candidates = $DB->get_records_select(
            'local_datacurso_heatmap_interventions',
            'closedat IS NULL AND timecreated <= :cutoff',
            ['cutoff' => $cutoff]
        );
        foreach ($candidates as $intervention) {
            $transaction = $DB->start_delegated_transaction();
            try {
                $returned = $DB->count_records_select(
                    'local_datacurso_heatmap_intrecip',
                    'interventionid = :id AND returnedat IS NOT NULL',
                    ['id' => $intervention->id]
                );
                $DB->update_record('local_datacurso_heatmap_interventions', (object) [
                    'id' => $intervention->id,
                    'returnedcount' => $returned,
                    'closedat' => time(),
                ]);
                $DB->delete_records('local_datacurso_heatmap_intrecip', ['interventionid' => $intervention->id]);
                $transaction->allow_commit();
            } catch (\Throwable $exception) {
                $transaction->rollback($exception);
            }
        }
    }

    /**
     * Merge one bounded batch of visit rows updated since the last run into the daily aggregates.
     *
     * Rows are taken in (timemodified, id) order after the watermark, up to the safety margin.
     * Each row contributes what it gained since its last merge, on the UTC day of its last update,
     * and its merged counters are then set to the values just read. A row the ingestor updates
     * meanwhile gets a newer timemodified, so its remaining gain is picked up by a later run.
     *
     * Consent: the merged delta skips excluded users, but their rows are still marked merged and
     * the watermark still passes them, so they are skipped for good.
     *
     * @param int $safe Rows last updated after this are left for a future run.
     * @return bool True if a batch was found and merged.
     */
    private static function stage_raw(int $safe): bool {
        global $DB;

        ['wm_rawts' => $wmts, 'wm_rawid' => $wmid] = state::get_many(['wm_rawts', 'wm_rawid']);
        [$csql, $cparams] = consent::sql_filter('userid', 'courseid', 'dchmcsr');
        $rows = $DB->get_records_sql(
            "SELECT id, courseid, COALESCE(cmid, 0) AS cmid, chapterid, userid, seconds, maxscroll, rageclicks, deadclicks,
                    mergedseconds, mergedrage, mergeddead, timemodified,
                    CASE WHEN $csql THEN 1 ELSE 0 END AS allowed
               FROM {local_datacurso_heatmap_logs}
              WHERE (timemodified > :wmts1 OR (timemodified = :wmts2 AND id > :wmid))
                    AND timemodified <= :safe
           ORDER BY timemodified ASC, id ASC",
            ['wmts1' => $wmts, 'wmts2' => $wmts, 'wmid' => $wmid, 'safe' => $safe] + $cparams,
            0,
            config::aggregate_batch()
        );
        if (!$rows) {
            // Either nothing new, or every candidate row is still inside the safety margin: leave
            // the watermark untouched, it will be picked up once those rows age past it.
            return false;
        }
        $last = end($rows);
        // Quizzes, lessons and H5P take their time from Moodle's durations (stage_durations()).
        $durationcmids = self::duration_cmids(array_map(fn(\stdClass $row): int => (int) $row->cmid, $rows));

        $deltas = [];
        $merged = [];
        foreach ($rows as $row) {
            if (
                (float) $row->seconds != (float) $row->mergedseconds || (int) $row->rageclicks !== (int) $row->mergedrage ||
                    (int) $row->deadclicks !== (int) $row->mergeddead
            ) {
                $merged[(int) $row->id] = [
                    'mergedseconds' => (float) $row->seconds,
                    'mergedrage' => (int) $row->rageclicks,
                    'mergeddead' => (int) $row->deadclicks,
                ];
            }
            if (!(int) $row->allowed) {
                continue;
            }
            $day = (int) $row->timemodified - ((int) $row->timemodified % DAYSECS);
            // A book chapter visit goes to that chapter's own row (see merge_daily()).
            self::add_delta($deltas, (int) $row->courseid, (int) $row->cmid, (int) $row->userid, $day, [
                'seconds' => isset($durationcmids[(int) $row->cmid])
                    ? 0.0 : max(0.0, (float) $row->seconds - (float) $row->mergedseconds),
                'maxscroll' => (int) $row->maxscroll,
                'rageclicks' => max(0, (int) $row->rageclicks - (int) $row->mergedrage),
                'deadclicks' => max(0, (int) $row->deadclicks - (int) $row->mergeddead),
            ], (int) $row->chapterid);
        }

        $transaction = $DB->start_delegated_transaction();
        try {
            self::merge_daily($deltas);
            foreach (array_chunk($merged, self::CHUNK, true) as $chunk) {
                self::update_by_id('local_datacurso_heatmap_logs', $chunk);
            }
            course_revision::bump(self::courseids_of($deltas));
            state::set_many(['wm_rawts' => (int) $last->timemodified, 'wm_rawid' => (int) $last->id]);
            $transaction->allow_commit();
        } catch (\Throwable $exception) {
            $transaction->rollback($exception);
        }
        return true;
    }

    /**
     * The given course modules that are quizzes, lessons or H5P activities.
     *
     * @param int[] $cmids Course module ids (0 for the course page is ignored).
     * @return array<int,true> Course module id => true.
     */
    private static function duration_cmids(array $cmids): array {
        global $DB;
        $cmids = array_values(array_unique(array_filter($cmids)));
        if (!$cmids) {
            return [];
        }
        [$modsql, $modparams] = $DB->get_in_or_equal(self::DURATION_MODULES, SQL_PARAMS_NAMED, 'durmod');
        $found = [];
        foreach (array_chunk($cmids, self::CHUNK) as $chunk) {
            [$cmsql, $cmparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'durcm');
            $ids = $DB->get_fieldset_sql(
                "SELECT cm.id FROM {course_modules} cm JOIN {modules} m ON m.id = cm.module
                  WHERE cm.id $cmsql AND m.name $modsql",
                $cmparams + $modparams
            );
            foreach ($ids as $id) {
                $found[(int) $id] = true;
            }
        }
        return $found;
    }

    /**
     * Add Moodle's own durations to the daily active time: finished quiz attempts, completed
     * lesson timers and H5P attempts that ended since the last run, on the UTC day they ended. The
     * browser estimate of those activities is left out by {@see self::stage_raw()}.
     *
     * Going forward only: the first run starts at the browser-log watermark, so time already
     * merged from the browser is never counted twice. Consent and availability apply as in the
     * other stages.
     *
     * @param int $safe Durations ending after this are left for a future run.
     * @return bool True when at least one duration was merged.
     */
    private static function stage_durations(int $safe): bool {
        global $DB;

        $since = state::get('wm_durts');
        if ($since <= 0) {
            $since = state::get('wm_rawts') ?: $safe;
        }
        if ($since >= $safe) {
            state::set('wm_durts', $since);
            return false;
        }
        $moduleids = $DB->get_records_list('modules', 'name', self::DURATION_MODULES, '', 'name, id');
        [$avsql, $avparams] = availability::sql_filter('cm.course', 'dchmavd');
        [$csql, $cparams] = consent::sql_filter('a.userid', 'cm.course', 'dchmcsd');
        $filters = "AND cm.course > 1 AND $avsql AND $csql";
        $sources = [
            'quiz' => "SELECT a.id, cm.course AS courseid, cm.id AS cmid, a.userid, a.timefinish AS ended,
                              a.timefinish - a.timestart AS seconds
                         FROM {quiz_attempts} a
                         JOIN {course_modules} cm ON cm.instance = a.quiz AND cm.module = :module
                        WHERE a.state = :finished AND a.preview = 0 AND a.timefinish > :since AND a.timefinish <= :safe
                              $filters",
            'lesson' => "SELECT a.id, cm.course AS courseid, cm.id AS cmid, a.userid, a.lessontime AS ended,
                                a.lessontime - a.starttime AS seconds
                           FROM {lesson_timer} a
                           JOIN {course_modules} cm ON cm.instance = a.lessonid AND cm.module = :module
                          WHERE a.completed = 1 AND a.lessontime > :since AND a.lessontime <= :safe $filters",
            'h5pactivity' => "SELECT a.id, cm.course AS courseid, cm.id AS cmid, a.userid, a.timemodified AS ended,
                                     a.duration AS seconds
                                FROM {h5pactivity_attempts} a
                                JOIN {course_modules} cm ON cm.instance = a.h5pactivityid AND cm.module = :module
                               WHERE a.duration > 0 AND a.timemodified > :since AND a.timemodified <= :safe $filters",
        ];

        $deltas = [];
        foreach ($sources as $modname => $sql) {
            if (!isset($moduleids[$modname])) {
                continue;
            }
            $params = ['module' => (int) $moduleids[$modname]->id, 'since' => $since, 'safe' => $safe,
                'finished' => 'finished'] + $avparams + $cparams;
            $recordset = $DB->get_recordset_sql($sql, $params);
            foreach ($recordset as $row) {
                $ended = (int) $row->ended;
                self::add_delta($deltas, (int) $row->courseid, (int) $row->cmid, (int) $row->userid, $ended - ($ended % DAYSECS), [
                    'seconds' => (float) min(self::MAX_DURATION_SECONDS, max(0, (int) $row->seconds)),
                ]);
            }
            $recordset->close();
        }

        $transaction = $DB->start_delegated_transaction();
        try {
            self::merge_daily($deltas);
            course_revision::bump(self::courseids_of($deltas));
            state::set('wm_durts', $safe);
            $transaction->allow_commit();
        } catch (\Throwable $exception) {
            $transaction->rollback($exception);
        }
        return (bool) $deltas;
    }

    /**
     * Merge one bounded batch of not-yet-processed `course_module_viewed` logstore events into
     * daily aggregates as "views" (the "alcance" metric).
     *
     * The watermark advances on the same "furthest safe id in the window" basis as
     * {@see self::stage_raw()}, independent of whether individual rows match the content filters
     * below (anonymous, logged-in-as, wrong target/action, site course). Deliberately NOT folding
     * those filters into the watermark query itself: a batch window dominated by unrelated log
     * events (quiz attempts, logins, anything that isn't a course_module view) would otherwise
     * never contain a single matching row, `MAX(id)` would come back NULL, and the watermark would
     * stall indefinitely even though there is nothing wrong — it would just never "progress" by
     * this stage's own definition of progress. Splitting concerns (watermark = safe id range;
     * filters = which rows count as a view) keeps this stage's progress guarantee identical to
     * stage_raw's regardless of the surrounding logstore's event mix.
     *
     * @param int $safe Rows with timecreated after this are left for a future run.
     * @return bool True if a batch was found and merged (even if it contributed zero views).
     */
    private static function stage_log(int $safe): bool {
        global $DB;

        if (!logstore::is_enabled()) {
            return false;
        }

        ['wm_logid' => $watermark, 'wm_logts' => $watermarkts] = state::get_many(['wm_logid', 'wm_logts']);
        // See stage_raw()'s matching comment: bound the batch by ROW COUNT, not by an absolute
        // "watermark + batch" id ceiling, since logstore ids are equally opaque auto-increment
        // values that need not start near 0 (hit directly by this plugin's own PHPUnit run, whose
        // test framework deliberately jumps every table's auto_increment far ahead between tests).
        $rows = $DB->get_records_sql(
            'SELECT id, timecreated FROM {logstore_standard_log}
              WHERE id > :watermark AND timecreated <= :safe
           ORDER BY id ASC',
            ['watermark' => $watermark, 'safe' => $safe],
            0,
            config::aggregate_batch()
        );
        if (!$rows) {
            return false;
        }
        $upper = (int) max(array_keys($rows));
        $uppertimecreated = (int) $rows[$upper]->timecreated;

        // Availability: the watermark's own boundary query above is NEVER filtered -- only the
        // delta rows actually merged below are. Excluded events are therefore
        // permanently skipped past the watermark, not merely deferred.
        [$avsql, $avparams] = availability::sql_filter('l.courseid', 'dchmavl');
        [$csql, $cparams] = consent::sql_filter('l.userid', 'l.courseid', 'dchmcsl');

        $dayexpr = '(l.timecreated - ' . $DB->sql_modulo('l.timecreated', DAYSECS) . ')';
        $sql = "SELECT l.courseid, l.contextinstanceid AS cmid, l.userid, $dayexpr AS day,
                       COUNT(*) AS views, MAX(l.timecreated) AS maxtimecreated
                  FROM {logstore_standard_log} l
                 WHERE l.id > :watermark AND l.id <= :upper
                       AND l.contextlevel = :contextlevel
                       AND l.crud = :crud
                       AND l.target = :target
                       AND l.action = :action
                       AND l.anonymous = 0
                       AND l.userid > 0
                       AND l.realuserid IS NULL
                       AND l.courseid > 1
                       AND $avsql
                       AND $csql
              GROUP BY l.courseid, l.contextinstanceid, l.userid, $dayexpr";
        $params = [
            'watermark' => $watermark,
            'upper' => $upper,
            'contextlevel' => CONTEXT_MODULE,
            'crud' => 'r',
            'target' => 'course_module',
            'action' => 'viewed',
        ] + $avparams + $cparams;

        $deltas = [];
        $recordset = $DB->get_recordset_sql($sql, $params);
        foreach ($recordset as $row) {
            self::add_delta($deltas, (int) $row->courseid, (int) $row->cmid, (int) $row->userid, (int) $row->day, [
                'views' => (int) $row->views,
            ]);
        }
        $recordset->close();

        // The watermark always advances to $upper's own timecreated, whether or not the batch
        // contained any matching (view) rows — see the class-level note above on why the
        // watermark's progress must not depend on content filters matching anything.
        $transaction = $DB->start_delegated_transaction();
        try {
            self::merge_daily($deltas);
            course_revision::bump(self::courseids_of($deltas));
            state::set_many(['wm_logid' => $upper, 'wm_logts' => max($watermarkts, $uppertimecreated)]);
            $transaction->allow_commit();
        } catch (\Throwable $exception) {
            $transaction->rollback($exception);
        }
        return true;
    }

    /**
     * Add one contribution to the per-(course, cm, chapter, user, day) delta it belongs to.
     *
     * @param array $deltas Deltas keyed by course, cm, chapter, user and day; updated in place.
     *      Shape: array<string,\stdClass>.
     * @param int $courseid Course id.
     * @param int $cmid Course module id, 0 for the course page.
     * @param int $userid User id.
     * @param int $day Midnight UTC of the day.
     * @param array $values Sum columns to add, and maxscroll to keep the maximum of.
     *      Shape: array<string,int|float>.
     * @param int $chapterid Book chapter the contribution was measured on, 0 for none.
     * @return void
     */
    private static function add_delta(
        array &$deltas,
        int $courseid,
        int $cmid,
        int $userid,
        int $day,
        array $values,
        int $chapterid = 0
    ): void {
        $key = $courseid . '|' . $cmid . '|' . $chapterid . '|' . $userid . '|' . $day;
        if (!isset($deltas[$key])) {
            $deltas[$key] = (object) ['courseid' => $courseid, 'cmid' => $cmid, 'chapterid' => $chapterid,
                'userid' => $userid, 'day' => $day, 'clicks' => 0, 'seconds' => 0.0, 'maxscroll' => 0, 'views' => 0,
                'rageclicks' => 0, 'deadclicks' => 0];
        }
        $delta = $deltas[$key];
        foreach (self::DAILY_SUMS as $column) {
            $delta->$column += $values[$column] ?? 0;
        }
        $delta->maxscroll = max($delta->maxscroll, (int) ($values['maxscroll'] ?? 0));
    }

    /**
     * Apply per-(course, cm, chapter, user, day) deltas to the daily aggregates by batch: sum
     * columns add up, scroll depth keeps the maximum, and a key seen for the first time gets a new row.
     *
     * A book chapter's time and scroll live only in that chapter's row, never also in the book's
     * chapterid 0 row, so adding up an activity's rows (as every report does) still gives its
     * totals, and its deepest scroll is still the maximum over them.
     *
     * The existing rows are read with one query per chunk of users, the new keys are inserted in
     * bulk and the existing rows are updated with one statement per chunk. Runs inside the
     * caller's transaction; only the aggregation writes this table, under its own lock, so the new
     * values can be computed from the rows just read.
     *
     * @param array $deltas Deltas built by {@see self::add_delta()}.
     *      Shape: array<string,\stdClass>.
     * @return void
     */
    private static function merge_daily(array $deltas): void {
        global $DB;
        if (!$deltas) {
            return;
        }
        $courseids = [];
        $userids = [];
        $minday = PHP_INT_MAX;
        $maxday = 0;
        foreach ($deltas as $delta) {
            $courseids[$delta->courseid] = $delta->courseid;
            $userids[$delta->userid] = $delta->userid;
            $minday = min($minday, $delta->day);
            $maxday = max($maxday, $delta->day);
        }

        $existing = [];
        [$coursesql, $courseparams] = $DB->get_in_or_equal(array_values($courseids), SQL_PARAMS_NAMED, 'mcourse');
        foreach (array_chunk(array_values($userids), self::CHUNK) as $chunk) {
            [$usersql, $userparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'muser');
            $recordset = $DB->get_recordset_select(
                'local_datacurso_heatmap_daily',
                "courseid $coursesql AND userid $usersql AND day >= :minday AND day <= :maxday",
                $courseparams + $userparams + ['minday' => $minday, 'maxday' => $maxday],
                '',
                'id, courseid, cmid, chapterid, userid, day, ' . implode(', ', self::DAILY_SUMS) . ', maxscroll'
            );
            foreach ($recordset as $row) {
                $key = $row->courseid . '|' . $row->cmid . '|' . $row->chapterid . '|' . $row->userid . '|' . $row->day;
                if (isset($deltas[$key])) {
                    $existing[$key] = $row;
                }
            }
            $recordset->close();
        }

        $inserts = [];
        $updates = [];
        foreach ($deltas as $key => $delta) {
            $row = $existing[$key] ?? null;
            $values = ['maxscroll' => max($row ? (int) $row->maxscroll : 0, $delta->maxscroll)];
            foreach (self::DAILY_SUMS as $column) {
                $values[$column] = ($row ? (int) $row->$column : 0) + (int) round((float) $delta->$column);
            }
            if ($row) {
                $updates[(int) $row->id] = $values;
            } else {
                $inserts[] = (object) (['courseid' => $delta->courseid, 'cmid' => $delta->cmid,
                    'chapterid' => $delta->chapterid, 'userid' => $delta->userid, 'day' => $delta->day] + $values);
            }
        }
        foreach (array_chunk($inserts, self::CHUNK) as $chunk) {
            $DB->insert_records('local_datacurso_heatmap_daily', $chunk);
        }
        foreach (array_chunk($updates, self::CHUNK, true) as $chunk) {
            self::update_by_id('local_datacurso_heatmap_daily', $chunk);
        }
    }

    /**
     * Update several rows of one table with a single statement: each column is set from a CASE
     * on the row id. Every value is numeric and written as a literal, never user input.
     *
     * @param string $table Table name, without prefix.
     * @param array $rows Row id => column => new value; every row
     *      carries the same columns.
     *      Shape: array<int,array<string,int|float>>.
     * @return void
     */
    private static function update_by_id(string $table, array $rows): void {
        global $DB;
        if (!$rows) {
            return;
        }
        $sets = [];
        foreach (array_keys(reset($rows)) as $column) {
            $cases = '';
            foreach ($rows as $id => $values) {
                $value = $values[$column];
                $literal = is_int($value) ? (string) $value : sprintf('%.2F', $value);
                $cases .= ' WHEN ' . (int) $id . ' THEN ' . $literal;
            }
            $sets[] = "$column = CASE id$cases END";
        }
        [$insql, $params] = $DB->get_in_or_equal(array_keys($rows), SQL_PARAMS_NAMED, 'updid');
        $DB->execute('UPDATE {' . $table . '} SET ' . implode(', ', $sets) . " WHERE id $insql", $params);
    }
}
