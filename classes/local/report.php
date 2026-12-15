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
 * Authorized, aggregate-only heatmap reporting.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class report {
    /**
     * @var int Max span (inclusive days) for the calendar + daily-trend chart. The weekly-averaged fallback mode is
     *     gone ({@see \local_datacurso_heatmap\local\calendar}),
     * so this is now a hard ceiling enforced by clamping (never throwing, see {@see self::date_filters()}),
     * not merely the point where the view used to switch rendering mode.
     */
    public const MAX_CALENDAR_RANGE_DAYS = 31;

    /** @var int Max span (inclusive days) for the course map and findings tabs. */
    public const MAX_STANDARD_RANGE_DAYS = 180;

    /** @var int Max span (inclusive days) per PERIOD for the before/after comparison. */
    public const MAX_COMPARE_RANGE_DAYS = 90;

    /**
     * @var int Shape version of a {@see self::matrix()} row. Bump snapshot::FORMAT along with it,
     * so persisted rows of an older shape are never served.
     */
    public const MATRIX_FORMAT = 5;

    /**
     * @var array<string,bool> Per-request memo of group scopes {@see self::require_group_scope()}
     * already allowed, keyed by "courseid:userid:groupid". Only ALLOWED scopes are memoized, so a
     * membership added mid-request (tests) is never denied from a stale entry.
     */
    private static array $groupscopememo = [];

    /**
     * Clear the per-request memos the report depends on: the allowed group scopes, the snapshot
     * layer's own statics (memo, available() memo, served registry) and course_revision's memo --
     * plain statics survive {@see \advanced_testcase::resetAfterTest()}, and course ids repeat
     * across tests.
     *
     * @return void
     */
    public static function reset_request_cache(): void {
        self::$groupscopememo = [];
        snapshot::reset_request_state();
        course_revision::reset_cache();
    }

    /**
     * Format a duration in seconds as a short human string, handling zero explicitly: core {@see format_time()}
     * returns the localized word for "just now" (en:
     * "now", es: "ahora") for 0 seconds, which reads as a timestamp ("this just happened"), not as
     * a genuine zero-length DURATION -- exactly the wrong meaning everywhere this plugin displays
     * an average/total ACTIVE TIME (course map cells, before/after compare, detail-panel cards,
     * cohort comparisons), where a true zero is a normal, real data point (e.g. a cohort that
     * technically "reached" an activity, per the reach/views signal, but the average active-time
     * signal for it rounds to zero), never "this just happened". Every call site in this plugin
     * that formats a DURATION (as opposed to an elapsed-since-an-instant lag, where "now" is the
     * correct reading -- see {@see \local_datacurso_heatmap\output\health_panel::format_lag()} and
     * `view.php`'s own freshness line) must go through this method instead of calling
     * {@see format_time()} directly.
     *
     * @param int $seconds Duration in seconds; a negative value is clamped to 0.
     * @return string Localized duration, or the explicit zero-duration string when $seconds <= 0.
     */
    public static function format_duration(int $seconds): string {
        return duration::format($seconds);
    }

    /**
     * Validate date-only inputs in the current user's timezone.
     *
     * A range
     * longer than $maxdays is never rejected -- it is CLAMPED to the last $maxdays days ending at
     * the requested "to" date, and the result says so via `clamped`/`requestedfrom`, so the caller
     * (view.php) can show a visible "Showing the last N days of the chosen range" notice instead
     * of a hard error. A genuinely malformed date, or `to` before `from`, is still rejected (those
     * are not "too long", they are not a valid range at all).
     *
     * @param string $from Inclusive ISO date; empty defaults to 30 days ago (or $maxdays ago if
     *                      shorter).
     * @param string $to Inclusive ISO date; empty defaults to today.
     * @param int $maxdays Longest span (inclusive days) this range is allowed to keep; a longer
     *                      request is clamped, ending at $to. One of
     *                      {@see self::MAX_CALENDAR_RANGE_DAYS}/{@see self::MAX_STANDARD_RANGE_DAYS}/
     *                      {@see self::MAX_COMPARE_RANGE_DAYS}, or another positive value for a
     *                      caller with its own bespoke ceiling.
     * @return array{from: string, to: string, start: int, end: int, clamped: bool,
     *               requestedfrom: string, maxdays: int} Normalized dates and half-open Unix
     *              timestamp interval; `requestedfrom` is the pre-clamp "from" the caller asked for
     *              (equal to `from` when `clamped` is false).
     */
    public static function date_filters(string $from = '', string $to = '', int $maxdays = self::MAX_STANDARD_RANGE_DAYS): array {
        $timezone = \core_date::get_user_timezone_object();
        $today = new \DateTimeImmutable('today', $timezone);
        $defaultspan = min(30, $maxdays);
        $from = $from === '' ? $today->modify('-' . ($defaultspan - 1) . ' days')->format('Y-m-d') : $from;
        $to = $to === '' ? $today->format('Y-m-d') : $to;
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $from, $timezone);
        $last = \DateTimeImmutable::createFromFormat('!Y-m-d', $to, $timezone);
        if (!$start || !$last || $start->format('Y-m-d') !== $from || $last->format('Y-m-d') !== $to) {
            throw new \moodle_exception('invaliddates', 'local_datacurso_heatmap');
        }
        if ($last < $start) {
            throw new \moodle_exception('invaliddates', 'local_datacurso_heatmap');
        }

        $requestedfrom = $from;
        $clamped = false;
        $spandays = $start->diff($last)->days + 1;
        if ($spandays > $maxdays) {
            $start = $last->modify('-' . ($maxdays - 1) . ' days');
            $from = $start->format('Y-m-d');
            $clamped = true;
        }

        return [
            'from' => $from,
            'to' => $to,
            'start' => $start->getTimestamp(),
            'end' => $last->modify('+1 day')->getTimestamp(),
            'clamped' => $clamped,
            'requestedfrom' => $requestedfrom,
            'maxdays' => $maxdays,
        ];
    }

    /**
     * The previous period of equal length immediately before the given range: used so the
     * Before/After comparison tab has a sensible default the very first time it is opened, instead
     * of showing only the "choose two ranges" validation error. Builds on
     * {@see self::date_filters()} for the actual timestamp/validation logic, so the default range
     * is guaranteed to be a valid, well-formed, non-overlapping range by construction (it ends the
     * day before the current range starts) -- never something that could itself trip
     * {@see self::validate_compare_ranges()}.
     *
     * @param string $from Current range's inclusive "from" date (already normalized ISO date).
     * @param string $to Current range's inclusive "to" date (already normalized ISO date).
     * @param int $maxdays Longest span (inclusive days) the compare-with period may keep
     *     ({@see self::MAX_COMPARE_RANGE_DAYS} per period); a current range
     *                      longer than this (already clamped upstream in the ordinary flow, but
     *                      defended here too) clamps the compare-with period to the same ceiling.
     * @return array Same shape as {@see self::date_filters()}: normalized dates and half-open
     *               Unix timestamp interval, for the equal-length period right before $from.
     */
    public static function default_compare_range(string $from, string $to, int $maxdays = self::MAX_COMPARE_RANGE_DAYS): array {
        $timezone = \core_date::get_user_timezone_object();
        $fromdate = \DateTimeImmutable::createFromFormat('!Y-m-d', $from, $timezone);
        $todate = \DateTimeImmutable::createFromFormat('!Y-m-d', $to, $timezone);
        $lengthdays = min($fromdate->diff($todate)->days + 1, $maxdays);
        $comparetodate = $fromdate->modify('-1 day');
        $comparefromdate = $comparetodate->modify('-' . ($lengthdays - 1) . ' days');
        return self::date_filters($comparefromdate->format('Y-m-d'), $comparetodate->format('Y-m-d'), $maxdays);
    }

    /**
     * Build the 4 fixed date-range presets offered as "Period" chips in the sidebar: "Last 7/30/90 days" plus
     * "Since the start of the course" (the course's own start date
     * through today), each already run through {@see self::date_filters()} so every preset is
     * guaranteed well-formed and within the tab maximum that method enforces. The caller (view.php)
     * marks a preset "active" by comparing its own `from`/`to` against the CURRENT request's
     * `from`/`to` -- there is no separate "which preset was picked" request parameter, since the
     * preset's own computed dates are exactly what the request already carries once a chip is
     * selected and the form auto-submits (spec item 1: "the server needs no new API").
     *
     * "Since the start of the course" is capped to the last $maxdays days (the same span
     * {@see self::date_filters()} itself allows for this tab) when the course is older than that: the
     * `capped` flag on that one preset lets the template explain the cap to the teacher, rather
     * than silently truncating history.
     *
     * @param \stdClass $course Course record (only `startdate` is read).
     * @param int $maxdays Longest span (inclusive days) any preset here may keep -- one of
     *                      {@see self::MAX_CALENDAR_RANGE_DAYS}/{@see self::MAX_STANDARD_RANGE_DAYS}/
     *                      {@see self::MAX_COMPARE_RANGE_DAYS}, per calling tab.
     * @return array{'7': array, '30': array, '90': array, 'all': array} Each entry is a
     *              {@see self::date_filters()} result, and the 'all' entry additionally carries a
     *              boolean `capped` key.
     */
    public static function period_presets(\stdClass $course, int $maxdays = self::MAX_STANDARD_RANGE_DAYS): array {
        $timezone = \core_date::get_user_timezone_object();
        $today = new \DateTimeImmutable('today', $timezone);
        $todaystr = $today->format('Y-m-d');

        $presets = [
            '7' => self::date_filters($today->modify('-6 days')->format('Y-m-d'), $todaystr, $maxdays),
            '30' => self::date_filters($today->modify('-29 days')->format('Y-m-d'), $todaystr, $maxdays),
            '90' => self::date_filters($today->modify('-89 days')->format('Y-m-d'), $todaystr, $maxdays),
        ];

        // A course with no real start date (startdate 0/unset, e.g. an old or badly-seeded course)
        // has no meaningful "since the course began" reference at all -- treating it as "starts
        // today" would silently collapse "Since the start of the course" to a useless single-day range, the exact
        // opposite of what a teacher asking for the whole course's history wants. Falling back to
        // the same $maxdays-day cap a genuinely long-running course gets is the safer, most-useful
        // default (spec: "if the course is longer, cap and say so" -- 0 already IS "longer" than
        // any real span this report can show in one range).
        $hasrealstart = !empty($course->startdate);
        $coursestartstr = $hasrealstart
            ? (new \DateTimeImmutable('@' . $course->startdate))->setTimezone($timezone)->format('Y-m-d')
            : $todaystr;
        $coursestart = \DateTimeImmutable::createFromFormat('!Y-m-d', $coursestartstr, $timezone);
        // A course that has not started yet has nothing before today: the shortcut shows only
        // today instead of an inverted range.
        if ($coursestart > $today) {
            $coursestart = $today;
            $coursestartstr = $todaystr;
        }
        $capped = !$hasrealstart || $coursestart->diff($today)->days > ($maxdays - 1);
        $allfrom = $capped ? $today->modify('-' . ($maxdays - 1) . ' days')->format('Y-m-d') : $coursestartstr;
        $presets['all'] = self::date_filters($allfrom, $todaystr, $maxdays) + ['capped' => $capped];

        return $presets;
    }

    /**
     * Resolve a group filter without allowing separate-groups access escalation.
     *
     * @param \stdClass $course Course record.
     * @param int $groupid Requested group ID; zero means the permitted default.
     * @return array Group choices, resolved group ID and restricted/empty flags.
     */
    public static function group_filter(\stdClass $course, int $groupid = 0): array {
        global $USER;
        $context = \context_course::instance($course->id);
        require_capability('local/datacurso_heatmap:viewreport', $context);
        $restricted = groups_get_course_groupmode($course) == SEPARATEGROUPS
            && !has_capability('moodle/site:accessallgroups', $context);
        $groups = groups_get_all_groups($course->id, $restricted ? $USER->id : 0);
        if ($groupid < 0 || ($groupid && !isset($groups[$groupid]))) {
            throw new \moodle_exception('invalidgroup', 'local_datacurso_heatmap');
        }
        if ($restricted && !$groupid && $groups) {
            $groupid = (int) array_key_first($groups);
        }
        return [
            'groups' => $groups,
            'groupid' => $groupid,
            'restricted' => $restricted,
            'empty' => $restricted && !$groups,
        ];
    }

    /**
     * Defensive group-scope guard for every aggregate primitive (report-export security fix).
     *
     * {@see self::group_filter()} resolves a separate-groups viewer without accessallgroups and
     * without any group membership to groupid 0 with `empty` set -- but group id 0 means "whole
     * course" to every primitive below, so a caller that forgot the `empty` flag leaked
     * course-wide aggregates. The primary guard is {@see view_state::group_empty()} (nothing is
     * fetched at all); this one makes the primitives themselves fail closed: a restricted viewer
     * asking for groupid 0, or anyone asking for a group they cannot see, gets
     * `errornogroupaccess` instead of data.
     *
     * Skipped while {@see snapshot::building()}: cron/adhoc builds compute the groupid 0 bundle on
     * purpose, persist it, and it is only ever served back through this same guard.
     *
     * @param \stdClass|int $course Course record (or id).
     * @param int $groupid Requested group id; 0 = whole course.
     * @return void
     * @throws \moodle_exception errornogroupaccess
     */
    public static function require_group_scope(\stdClass|int $course, int $groupid): void {
        global $USER;
        if (snapshot::building()) {
            return;
        }
        $courseid = is_int($course) ? $course : (int) $course->id;
        $key = $courseid . ':' . (int) $USER->id . ':' . $groupid;
        if (isset(self::$groupscopememo[$key])) {
            return;
        }
        if (is_int($course) || !isset($course->groupmode)) {
            $course = get_course($courseid);
        }
        $context = \context_course::instance($courseid);
        $restricted = groups_get_course_groupmode($course) == SEPARATEGROUPS
            && !has_capability('moodle/site:accessallgroups', $context);
        if ($groupid < 0 || ($groupid === 0 && $restricted)) {
            throw new \moodle_exception('errornogroupaccess', 'local_datacurso_heatmap');
        }
        if ($groupid > 0) {
            $groups = groups_get_all_groups($courseid, $restricted ? $USER->id : 0);
            if (!isset($groups[$groupid])) {
                throw new \moodle_exception('errornogroupaccess', 'local_datacurso_heatmap');
            }
        }
        self::$groupscopememo[$key] = true;
    }

    /**
     * Single cm-by-user matrix query backing the map/cohort UI. Group and cohort filters compose: the cohort
     * bucket is itself already computed over the group-filtered population
     * ({@see cohorts::compute()}), and the matrix query further intersects the two id sets before
     * ever touching the daily table.
     *
     * Userids are used only to build the trackable-population id list passed into SQL; they never
     * appear in the returned array. k-anonymity ({@see config::min_cohort_size()}) is enforced on
     * the final, filtered population size: a suppressed result carries the true count (for an
     * honest "fewer than N" message) but an empty `metrics` array.
     *
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Requested group ID; 0 = whole course.
     * @param string $cohort One of 'all', 'high', 'risk'.
     * @return array{population: int, suppressed: bool, metrics: array}
     */
    public static function matrix(\stdClass $course, int $start, int $end, int $groupid = 0, string $cohort = 'all'): array {
        if (!in_array($cohort, ['all', 'high', 'risk'], true)) {
            throw new \moodle_exception('invalidrequest', 'local_datacurso_heatmap');
        }
        if ($start < 0 || $end <= $start || ($end - $start) > 367 * DAYSECS) {
            throw new \moodle_exception('invaliddates', 'local_datacurso_heatmap');
        }
        self::require_group_scope($course, $groupid);

        // Every cohort is a slice of ONE bundle (a single daily scan), served by the snapshot layer.
        $bundle = self::matrix_bundle($course, $start, $end, $groupid);
        return $bundle[$cohort] ?? ['population' => 0, 'suppressed' => false, 'metrics' => []];
    }

    /**
     * The whole `{all, high, risk}` matrix bundle for one window, exactly what a `matrix:*`
     * snapshot row stores. {@see snapshot_builder} and
     * {@see \local_datacurso_heatmap\task\snapshot_build_adhoc} persist THIS (never
     * {@see self::matrix()}'s single-cohort slice), so every later cohort read hits the same row.
     *
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Requested group ID; 0 = whole course.
     * @return array{all: array, high: array, risk: array}
     */
    public static function matrix_bundle(\stdClass $course, int $start, int $end, int $groupid = 0): array {
        if ($start < 0 || $end <= $start || ($end - $start) > 367 * DAYSECS) {
            throw new \moodle_exception('invaliddates', 'local_datacurso_heatmap');
        }
        self::require_group_scope($course, $groupid);
        return snapshot::fetch(
            'matrix',
            $course,
            $start,
            $end,
            $groupid,
            fn() => self::matrix_bundle_uncached($course, $start, $end, $groupid)
        );
    }

    /**
     * The body of {@see self::matrix_bundle()}: ONE daily-table scan folds into all three cohort
     * variants at once.
     *
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Resolved group ID (0 = whole course).
     * @return array{all: array, high: array, risk: array} Each entry shaped like
     *      {@see self::matrix()}'s own return value.
     */
    private static function matrix_bundle_uncached(\stdClass $course, int $start, int $end, int $groupid): array {
        global $DB;

        $empty = ['population' => 0, 'suppressed' => false, 'metrics' => []];
        $floor = config::min_cohort_size();
        $trackable = population::trackable_userids($course->id, $groupid);

        // Each cohort, branch by branch: empty population -> $empty; under the k floor -> true
        // count, suppressed, no metrics; otherwise an active set to fold.
        $bundle = [];
        $activesets = [];
        $members = ['all' => $trackable];
        $buckets = cohorts::compute($course->id, $groupid);
        foreach (['high', 'risk'] as $name) {
            if (!$buckets['available']) {
                $bundle[$name] = $empty;
                continue;
            }
            $bucket = $buckets[$name];
            if ($bucket['suppressed']) {
                $bundle[$name] = ['population' => $bucket['count'], 'suppressed' => true, 'metrics' => []];
                continue;
            }
            if (!$bucket['userids']) {
                $bundle[$name] = $empty;
                continue;
            }
            $members[$name] = array_values(array_intersect($trackable, $bucket['userids']));
        }
        foreach ($members as $name => $userids) {
            if (!$userids) {
                $bundle[$name] = $empty;
            } else if (count($userids) < $floor) {
                $bundle[$name] = ['population' => count($userids), 'suppressed' => true, 'metrics' => []];
            } else {
                $bundle[$name] = ['population' => count($userids), 'suppressed' => false, 'metrics' => []];
                $activesets[$name] = array_flip($userids);
            }
        }
        // Stable key order regardless of which branch filled each cohort first.
        $bundle = ['all' => $bundle['all'], 'high' => $bundle['high'], 'risk' => $bundle['risk']];
        if (!$activesets) {
            return $bundle;
        }

        foreach (self::compute_matrix_multi($course, $start, $end, $activesets) as $name => $metrics) {
            $bundle[$name]['metrics'] = $metrics;
        }
        return $bundle;
    }

    /**
     * ONE daily-table scan, folded into every active set's own per-cmid metrics.
     *
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param array $sets Set name => userid-keyed hash set.
     *      Shape: array<string,array<int,int>>.
     * @return array<string,array> Set name => per-cmid metrics, same shape as {@see self::fold_matrix_rows_multi()}.
     */
    private static function compute_matrix_multi(\stdClass $course, int $start, int $end, array $sets): array {
        global $DB;
        $params = ['courseid' => $course->id, 'end' => $end, 'periodstart' => $start - DAYSECS];
        $sql = "SELECT cmid, userid,
                       SUM(clicks) AS clicks,
                       SUM(seconds) AS seconds,
                       MAX(maxscroll) AS maxscroll,
                       SUM(views) AS views,
                       SUM(rageclicks) AS rageclicks,
                       SUM(deadclicks) AS deadclicks
                  FROM {local_datacurso_heatmap_daily}
                 WHERE courseid = :courseid AND day < :end AND day > :periodstart
              GROUP BY cmid, userid";
        $modinfo = get_fast_modinfo($course);
        $recordset = $DB->get_recordset_sql($sql, $params);
        $result = self::fold_matrix_rows_multi($recordset, $modinfo, true, $sets);
        $recordset->close();
        foreach (self::compute_chapters_multi($course, $modinfo, $params, $sets) as $name => $bycm) {
            foreach ($bycm as $cmid => $chapters) {
                if (isset($result[$name][$cmid])) {
                    $result[$name][$cmid]['chapters'] = $chapters;
                }
            }
        }
        return array_map(fn(array $metrics): array => self::finalize_metrics($metrics), $result);
    }

    /**
     * Per book chapter figures of every active set, from the daily rows that carry a chapter.
     *
     * Per chapter: the total active seconds, `readers` (students the tracker measured on it, the
     * denominator of its average time), and the median of the per-student deepest scroll with
     * `scrollreach`, the number of students it is the median of.
     *
     * @param \stdClass $course Course record.
     * @param \course_modinfo $modinfo Course module info, used only to drop stale cmids.
     * @param array $params Window parameters of {@see self::compute_matrix_multi()}'s query.
     * @param array $sets Set name => userid-keyed hash set.
     *      Shape: array<string,array<int,int>>.
     * @return array Set name => cmid => chapter id => figures.
     */
    private static function compute_chapters_multi(\stdClass $course, \course_modinfo $modinfo, array $params, array $sets): array {
        global $DB;
        $recordset = $DB->get_recordset_sql(
            "SELECT cmid, chapterid, userid, SUM(seconds) AS seconds, MAX(maxscroll) AS maxscroll
               FROM {local_datacurso_heatmap_daily}
              WHERE courseid = :courseid AND day < :end AND day > :periodstart AND chapterid > 0
           GROUP BY cmid, chapterid, userid",
            $params
        );
        $result = array_fill_keys(array_keys($sets), []);
        foreach ($recordset as $record) {
            $cmid = (int) $record->cmid;
            if (!isset($modinfo->cms[$cmid])) {
                continue;
            }
            $seconds = (float) $record->seconds;
            $scroll = (float) $record->maxscroll;
            foreach ($sets as $name => $set) {
                if (!isset($set[(int) $record->userid])) {
                    continue;
                }
                $entry = $result[$name][$cmid][(int) $record->chapterid] ??
                    ['seconds' => 0.0, 'readers' => 0, 'scrollsamples' => []];
                $entry['seconds'] += $seconds;
                $entry['readers'] += ($seconds > 0 || $scroll > 0) ? 1 : 0;
                if ($scroll > 0) {
                    $entry['scrollsamples'][] = $scroll;
                }
                $result[$name][$cmid][(int) $record->chapterid] = $entry;
            }
        }
        $recordset->close();
        foreach ($result as $name => $bycm) {
            foreach ($bycm as $cmid => $chapters) {
                ksort($chapters);
                foreach ($chapters as $chapterid => $entry) {
                    $chapters[$chapterid] = ['seconds' => $entry['seconds'], 'readers' => $entry['readers'],
                        'scroll' => self::median($entry['scrollsamples']), 'scrollreach' => count($entry['scrollsamples'])];
                }
                $result[$name][$cmid] = $chapters;
            }
        }
        return $result;
    }

    /**
     * The median of some numbers, 0.0 when there are none.
     *
     * @param float[] $samples Numbers, in any order.
     * @return float
     */
    private static function median(array $samples): float {
        sort($samples);
        $count = count($samples);
        if (!$count) {
            return 0.0;
        }
        $middle = intdiv($count, 2);
        return (float) ($count % 2 ? $samples[$middle] : ($samples[$middle - 1] + $samples[$middle]) / 2);
    }

    /**
     * Fold (cmid, userid) grain records into per-set, per-cmid metrics in a SINGLE pass, skipping a
     * cmid no longer present in modinfo and any userid outside a set.
     *
     * @param iterable $records Rows with cmid, userid, clicks, seconds, maxscroll, views, rageclicks, deadclicks.
     * @param \course_modinfo $modinfo Course module info, used only to drop stale cmids.
     * @param bool $hasfrustration Whether rageclicks/deadclicks columns carry real data.
     * @param array $sets Set name => userid-keyed hash set.
     *      Shape: array<string,array<int,int>>.
     * @param array $seed Existing per-set, per-cmid metrics to accumulate into, for
     *      callers folding several chunked recordsets (a disjoint userid chunk each) into one result.
     *      Shape: array<string,array>.
     * @return array<string,array> Set name => per-cmid metrics.
     */
    private static function fold_matrix_rows_multi(
        iterable $records,
        \course_modinfo $modinfo,
        bool $hasfrustration,
        array $sets,
        array $seed = []
    ): array {
        $result = $seed ?: array_fill_keys(array_keys($sets), []);
        foreach ($records as $record) {
            $cmid = (int) $record->cmid;
            // A cmid gone from modinfo is dropped, and so is the course page (cmid 0): the browser
            // tracker only runs on activity pages, so it is never a row of the report.
            if (!isset($modinfo->cms[$cmid])) {
                continue;
            }
            $userid = (int) $record->userid;
            $frustration = $hasfrustration ? ((int) $record->rageclicks + (int) $record->deadclicks) : 0;
            foreach ($sets as $name => $set) {
                if (isset($set[$userid])) {
                    $result[$name][$cmid] = self::add_record_to_metrics(
                        $result[$name][$cmid] ?? self::empty_metrics(),
                        $record,
                        $frustration
                    );
                }
            }
        }
        return $result;
    }

    /**
     * Whether the browser tracker measured a student on an activity at all.
     *
     * Time, clicks, scroll and frustration only come from the tracker; a logstore view alone
     * does not (a file or link opens without the tracker ever running), so a view-only student
     * has no measured time and must not pull an average time down.
     *
     * @param float $seconds Active seconds.
     * @param int $clicks Clicks.
     * @param float $maxscroll Deepest scroll.
     * @param int $frustration Rage plus dead clicks.
     * @return bool
     */
    private static function tracker_measured(float $seconds, int $clicks, float $maxscroll, int $frustration): bool {
        return $seconds > 0 || $clicks > 0 || $maxscroll > 0 || $frustration > 0;
    }

    /**
     * A zeroed per-cmid metrics entry, the shape {@see self::fold_matrix_rows_multi()} accumulates into.
     *
     * `timereach` counts the students the browser tracker actually measured
     * ({@see self::tracker_measured()}): the only valid denominator for an average time.
     * `frustrated` counts the students with at least one rage or dead click.
     *
     * @return array{views: int, seconds: float, scroll: float, clicks: int, frustration: int,
     *      reach: int, timereach: int, frustrationreach: int, frustrated: int}
     */
    private static function empty_metrics(): array {
        return ['views' => 0, 'seconds' => 0.0, 'scroll' => 0.0, 'scrollsamples' => [], 'clicks' => 0,
            'frustration' => 0, 'reach' => 0, 'timereach' => 0, 'frustrationreach' => 0, 'frustrated' => 0];
    }

    /**
     * Turn folded per-cmid metrics into their final shape: `scroll` becomes the median of the
     * per-student deepest scroll (a typical reader, not the single deepest one) and
     * `scrollreach` the number of students with a scroll reading. The raw samples are dropped so
     * cached and persisted payloads stay small.
     *
     * @param array $metrics Per-cmid metrics from a fold.
     *      Shape: array<int, array>.
     * @return array<int, array> The same metrics, finalized.
     */
    private static function finalize_metrics(array $metrics): array {
        foreach ($metrics as $cmid => $entry) {
            $samples = $entry['scrollsamples'] ?? [];
            unset($entry['scrollsamples']);
            $entry['scroll'] = self::median($samples);
            $entry['scrollreach'] = count($samples);
            $metrics[$cmid] = $entry;
        }
        return $metrics;
    }

    /**
     * Add one (cmid, userid) grain record to a per-cmid metrics entry.
     *
     * @param array $entry Entry from {@see self::empty_metrics()} or a previous call.
     * @param \stdClass $record Row with views, seconds, clicks and maxscroll.
     * @param int $frustration Rage plus dead clicks of this record (0 when not captured).
     * @return array The updated entry.
     */
    private static function add_record_to_metrics(array $entry, \stdClass $record, int $frustration): array {
        $views = (int) $record->views;
        $seconds = (float) $record->seconds;
        $clicks = (int) $record->clicks;
        $hasactivity = $views > 0 || $seconds > 0 || $clicks > 0;
        $entry['views'] += $views;
        $entry['seconds'] += $seconds;
        if ((float) $record->maxscroll > 0) {
            $entry['scrollsamples'][] = (float) $record->maxscroll;
        }
        $entry['clicks'] += $clicks;
        $entry['frustration'] += $frustration;
        $entry['reach'] += $hasactivity ? 1 : 0;
        $entry['timereach'] += self::tracker_measured($seconds, $clicks, (float) $record->maxscroll, $frustration) ? 1 : 0;
        $entry['frustrationreach'] += ($hasactivity || $frustration > 0) ? 1 : 0;
        $entry['frustrated'] += $frustration > 0 ? 1 : 0;
        return $entry;
    }

    /**
     * Validate a before/after comparison's two ranges: each range must itself be non-empty (end
     * after start), and the two ranges (treated as half-open [start, end) intervals, consistent
     * with every other range in this class) must not overlap. Called before any aggregation query
     * runs.
     *
     * @param array $rangea First range.
     *      Shape: array{start:int,end:int}.
     * @param array $rangeb Second range.
     *      Shape: array{start:int,end:int}.
     * @return void
     * @throws \moodle_exception If either range is invalid or the two ranges overlap.
     */
    public static function validate_compare_ranges(array $rangea, array $rangeb): void {
        if ($rangea['end'] <= $rangea['start'] || $rangeb['end'] <= $rangeb['start']) {
            throw new \moodle_exception('invalidcomparerange', 'local_datacurso_heatmap');
        }
        // Half-open intervals overlap iff each starts before the other ends.
        if ($rangea['start'] < $rangeb['end'] && $rangeb['start'] < $rangea['end']) {
            throw new \moodle_exception('invalidcomparerange', 'local_datacurso_heatmap');
        }
    }

    /**
     * Before/after comparison: two independently cached {@see self::matrix()} calls
     * side by side, folded into a per-cm delta (absolute views/seconds and percentage-point reach
     * share) so the UI never has to re-derive it. Each range's own k-anonymity suppression
     * ({@see self::matrix()}) is preserved as-is on `before`/`after`; a cmid present in only one
     * side's `metrics` is treated as zero on the other side for the delta, not skipped, so an
     * activity that only existed/had data in one period still shows a directional delta.
     *
     * @param \stdClass $course Course record.
     * @param array $rangea Earlier range ("before").
     *      Shape: array{start:int,end:int}.
     * @param array $rangeb Later range ("after").
     *      Shape: array{start:int,end:int}.
     * @param int $groupid Requested group ID; 0 = whole course.
     * @param string $cohort One of 'all', 'high', 'risk'.
     * @return array{before: array, after: array, rows: array, beforeempty: bool, afterempty: bool,
     *      ranges: array{before: array, after: array}}
     *      `beforeempty` / `afterempty` say a period has no students or no activity figures: its deltas
     *      would only be growth from (or a fall to) 0 %, so callers must not present them.
     *      `ranges` are the two periods as asked, so a message can name their dates.
     */
    public static function compare(
        \stdClass $course,
        array $rangea,
        array $rangeb,
        int $groupid = 0,
        string $cohort = 'all',
    ): array {
        self::validate_compare_ranges($rangea, $rangeb);
        self::defer_cold_pair($course, $rangea, $rangeb, $groupid);

        $before = self::matrix($course, $rangea['start'], $rangea['end'], $groupid, $cohort);
        $after = self::matrix($course, $rangeb['start'], $rangeb['end'], $groupid, $cohort);

        $rows = [];
        if (!$before['suppressed'] && !$after['suppressed']) {
            $cmids = array_unique(array_merge(array_keys($before['metrics']), array_keys($after['metrics'])));
            foreach ($cmids as $cmid) {
                $rowbefore = $before['metrics'][$cmid] ?? null;
                $rowafter = $after['metrics'][$cmid] ?? null;
                $rows[$cmid] = [
                    'before' => $rowbefore,
                    'after' => $rowafter,
                    'deltaviews' => ($rowafter['views'] ?? 0) - ($rowbefore['views'] ?? 0),
                    'deltaseconds' => ($rowafter['seconds'] ?? 0.0) - ($rowbefore['seconds'] ?? 0.0),
                    'deltareachpp' => self::reach_share((int) ($rowafter['reach'] ?? 0), $after['population'])
                        - self::reach_share((int) ($rowbefore['reach'] ?? 0), $before['population']),
                ];
            }
        }

        return [
            'before' => $before,
            'after' => $after,
            'rows' => $rows,
            'beforeempty' => self::period_empty($before),
            'afterempty' => self::period_empty($after),
            'ranges' => ['before' => $rangea, 'after' => $rangeb],
        ];
    }

    /**
     * Whether a period of a comparison has nothing to compare with: no students, or no activity
     * figures at all. A period hidden for privacy is not "empty": it is suppressed.
     *
     * @param array $side {@see self::matrix()} result of the period.
     * @return bool True when the period has no population or no metrics.
     */
    private static function period_empty(array $side): bool {
        if (!empty($side['suppressed'])) {
            return false;
        }
        return (int) ($side['population'] ?? 0) <= 0 || empty($side['metrics']);
    }

    /**
     * A two-period read (the before/after comparison, its trend findings) on a course where neither
     * period is prepared yet: computing both in the request costs two full matrices, seconds on a
     * large course. When a period has more daily rows than {@see config::pair_inline_max_rows()},
     * both are queued for the background build and the read answers "pending" right away. With
     * either period prepared, or both small, nothing is deferred: the figures are computed exactly
     * as before, in the request.
     *
     * @param \stdClass $course Course record.
     * @param array $rangea One period.
     *      Shape: array{start:int,end:int}.
     * @param array $rangeb The other period.
     *      Shape: array{start:int,end:int}.
     * @param int $groupid Requested group ID; 0 = whole course.
     * @return void
     * @throws snapshot_pending When both periods were queued for the background build.
     */
    public static function defer_cold_pair(\stdClass $course, array $rangea, array $rangeb, int $groupid): void {
        foreach ([$rangea, $rangeb] as $range) {
            if ($range['start'] < 0 || $range['end'] <= $range['start'] || ($range['end'] - $range['start']) > 367 * DAYSECS) {
                // Invalid dates: the matrix read reports them.
                return;
            }
        }
        self::require_group_scope($course, $groupid);
        $missinga = snapshot::missing('matrix', $course, $rangea['start'], $rangea['end'], $groupid);
        if (!$missinga || !snapshot::missing('matrix', $course, $rangeb['start'], $rangeb['end'], $groupid)) {
            return;
        }
        $limit = config::pair_inline_max_rows();
        if (!self::daily_rows_over($course, $rangea, $limit) && !self::daily_rows_over($course, $rangeb, $limit)) {
            return;
        }
        $keys = [];
        foreach ([$rangea, $rangeb] as $range) {
            $keys[] = snapshot::queue('matrix', $course, $range['start'], $range['end'], $groupid);
        }
        throw new snapshot_pending(array_values(array_unique($keys)));
    }

    /**
     * Whether a period has more than $limit daily rows of the course, the rows a matrix of it reads
     * (same filter as {@see self::compute_matrix_multi()}). Reads at most $limit + 1 index entries.
     *
     * @param \stdClass $course Course record.
     * @param array $range Period.
     *      Shape: array{start:int,end:int}.
     * @param int $limit Row limit.
     * @return bool
     */
    private static function daily_rows_over(\stdClass $course, array $range, int $limit): bool {
        global $DB;
        $rows = $DB->get_records_sql(
            "SELECT id
               FROM {local_datacurso_heatmap_daily}
              WHERE courseid = :courseid AND day < :end AND day > :periodstart",
            ['courseid' => $course->id, 'end' => $range['end'], 'periodstart' => $range['start'] - DAYSECS],
            $limit,
            1
        );
        return (bool) $rows;
    }

    /**
     * The period of equal length (in whole days of the viewer's time zone) ending where the given
     * one starts, so a period across a clock change still starts at midnight.
     *
     * @param int $start Inclusive start of the period.
     * @param int $end Exclusive end of the period.
     * @return array{start: int, end: int}
     */
    public static function previous_period(int $start, int $end): array {
        $days = max(1, (int) round(($end - $start) / DAYSECS));
        $from = (new \DateTimeImmutable('@' . $start))->setTimezone(\core_date::get_user_timezone_object());
        return ['start' => $from->modify('-' . $days . ' days')->getTimestamp(), 'end' => $start];
    }

    /**
     * The reach share of a population: the one formula every reach percentage uses, unrounded and
     * clamped to 0-100, 0 without a population.
     *
     * @param int $reach Students reached.
     * @param int $population Trackable/cohort population.
     * @return float Reach share, 0-100.
     */
    public static function reach_share(int $reach, int $population): float {
        if ($population <= 0) {
            return 0.0;
        }
        return (float) min(100, $reach / $population * 100);
    }
}
