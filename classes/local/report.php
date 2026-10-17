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
     * @var int Shape version of a {@see self::matrix()} row: part of every matrix cache key, so
     * cached rows of an older shape are never served. Bump snapshot::FORMAT along with it.
     */
    public const MATRIX_FORMAT = 4;

    /**
     * @var array<string,array> Per-request memoization of {@see self::matrix()} results, keyed by
     * the exact same cache key {@see self::matrix()} uses for the MUC `reportdata` cache (course,
     * range, group, cohort, aggrevision) -- so it never needs its own invalidation logic, it simply
     * stops matching once new data has been merged, same as the MUC cache it sits in front of.
     *
     * matrix() is called several times per page render (course map, before/after compare, prior-
     * period findings, cohort findings), each time with identical arguments for a given render:
     * this avoids paying even a warm-cache backend round trip (APCu/Redis) more than once per
     * distinct (course, range, group, cohort) tuple in a single request (perf P0).
     *
     * Reset explicitly by {@see self::reset_request_cache()}, same convention as
     * {@see population::reset_cache()}: a process-lifetime static with no automatic per-PHPUnit-test
     * invalidation, since {@see \advanced_testcase::resetAfterTest()}'s DB rollback and MUC purge do
     * not touch plain PHP statics.
     */
    private static array $matrixcache = [];

    /**
     * @var array<string,bool> Per-request memo of group scopes {@see self::require_group_scope()}
     * already allowed, keyed by "courseid:userid:groupid". Only ALLOWED scopes are memoized, so a
     * membership added mid-request (tests) is never denied from a stale entry.
     */
    private static array $groupscopememo = [];

    /**
     * Clear the per-request matrix() memoization (perf P0), so the next call recomputes from the
     * MUC cache or the daily table. Call this wherever {@see population::reset_cache()} is already
     * called in tests, and after anything that changes aggregated data mid-request (there is no
     * such call site today; {@see \local_datacurso_heatmap\local\aggregator::run()} runs in its own
     * request/task).
     *
     * Report-snapshots: also clears the snapshot layer's own per-request statics (memo, available()
     * memo, served registry) and course_revision's memo -- plain statics survive
     * {@see \advanced_testcase::resetAfterTest()}, and course ids repeat across tests.
     *
     * @return void
     */
    public static function reset_request_cache(): void {
        self::$matrixcache = [];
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
        if ($seconds <= 0) {
            return get_string('duration:zero', 'local_datacurso_heatmap');
        }
        return format_time($seconds);
    }

    /**
     * Validate date-only inputs in the current user's timezone.
     *
     * A range
     * longer than $maxdays is never rejected -- it is CLAMPED to the last $maxdays days ending at
     * the requested "to" date, and the result says so via `clamped`/`requestedfrom`, so the caller
     * (view.php) can show a visible "Mostrando los últimos N días del rango elegido" notice instead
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
     * @param int $maxdays Longest span (inclusive days) the compare-with period may keep ({@see
     *     self::MAX_COMPARE_RANGE_DAYS} per period); a current range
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
     * Build the 4 fixed date-range presets offered as "Periodo" chips in the sidebar: "Últimos 7/30/90 días" plus
     * "Todo el curso" (the course's own start date
     * through today), each already run through {@see self::date_filters()} so every preset is
     * guaranteed well-formed and within the 366-day span that method enforces. The caller (view.php)
     * marks a preset "active" by comparing its own `from`/`to` against the CURRENT request's
     * `from`/`to` -- there is no separate "which preset was picked" request parameter, since the
     * preset's own computed dates are exactly what the request already carries once a chip is
     * selected and the form auto-submits (spec item 1: "the server needs no new API").
     *
     * "Todo el curso" is capped to the last $maxdays days (the same span {@see
     * self::date_filters()} itself allows for this tab) when the course is older than that: the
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
        // today" would silently collapse "Todo el curso" to a useless single-day range, the exact
        // opposite of what a teacher asking for the whole course's history wants. Falling back to
        // the same $maxdays-day cap a genuinely long-running course gets is the safer, most-useful
        // default (spec: "if the course is longer, cap and say so" -- 0 already IS "longer" than
        // any real span this report can show in one range).
        $hasrealstart = !empty($course->startdate);
        $coursestartstr = $hasrealstart
            ? (new \DateTimeImmutable('@' . $course->startdate))->setTimezone($timezone)->format('Y-m-d')
            : $todaystr;
        $coursestart = \DateTimeImmutable::createFromFormat('!Y-m-d', $coursestartstr, $timezone);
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
     * Fetch aggregate values only, never identities or arbitrary stored selectors.
     *
     * Reads exclusively from {@see \local_datacurso_heatmap_daily} (never raw events or the
     * logstore) restricted to the trackable population (never a viewreport holder's own
     * course-module views), and caches the result keyed by every input that can change it plus the
     * aggregation revision: a cache hit therefore never needs to be invalidated explicitly, it
     * simply stops matching once new data has been merged.
     *
     * Pre-upgrade fallback: on a live site not yet upgraded to the daily-aggregate schema, the
     * daily table (and the `state` row backing `aggrevision`) do not exist. Rather than fatal, this
     * falls back to the original raw-log query, uncached — see
     * {@see self::compute_data_from_raw_logs()}. The matching guard lives in
     * {@see \local_datacurso_heatmap\local\aggregator::run()} and
     * {@see \local_datacurso_heatmap\task\purge_logs}: none of the three assume the new schema
     * exists before the site is upgraded.
     *
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Requested group ID.
     * @return array Module metrics and separate course-page metrics.
     */
    public static function get_data(\stdClass $course, int $start, int $end, int $groupid = 0): array {
        global $DB;
        $filter = self::group_filter($course, $groupid);
        if ($start < 0 || $end <= $start || ($end - $start) > 367 * DAYSECS) {
            throw new \moodle_exception('invaliddates', 'local_datacurso_heatmap');
        }
        $empty = [
            'modules' => [],
            'page' => ['clicks' => 0, 'seconds' => 0.0, 'scroll' => 0.0],
            'totalclicks' => 0,
            'totalseconds' => 0.0,
        ];
        if ($filter['empty']) {
            return $empty;
        }

        if (!$DB->get_manager()->table_exists('local_datacurso_heatmap_daily')) {
            return self::compute_data_from_raw_logs($course, $start, $end, $filter['groupid'], $empty);
        }

        $cache = \cache::make('local_datacurso_heatmap', 'reportdata');
        $cachekey = sha1(json_encode([
            $course->id, $start, $end, $filter['groupid'], state::get('aggrevision', 0),
        ]));
        $cached = $cache->get($cachekey);
        if ($cached !== false) {
            return $cached;
        }

        $data = self::compute_data($course, $start, $end, $filter['groupid'], $empty);
        $cache->set($cachekey, $data);
        return $data;
    }

    /**
     * Aggregate daily rows for the trackable population into the report's output shape.
     *
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Resolved group ID (0 = whole course).
     * @param array $empty Zero-valued output shape to build on.
     * @return array Module metrics and separate course-page metrics.
     */
    private static function compute_data(\stdClass $course, int $start, int $end, int $groupid, array $empty): array {
        global $DB;

        $trackable = population::trackable_userids($course->id, $groupid);
        if (!$trackable) {
            return $empty;
        }
        $trackableset = array_flip($trackable);

        // Deliberately NO `userid IN (...)` here (previously hundreds of ids) -- with a handful of
        // course/day-range predicates and hundreds of literal userids in the IN-list, MariaDB's
        // optimizer sometimes preferred the single-column `userid` FK-support index over the
        // (courseid, day) / (courseid, day, cmid, userid) index, turning a sub-second query into a
        // 20+ second one. Filtering by courseid + day range only keeps the WHERE clause cheap and
        // index-friendly regardless of population size, and the trackable-population intersection
        // happens here in PHP instead, against a hash set built once above -- exactly the same
        // population::trackable_userids() population this query filtered in SQL before, just
        // applied after the fact.
        //
        // GROUP BY cmid, userid (rather than cmid alone) is required to make that PHP-side filter
        // possible: a per-cmid-only SQL aggregate would already have summed in every course
        // enrolment's activity, including a viewreport holder's own course-module views this method
        // must never surface, before this method ever saw a userid to filter on.
        $params = [
            'courseid' => $course->id,
            'end' => $end,
            // A daily row's `day` is a UTC-midnight boundary; a row overlaps the requested window
            // whenever its [day, day+DAYSECS) range intersects [start, end). Comparing against
            // start - DAYSECS instead of start alone is deliberately generous by up to one day at
            // the early edge, accepted as the cost of storing UTC days against a caller-timezone
            // range, rather than risk silently dropping a day that does overlap.
            'periodstart' => $start - DAYSECS,
        ];
        $sql = "SELECT cmid, userid,
                       SUM(clicks) AS clicks,
                       SUM(seconds) AS seconds,
                       MAX(maxscroll) AS maxscroll
                  FROM {local_datacurso_heatmap_daily}
                 WHERE courseid = :courseid AND day < :end AND day > :periodstart
              GROUP BY cmid, userid";
        // Note: get_recordset_sql(), not get_records_sql(): the latter keys its return array by the first
        // selected column ("cmid"), which is not unique here (grouped by cmid AND userid) -- same
        // bugfix already applied to compute_matrix() below.
        $recordset = $DB->get_recordset_sql($sql, $params);

        $data = $empty;
        $bycm = [];
        foreach ($recordset as $record) {
            if (!isset($trackableset[(int) $record->userid])) {
                continue;
            }
            $cmid = (int) $record->cmid;
            if (!isset($bycm[$cmid])) {
                $bycm[$cmid] = ['clicks' => 0, 'seconds' => 0.0, 'scroll' => 0.0];
            }
            $bycm[$cmid]['clicks'] += (int) $record->clicks;
            $bycm[$cmid]['seconds'] += (float) $record->seconds;
            $bycm[$cmid]['scroll'] = max($bycm[$cmid]['scroll'], (float) $record->maxscroll);
        }
        $recordset->close();

        $modinfo = get_fast_modinfo($course);
        foreach ($bycm as $cmid => $metric) {
            if ($cmid) {
                if (!isset($modinfo->cms[$cmid]) || !$modinfo->cms[$cmid]->uservisible) {
                    continue;
                }
                $data['modules'][] = ['cmid' => $cmid] + $metric;
            } else {
                $data['page'] = $metric;
            }
            $data['totalclicks'] += $metric['clicks'];
            $data['totalseconds'] += $metric['seconds'];
        }
        return $data;
    }

    /**
     * Pre-upgrade fallback: aggregate directly from raw interaction logs, exactly as this method
     * did before the migration to the daily table. Never cached (there is no `aggrevision` to key
     * on without the `state` table), and never restricted to the trackable population by
     * {@see population::trackable_userids()} (that class's own SQL does not depend on this
     * plugin's schema, so it would work, but keeping this path byte-for-byte the original
     * pre-migration behavior avoids introducing an untested combination on a live,
     * not-yet-upgraded site).
     *
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Resolved group ID (0 = whole course).
     * @param array $empty Zero-valued output shape to build on.
     * @return array Module metrics and separate course-page metrics.
     */
    private static function compute_data_from_raw_logs(
        \stdClass $course,
        int $start,
        int $end,
        int $groupid,
        array $empty
    ): array {
        global $DB;

        $params = ['courseid' => $course->id, 'starttime' => $start, 'endtime' => $end];
        $groupwhere = '';
        if ($groupid) {
            // EXISTS avoids multiplication when a learner belongs to several groups.
            $groupwhere = ' AND EXISTS (SELECT 1 FROM {groups_members} gm
                                        WHERE gm.userid = l.userid AND gm.groupid = :groupid)';
            $params['groupid'] = $groupid;
        }
        $sql = "SELECT COALESCE(l.cmid, 0) AS cmid,
                       SUM(CASE WHEN l.event_type = 'click' THEN 1 ELSE 0 END) AS clicks,
                       SUM(CASE WHEN l.event_type = 'time' THEN l.value ELSE 0 END) AS seconds,
                       MAX(CASE WHEN l.event_type = 'scroll' THEN l.value ELSE 0 END) AS scroll
                  FROM {local_datacurso_heatmap_logs} l
             LEFT JOIN {course_modules} cm ON cm.id = l.cmid AND cm.course = l.courseid
                 WHERE l.courseid = :courseid AND l.timecreated >= :starttime AND l.timecreated < :endtime
                       AND (l.cmid IS NULL OR cm.id IS NOT NULL) $groupwhere
              GROUP BY COALESCE(l.cmid, 0)";
        $records = $DB->get_records_sql($sql, $params);

        $data = $empty;
        $modinfo = get_fast_modinfo($course);
        foreach ($records as $record) {
            $cmid = (int) $record->cmid;
            $metric = [
                'clicks' => (int) $record->clicks,
                'seconds' => (float) $record->seconds,
                'scroll' => (float) $record->scroll,
            ];
            if ($cmid) {
                if (!isset($modinfo->cms[$cmid]) || !$modinfo->cms[$cmid]->uservisible) {
                    continue;
                }
                $data['modules'][] = ['cmid' => $cmid] + $metric;
            } else {
                $data['page'] = $metric;
            }
            $data['totalclicks'] += $metric['clicks'];
            $data['totalseconds'] += $metric['seconds'];
        }
        return $data;
    }

    /**
     * Single cm-by-user matrix query backing the map/cohort UI: a separate entry point from
     * {@see self::get_data()} (whose differently-shaped output is kept unchanged for backwards
     * compatibility with any earlier call site). Group and cohort filters compose: the cohort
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

        // On a live site before the snapshot schema exists, or with the kill switch off, this must
        // behave EXACTLY as before the snapshot layer existed --
        // {@see self::matrix_legacy_percohort()} is this method's untouched pre-snapshot body.
        // Once the snapshot layer is available, route through it with a ONE-scan {all,high,risk}
        // bundle instead of a per-cohort query.
        if (!snapshot::available() && !snapshot::building()) {
            return self::matrix_legacy_percohort($course, $start, $end, $groupid, $cohort);
        }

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
     * Pre-snapshot body of {@see self::matrix()}: one MUC-cached query per (course, range, group,
     * cohort). Kept byte-for-byte so a live site without the snapshot schema (or with
     * `snapshotsenabled=0`) behaves exactly as before the snapshot layer existed.
     *
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Requested group ID; 0 = whole course.
     * @param string $cohort One of 'all', 'high', 'risk'.
     * @return array{population: int, suppressed: bool, metrics: array}
     */
    private static function matrix_legacy_percohort(\stdClass $course, int $start, int $end, int $groupid, string $cohort): array {
        global $DB;

        $empty = ['population' => 0, 'suppressed' => false, 'metrics' => []];

        $useridfilter = null;
        if ($cohort !== 'all') {
            $buckets = cohorts::compute($course->id, $groupid);
            if (!$buckets['available']) {
                return $empty;
            }
            $bucket = $cohort === 'high' ? $buckets['high'] : $buckets['risk'];
            if ($bucket['suppressed']) {
                return ['population' => $bucket['count'], 'suppressed' => true, 'metrics' => []];
            }
            $useridfilter = $bucket['userids'];
            if (!$useridfilter) {
                return $empty;
            }
        }

        if (!$DB->get_manager()->table_exists('local_datacurso_heatmap_daily')) {
            return self::compute_matrix_from_raw_logs($course, $start, $end, $groupid, $useridfilter, $empty);
        }

        $cachekey = sha1(json_encode([
            'matrix', self::MATRIX_FORMAT, $course->id, $start, $end, $groupid, $cohort, state::get('aggrevision', 0),
        ]));
        // Check the per-request static cache before ever touching the MUC 'reportdata'
        // cache backend -- matrix() is called several times per page render (course map,
        // before/after compare, prior-period findings, cohort findings) with identical arguments,
        // and even a warm MUC hit still costs a backend round trip (APCu/Redis) that this avoids
        // for every call after the first, within one request. See {@see self::$matrixcache}.
        if (array_key_exists($cachekey, self::$matrixcache)) {
            return self::$matrixcache[$cachekey];
        }

        $cache = \cache::make('local_datacurso_heatmap', 'reportdata');
        $cached = $cache->get($cachekey);
        if ($cached !== false) {
            self::$matrixcache[$cachekey] = $cached;
            return $cached;
        }

        $data = self::compute_matrix($course, $start, $end, $groupid, $useridfilter, $empty);
        $cache->set($cachekey, $data);
        self::$matrixcache[$cachekey] = $data;
        return $data;
    }

    /**
     * Aggregate daily rows, grouped by (cmid, userid), into the matrix output shape.
     *
     * Deliberately does NOT filter by {@see \core_course\cm_info::$uservisible}: unlike
     * {@see self::get_data()} (built for an in-DOM overlay of the viewing teacher's own rendered
     * course), the map built from this data is the report's own structure
     * ({@see \local_datacurso_heatmap\local\course_map}), so a hidden/restricted activity's data
     * must still reach the teacher.
     *
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Resolved group ID (0 = whole course).
     * @param int[]|null $useridfilter Cohort user ids to intersect with the population, or null.
     * @param array $empty Zero-valued output shape to build on.
     * @return array{population: int, suppressed: bool, metrics: array}
     */
    private static function compute_matrix(
        \stdClass $course,
        int $start,
        int $end,
        int $groupid,
        ?array $useridfilter,
        array $empty
    ): array {
        global $DB;

        $trackable = population::trackable_userids($course->id, $groupid);
        if ($useridfilter !== null) {
            $trackable = array_values(array_intersect($trackable, $useridfilter));
        }
        if (!$trackable) {
            return $empty;
        }
        if (count($trackable) < config::min_cohort_size()) {
            return ['population' => count($trackable), 'suppressed' => true, 'metrics' => []];
        }

        // Deliberately NO `userid IN (...)` (previously hundreds of ids) -- see the matching
        // comment in {@see self::compute_data()} for why: MariaDB could pick the
        // single-column userid FK-support index over (courseid, day, cmid, userid), turning this
        // into a 20+ second query regardless of how selective the IN-list looked on paper. Filter
        // by courseid + day range only, and intersect with the trackable/cohort population as a PHP
        // hash set while folding rows below.
        $params = [
            'courseid' => $course->id,
            'end' => $end,
            'periodstart' => $start - DAYSECS,
        ];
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
        // Note: get_records_sql() keys its return array by the first selected column, which must be
        // unique across the whole resultset or Moodle silently drops every row but the last one
        // sharing that key (with only a debugging() warning, never a fatal) -- `cmid` is NOT
        // unique here (this query groups by cmid AND userid), so on any course with more than one
        // trackable user per cm this would silently discard every user's row but one per cm,
        // corrupting reach/seconds/views for every metric derived from this matrix.
        // get_recordset_sql() has no such uniqueness requirement.
        $recordset = $DB->get_recordset_sql($sql, $params);

        $modinfo = get_fast_modinfo($course);
        $trackableset = array_flip($trackable);
        $metrics = self::finalize_metrics(self::fold_matrix_rows($recordset, $modinfo, true, $trackableset));
        $recordset->close();
        return ['population' => count($trackable), 'suppressed' => false, 'metrics' => $metrics];
    }

    /**
     * Pre-upgrade fallback for {@see self::matrix()}: the same (cmid, userid) grain over raw
     * interaction logs, for a site where the daily table does not exist yet (mirrors
     * {@see self::compute_data_from_raw_logs()}). `views` and frustration counters are always 0
     * here: the raw log table has no logstore-derived views merge and no rage/dead click columns
     * before P3, exactly as {@see self::compute_data_from_raw_logs()} never had them either.
     *
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Resolved group ID (0 = whole course).
     * @param int[]|null $useridfilter Cohort user ids to intersect with the population, or null.
     * @param array $empty Zero-valued output shape to build on.
     * @return array{population: int, suppressed: bool, metrics: array}
     */
    private static function compute_matrix_from_raw_logs(
        \stdClass $course,
        int $start,
        int $end,
        int $groupid,
        ?array $useridfilter,
        array $empty
    ): array {
        global $DB;

        $trackable = population::trackable_userids($course->id, $groupid);
        if ($useridfilter !== null) {
            $trackable = array_values(array_intersect($trackable, $useridfilter));
        }
        if (!$trackable) {
            return $empty;
        }
        if (count($trackable) < config::min_cohort_size()) {
            return ['population' => count($trackable), 'suppressed' => true, 'metrics' => []];
        }

        $modinfo = get_fast_modinfo($course);
        // Raw-logs fallback query below already restricts to `userid $insql` in SQL (this pre-
        // upgrade path is never the perf-P0 target -- it only runs on a site whose daily table does
        // not exist yet), so every row here is already trackable; pass the full set through as a
        // no-op filter rather than duplicating two code paths for fold_matrix_rows().
        $trackableset = array_flip($trackable);

        // Bound each IN clause (MSSQL's ~2100-parameter limit, Oracle's 1000-item IN limit): a
        // user only ever falls in one chunk, so folding each chunk's result into the same
        // accumulator is equivalent to one unbounded query.
        $metrics = [];
        foreach (array_chunk($trackable, 1000) as $chunk) {
            [$insql, $inparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'user');
            $params = array_merge($inparams, ['courseid' => $course->id, 'starttime' => $start, 'endtime' => $end]);
            $sql = "SELECT COALESCE(l.cmid, 0) AS cmid, l.userid,
                           SUM(CASE WHEN l.event_type = 'click' THEN 1 ELSE 0 END) AS clicks,
                           SUM(CASE WHEN l.event_type = 'time' THEN l.value ELSE 0 END) AS seconds,
                           MAX(CASE WHEN l.event_type = 'scroll' THEN l.value ELSE 0 END) AS maxscroll,
                           0 AS views, 0 AS rageclicks, 0 AS deadclicks
                      FROM {local_datacurso_heatmap_logs} l
                     WHERE l.courseid = :courseid AND l.timecreated >= :starttime AND l.timecreated < :endtime
                           AND l.userid $insql
                  GROUP BY COALESCE(l.cmid, 0), l.userid";
            // Same get_records_sql()-key-collision bugfix as compute_matrix() above: cmid is not
            // unique across this (cmid, userid) grain either.
            $recordset = $DB->get_recordset_sql($sql, $params);
            $metrics = self::fold_matrix_rows($recordset, $modinfo, false, $trackableset, $metrics);
            $recordset->close();
        }
        $metrics = self::finalize_metrics($metrics);
        return ['population' => count($trackable), 'suppressed' => false, 'metrics' => $metrics];
    }

    /**
     * Fold (cmid, userid) grain records into per-cm totals plus a distinct "reach" (touched-by)
     * count, skipping a non-course-page cmid no longer present in modinfo and any userid not in
     * the trackable/cohort population (perf P0: the caller's SQL no longer filters by userid, so
     * this is now the only place that intersection happens for {@see self::compute_matrix()}).
     *
     * @param iterable $records Rows with cmid, userid, clicks, seconds, maxscroll, views, rageclicks, deadclicks.
     * @param \course_modinfo $modinfo Course module info, used only to drop stale cmids.
     * @param bool $hasfrustration Whether rageclicks/deadclicks columns carry real data.
     * @param array<int,int> $trackableset Trackable/cohort userids as a hash set (array_flip'd).
     * @param array $seed Existing per-cmid metrics to accumulate into, for callers folding several
     *      chunked recordsets (a disjoint userid chunk each) into one combined result.
     * @return array Per-cmid metrics: views, seconds, scroll, clicks, frustration, reach.
     */
    private static function fold_matrix_rows(
        iterable $records,
        \course_modinfo $modinfo,
        bool $hasfrustration,
        array $trackableset,
        array $seed = []
    ): array {
        $byrow = $seed;
        foreach ($records as $record) {
            if (!isset($trackableset[(int) $record->userid])) {
                continue;
            }
            $cmid = (int) $record->cmid;
            if ($cmid && !isset($modinfo->cms[$cmid])) {
                continue;
            }
            if (!isset($byrow[$cmid])) {
                $byrow[$cmid] = self::empty_metrics();
            }
            $views = (int) $record->views;
            $seconds = (float) $record->seconds;
            $clicks = (int) $record->clicks;
            $frustration = $hasfrustration ? ((int) $record->rageclicks + (int) $record->deadclicks) : 0;
            $byrow[$cmid]['views'] += $views;
            $byrow[$cmid]['seconds'] += $seconds;
            if ((float) $record->maxscroll > 0) {
                $byrow[$cmid]['scrollsamples'][] = (float) $record->maxscroll;
            }
            $byrow[$cmid]['clicks'] += $clicks;
            $byrow[$cmid]['frustration'] += $frustration;
            if ($views > 0 || $seconds > 0 || $clicks > 0) {
                $byrow[$cmid]['reach']++;
            }
            if (self::tracker_measured($seconds, $clicks, (float) $record->maxscroll, $frustration)) {
                $byrow[$cmid]['timereach']++;
            }
            if ($frustration > 0) {
                $byrow[$cmid]['frustrated']++;
            }
            // Note: `reach` above (views/seconds/clicks only) is the engagement-reach denominator used by
            // lowreach/cohortgap/dropoff/regression — it must stay that way, since a student who
            // ONLY rage/dead-clicks never had "time on task" to average. The High Frustration
            // finding, though, needs its own denominator: a student whose only signal on this
            // activity is frustration must still count as "contributing", not "per reach". Tracked
            // separately so the other rules' semantics don't shift.
            if ($views > 0 || $seconds > 0 || $clicks > 0 || $frustration > 0) {
                $byrow[$cmid]['frustrationreach']++;
            }
        }
        return $byrow;
    }

    /**
     * The snapshot-routed body of {@see self::matrix()}. ONE daily-table scan folds into all three
     * cohort variants at once, instead of {@see self::matrix_legacy_percohort()}'s one query per
     * cohort.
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

        // Each cohort's shape mirrors matrix_legacy_percohort() + compute_matrix() EXACTLY
        // (spec/Preserved invariants: the suppressed/aggregate-only result must be identical to
        // the live-compute path), branch by branch: empty population -> $empty; under the k floor
        // -> true count, suppressed, no metrics; otherwise an active set to fold.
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

        $metricsbyset = $DB->get_manager()->table_exists('local_datacurso_heatmap_daily')
            ? self::compute_matrix_multi($course, $start, $end, $activesets)
            : self::compute_matrix_multi_from_raw_logs($course, $start, $end, $activesets);
        foreach ($metricsbyset as $name => $metrics) {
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
     * @param array<string,array<int,int>> $sets Set name => userid-keyed hash set.
     * @return array<string,array> Set name => per-cmid metrics, same shape as {@see self::fold_matrix_rows()}.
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
        $recordset = $DB->get_recordset_sql($sql, $params);
        $result = self::fold_matrix_rows_multi($recordset, get_fast_modinfo($course), true, $sets);
        $recordset->close();
        return array_map(fn(array $metrics): array => self::finalize_metrics($metrics), $result);
    }

    /**
     * Pre-upgrade fallback for {@see self::compute_matrix_multi()}: same (cmid, userid) grain over
     * raw interaction logs, restricted in SQL to the union of every active set's userids.
     *
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param array<string,array<int,int>> $sets Set name => userid-keyed hash set.
     * @return array<string,array> Set name => per-cmid metrics.
     */
    private static function compute_matrix_multi_from_raw_logs(\stdClass $course, int $start, int $end, array $sets): array {
        global $DB;
        $union = [];
        foreach ($sets as $set) {
            $union += $set;
        }
        $userids = array_keys($union);
        if (!$userids) {
            return array_fill_keys(array_keys($sets), []);
        }
        $modinfo = get_fast_modinfo($course);
        // Bound each IN clause (MSSQL's ~2100-parameter limit, Oracle's 1000-item IN limit): a
        // user only ever falls in one chunk, so folding each chunk's result into the same
        // accumulator is equivalent to one unbounded query.
        $result = array_fill_keys(array_keys($sets), []);
        foreach (array_chunk($userids, 1000) as $chunk) {
            [$insql, $inparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'user');
            $params = array_merge($inparams, ['courseid' => $course->id, 'starttime' => $start, 'endtime' => $end]);
            $sql = "SELECT COALESCE(l.cmid, 0) AS cmid, l.userid,
                           SUM(CASE WHEN l.event_type = 'click' THEN 1 ELSE 0 END) AS clicks,
                           SUM(CASE WHEN l.event_type = 'time' THEN l.value ELSE 0 END) AS seconds,
                           MAX(CASE WHEN l.event_type = 'scroll' THEN l.value ELSE 0 END) AS maxscroll,
                           0 AS views, 0 AS rageclicks, 0 AS deadclicks
                      FROM {local_datacurso_heatmap_logs} l
                     WHERE l.courseid = :courseid AND l.timecreated >= :starttime AND l.timecreated < :endtime
                           AND l.userid $insql
                  GROUP BY COALESCE(l.cmid, 0), l.userid";
            $recordset = $DB->get_recordset_sql($sql, $params);
            $result = self::fold_matrix_rows_multi($recordset, $modinfo, false, $sets, $result);
            $recordset->close();
        }
        return array_map(fn(array $metrics): array => self::finalize_metrics($metrics), $result);
    }

    /**
     * Fold (cmid, userid) grain records into per-set, per-cmid metrics in a SINGLE pass, instead of
     * {@see self::fold_matrix_rows()}'s one-set-at-a-time shape.
     *
     * @param iterable $records Rows with cmid, userid, clicks, seconds, maxscroll, views, rageclicks, deadclicks.
     * @param \course_modinfo $modinfo Course module info, used only to drop stale cmids.
     * @param bool $hasfrustration Whether rageclicks/deadclicks columns carry real data.
     * @param array<string,array<int,int>> $sets Set name => userid-keyed hash set.
     * @param array<string,array> $seed Existing per-set, per-cmid metrics to accumulate into, for
     *      callers folding several chunked recordsets (a disjoint userid chunk each) into one result.
     * @return array<string,array> Set name => per-cmid metrics, same shape as {@see self::fold_matrix_rows()}.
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
            if ($cmid && !isset($modinfo->cms[$cmid])) {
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
     * @param array<int, array> $metrics Per-cmid metrics from a fold.
     * @return array<int, array> The same metrics, finalized.
     */
    private static function finalize_metrics(array $metrics): array {
        foreach ($metrics as $cmid => $entry) {
            $samples = $entry['scrollsamples'] ?? [];
            sort($samples);
            $count = count($samples);
            $median = 0.0;
            if ($count) {
                $middle = intdiv($count, 2);
                $median = $count % 2 ? $samples[$middle] : ($samples[$middle - 1] + $samples[$middle]) / 2;
            }
            unset($entry['scrollsamples']);
            $entry['scroll'] = (float) $median;
            $entry['scrollreach'] = $count;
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
     * @param array{start:int,end:int} $rangea First range.
     * @param array{start:int,end:int} $rangeb Second range.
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
     * @param array{start:int,end:int} $rangea Earlier range ("before").
     * @param array{start:int,end:int} $rangeb Later range ("after").
     * @param int $groupid Requested group ID; 0 = whole course.
     * @param string $cohort One of 'all', 'high', 'risk'.
     * @return array{before: array, after: array, rows: array}
     */
    public static function compare(
        \stdClass $course,
        array $rangea,
        array $rangeb,
        int $groupid = 0,
        string $cohort = 'all',
    ): array {
        self::validate_compare_ranges($rangea, $rangeb);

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
                    'deltareachpp' => self::reach_pct($rowafter, $after['population'])
                        - self::reach_pct($rowbefore, $before['population']),
                ];
            }
        }

        return ['before' => $before, 'after' => $after, 'rows' => $rows];
    }

    /**
     * Reach as a percentage of population, 0 when there is no row or no population.
     *
     * @param ?array $row One {@see self::matrix()} `metrics[cmid]` row, or null.
     * @param int $population Trackable/cohort population for the same matrix result.
     * @return float Reach share, 0-100.
     */
    private static function reach_pct(?array $row, int $population): float {
        if (!$row || $population <= 0) {
            return 0.0;
        }
        return $row['reach'] / $population * 100;
    }
}
