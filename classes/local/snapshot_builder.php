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
 * Prebuild the standard snapshot bundle for one course, and drive the bounded cron prebuild stage
 * (design: snapshot_builder.php).
 *
 * {@see self::build_course()} always builds the DEFAULT variant only (groupid=0, cohort=all):
 * any other group/cohort combination is built lazily on
 * first request through {@see compute_guard}, never by cron.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class snapshot_builder {
    /** @var string Lock factory resource, shared with {@see compute_guard}'s own `snapk_`/slot locks. */
    private const LOCK_RESOURCE = 'local_datacurso_heatmap';

    /** @var string[] Matrix viewkeys built for every course. */
    private const MATRIX_KEYS = ['start180', 'last30', 'last7', 'prev30'];

    /** @var string[] Findings viewkeys built for every course. */
    private const FINDINGS_KEYS = ['start180', 'last30', 'last7'];

    /** @var string Fixed viewkey for calgrid/caltrend/cohortmeta (always the last30 window). */
    private const CALENDAR_KEY = 'last30';

    /** @var int Custom-range snapshot rows older than this are purged every run_stage(). */
    private const CUSTOM_ROW_MAX_AGE_DAYS = 1;

    /** @var int Largest courseid list per cleanup DELETE. */
    private const CLEANUP_CHUNK = 500;

    /**
     * Build the whole standard bundle for one course's default (groupid=0, cohort=all) variant.
     *
     * Reads the course's datarev BEFORE computing anything, so a concurrent merge that bumps it
     * mid-build is correctly left dirty for the next run ({@see course_revision::clear_dirty_if()}).
     *
     * @param \stdClass $course Course record.
     * @param \DateTimeZone $timezone Explicit build timezone (never the ambient session one).
     * @return bool True if the build ran (false only when another build already holds this course's lock).
     */
    public static function build_course(\stdClass $course, \DateTimeZone $timezone): bool {
        $factory = \core\lock\lock_config::get_lock_factory(self::LOCK_RESOURCE);
        $lock = $factory->get_lock('snapc_' . $course->id, 0);
        if (!$lock) {
            return false;
        }
        // One global compute slot for the whole bundle (design: "takes the snapc lock and one
        // slot"), so cron/adhoc builds and inline web computes share the same concurrency bound.
        $slot = compute_guard::acquire_slot();
        if (!$slot) {
            $lock->release();
            return false;
        }

        try {
            // Always a fresh read (never the request memo): another process may have bumped it.
            course_revision::reset_cache();
            $crev = course_revision::get($course->id);
            $datarev = (int) $crev->datarev;
            // Force any pending modinfo rebuild NOW, before reading cacherev: report::matrix_bundle()
            // and friends below call get_fast_modinfo($course) for the first time this request, and
            // when a course's cache was never built (or is stale) that call rebuilds it and bumps
            // course.cacherev -- mutating THIS $course object in place. Capturing cacherev before
            // that would persist a value already stale by the time the build finishes, so every
            // freshness check against the (already rebuilt) real course would wrongly call it stale.
            get_fast_modinfo($course);
            $cacherev = (int) $course->cacherev;
            $settingshash = snapshot::settings_hash();
            $groupid = 0;

            snapshot::set_building(true);
            try {
                foreach (self::MATRIX_KEYS as $id) {
                    $window = viewkey::window($course, $id, $timezone);
                    // The whole {all,high,risk} bundle (design: "Cohort dimension"), never a
                    // single-cohort slice: every later cohort read must hit this same row.
                    $data = report::matrix_bundle($course, $window['start'], $window['end'], $groupid);
                    self::persist_one(
                        $course->id,
                        $groupid,
                        'matrix',
                        $id,
                        $timezone,
                        null,
                        $window,
                        $datarev,
                        $cacherev,
                        $settingshash,
                        $data
                    );
                }
                foreach (self::FINDINGS_KEYS as $id) {
                    $window = viewkey::window($course, $id, $timezone);
                    $data = findings::compute($course, $window['start'], $window['end'], $groupid);
                    self::persist_one(
                        $course->id,
                        $groupid,
                        'findings',
                        $id,
                        $timezone,
                        current_language(),
                        $window,
                        $datarev,
                        $cacherev,
                        $settingshash,
                        $data
                    );
                }
                $window = viewkey::window($course, self::CALENDAR_KEY, $timezone);
                self::persist_one(
                    $course->id,
                    $groupid,
                    'calgrid',
                    self::CALENDAR_KEY,
                    $timezone,
                    null,
                    $window,
                    $datarev,
                    $cacherev,
                    $settingshash,
                    calendar::grid_payload($course, $window['start'], $window['end'], $groupid)
                );
                self::persist_one(
                    $course->id,
                    $groupid,
                    'caltrend',
                    self::CALENDAR_KEY,
                    $timezone,
                    null,
                    $window,
                    $datarev,
                    $cacherev,
                    $settingshash,
                    calendar::daily_trend($course, $window['start'], $window['end'], $groupid)
                );
                self::persist_one(
                    $course->id,
                    $groupid,
                    'cohortmeta',
                    snapshot::NOWINDOW_ID,
                    $timezone,
                    null,
                    ['start' => 0, 'end' => 0],
                    $datarev,
                    $cacherev,
                    $settingshash,
                    cohorts::meta($course->id, $groupid)
                );
            } finally {
                snapshot::set_building(false);
            }

            course_revision::clear_dirty_if($course->id, $datarev);
            return true;
        } finally {
            $slot->release();
            $lock->release();
        }
    }

    /**
     * Whether {@see self::build_course()} builds this full viewkey. Only such a key may be queued as a
     * whole-course bundle rebuild: any other one (e.g. `matrix:last90`) has to be queued on its own,
     * or the bundle rebuild would never prepare it.
     *
     * @param string $fullkey Full "kind:id" viewkey, e.g. "matrix:last30".
     * @return bool
     */
    public static function bundle_builds(string $fullkey): bool {
        [$kind, $id] = array_pad(explode(':', $fullkey, 2), 2, '');
        return match ($kind) {
            'matrix' => in_array($id, self::MATRIX_KEYS, true),
            'findings' => in_array($id, self::FINDINGS_KEYS, true),
            'calgrid', 'caltrend' => $id === self::CALENDAR_KEY,
            'cohortmeta' => $id === snapshot::NOWINDOW_ID,
            default => false,
        };
    }

    /**
     * Recompute and persist exactly one full viewkey, under one compute slot + its single-flight key
     * lock (same bound as an inline web compute, {@see compute_guard::run()}). Shared by
     * {@see \local_datacurso_heatmap\task\snapshot_build_adhoc} (its `custom` mode, off-request) and
     * {@see snapshot::status()} (fix/pending-inline: one inline rebuild attempt per poll, on-request,
     * when a slot happens to be free) -- both need the EXACT same single-key rebuild semantics.
     *
     * @param \stdClass $course Course record.
     * @param int $groupid Group ID.
     * @param \DateTimeZone $timezone Explicit build timezone.
     * @param ?string $fullkey Full "kind:id" viewkey; a no-op (false) if malformed or missing.
     * @param string $lang Language for the findings variant (its `text` is localized).
     * @return ?bool True once persisted, false on a malformed/unrecognised key, null when every
     *      compute slot is busy or this exact key is already being computed elsewhere (the caller
     *      decides whether to requeue an adhoc retry or simply report "not ready yet").
     */
    public static function build_single_key(
        \stdClass $course,
        int $groupid,
        \DateTimeZone $timezone,
        ?string $fullkey,
        string $lang
    ): ?bool {
        if (!$fullkey || !str_contains($fullkey, ':')) {
            return false;
        }
        [$kind, $id] = explode(':', $fullkey, 2);

        if ($kind === 'cohortmeta') {
            $window = ['start' => 0, 'end' => 0];
        } else {
            try {
                $window = viewkey::window($course, $id, $timezone);
            } catch (\moodle_exception $exception) {
                return false;
            }
        }

        // Read datarev BEFORE computing (same rule as build_course()): a merge that lands mid-compute
        // must leave this row stale, never mislabelled fresh.
        course_revision::reset_cache();
        $crev = course_revision::get($course->id);
        $variant = snapshot::variant($kind, $timezone, $lang);

        $result = compute_guard::run(
            $course->id . ':' . $groupid . ':' . $fullkey . ':' . $variant,
            function () use ($kind, $course, $window, $groupid, $lang) {
                $previouslang = force_current_language($lang);
                snapshot::set_building(true);
                try {
                    return self::compute_one($kind, $course, $window, $groupid) ?? false;
                } finally {
                    snapshot::set_building(false);
                    force_current_language($previouslang);
                }
            }
        );
        if ($result === null) {
            // Every slot busy (or this exact key is already being computed elsewhere).
            return null;
        }
        if ($result === false) {
            return false;
        }

        snapshot::persist(
            $course->id,
            $groupid,
            $fullkey,
            $variant,
            $window['start'],
            $window['end'],
            (int) $crev->datarev,
            (int) $course->cacherev,
            snapshot::settings_hash(),
            $result
        );
        return true;
    }

    /**
     * Compute one kind's PERSISTED payload over an already-resolved window: the same shape
     * {@see snapshot::fetch()} stores for that kind (matrix = the whole {all,high,risk} bundle,
     * calgrid = the raw hourly payload), never a view-time rendering of it.
     *
     * @param string $kind One of 'matrix', 'findings', 'calgrid', 'caltrend', 'cohortmeta'.
     * @param \stdClass $course Course record.
     * @param array $window Resolved window.
     *      Shape: array{start:int,end:int}.
     * @param int $groupid Group ID.
     * @return ?array The computed data, or null for an unrecognized kind.
     */
    private static function compute_one(string $kind, \stdClass $course, array $window, int $groupid): ?array {
        switch ($kind) {
            case 'matrix':
                return report::matrix_bundle($course, $window['start'], $window['end'], $groupid);
            case 'findings':
                return findings::compute($course, $window['start'], $window['end'], $groupid);
            case 'calgrid':
                return calendar::grid_payload($course, $window['start'], $window['end'], $groupid);
            case 'caltrend':
                return calendar::daily_trend($course, $window['start'], $window['end'], $groupid);
            case 'cohortmeta':
                return cohorts::meta($course->id, $groupid);
            default:
                return null;
        }
    }

    /**
     * Persist one bundle key, refusing anything absurdly large rather than fatal (the builder never persists
     * anything over 1 MB).
     *
     * @param int $courseid Course ID.
     * @param int $groupid Group ID.
     * @param string $kind View kind.
     * @param string $id Relative viewkey id ('-' for the id-less cohortmeta key).
     * @param \DateTimeZone $timezone Explicit build timezone.
     * @param ?string $lang Current language, only meaningful for findings.
     * @param array $window The window this data was computed for.
     *      Shape: array{start:int,end:int}.
     * @param int $datarev Course datarev read at the start of the build.
     * @param int $cacherev Course cacherev read at the start of the build.
     * @param string $settingshash Current settings hash.
     * @param array $data Computed payload.
     * @return void
     */
    private static function persist_one(
        int $courseid,
        int $groupid,
        string $kind,
        string $id,
        \DateTimeZone $timezone,
        ?string $lang,
        array $window,
        int $datarev,
        int $cacherev,
        string $settingshash,
        array $data
    ): void {
        $variant = snapshot::variant($kind, $timezone, $lang);
        snapshot::persist(
            $courseid,
            $groupid,
            $kind . ':' . $id,
            $variant,
            $window['start'],
            $window['end'],
            $datarev,
            $cacherev,
            $settingshash,
            $data
        );
    }

    /**
     * Bounded cron prebuild stage, called from
     * {@see aggregator::run()}. Candidates are courses viewed within
     * {@see config::snapshot_keepdays()} that are either dirty or not built yet today, most-dirty
     * and most-recently-viewed first. Grade fingerprints are synced for those SAME candidates
     * first, so a grade-only change is picked up in the same pass it is detected in.
     *
     * @param int $deadline Unix timestamp; stop starting a new course's build at or after this.
     * @return int Number of courses built this call.
     */
    public static function run_stage(int $deadline): int {
        global $DB;
        if (!snapshot::available()) {
            return 0;
        }

        $keepfloor = time() - config::snapshot_keepdays() * DAYSECS;
        $todaystart = time() - (time() % DAYSECS);
        $candidates = $DB->get_records_select(
            'local_datacurso_heatmap_crev',
            'lastviewed >= :keepfloor AND (dirty = 1 OR lastbuilt < :todaystart)',
            ['keepfloor' => $keepfloor, 'todaystart' => $todaystart],
            'dirty DESC, lastviewed DESC'
        );
        if (!$candidates) {
            self::cleanup();
            return 0;
        }

        $courseids = array_map(fn($row) => (int) $row->courseid, array_values($candidates));
        // Availability: a course disabled after it was last viewed must
        // never be prebuilt, even though it is still a `crev` candidate.
        $courseids = availability::filter_courseids($courseids);
        if (!$courseids) {
            self::cleanup();
            return 0;
        }
        course_revision::sync_grade_fingerprints($courseids);

        $timezone = \core_date::get_user_timezone_object();
        $built = 0;
        foreach ($courseids as $courseid) {
            if (time() >= $deadline) {
                break;
            }
            $course = $DB->get_record('course', ['id' => $courseid]);
            if (!$course) {
                continue;
            }
            try {
                if (self::build_course($course, $timezone)) {
                    $built++;
                    course_failures::clear(course_failures::CALC_SNAP, (int) $courseid);
                } else if (!compute_guard::has_free_slot()) {
                    // Every slot is busy (web computes or adhoc builds): stop, the rest stays dirty
                    // for the next cron tick (design: "stops at the deadline or when no slot is free").
                    break;
                }
            } catch (\Throwable $e) {
                // One failing course must not stop the stage: it stays dirty (never cleared) and is
                // retried on the next run.
                mtrace('local_datacurso_heatmap: course ' . $courseid . ' failed: ' . $e->getMessage());
                course_failures::record_failure(course_failures::CALC_SNAP, (int) $courseid);
            }
        }

        self::cleanup();
        return $built;
    }

    /**
     * Purge custom-range rows older than {@see self::CUSTOM_ROW_MAX_AGE_DAYS}, and every teacher-view
     * row of a course not viewed for 2x {@see config::snapshot_keepdays()}.
     *
     * The institutional `inst:*` rows are left alone: they are built for courses no teacher opens
     * and are purged by {@see \local_datacurso_heatmap\local\institutional\builder} itself.
     *
     * @return void
     */
    private static function cleanup(): void {
        global $DB;
        $customcutoff = time() - self::CUSTOM_ROW_MAX_AGE_DAYS * DAYSECS;
        $DB->delete_records_select(
            'local_datacurso_heatmap_snap',
            $DB->sql_like('viewkey', ':pattern') . ' AND builtat < :cutoff',
            ['pattern' => '%:c:%', 'cutoff' => $customcutoff]
        );

        $stalefloor = time() - 2 * config::snapshot_keepdays() * DAYSECS;
        $staleids = $DB->get_fieldset_select(
            'local_datacurso_heatmap_crev',
            'courseid',
            'lastviewed < :stalefloor',
            ['stalefloor' => $stalefloor]
        );
        foreach (array_chunk($staleids, self::CLEANUP_CHUNK) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'stale');
            $DB->delete_records_select(
                'local_datacurso_heatmap_snap',
                "courseid $insql AND " . $DB->sql_like('viewkey', ':inst', true, true, true),
                $params + ['inst' => 'inst:%']
            );
        }
    }
}
