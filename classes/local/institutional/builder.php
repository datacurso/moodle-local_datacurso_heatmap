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

use local_datacurso_heatmap\local\availability;
use local_datacurso_heatmap\local\compute_guard;
use local_datacurso_heatmap\local\config;
use local_datacurso_heatmap\local\consent;
use local_datacurso_heatmap\local\course_failures;
use local_datacurso_heatmap\local\course_revision;
use local_datacurso_heatmap\local\population;
use local_datacurso_heatmap\local\snapshot;
use local_datacurso_heatmap\local\state;
use local_datacurso_heatmap\local\viewkey;
use local_datacurso_heatmap\task\institutional_build_adhoc;

/**
 * Bounded cron build of the institutional view.
 *
 * The nightly run builds only the subtrees of categories a manager opened within
 * {@see config::snapshot_keepdays()} (or every category once the site page was opened). Only
 * tracked courses with daily data in the two windows are computed; every other course gets no
 * inst row and is counted by the fold through its cheap status
 * ({@see course_stats::quick_payload()}). Candidate courses are read in courseid order,
 * {@see config::institutional_batch()} at a time; a run stops at its deadline or when no compute
 * slot is free and continues through a deduped {@see institutional_build_adhoc}. A course whose
 * two inst rows are fresh is skipped. Once the scope is complete its categories are folded into
 * catsnap, and the nightly run purges the rows of deleted or long-unviewed categories. The page itself never computes.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class builder {
    /** @var string Lock factory resource, shared with compute_guard's slots. */
    private const LOCK_RESOURCE = 'local_datacurso_heatmap';

    /** @var string Prefix of the per-course single-flight lock. */
    private const LOCK_PREFIX = 'instc_';

    /** @var string Snapshot kind of the per-course rows. */
    public const KIND = 'inst';

    /** @var int Seconds a continuation waits when every compute slot was busy. */
    private const BUSY_DELAY = 60;

    /** @var int Continuations in a row that may leave the cursor unchanged before the build gives up. */
    public const MAX_ATTEMPTS = 5;

    /** @var int Largest id list per IN clause. */
    private const CHUNK = 500;

    /** @var int Number of course computes this request (test and bench instrumentation). */
    private static int $computecount = 0;

    /** @var int[] Courses skipped this request because another calculation held their lock. */
    private static array $busy = [];

    /**
     * Clear every per-request static this build depends on (tasks call it first: one cron process
     * runs many tasks).
     *
     * @return void
     */
    public static function reset(): void {
        self::$computecount = 0;
        self::$busy = [];
        snapshot::reset_request_state();
        course_revision::reset_cache();
        population::reset_cache();
        availability::reset_cache();
        consent::reset_cache();
    }

    /**
     * Number of course computes this request.
     *
     * @return int
     */
    public static function computecount(): int {
        return self::$computecount;
    }

    /**
     * Whether the institutional view is on (the setting, a kill switch).
     *
     * @return bool
     */
    public static function available(): bool {
        return config::institutional_enabled();
    }

    /**
     * The build timezone: always the server one, never the cron user's.
     *
     * @return \DateTimeZone
     */
    public static function timezone(): \DateTimeZone {
        return \core_date::get_server_timezone_object();
    }

    /**
     * Queue a build (first view of a category, or a continuation).
     *
     * A first-view queue (attempt 0) is deduped against any queued task with the same customdata. A retry
     * of a slice that made no progress carries an `attempt` counter, so it never matches the adhoc task
     * that is still running (and still in task_adhoc) with the same cursor.
     *
     * @param ?int $categoryid Category subtree to build, 0 for the site, null for the nightly scope.
     * @param int $after Courseid cursor.
     * @param int $delay Seconds before it may run.
     * @param int $attempt Consecutive continuations that did not advance the cursor.
     * @return bool Whether a task was queued.
     */
    public static function queue(?int $categoryid, int $after = 0, int $delay = 0, int $attempt = 0): bool {
        $task = new institutional_build_adhoc();
        $data = ['categoryid' => $categoryid, 'after' => $after];
        if ($attempt > 0) {
            $data['attempt'] = $attempt;
        }
        $task->set_custom_data($data);
        if ($delay > 0) {
            $task->set_next_run_time(time() + $delay);
        }
        return \core\task\manager::queue_adhoc_task($task, true) !== false;
    }

    /**
     * Queue the retry of courses that were skipped because another calculation held their lock.
     *
     * @param ?int $categoryid Scope, see {@see self::queue()}.
     * @param int[] $courseids Busy course ids.
     * @param int $attempt Retry number, 1 for the first.
     * @return void
     */
    private static function queue_retry(?int $categoryid, array $courseids, int $attempt): void {
        $task = new institutional_build_adhoc();
        $task->set_custom_data([
            'categoryid' => $categoryid, 'after' => 0, 'retry' => array_values($courseids), 'attempt' => $attempt,
        ]);
        $task->set_next_run_time(time() + self::BUSY_DELAY);
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * Rebuild only the courses that were busy, then refold the scope; the ones still busy are queued
     * again until {@see self::MAX_ATTEMPTS}, after which they wait for the next full run.
     *
     * @param ?int $categoryid Scope, see {@see self::queue()}.
     * @param int[] $courseids Busy course ids.
     * @param int $attempt Retry number of this run.
     * @return void
     */
    private static function retry_busy(?int $categoryid, array $courseids, int $attempt): void {
        global $DB;
        if (!self::available()) {
            return;
        }
        $tz = self::timezone();
        if ($courseids) {
            [$insql, $params] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED);
            $courses = $DB->get_records_select('course', "id $insql", $params, 'id');
            $ids = array_keys($courses);
            foreach ($courses as $id => $course) {
                if (self::attempt_course($course, $tz) === null) {
                    // No free compute slot: this course and the ones not attempted yet wait for the next retry.
                    self::$busy = array_merge(self::$busy, array_slice($ids, array_search($id, $ids)));
                    break;
                }
            }
        }
        self::finish($categoryid, self::scope($categoryid), $tz);
        $still = self::$busy;
        if (!$still) {
            return;
        }
        if ($attempt >= self::MAX_ATTEMPTS) {
            mtrace('local_datacurso_heatmap: courses ' . implode(',', $still) . ' still busy after ' . self::MAX_ATTEMPTS
                . ' retries, left for the next full run');
            return;
        }
        self::queue_retry($categoryid, $still, $attempt + 1);
    }

    /**
     * Run one bounded slice and queue its continuation when it did not finish.
     *
     * A course skipped because another calculation held its lock is queued for a retry
     * ({@see self::retry_busy()}) when `$retry` is empty; a retry run rebuilds only `$retry`.
     *
     * @param ?int $categoryid Scope, see {@see self::queue()}.
     * @param int $after Courseid cursor.
     * @param int $deadline Unix time after which no new course starts.
     * @param int $attempt Consecutive slices that left the cursor unchanged, or the retry number of a retry run.
     * @param int[] $retry Busy course ids to rebuild alone (empty for a normal slice).
     * @return void
     */
    public static function advance(?int $categoryid, int $after, int $deadline, int $attempt = 0, array $retry = []): void {
        self::$busy = [];
        if ($retry) {
            self::retry_busy($categoryid, $retry, $attempt);
            return;
        }
        $cursor = self::run($categoryid, $after, $deadline);
        if (self::$busy) {
            self::queue_retry($categoryid, self::$busy, 1);
        }
        if ($cursor === null) {
            return;
        }
        $nextattempt = 0;
        if ($cursor === $after) {
            $nextattempt = $attempt + 1;
            if ($nextattempt > self::MAX_ATTEMPTS) {
                mtrace('local_datacurso_heatmap: institutional build made no progress after '
                    . self::MAX_ATTEMPTS . ' attempts, giving up (category ' . json_encode($categoryid)
                    . ', after ' . $after . ')');
                return;
            }
        }
        $delay = compute_guard::has_free_slot() ? 0 : self::BUSY_DELAY;
        if (!self::queue($categoryid, $cursor, $delay, $nextattempt)) {
            mtrace('local_datacurso_heatmap: institutional continuation was not queued (category '
                . json_encode($categoryid) . ', after ' . $cursor . ', attempt ' . $nextattempt . ')');
        }
    }

    /**
     * Build the courses of a scope after a cursor, then fold the scope once it is complete.
     * At least one course is attempted per call, so a continuation always makes progress.
     *
     * @param ?int $categoryid Scope, see {@see self::queue()}.
     * @param int $after Courseid cursor.
     * @param int $deadline Unix time after which no new course starts.
     * @return ?int Null when the scope is complete (or the view is off), else the cursor.
     */
    public static function run(?int $categoryid, int $after, int $deadline): ?int {
        if (!self::available()) {
            return null;
        }
        $tz = self::timezone();
        $categoryids = self::scope($categoryid);
        $cursor = $categoryids ? self::build_courses($categoryids, $after, $deadline, $tz) : null;
        if ($cursor !== null) {
            return $cursor;
        }
        self::finish($categoryid, $categoryids, $tz);
        return null;
    }

    /**
     * Build one course's inst rows unless they are fresh.
     *
     * @param \stdClass $course Course record.
     * @param \DateTimeZone $tz Build timezone.
     * @return ?bool True when built, false when skipped (fresh, or another build holds the course),
     *      null when no compute slot is free.
     */
    public static function build_course(\stdClass $course, \DateTimeZone $tz): ?bool {
        if (self::is_fresh($course, $tz)) {
            return false;
        }
        $lock = \core\lock\lock_config::get_lock_factory(self::LOCK_RESOURCE)->get_lock(self::LOCK_PREFIX . $course->id, 0);
        if (!$lock) {
            self::$busy[] = (int) $course->id;
            return false;
        }
        $slot = compute_guard::acquire_slot();
        if (!$slot) {
            $lock->release();
            return null;
        }
        try {
            self::compute_and_persist($course, $tz);
            return true;
        } finally {
            $slot->release();
            $lock->release();
            population::reset_cache();
        }
    }

    /**
     * Whether both inst rows of a course match its current datarev, cacherev, settings and windows.
     *
     * @param \stdClass $course Course record.
     * @param \DateTimeZone $tz Build timezone.
     * @return bool
     */
    public static function is_fresh(\stdClass $course, \DateTimeZone $tz): bool {
        global $DB;
        $rows = $DB->get_records_select(
            'local_datacurso_heatmap_snap',
            'courseid = :courseid AND groupid = 0 AND variant = :variant AND (viewkey = :a OR viewkey = :b)',
            ['courseid' => $course->id, 'variant' => $tz->getName(), 'a' => 'inst:last30', 'b' => 'inst:prev30'],
            '',
            'viewkey, datarev, cacherev, settingshash, windowstart, windowend'
        );
        if (count($rows) !== count(course_stats::WINDOWS)) {
            return false;
        }
        $expected = [
            'datarev' => (int) course_revision::get((int) $course->id)->datarev,
            'cacherev' => (int) $course->cacherev,
            'settingshash' => snapshot::settings_hash(),
        ];
        foreach (course_stats::WINDOWS as $id) {
            if (!self::row_matches($rows[self::KIND . ':' . $id], $expected, viewkey::window($course, $id, $tz))) {
                return false;
            }
        }
        return true;
    }

    /**
     * Expand root categories to themselves plus every descendant, from the category paths.
     *
     * @param int[] $roots Root category ids.
     * @param array $paths Category id => path ("/1/5/9").
     *      Shape: array<int,string>.
     * @return int[] Ascending ids.
     */
    public static function expand(array $roots, array $paths): array {
        $roots = array_flip($roots);
        $ids = [];
        foreach ($paths as $id => $path) {
            if (array_intersect_key(array_flip(explode('/', trim($path, '/'))), $roots)) {
                $ids[] = (int) $id;
            }
        }
        sort($ids);
        return $ids;
    }

    /**
     * Category ids of a scope.
     *
     * @param ?int $categoryid Null for the nightly gate, 0 for every category, else one subtree.
     * @return int[]
     */
    private static function scope(?int $categoryid): array {
        global $DB;
        $paths = $DB->get_records_menu('course_categories', null, 'id', 'id, path');
        if ($categoryid === null) {
            return self::gated(time() - config::snapshot_keepdays() * DAYSECS, $paths);
        }
        return $categoryid === 0 ? array_map('intval', array_keys($paths)) : self::expand([$categoryid], $paths);
    }

    /**
     * Categories in the nightly gate: viewed, or under a viewed category, since $since.
     *
     * @param int $since Unix time.
     * @param array $paths Category id => path.
     *      Shape: array<int,string>.
     * @return int[]
     */
    private static function gated(int $since, array $paths): array {
        global $DB;
        if (state::get(rollup::SITE_STATE) >= $since) {
            return array_map('intval', array_keys($paths));
        }
        $roots = $DB->get_fieldset_select(rollup::TABLE, 'categoryid', 'lastviewed >= :since', ['since' => $since]);
        return self::expand(array_map('intval', $roots), $paths);
    }

    /**
     * Build the scope's courses page by page from the cursor.
     *
     * @param int[] $categoryids Scope.
     * @param int $after Courseid cursor.
     * @param int $deadline Deadline.
     * @param \DateTimeZone $tz Build timezone.
     * @return ?int Null when every course was attempted, else the cursor to continue from.
     */
    private static function build_courses(array $categoryids, int $after, int $deadline, \DateTimeZone $tz): ?int {
        $attempted = 0;
        while ($page = self::course_page($categoryids, $after, $tz)) {
            foreach ($page as $course) {
                if ($attempted > 0 && time() >= $deadline) {
                    return $after;
                }
                if (self::attempt_course($course, $tz) === null) {
                    return $after;
                }
                $after = (int) $course->id;
                $attempted++;
            }
        }
        return null;
    }

    /**
     * Build one course, recording or clearing its failure; a throwing course never stops the rest.
     *
     * @param \stdClass $course Course record.
     * @param \DateTimeZone $tz Build timezone.
     * @return ?bool As {@see self::build_course()}; false also after a failure.
     */
    private static function attempt_course(\stdClass $course, \DateTimeZone $tz): ?bool {
        try {
            $built = self::build_course($course, $tz);
            if ($built) {
                course_failures::clear(course_failures::CALC_INST, (int) $course->id);
            }
            return $built;
        } catch (\Throwable $e) {
            // The course is counted as attempted, has no inst rows, and the fold reads it by its quick status.
            mtrace('local_datacurso_heatmap: course ' . $course->id . ' failed: ' . $e->getMessage());
            course_failures::record_failure(course_failures::CALC_INST, (int) $course->id);
            return false;
        }
    }

    /**
     * The next page of candidate courses of the scope, in courseid order: only tracked courses
     * with daily data in the two windows are ever computed ({@see course_stats::candidate_sql()}).
     *
     * @param int[] $categoryids Scope.
     * @param int $after Courseid cursor.
     * @param \DateTimeZone $tz Build timezone.
     * @return \stdClass[]
     */
    private static function course_page(array $categoryids, int $after, \DateTimeZone $tz): array {
        global $DB;
        $batch = config::institutional_batch();
        [$candsql, $candparams] = course_stats::candidate_sql($tz);
        $courses = [];
        foreach (array_chunk($categoryids, self::CHUNK) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'instcat');
            $courses += $DB->get_records_sql(
                "SELECT c.* FROM {course} c WHERE c.category $insql AND c.id > :after AND $candsql ORDER BY c.id",
                $params + $candparams + ['after' => $after],
                0,
                $batch
            );
        }
        ksort($courses);
        return array_slice($courses, 0, $batch, true);
    }

    /**
     * Drop the inst rows of the scope's courses that are no longer candidates (no data in the
     * windows, or tracking off), so the fold counts them by their cheap status instead of a stale
     * window.
     *
     * @param int[] $categoryids Scope.
     * @param \DateTimeZone $tz Build timezone.
     * @return void
     */
    private static function drop_non_candidates(array $categoryids, \DateTimeZone $tz): void {
        global $DB;
        [$candsql, $candparams] = course_stats::candidate_sql($tz);
        foreach (array_chunk($categoryids, self::CHUNK) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'instdrop');
            $DB->delete_records_select(
                'local_datacurso_heatmap_snap',
                $DB->sql_like('viewkey', ':kind') . " AND courseid IN (
                    SELECT c.id FROM {course} c WHERE c.category $insql AND NOT ($candsql))",
                $params + $candparams + ['kind' => self::KIND . ':%']
            );
        }
    }

    /**
     * Compute both windows and persist them as inst snapshot rows. The datarev is read BEFORE the
     * compute, and modinfo is rebuilt before cacherev is read (same rules as snapshot_builder).
     *
     * @param \stdClass $course Course record.
     * @param \DateTimeZone $tz Build timezone.
     * @return void
     */
    private static function compute_and_persist(\stdClass $course, \DateTimeZone $tz): void {
        course_revision::reset_cache();
        $datarev = (int) course_revision::get((int) $course->id)->datarev;
        get_fast_modinfo($course);
        $cacherev = (int) $course->cacherev;
        $hash = snapshot::settings_hash();
        $stats = course_stats::build($course, $tz);
        self::$computecount++;
        foreach (course_stats::WINDOWS as $id) {
            $window = viewkey::window($course, $id, $tz);
            snapshot::persist(
                (int) $course->id,
                0,
                self::KIND . ':' . $id,
                $tz->getName(),
                $window['start'],
                $window['end'],
                $datarev,
                $cacherev,
                $hash,
                $stats[$id]
            );
        }
    }

    /**
     * Whether one stored inst row matches the expected revisions and window.
     *
     * @param \stdClass $row Snapshot row.
     * @param array $expected Current values.
     *      Shape: array{datarev:int,cacherev:int,settingshash:string}.
     * @param array $window Current window.
     *      Shape: array{start:int,end:int}.
     * @return bool
     */
    private static function row_matches(\stdClass $row, array $expected, array $window): bool {
        return (int) $row->datarev === $expected['datarev']
            && (int) $row->cacherev === $expected['cacherev']
            && $row->settingshash === $expected['settingshash']
            && (int) $row->windowstart === $window['start']
            && (int) $row->windowend === $window['end'];
    }

    /**
     * Fold a completed scope, record a requested view, and (nightly only) purge stale rollups.
     *
     * @param ?int $categoryid Requested scope.
     * @param int[] $categoryids Categories of the scope.
     * @param \DateTimeZone $tz Build timezone.
     * @return void
     */
    private static function finish(?int $categoryid, array $categoryids, \DateTimeZone $tz): void {
        self::drop_non_candidates($categoryids, $tz);
        foreach ($categoryids as $id) {
            rollup::fold_category($id, $tz);
        }
        if ($categoryid !== null) {
            rollup::touch_viewed($categoryid);
            return;
        }
        self::purge();
    }

    /**
     * Drop the catsnap rows of deleted categories and, for categories out of the gate for
     * 2x keepdays, their catsnap row and their own courses' inst rows.
     *
     * @return void
     */
    private static function purge(): void {
        global $DB;
        $DB->delete_records_select(rollup::TABLE, 'categoryid NOT IN (SELECT id FROM {course_categories})');
        $paths = $DB->get_records_menu('course_categories', null, 'id', 'id, path');
        $keep = array_flip(self::gated(time() - 2 * config::snapshot_keepdays() * DAYSECS, $paths));
        $stale = array_diff_key(
            array_flip(array_map('intval', $DB->get_fieldset_select(rollup::TABLE, 'categoryid', '1 = 1'))),
            $keep
        );
        foreach (array_chunk(array_keys($stale), self::CHUNK) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'instold');
            $DB->delete_records_select(
                'local_datacurso_heatmap_snap',
                $DB->sql_like('viewkey', ':kind') . " AND courseid IN (SELECT id FROM {course} WHERE category $insql)",
                $params + ['kind' => self::KIND . ':%']
            );
            $DB->delete_records_select(rollup::TABLE, "categoryid $insql", $params);
        }
    }
}
