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
 * Merges raw interaction events and standard-logstore views into the daily aggregate table.
 *
 * Both the scheduled task and the "actualizar ahora" ad-hoc task call {@see self::run()}. The
 * merge is watermark-driven (`wm_rawid`, `wm_logid` in {@see state}) and idempotent: re-running
 * over an already-merged range is a guaranteed no-op because the watermark, once advanced, is
 * never re-processed. Every merge and its watermark advance happen inside the same delegated
 * transaction, which is what makes that guarantee hold even if a run is interrupted.
 *
 * The raw-log and logstore stages feed {@see self::stage_hourly()}, which folds into the 7x24
 * calendar without ever storing per-user rows: only distinct trackable-active-user counts and
 * summed seconds, per (course, group, closed hour). Rageclicks/deadclicks fold into the same
 * raw-log merge and add a course-wide, per-element-kind breakdown into
 * `local_datacurso_heatmap_frustkind` ({@see self::merge_frustkind()}), gated by
 * {@see config::frustration_schema_ready()} so it stays a clean no-op until a site is upgraded to
 * the schema that adds it. Intervention follow-up (`close_interventions()`) is a separate stage.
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

        // Pre-upgrade site: the state/daily/hourly schema does not exist yet. No-op cleanly
        // instead of fataling cron — see
        // the matching guard in \local_datacurso_heatmap\task\purge_logs::purge_before().
        if (!$DB->get_manager()->table_exists('local_datacurso_heatmap_state')) {
            return false;
        }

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
            state::set('backfilldone', $caughtup ? 1 : 0);

            $hourlyprogress = self::stage_hourly($safe, $mergedeadline);
            $merged = $merged || $hourlyprogress;
            population::reset_cache();

            self::close_interventions($safe);

            if ($merged) {
                state::increment('aggrevision', 1);
            }
            state::set('lastrun', time());
            state::set('lastrunduration', time() - $start);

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
            // No prior watermark (schema created outside db/upgrade.php's seeding, e.g. straight
            // from install.xml in a test): start from the current closed-hour boundary rather
            // than backfilling from the epoch — hourly is a going-forward calendar feed, not a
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
     * Merge one closed hour: per-course active trackable users and summed seconds, then one row
     * for the whole course (groupid 0) plus one row per group the active users belong to.
     *
     * "Active" means either a raw interaction row (any type) or a genuine logstore course-module
     * view in the window; seconds are summed only from raw 'time' rows, since logstore views carry
     * no duration. Runs inside the caller's transaction (the same one that advances `wm_hour`), so
     * the "one pass, exactly once" guarantee for `activeusers` holds even across a crash.
     *
     * @param int $hourstart Inclusive start of the hour (unix ts, UTC-aligned).
     * @param int $hourend Exclusive end of the hour.
     * @return void
     */
    private static function merge_hour(int $hourstart, int $hourend): void {
        global $DB;

        $rawsql = "SELECT courseid, userid,
                          SUM(CASE WHEN event_type = 'time' THEN value ELSE 0 END) AS seconds
                     FROM {local_datacurso_heatmap_logs}
                    WHERE timecreated >= :start1 AND timecreated < :end1
                 GROUP BY courseid, userid";
        $activity = [];
        $rawrecordset = $DB->get_recordset_sql($rawsql, ['start1' => $hourstart, 'end1' => $hourend]);
        foreach ($rawrecordset as $row) {
            $activity[(int) $row->courseid][(int) $row->userid] = (int) round((float) $row->seconds);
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
                if (!isset($activity[$courseid][$userid])) {
                    $activity[$courseid][$userid] = 0;
                }
            }
            $viewrecordset->close();
        }

        foreach ($activity as $courseid => $userseconds) {
            self::merge_hour_course($courseid, $hourstart, $userseconds);
        }
    }

    /**
     * Merge one course's hour: delete any existing rows for (courseid, hourstart), then insert a
     * fresh whole-course row and one row per group with at least one trackable active member.
     *
     * @param int $courseid Course ID.
     * @param int $hourstart Hour boundary (matches the row key, not the merge window).
     * @param array<int,int> $userseconds Active userid => summed seconds this hour, unfiltered.
     * @return void
     */
    private static function merge_hour_course(int $courseid, int $hourstart, array $userseconds): void {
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
        self::insert_hourly_row($courseid, 0, $hourstart, array_intersect_key($userseconds, $trackable));

        foreach (groups_get_all_groups($courseid) as $group) {
            $grouptrackable = array_flip(population::trackable_userids($courseid, (int) $group->id));
            $groupactive = array_intersect_key($userseconds, $grouptrackable);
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
     * @param array<int,int> $active Trackable active userid => seconds for this course/group/hour.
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
            'seconds' => array_sum($active),
        ]);
    }

    /**
     * Intervention follow-up: mark returns for still-open recipients, then close (write
     * `returnedcount`, purge `intrecip`) every intervention whose 7-day window has fully elapsed
     * against the data actually ingested so far -- never against the wall clock alone, so a window
     * is never closed before its own follow-up activity has actually been processed (see
     * {@see self::mark_returns()} and {@see self::close_expired_interventions()}).
     *
     * A clean no-op on a site not yet upgraded to create `local_datacurso_heatmap_interventions`/
     * `local_datacurso_heatmap_intrecip`, same `table_exists()`-guard convention as every other
     * addition to this class.
     *
     * @param int $safe Same safety-margin instant every other stage in this run uses.
     * @return void
     */
    private static function close_interventions(int $safe): void {
        global $DB;
        if (!$DB->get_manager()->table_exists('local_datacurso_heatmap_intrecip')) {
            return;
        }
        self::mark_returns($safe);
        self::close_expired_interventions($safe);
    }

    /**
     * Mark `returnedat` for every still-open recipient who has an interaction (this plugin's own
     * raw log, or, when enabled, a genuine `course_module_viewed` logstore row) on the
     * intervention's own activity (anywhere in the course when the intervention is not tied to
     * one activity), after the intervention's own `timecreated`, up to the same safety margin the
     * rest of this run uses.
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
            $rawwhere = 'courseid = :courseid AND userid = :userid AND timecreated > :sent AND timecreated <= :safe';
            $rawparams = ['courseid' => $row->courseid, 'userid' => $row->userid, 'sent' => $row->timecreated, 'safe' => $safe];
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
                    'sent' => $row->timecreated, 'safe' => $safe,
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
                $DB->set_field('local_datacurso_heatmap_intrecip', 'returnedat', $safe, ['id' => $row->id]);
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
     * Merge one bounded batch of not-yet-processed raw interaction events into daily aggregates.
     *
     * @param int $safe Rows with timecreated after this are left for a future run.
     * @return bool True if a batch was found and merged.
     */
    private static function stage_raw(int $safe): bool {
        global $DB;

        $watermark = state::get('wm_rawid', 0);
        // The batch boundary must be bounded by ROW COUNT, not by an absolute "watermark + batch"
        // id ceiling: `id` is an opaque auto-increment value that need not start near 0 or be
        // densely packed (a table recreated after a purge, or — as hit during this gate's own
        // PHPUnit run — a test environment that deliberately jumps auto_increment way ahead
        // between tests). A fixed id ceiling can silently exclude every row in the table forever,
        // since the watermark then never advances. Ordering by id and limiting by row count finds
        // the batch boundary correctly regardless of where ids start.
        $rows = $DB->get_records_sql(
            'SELECT id FROM {local_datacurso_heatmap_logs} WHERE id > :watermark AND timecreated <= :safe ORDER BY id ASC',
            ['watermark' => $watermark, 'safe' => $safe],
            0,
            config::aggregate_batch()
        );
        if (!$rows) {
            // Either nothing new, or every candidate row is still inside the safety margin: leave
            // the watermark untouched, it will be picked up once those rows age past it.
            return false;
        }
        $upper = (int) max(array_keys($rows));

        // Consent: like availability in stage_log, only the merged delta rows are filtered, never
        // the watermark boundary above, so an excluded user's events are skipped past for good.
        [$csql, $cparams] = consent::sql_filter('l.userid', 'dchmcsr');
        $dayexpr = '(l.timecreated - ' . $DB->sql_modulo('l.timecreated', DAYSECS) . ')';
        $sql = "SELECT l.courseid, COALESCE(l.cmid, 0) AS cmid, l.userid, $dayexpr AS day,
                       SUM(CASE WHEN l.event_type = 'click' THEN 1 ELSE 0 END) AS clicks,
                       SUM(CASE WHEN l.event_type = 'time' THEN l.value ELSE 0 END) AS seconds,
                       MAX(CASE WHEN l.event_type = 'scroll' THEN l.value ELSE 0 END) AS maxscroll,
                       SUM(CASE WHEN l.event_type = 'rageclick' THEN 1 ELSE 0 END) AS rageclicks,
                       SUM(CASE WHEN l.event_type = 'deadclick' THEN 1 ELSE 0 END) AS deadclicks,
                       MAX(l.timecreated) AS maxtimecreated
                  FROM {local_datacurso_heatmap_logs} l
                 WHERE l.id > :watermark AND l.id <= :upper
                       AND $csql
              GROUP BY l.courseid, COALESCE(l.cmid, 0), l.userid, $dayexpr";
        $deltas = [];
        $maxtimecreated = state::get('wm_rawts', 0);
        $recordset = $DB->get_recordset_sql($sql, ['watermark' => $watermark, 'upper' => $upper] + $cparams);
        foreach ($recordset as $delta) {
            $deltas[] = $delta;
            $maxtimecreated = max($maxtimecreated, (int) $delta->maxtimecreated);
        }
        $recordset->close();

        // Per-element-kind breakdown into the frustkind table: a separate GROUP BY over the SAME
        // [watermark, upper] window so both tables stay consistent with a single watermark.
        // Guarded by frustration_schema_ready(): the `element_kind` column this query selects does
        // not exist on a site not yet upgraded to add it (see config's own schema-ready check),
        // and no rageclick/deadclick row can exist in this table before then either (the ingestor
        // never persists one), so this is skipped, not merely empty, on a pre-upgrade site.
        $frustkinddeltas = [];
        if (config::frustration_schema_ready()) {
            [$fsql, $fparams] = consent::sql_filter('l.userid', 'dchmcsf');
            $frustsql = "SELECT l.courseid, COALESCE(l.cmid, 0) AS cmid, $dayexpr AS day, l.element_kind AS elementkind,
                                SUM(CASE WHEN l.event_type = 'rageclick' THEN 1 ELSE 0 END) AS rage,
                                SUM(CASE WHEN l.event_type = 'deadclick' THEN 1 ELSE 0 END) AS dead
                           FROM {local_datacurso_heatmap_logs} l
                          WHERE l.id > :watermark AND l.id <= :upper
                                AND l.event_type IN ('rageclick', 'deadclick')
                                AND $fsql
                       GROUP BY l.courseid, COALESCE(l.cmid, 0), $dayexpr, l.element_kind";
            $frustrecordset = $DB->get_recordset_sql(
                $frustsql,
                ['watermark' => $watermark, 'upper' => $upper] + $fparams
            );
            foreach ($frustrecordset as $delta) {
                $frustkinddeltas[] = $delta;
            }
            $frustrecordset->close();
        }

        $transaction = $DB->start_delegated_transaction();
        try {
            self::merge_daily($deltas);
            self::merge_frustkind($frustkinddeltas);
            course_revision::bump(self::courseids_of($deltas));
            state::set('wm_rawid', $upper);
            state::set('wm_rawts', $maxtimecreated);
            $transaction->allow_commit();
        } catch (\Throwable $exception) {
            $transaction->rollback($exception);
        }
        return true;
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

        $watermark = state::get('wm_logid', 0);
        // See stage_raw()'s matching comment: bound the batch by ROW COUNT, not by an absolute
        // "watermark + batch" id ceiling, since logstore ids are equally opaque auto-increment
        // values that need not start near 0 (hit directly by this plugin's own PHPUnit run, whose
        // test framework deliberately jumps every table's auto_increment far ahead between tests).
        $rows = $DB->get_records_sql(
            'SELECT id FROM {logstore_standard_log} WHERE id > :watermark AND timecreated <= :safe ORDER BY id ASC',
            ['watermark' => $watermark, 'safe' => $safe],
            0,
            config::aggregate_batch()
        );
        if (!$rows) {
            return false;
        }
        $upper = (int) max(array_keys($rows));

        // Availability: the watermark's own boundary query above is NEVER filtered -- only the
        // delta rows actually merged below are. Excluded events are therefore
        // permanently skipped past the watermark, not merely deferred.
        [$avsql, $avparams] = availability::sql_filter('l.courseid', 'dchmavl');
        [$csql, $cparams] = consent::sql_filter('l.userid', 'dchmcsl');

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
        foreach ($recordset as $delta) {
            $deltas[] = $delta;
        }
        $recordset->close();

        // The watermark always advances to $upper's own timecreated, whether or not the batch
        // contained any matching (view) rows — see the class-level note above on why the
        // watermark's progress must not depend on content filters matching anything.
        $uppertimecreated = (int) $DB->get_field('logstore_standard_log', 'timecreated', ['id' => $upper]);
        $watermarktimecreated = max(state::get('wm_logts', 0), $uppertimecreated);

        $transaction = $DB->start_delegated_transaction();
        try {
            self::merge_views($deltas);
            course_revision::bump(self::courseids_of($deltas));
            state::set('wm_logid', $upper);
            state::set('wm_logts', $watermarktimecreated);
            $transaction->allow_commit();
        } catch (\Throwable $exception) {
            $transaction->rollback($exception);
        }
        return true;
    }

    /**
     * Apply per-(course, cm, user, day) daily deltas: increment sum columns, take the max for
     * scroll depth, insert a fresh row when this is the first activity for that key.
     *
     * Runs entirely inside the caller's transaction, and the batch is bounded by
     * {@see config::aggregate_batch()}, so a plain select-then-update-or-insert per key (rather
     * than a single cross-DB upsert, which Moodle's DML layer has no portable primitive for) is
     * both correct and cheap: at most one extra round trip per distinct key in the batch.
     *
     * @param \stdClass[] $deltas One row per (courseid, cmid, userid, day).
     * @return void
     */
    private static function merge_daily(array $deltas): void {
        global $DB;
        if (!$deltas) {
            return;
        }
        $now = time();
        foreach ($deltas as $delta) {
            $conditions = [
                'courseid' => (int) $delta->courseid,
                'cmid' => (int) $delta->cmid,
                'userid' => (int) $delta->userid,
                'day' => (int) $delta->day,
            ];
            $existing = $DB->get_record('local_datacurso_heatmap_daily', $conditions);
            if ($existing) {
                $DB->update_record('local_datacurso_heatmap_daily', (object) [
                    'id' => $existing->id,
                    'clicks' => $existing->clicks + (int) $delta->clicks,
                    'seconds' => $existing->seconds + (int) round((float) $delta->seconds),
                    'maxscroll' => max((int) $existing->maxscroll, (int) round((float) $delta->maxscroll)),
                    'rageclicks' => $existing->rageclicks + (int) ($delta->rageclicks ?? 0),
                    'deadclicks' => $existing->deadclicks + (int) ($delta->deadclicks ?? 0),
                    'timemodified' => $now,
                ]);
            } else {
                $DB->insert_record('local_datacurso_heatmap_daily', (object) array_merge($conditions, [
                    'clicks' => (int) $delta->clicks,
                    'seconds' => (int) round((float) $delta->seconds),
                    'maxscroll' => (int) round((float) $delta->maxscroll),
                    'views' => 0,
                    'rageclicks' => (int) ($delta->rageclicks ?? 0),
                    'deadclicks' => (int) ($delta->deadclicks ?? 0),
                    'timemodified' => $now,
                ]));
            }
        }
    }

    /**
     * Apply per-(course, cm, day, elementkind) rage/dead-click deltas onto the frustkind table,
     * deliberately without userid: only a course-wide breakdown by closed-vocabulary element kind,
     * never per-student.
     *
     * Same select-then-update-or-insert shape as {@see self::merge_daily()}, for the same reason:
     * cross-DB, no portable upsert primitive, and the batch is already bounded.
     *
     * @param \stdClass[] $deltas One row per (courseid, cmid, day, elementkind).
     * @return void
     */
    private static function merge_frustkind(array $deltas): void {
        global $DB;
        if (!$deltas) {
            return;
        }
        foreach ($deltas as $delta) {
            $conditions = [
                'courseid' => (int) $delta->courseid,
                'cmid' => (int) $delta->cmid,
                'day' => (int) $delta->day,
                'elementkind' => $delta->elementkind,
            ];
            $existing = $DB->get_record('local_datacurso_heatmap_frustkind', $conditions);
            if ($existing) {
                $DB->update_record('local_datacurso_heatmap_frustkind', (object) [
                    'id' => $existing->id,
                    'rage' => $existing->rage + (int) $delta->rage,
                    'dead' => $existing->dead + (int) $delta->dead,
                ]);
            } else {
                $DB->insert_record('local_datacurso_heatmap_frustkind', (object) array_merge($conditions, [
                    'rage' => (int) $delta->rage,
                    'dead' => (int) $delta->dead,
                ]));
            }
        }
    }

    /**
     * Apply per-(course, cm, user, day) view-count deltas from the logstore onto daily aggregates.
     *
     * Separate from {@see self::merge_daily()} because its source rows never carry
     * clicks/seconds/maxscroll (those come only from this plugin's own raw log), so this merge
     * only ever touches the `views` column and only inserts a bare row when a course was viewed
     * with no other own-telemetry that day.
     *
     * @param \stdClass[] $deltas One row per (courseid, cmid, userid, day).
     * @return void
     */
    private static function merge_views(array $deltas): void {
        global $DB;
        if (!$deltas) {
            return;
        }
        $now = time();
        foreach ($deltas as $delta) {
            $conditions = [
                'courseid' => (int) $delta->courseid,
                'cmid' => (int) $delta->cmid,
                'userid' => (int) $delta->userid,
                'day' => (int) $delta->day,
            ];
            $existing = $DB->get_record('local_datacurso_heatmap_daily', $conditions);
            if ($existing) {
                $DB->update_record('local_datacurso_heatmap_daily', (object) [
                    'id' => $existing->id,
                    'views' => $existing->views + (int) $delta->views,
                    'timemodified' => $now,
                ]);
            } else {
                $DB->insert_record('local_datacurso_heatmap_daily', (object) array_merge($conditions, [
                    'clicks' => 0,
                    'seconds' => 0,
                    'maxscroll' => 0,
                    'views' => (int) $delta->views,
                    'rageclicks' => 0,
                    'deadclicks' => 0,
                    'timemodified' => $now,
                ]));
            }
        }
    }
}
