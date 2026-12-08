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
 * Report snapshot read/write path (design: "The snapshot layer goes in at the primitive level").
 *
 * {@see \local_datacurso_heatmap\local\report::matrix()}, {@see \local_datacurso_heatmap\local\findings::compute()},
 * {@see \local_datacurso_heatmap\local\calendar::build()}/{@see \local_datacurso_heatmap\local\calendar::daily_trend()}
 * and {@see \local_datacurso_heatmap\local\cohorts::meta()} all route their heavy computation through
 * {@see self::fetch()}. The order is: snapshot row (DB) -> compute_guard inline -> adhoc + pending.
 * Every path is gated by {@see self::available()} (the setting, memoized per request): with the
 * kill switch off, this is a passthrough to $compute, memoized per request.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class snapshot {
    /** @var string Table storing one persisted view row. */
    private const TABLE = 'local_datacurso_heatmap_snap';

    /**
     * @var int Payload format version; part of {@see self::settings_hash()}. Bump it together with
     * {@see report::MATRIX_FORMAT} whenever a persisted payload changes shape.
     */
    private const FORMAT = 5;

    /**
     * @var int Data revision of a row marked for rebuild: never a real course data revision (they
     * start at 0 and only grow), so the row is never fresh again until it is rebuilt.
     */
    private const STALE_DATAREV = -1;

    /** @var int Longest custom-range span (inclusive days) computed inline; longer goes adhoc. */
    public const MAX_INLINE_CUSTOM_DAYS = 31;

    /** @var ?bool Per-request memoization of {@see self::available()}. */
    private static ?bool $availablememo = null;

    /** @var bool Whether {@see \local_datacurso_heatmap\local\snapshot_builder} is currently building. */
    private static bool $building = false;

    /**
     * @var bool Report-export mode: while true, a MISSING view never runs
     *      {@see compute_guard::run()} inline regardless of window size -- it always queues the
     *      adhoc build and throws {@see snapshot_pending} immediately. A download request must
     *      never pay for heavy inline computation; only {@see \local_datacurso_heatmap\local\export\request}
     *      sets this, always paired with {@see self::reset_request_state()} by the next request.
     */
    private static bool $serveonly = false;

    /** @var int Number of times $compute has actually run this request (test/bench instrumentation). */
    private static int $computecount = 0;

    /** @var array<string,array{builtat:int,stale:bool}> Per-request "what was served" registry. */
    private static array $served = [];

    /**
     * @var array<string,array> Per-request memo of already-served/computed payloads (design: "request
     *      memo -> snapshot row -> compute_guard inline -> adhoc"), keyed by {@see self::memo_key()}.
     *      report_page asks report::matrix() once per cohort for the same window: all three calls
     *      share one bundle row, read once.
     */
    private static array $memo = [];

    /**
     * @var int Depth of inline computations currently running inside {@see compute_guard}: a
     *      primitive computed inline (e.g. findings::compute() reading report::matrix()) must not
     *      grab a SECOND compute slot for its nested calls, nor throw pending halfway through.
     */
    private static int $nesting = 0;

    /** @var string Fixed id of the window-less `cohortmeta` kind (`cohortmeta:-`). */
    public const NOWINDOW_ID = '-';

    /**
     * Clear every per-request static (available() memo, building flag, computecount, served
     * registry). Same convention as {@see \local_datacurso_heatmap\local\population::reset_cache()}:
     * plain statics are not touched by {@see \advanced_testcase::resetAfterTest()}'s DB rollback.
     *
     * @return void
     */
    public static function reset_request_state(): void {
        self::$availablememo = null;
        self::$building = false;
        self::$computecount = 0;
        self::$served = [];
        self::$memo = [];
        self::$nesting = 0;
        self::$serveonly = false;
    }

    /**
     * Toggle serve-only mode: set true by an export request BEFORE any
     * {@see self::fetch()} call, so a MISSING view is never computed inline. Never toggled back to
     * false explicitly by a caller -- {@see self::reset_request_state()} clears it for the next
     * request, the same convention as {@see self::set_building()} for the builder's own flag.
     *
     * @param bool $value True to refuse inline compute on a MISSING view.
     * @return void
     */
    public static function set_serveonly(bool $value): void {
        self::$serveonly = $value;
    }

    /**
     * Whether serve-only (export) mode is currently active.
     *
     * @return bool
     */
    public static function serveonly(): bool {
        return self::$serveonly;
    }

    /**
     * Whether the snapshot layer is on for this request (the `snapshotsenabled` setting). Memoized
     * per request.
     *
     * @return bool
     */
    public static function available(): bool {
        if (self::$availablememo === null) {
            self::$availablememo = config::snapshots_enabled();
        }
        return self::$availablememo;
    }

    /**
     * Whether {@see \local_datacurso_heatmap\local\snapshot_builder} is currently mid-build: nested
     * {@see self::fetch()} calls from a primitive the builder itself calls (e.g.
     * report::matrix() inside {@see snapshot_builder::build_course()}) must compute directly, never
     * recurse into locks/adhoc queuing -- the builder persists the standard bundle keys itself.
     *
     * @return bool
     */
    public static function building(): bool {
        return self::$building;
    }

    /**
     * Toggle build mode. Only {@see snapshot_builder} calls this, always paired in a try/finally.
     *
     * @param bool $value True while a build is in progress.
     * @return void
     */
    public static function set_building(bool $value): void {
        self::$building = $value;
        // A build covers one course: never let its memo outlive it (a cron stage builds many
        // courses in one process, and the next one must never see this one's payloads).
        self::$memo = [];
    }

    /**
     * Number of times $compute has actually executed this request (test/bench instrumentation).
     *
     * @return int
     */
    public static function computecount(): int {
        return self::$computecount;
    }

    /**
     * What was actually served this request, keyed by the full viewkey (e.g. "matrix:last30"),
     * for the view's own freshness label (oldest builtat wins).
     *
     * @return array<string,array{builtat:int,stale:bool}>
     */
    public static function served(): array {
        return self::$served;
    }

    /**
     * Serve one view, through the DB row -> compute_guard -> adhoc/pending order.
     *
     * @param string $kind One of 'matrix', 'findings', 'calgrid', 'caltrend', 'cohortmeta'.
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Requested group ID; 0 = whole course.
     * @param callable $compute Zero-argument callable performing the actual (expensive) computation.
     * @return array The computed (or persisted) data.
     * @throws snapshot_pending When nothing can be served yet; an adhoc build has already been queued.
     */
    public static function fetch(string $kind, \stdClass $course, int $start, int $end, int $groupid, callable $compute): array {
        $memokey = self::memo_key($kind, (int) $course->id, $start, $end, $groupid);
        if (array_key_exists($memokey, self::$memo)) {
            return self::$memo[$memokey];
        }
        if (!self::$building && !self::available()) {
            // Kill switch off: compute directly, still once per request.
            return self::$memo[$memokey] = $compute();
        }
        if (self::$building || self::$nesting > 0) {
            // Build mode, or nested inside an inline compute that already holds a slot: compute
            // directly, never recurse into locks/adhoc (the outer caller decides what to persist).
            self::$computecount++;
            return self::$memo[$memokey] = $compute();
        }

        global $DB;
        ['timezone' => $timezone, 'fullkey' => $fullkey, 'variant' => $variant] = self::key($kind, $course, $start, $end);
        if (population::below_floor((int) $course->id, $groupid)) {
            // Today's population is under the minimum group size: a stored row (fresh or stale) was
            // computed with more students and must never be served. Compute it live -- every compute
            // returns its suppressed payload at this size, so it is cheap -- and persist nothing.
            self::$computecount++;
            self::$served[$fullkey] = ['builtat' => time(), 'stale' => false];
            return self::$memo[$memokey] = $compute();
        }
        $usebundle = self::use_bundle($groupid, $fullkey);

        $crev = course_revision::get($course->id);
        $settingshash = self::settings_hash();
        $conditions = [
            'courseid' => $course->id, 'groupid' => $groupid, 'viewkey' => $fullkey, 'variant' => $variant,
        ];
        $row = $DB->get_record(self::TABLE, $conditions);

        if ($row) {
            $fresh = (int) $row->datarev === (int) $crev->datarev
                && (int) $row->cacherev === (int) $course->cacherev
                && $row->settingshash === $settingshash
                && (int) $row->windowstart === $start
                && (int) $row->windowend === $end;
            if ($fresh) {
                self::$served[$fullkey] = ['builtat' => (int) $row->builtat, 'stale' => false];
                return self::$memo[$memokey] = self::decode($row->payload);
            }

            // STALE: still serve it, labelled with its age, and queue a rebuild -- unless it was
            // built under another minimum group size or other consent settings: its suppression or
            // its students no longer match the current privacy rules, so it is treated as missing
            // and never shown.
            if ($row->settingshash === $settingshash || self::same_privacy_floor($row->payload)) {
                self::$served[$fullkey] = ['builtat' => (int) $row->builtat, 'stale' => true];
                self::queue_adhoc($course->id, $groupid, $timezone, $usebundle, $fullkey);
                return self::$memo[$memokey] = self::decode($row->payload);
            }
        }

        // MISSING.
        $windowdays = (int) ceil(($end - $start) / DAYSECS);
        if (!self::$serveonly && $windowdays <= self::MAX_INLINE_CUSTOM_DAYS) {
            $lockkey = $course->id . ':' . $groupid . ':' . $fullkey . ':' . $variant;
            $result = compute_guard::run($lockkey, function () use ($compute) {
                self::$computecount++;
                self::$nesting++;
                try {
                    return $compute();
                } finally {
                    self::$nesting--;
                }
            });
            if ($result !== null) {
                self::persist(
                    $course->id,
                    $groupid,
                    $fullkey,
                    $variant,
                    $start,
                    $end,
                    (int) $crev->datarev,
                    (int) $course->cacherev,
                    $settingshash,
                    $result
                );
                self::$served[$fullkey] = ['builtat' => time(), 'stale' => false];
                return self::$memo[$memokey] = $result;
            }
        }

        self::queue_adhoc($course->id, $groupid, $timezone, $usebundle, $fullkey);
        throw new snapshot_pending([$fullkey]);
    }

    /**
     * Whether a view has nothing to serve yet: no request memo, no fresh row and no stale row built
     * under the current privacy rules, so {@see self::fetch()} would have to compute it. Always
     * false with the layer off, mid-build or inside an inline compute, where fetch() computes
     * directly anyway. Reads no payload unless the row was built under other settings.
     *
     * @param string $kind View kind.
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Group ID; 0 = whole course.
     * @return bool
     */
    public static function missing(string $kind, \stdClass $course, int $start, int $end, int $groupid): bool {
        if (self::$building || self::$nesting > 0 || !self::available()) {
            return false;
        }
        if (array_key_exists(self::memo_key($kind, (int) $course->id, $start, $end, $groupid), self::$memo)) {
            return false;
        }
        global $DB;
        ['fullkey' => $fullkey, 'variant' => $variant] = self::key($kind, $course, $start, $end);
        $conditions = ['courseid' => $course->id, 'groupid' => $groupid, 'viewkey' => $fullkey, 'variant' => $variant];
        $row = $DB->get_record(self::TABLE, $conditions, 'id, settingshash');
        if (!$row) {
            return true;
        }
        if ($row->settingshash === self::settings_hash()) {
            return false;
        }
        return !self::same_privacy_floor((string) $DB->get_field(self::TABLE, 'payload', ['id' => $row->id]));
    }

    /**
     * Queue the background build of one view without computing anything (dedupe-safe), the same
     * build {@see self::fetch()} queues for it.
     *
     * @param string $kind View kind.
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Group ID; 0 = whole course.
     * @return string The view's full viewkey, for the caller's {@see snapshot_pending}.
     */
    public static function queue(string $kind, \stdClass $course, int $start, int $end, int $groupid): string {
        ['timezone' => $timezone, 'fullkey' => $fullkey] = self::key($kind, $course, $start, $end);
        self::queue_adhoc((int) $course->id, $groupid, $timezone, self::use_bundle($groupid, $fullkey), $fullkey);
        return $fullkey;
    }

    /**
     * The identity of one view in the viewer's timezone: its full viewkey and variant.
     *
     * @param string $kind View kind.
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @return array{timezone: \DateTimeZone, fullkey: string, variant: string}
     */
    private static function key(string $kind, \stdClass $course, int $start, int $end): array {
        $timezone = \core_date::get_user_timezone_object();
        $id = $kind === 'cohortmeta' ? self::NOWINDOW_ID : viewkey::classify($course, $kind, $start, $end, $timezone);
        return ['timezone' => $timezone, 'fullkey' => $kind . ':' . $id, 'variant' => self::variant($kind, $timezone)];
    }

    /**
     * Whether a view is rebuilt with the whole-course bundle. Only a groupid=0 key the bundle actually
     * builds is: any other group (or cohort-filtered variant, never persisted by cron), a custom range
     * and a relative id outside the bundle (last90, prev90, ...) always queue a single-key rebuild,
     * or the requested view would never be built.
     *
     * @param int $groupid Group ID.
     * @param string $fullkey Full viewkey.
     * @return bool
     */
    private static function use_bundle(int $groupid, string $fullkey): bool {
        return $groupid === 0 && snapshot_builder::bundle_builds($fullkey);
    }

    /**
     * Poll status for one or more full viewkeys (the get_snapshot_status web service).
     *
     * fix/pending-inline: a MISSING key (never built at all) gets ONE inline build attempt, right
     * here, before answering not-ready -- reusing the exact same compute_guard-bounded single-key
     * rebuild {@see snapshot_builder::build_single_key()} the adhoc task uses, so a teacher who keeps
     * the tab open no longer depends on cron picking up the queued adhoc to ever leave "Calculando…".
     * A STALE row (exists, but its datarev/cacherev/settingshash/window no longer match) is left
     * alone here on purpose: {@see self::fetch()} already serves it immediately (never blocks a page
     * render on it) and queues its own rebuild, so a poll never actually happens for that case in
     * practice -- only ever for a key that threw {@see snapshot_pending} because it was MISSING.
     * At most one build is attempted per poll request (never more, regardless of how many keys are
     * still pending), and only when the window is within {@see self::MAX_INLINE_CUSTOM_DAYS} --
     * the SAME bound {@see self::fetch()} applies to an inline MISSING compute.
     *
     * @param int $courseid Course ID.
     * @param int $groupid Group ID.
     * @param string[] $keys Full viewkeys, e.g. "matrix:last30".
     * @param int $since Unix timestamp; a row built before this is not "ready" yet, even if it
     *      happens to already be fresh (it must be a build that started AFTER the poll began).
     * @param \DateTimeZone $timezone Explicit timezone matching the original request.
     * @param string $lang Current language, for the findings variant.
     * @return array{success: bool, ready: bool, retryafter: int}
     */
    public static function status(
        int $courseid,
        int $groupid,
        array $keys,
        int $since,
        \DateTimeZone $timezone,
        string $lang,
    ): array {
        if (!self::available() || !$keys) {
            return ['success' => true, 'ready' => true, 'retryafter' => 0];
        }
        global $DB;
        $crev = course_revision::get($courseid);
        $course = $DB->get_record('course', ['id' => $courseid]);
        $settingshash = self::settings_hash();
        $triedinlinebuild = false;
        $rows = self::freshness_rows($courseid, $groupid, $keys);

        foreach ($keys as $fullkey) {
            [$kind] = explode(':', $fullkey, 2);
            $variant = self::variant($kind, $timezone, $lang);
            $row = $rows[$fullkey . '|' . $variant] ?? false;
            if (self::row_is_fresh($row, $since, $crev, $course, $settingshash)) {
                continue;
            }

            if ($row === false && !$triedinlinebuild && $course) {
                // Only a MISSING row is attempted here, and only once per poll (never per key): a
                // poll request must never itself turn into a second stampede of heavy computes.
                $triedinlinebuild = true;
                if (self::build_one_now($course, $groupid, $fullkey, $timezone, $lang)) {
                    $row = self::freshness_rows($courseid, $groupid, [$fullkey])[$fullkey . '|' . $variant] ?? false;
                    if (self::row_is_fresh($row, $since, $crev, $course, $settingshash)) {
                        continue;
                    }
                }
            }
            return ['success' => true, 'ready' => false, 'retryafter' => 5];
        }
        return ['success' => true, 'ready' => true, 'retryafter' => 0];
    }

    /**
     * The freshness fields of the rows of some viewkeys, in one query and without their payloads
     * (a payload can weigh up to 1 MB; a poll only needs to know whether the row is current).
     *
     * @param int $courseid Course ID.
     * @param int $groupid Group ID.
     * @param string[] $keys Full viewkeys.
     * @return array<string,\stdClass> Keyed by "viewkey|variant".
     */
    private static function freshness_rows(int $courseid, int $groupid, array $keys): array {
        global $DB;
        [$insql, $params] = $DB->get_in_or_equal(array_values(array_unique($keys)), SQL_PARAMS_NAMED, 'snapkey');
        $records = $DB->get_recordset_select(
            self::TABLE,
            "courseid = :courseid AND groupid = :groupid AND viewkey $insql",
            $params + ['courseid' => $courseid, 'groupid' => $groupid],
            '',
            'id, viewkey, variant, builtat, datarev, cacherev, settingshash'
        );
        $rows = [];
        foreach ($records as $record) {
            $rows[$record->viewkey . '|' . $record->variant] = $record;
        }
        $records->close();
        return $rows;
    }

    /**
     * Whether a persisted row satisfies the SAME freshness contract as {@see self::fetch()}, plus
     * the poll's own "built after I started waiting" recency check.
     *
     * @param \stdClass|false $row The persisted row, or false when none exists yet.
     * @param int $since Unix timestamp; the row must have been built at or after this.
     * @param \stdClass $crev The course's current revision row.
     * @param \stdClass|false $course The course record (cacherev check is skipped when this is false).
     * @param string $settingshash Current settings hash.
     * @return bool
     */
    private static function row_is_fresh($row, int $since, \stdClass $crev, $course, string $settingshash): bool {
        return $row
            && (int) $row->builtat >= $since
            && (int) $row->datarev === (int) $crev->datarev
            && (!$course || (int) $row->cacherev === (int) $course->cacherev)
            && $row->settingshash === $settingshash;
    }

    /**
     * Attempt to build and persist exactly ONE missing key right now (fix/pending-inline), reusing
     * {@see snapshot_builder::build_single_key()} -- the same compute_guard-bounded rebuild the adhoc
     * task performs off-request. Refuses a window longer than {@see self::MAX_INLINE_CUSTOM_DAYS},
     * exactly like an inline compute on a MISSING key in {@see self::fetch()}.
     *
     * @param \stdClass $course Full course record.
     * @param int $groupid Group ID.
     * @param string $fullkey Full "kind:id" viewkey.
     * @param \DateTimeZone $timezone Explicit timezone matching the original request.
     * @param string $lang Current language, for the findings variant.
     * @return bool True only if the key was actually computed and persisted this call.
     */
    private static function build_one_now(
        \stdClass $course,
        int $groupid,
        string $fullkey,
        \DateTimeZone $timezone,
        string $lang,
    ): bool {
        if (!str_contains($fullkey, ':')) {
            return false;
        }
        [$kind, $id] = explode(':', $fullkey, 2);
        if ($kind !== 'cohortmeta') {
            try {
                $window = viewkey::window($course, $id, $timezone);
            } catch (\moodle_exception $exception) {
                return false;
            }
            $windowdays = (int) ceil(($window['end'] - $window['start']) / DAYSECS);
            if ($windowdays > self::MAX_INLINE_CUSTOM_DAYS) {
                return false;
            }
        }
        return snapshot_builder::build_single_key($course, $groupid, $timezone, $fullkey, $lang) === true;
    }

    /**
     * Queue a dedupe-safe adhoc rebuild for a course.
     *
     * @param int $courseid Course ID.
     * @param int $groupid Group ID.
     * @param \DateTimeZone $timezone Explicit timezone for the build.
     * @param bool $usebundle Whether to rebuild the whole groupid=0 standard bundle, or just this
     *      one key (any other group, or a custom range, always rebuilds a single key).
     * @param string $fullkey The full "kind:id" key that triggered this (used only in single-key mode).
     * @return void
     */
    private static function queue_adhoc(
        int $courseid,
        int $groupid,
        \DateTimeZone $timezone,
        bool $usebundle,
        string $fullkey,
    ): void {
        $task = new \local_datacurso_heatmap\task\snapshot_build_adhoc();
        $task->set_custom_data([
            'courseid' => $courseid,
            'groupid' => $groupid,
            'tz' => $timezone->getName(),
            'lang' => current_language(),
            'mode' => $usebundle ? 'bundle' : 'custom',
            'viewkey' => $usebundle ? null : $fullkey,
        ]);
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * Persist a computed result, upserting on the (courseid, groupid, viewkey, variant) unique key.
     *
     * Outside a transaction a rare race (two callers both finding the row missing) is recovered by
     * catching the failed insert and updating the winner's row. Inside a transaction that recovery
     * is never used: on Postgres a failed statement aborts the WHOLE enclosing transaction and
     * rejects every further command, so catching the insert failure would leave the caller's
     * transaction unusable. There the write is a plain check-then-insert/update; concurrent builds
     * of the same key are already serialised by the compute guard and the build lock.
     *
     * @param int $courseid Course ID.
     * @param int $groupid Group ID.
     * @param string $fullkey Full viewkey, e.g. "matrix:last30".
     * @param string $variant Variant string (tz, or tz|lang).
     * @param int $windowstart Inclusive Unix timestamp.
     * @param int $windowend Exclusive Unix timestamp.
     * @param int $datarev The course's datarev at the time computation started.
     * @param int $cacherev The course's cacherev at the time computation started.
     * @param string $settingshash Current settings hash.
     * @param array $data The computed result to store.
     * @return void
     */
    public static function persist(
        int $courseid,
        int $groupid,
        string $fullkey,
        string $variant,
        int $windowstart,
        int $windowend,
        int $datarev,
        int $cacherev,
        string $settingshash,
        array $data
    ): void {
        global $DB;
        $payload = self::encode($data);
        if (strlen($payload) > 1024 * 1024) {
            debugging(
                'local_datacurso_heatmap: refusing to persist an oversized snapshot payload for ' . $fullkey,
                DEBUG_DEVELOPER
            );
            return;
        }
        $conditions = ['courseid' => $courseid, 'groupid' => $groupid, 'viewkey' => $fullkey, 'variant' => $variant];
        $record = (object) ($conditions + [
            'windowstart' => $windowstart, 'windowend' => $windowend,
            'datarev' => $datarev, 'cacherev' => $cacherev, 'settingshash' => $settingshash,
            'payload' => $payload, 'builtat' => time(),
        ]);
        $existing = $DB->get_record(self::TABLE, $conditions, 'id');
        if ($existing) {
            $record->id = $existing->id;
            $DB->update_record(self::TABLE, $record);
            return;
        }
        if ($DB->is_transaction_started()) {
            // The row was just checked above: write it directly, never catch-and-reread here.
            $DB->insert_record(self::TABLE, $record);
            return;
        }
        try {
            $DB->insert_record(self::TABLE, $record);
        } catch (\dml_exception $exception) {
            // Unique-key race: another caller persisted the same key first.
            $existing = $DB->get_record(self::TABLE, $conditions, 'id');
            if ($existing) {
                $record->id = $existing->id;
                $DB->update_record(self::TABLE, $record);
            }
        }
    }

    /**
     * The variant string for a kind: tz alone, or `tz|lang` for findings (its `text` is localized).
     * Public: {@see snapshot_builder} must derive the exact same variant to persist a row that a
     * later {@see self::fetch()}/{@see self::status()} call will actually match against.
     *
     * @param string $kind View kind.
     * @param \DateTimeZone $timezone Explicit timezone.
     * @param ?string $lang Current language; defaults to {@see current_language()} when omitted.
     * @return string
     */
    public static function variant(string $kind, \DateTimeZone $timezone, ?string $lang = null): string {
        if ($kind !== 'findings') {
            return $timezone->getName();
        }
        return $timezone->getName() . '|' . ($lang ?? current_language());
    }

    /**
     * Settings hash: any threshold this plugin's rules depend on, plus format versions -- a change
     * to any of these invalidates every persisted snapshot without a schema bump. Public:
     * {@see snapshot_builder} needs the exact same hash to persist rows {@see self::fetch()} will
     * later recognize as fresh.
     *
     * @return string
     */
    public static function settings_hash(): string {
        $parts = [
            config::min_cohort_size(), config::cohort_high_pct(), config::cohort_risk_pct(),
            findings::RULE_VERSION, self::FORMAT,
        ];
        // Consent: appended only while the gate is on, so the hash stays byte-identical when it is
        // off (no mass rebuild on upgrade). A mode, policy or policy-version change then
        // invalidates every persisted snapshot.
        $fingerprint = consent::fingerprint();
        if ($fingerprint !== '') {
            $parts[] = $fingerprint;
        }
        return sha1(implode('|', $parts));
    }

    /**
     * Encode data as a persisted payload envelope, recording the privacy rules it was built under
     * (the minimum group size and the consent fingerprint), so a stale row built under other ones
     * is never served ({@see self::same_privacy_floor()}). Public: the institutional rollup stores
     * its category rows with the same envelope.
     *
     * @param array $data Data to persist.
     * @return string
     */
    public static function encode(array $data): string {
        return json_encode(
            ['v' => 1, 'k' => config::min_cohort_size(), 'c' => consent::fingerprint(), 'data' => $data],
            JSON_PRESERVE_ZERO_FRACTION
        );
    }

    /**
     * Whether a persisted payload was built under the current privacy rules: the same minimum
     * group size and the same consent mode, policy and policy version. A payload written before
     * those rules were recorded in it counts as built under other ones.
     *
     * @param string $payload JSON envelope written by {@see self::encode()}.
     * @return bool
     */
    public static function same_privacy_floor(string $payload): bool {
        $decoded = json_decode($payload, true);
        return isset($decoded['k']) && (int) $decoded['k'] === config::min_cohort_size()
            && self::same_consent($payload);
    }

    /**
     * Whether a persisted payload was built under the current consent settings (mode, policy and
     * policy version), so it counts only students the gate still lets in. A payload written before
     * those settings were recorded in it counts as built under other ones. Public: the
     * institutional view, which applies the minimum group size again when it renders, checks only
     * this part.
     *
     * @param string $payload JSON envelope written by {@see self::encode()}.
     * @return bool
     */
    public static function same_consent(string $payload): bool {
        $decoded = json_decode($payload, true);
        return isset($decoded['c']) && $decoded['c'] === consent::fingerprint();
    }

    /**
     * Decode a persisted payload back into its data array.
     *
     * @param string $payload JSON envelope written by {@see self::persist()}.
     * @return array
     */
    private static function decode(string $payload): array {
        $decoded = json_decode($payload, true);
        return $decoded['data'] ?? [];
    }

    /**
     * Request-memo key: kind + course + absolute window + group, plus the language for findings
     * (its `text` is localized; every other kind's payload is timezone/language independent).
     *
     * @param string $kind View kind.
     * @param int $courseid Course ID.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Group ID.
     * @return string
     */
    private static function memo_key(string $kind, int $courseid, int $start, int $end, int $groupid): string {
        $lang = $kind === 'findings' ? current_language() : '';
        return implode('|', [$kind, $courseid, $start, $end, $groupid, $lang]);
    }

    /**
     * Remove every snapshot row AND the revision row of a course (course_deleted observer, and
     * privacy delete_data_for_all_users_in_context).
     *
     * @param int $courseid Course ID.
     * @param ?int $categoryid The course's category when the caller knows it (the course row may
     *      already be gone); null to read it before the rows are removed.
     * @return void
     */
    public static function purge_course(int $courseid, ?int $categoryid = null): void {
        global $DB;
        $categoryid ??= (int) $DB->get_field('course', 'category', ['id' => $courseid]);
        $DB->delete_records(self::TABLE, ['courseid' => $courseid]);
        course_revision::delete($courseid);
        self::$memo = [];
        institutional\rollup::refold_for_course($courseid, $categoryid);
    }

    /**
     * Mark the prepared views of one group for rebuild, leaving the course's other views alone
     * (a group membership change). The rows stay servable as stale, exactly like rows whose data
     * changed: the next view serves them labelled with their age and queues their rebuild.
     *
     * @param int $courseid Course ID.
     * @param int $groupid Group ID.
     * @return void
     */
    public static function invalidate_group(int $courseid, int $groupid): void {
        global $DB;
        $DB->set_field(self::TABLE, 'datarev', self::STALE_DATAREV, ['courseid' => $courseid, 'groupid' => $groupid]);
        self::$memo = [];
    }

    /**
     * Drop the prepared views of a deleted group.
     *
     * @param int $courseid Course ID.
     * @param int $groupid Group ID.
     * @return void
     */
    public static function purge_group(int $courseid, int $groupid): void {
        global $DB;
        $DB->delete_records(self::TABLE, ['courseid' => $courseid, 'groupid' => $groupid]);
        self::$memo = [];
    }

    /**
     * Drop every snapshot row of a course and bump its datarev (privacy per-user erasure): the
     * aggregates the rows were built from just changed, so nothing persisted may be served again.
     *
     * @param int $courseid Course ID.
     * @return void
     */
    public static function invalidate_course(int $courseid): void {
        global $DB;
        $DB->delete_records(self::TABLE, ['courseid' => $courseid]);
        course_revision::bump([$courseid]);
        self::$memo = [];
        institutional\rollup::refold_for_course($courseid);
    }
}
