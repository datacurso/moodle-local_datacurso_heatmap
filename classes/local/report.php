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
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle. If not, see <http://www.gnu.org/licenses/>.

namespace local_datcursoheatmap\local;

/**
 * Authorized, aggregate-only heatmap reporting.
 *
 * @package local_datcursoheatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class report {
    /**
     * Format a duration in seconds as a short human string, handling zero explicitly (round-2
     * follow-up bugfix): core {@see format_time()} returns the localized word for "just now" (en:
     * "now", es: "ahora") for 0 seconds, which reads as a timestamp ("this just happened"), not as
     * a genuine zero-length DURATION -- exactly the wrong meaning everywhere this plugin displays
     * an average/total ACTIVE TIME (course map cells, before/after compare, detail-panel cards,
     * cohort comparisons), where a true zero is a normal, real data point (e.g. a cohort that
     * technically "reached" an activity, per the reach/views signal, but the average active-time
     * signal for it rounds to zero), never "this just happened". Every call site in this plugin
     * that formats a DURATION (as opposed to an elapsed-since-an-instant lag, where "now" is the
     * correct reading -- see {@see \local_datcursoheatmap\output\health_panel::format_lag()} and
     * `view.php`'s own freshness line) must go through this method instead of calling
     * {@see format_time()} directly.
     *
     * @param int $seconds Duration in seconds; a negative value is clamped to 0.
     * @return string Localized duration, or the explicit zero-duration string when $seconds <= 0.
     */
    public static function format_duration(int $seconds): string {
        if ($seconds <= 0) {
            return get_string('duration:zero', 'local_datcursoheatmap');
        }
        return format_time($seconds);
    }

    /**
     * Validate date-only inputs in the current user's timezone.
     *
     * @param string $from Inclusive ISO date; empty defaults to 30 days ago.
     * @param string $to Inclusive ISO date; empty defaults to today.
     * @return array Normalized dates and half-open Unix timestamp interval.
     */
    public static function date_filters(string $from = '', string $to = ''): array {
        $timezone = \core_date::get_user_timezone_object();
        $today = new \DateTimeImmutable('today', $timezone);
        $from = $from === '' ? $today->modify('-29 days')->format('Y-m-d') : $from;
        $to = $to === '' ? $today->format('Y-m-d') : $to;
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $from, $timezone);
        $last = \DateTimeImmutable::createFromFormat('!Y-m-d', $to, $timezone);
        if (!$start || !$last || $start->format('Y-m-d') !== $from || $last->format('Y-m-d') !== $to) {
            throw new \moodle_exception('invaliddates', 'local_datcursoheatmap');
        }
        if ($last < $start || $start->diff($last)->days > 365) {
            throw new \moodle_exception('invaliddates', 'local_datcursoheatmap');
        }
        return [
            'from' => $from,
            'to' => $to,
            'start' => $start->getTimestamp(),
            'end' => $last->modify('+1 day')->getTimestamp(),
        ];
    }

    /**
     * The previous period of equal length immediately before the given range (item 2, polish round
     * 2): used so the Before/After comparison tab has a sensible default the very first time it is
     * opened, instead of showing only the "choose two ranges" validation error. Builds on
     * {@see self::date_filters()} for the actual timestamp/validation logic, so the default range
     * is guaranteed to be a valid, well-formed, non-overlapping range by construction (it ends the
     * day before the current range starts) -- never something that could itself trip
     * {@see self::validate_compare_ranges()}.
     *
     * @param string $from Current range's inclusive "from" date (already normalized ISO date).
     * @param string $to Current range's inclusive "to" date (already normalized ISO date).
     * @return array Same shape as {@see self::date_filters()}: normalized dates and half-open
     *               Unix timestamp interval, for the equal-length period right before $from.
     */
    public static function default_compare_range(string $from, string $to): array {
        $timezone = \core_date::get_user_timezone_object();
        $fromdate = \DateTimeImmutable::createFromFormat('!Y-m-d', $from, $timezone);
        $todate = \DateTimeImmutable::createFromFormat('!Y-m-d', $to, $timezone);
        $lengthdays = $fromdate->diff($todate)->days + 1;
        $comparetodate = $fromdate->modify('-1 day');
        $comparefromdate = $comparetodate->modify('-' . ($lengthdays - 1) . ' days');
        return self::date_filters($comparefromdate->format('Y-m-d'), $comparetodate->format('Y-m-d'));
    }

    /**
     * Build the 4 fixed date-range presets offered as "Periodo" chips in the sidebar (round-3 UX
     * redesign, item 1): "Últimos 7/30/90 días" plus "Todo el curso" (the course's own start date
     * through today), each already run through {@see self::date_filters()} so every preset is
     * guaranteed well-formed and within the 366-day span that method enforces. The caller (view.php)
     * marks a preset "active" by comparing its own `from`/`to` against the CURRENT request's
     * `from`/`to` -- there is no separate "which preset was picked" request parameter, since the
     * preset's own computed dates are exactly what the request already carries once a chip is
     * selected and the form auto-submits (spec item 1: "the server needs no new API").
     *
     * "Todo el curso" is capped to the last 365 days (the same span {@see self::date_filters()}
     * itself allows) when the course is older than that: the `capped` flag on that one preset lets
     * the template explain the cap to the teacher, rather than silently truncating history.
     *
     * @param \stdClass $course Course record (only `startdate` is read).
     * @return array{'7': array, '30': array, '90': array, 'all': array} Each entry is a
     *              {@see self::date_filters()} result, and the 'all' entry additionally carries a
     *              boolean `capped` key.
     */
    public static function period_presets(\stdClass $course): array {
        $timezone = \core_date::get_user_timezone_object();
        $today = new \DateTimeImmutable('today', $timezone);
        $todaystr = $today->format('Y-m-d');

        $presets = [
            '7' => self::date_filters($today->modify('-6 days')->format('Y-m-d'), $todaystr),
            '30' => self::date_filters($today->modify('-29 days')->format('Y-m-d'), $todaystr),
            '90' => self::date_filters($today->modify('-89 days')->format('Y-m-d'), $todaystr),
        ];

        // A course with no real start date (startdate 0/unset, e.g. an old or badly-seeded course)
        // has no meaningful "since the course began" reference at all -- treating it as "starts
        // today" would silently collapse "Todo el curso" to a useless single-day range, the exact
        // opposite of what a teacher asking for the whole course's history wants. Falling back to
        // the same 365-day cap a genuinely long-running course gets is the safer, most-useful
        // default (spec: "if the course is longer, cap and say so" -- 0 already IS "longer" than
        // any real span this report can show in one range).
        $hasrealstart = !empty($course->startdate);
        $coursestartstr = $hasrealstart
            ? (new \DateTimeImmutable('@' . $course->startdate))->setTimezone($timezone)->format('Y-m-d')
            : $todaystr;
        $coursestart = \DateTimeImmutable::createFromFormat('!Y-m-d', $coursestartstr, $timezone);
        $capped = !$hasrealstart || $coursestart->diff($today)->days > 365;
        $allfrom = $capped ? $today->modify('-365 days')->format('Y-m-d') : $coursestartstr;
        $presets['all'] = self::date_filters($allfrom, $todaystr) + ['capped' => $capped];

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
        require_capability('local/datcursoheatmap:viewreport', $context);
        $restricted = groups_get_course_groupmode($course) == SEPARATEGROUPS
            && !has_capability('moodle/site:accessallgroups', $context);
        $groups = groups_get_all_groups($course->id, $restricted ? $USER->id : 0);
        if ($groupid < 0 || ($groupid && !isset($groups[$groupid]))) {
            throw new \moodle_exception('invalidgroup', 'local_datcursoheatmap');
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
     * Fetch aggregate values only, never identities or arbitrary stored selectors.
     *
     * Reads exclusively from {@see \local_datcursoheatmap_daily} (never raw events or the
     * logstore, D3/D6) restricted to the trackable population (never a viewreport holder's own
     * course-module views, DD4/DD5), and caches the result keyed by every input that can change
     * it plus the aggregation revision (D6): a cache hit therefore never needs to be invalidated
     * explicitly, it simply stops matching once new data has been merged.
     *
     * Pre-upgrade fallback: on a live site where B1's lock window has not landed yet, the daily
     * table (and the `state` row backing `aggrevision`) do not exist. Rather than fatal, this
     * falls back to the original raw-log query this method used before B4, uncached — see
     * {@see self::compute_data_from_raw_logs()}. The matching guard lives in
     * {@see \local_datcursoheatmap\local\aggregator::run()} and
     * {@see \local_datcursoheatmap\task\purge_logs}: none of the three assume the new schema
     * exists before B6's lock window bumps the plugin version.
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
            throw new \moodle_exception('invaliddates', 'local_datcursoheatmap');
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

        if (!$DB->get_manager()->table_exists('local_datcursoheatmap_daily')) {
            return self::compute_data_from_raw_logs($course, $start, $end, $filter['groupid'], $empty);
        }

        $cache = \cache::make('local_datcursoheatmap', 'reportdata');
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

        [$insql, $inparams] = $DB->get_in_or_equal($trackable, SQL_PARAMS_NAMED, 'user');
        // A daily row's `day` is a UTC-midnight boundary (D1/DD13); a row overlaps the requested
        // window whenever its [day, day+DAYSECS) range intersects [start, end). Comparing against
        // start - DAYSECS instead of start alone is deliberately generous by up to one day at the
        // early edge, which DD13 accepts as the cost of storing UTC days against a caller-timezone
        // range, rather than risk silently dropping a day that does overlap.
        $params = array_merge($inparams, [
            'courseid' => $course->id,
            'end' => $end,
            'periodstart' => $start - DAYSECS,
        ]);
        $sql = "SELECT cmid,
                       SUM(clicks) AS clicks,
                       SUM(seconds) AS seconds,
                       MAX(maxscroll) AS maxscroll
                  FROM {local_datcursoheatmap_daily}
                 WHERE courseid = :courseid AND day < :end AND day > :periodstart AND userid $insql
              GROUP BY cmid";
        $records = $DB->get_records_sql($sql, $params);

        $data = $empty;
        $modinfo = get_fast_modinfo($course);
        foreach ($records as $record) {
            $cmid = (int) $record->cmid;
            $metric = [
                'clicks' => (int) $record->clicks,
                'seconds' => (float) $record->seconds,
                'scroll' => (float) $record->maxscroll,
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
     * Pre-upgrade fallback: aggregate directly from raw interaction logs, exactly as this method
     * did before B4's migration to the daily table. Never cached (there is no `aggrevision` to key
     * on without the `state` table), and never restricted to the trackable population by
     * {@see population::trackable_userids()} (that class's own SQL does not depend on this
     * plugin's schema, so it would work, but keeping this path byte-for-byte the pre-B4 behavior
     * avoids introducing an untested combination on a live, not-yet-upgraded site).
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
                  FROM {local_datcursoheatmap_logs} l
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
     * Single cm-by-user matrix query (DD14) backing the P1 map/cohort UI (B8): a separate,
     * DD14-shaped entry point from {@see self::get_data()} (P0's own, differently-shaped output
     * kept unchanged for backwards compatibility with any earlier call site). Group and cohort
     * filters compose (spec P1/Combined Group + Cohort Filtering): the cohort bucket is itself
     * already computed over the group-filtered population ({@see cohorts::compute()}), and the
     * matrix query further intersects the two id sets before ever touching the daily table.
     *
     * Userids are used only to build the trackable-population id list passed into SQL; they never
     * appear in the returned array (DD14). k-anonymity ({@see config::min_cohort_size()}) is
     * enforced on the final, filtered population size: a suppressed result carries the true count
     * (for an honest "fewer than N" message) but an empty `metrics` array.
     *
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Requested group ID; 0 = whole course.
     * @param string $cohort One of 'all', 'high', 'risk'.
     * @return array{population: int, suppressed: bool, metrics: array}
     */
    public static function matrix(\stdClass $course, int $start, int $end, int $groupid = 0, string $cohort = 'all'): array {
        global $DB;

        if (!in_array($cohort, ['all', 'high', 'risk'], true)) {
            throw new \moodle_exception('invalidrequest', 'local_datcursoheatmap');
        }
        if ($start < 0 || $end <= $start || ($end - $start) > 367 * DAYSECS) {
            throw new \moodle_exception('invaliddates', 'local_datcursoheatmap');
        }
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

        if (!$DB->get_manager()->table_exists('local_datcursoheatmap_daily')) {
            return self::compute_matrix_from_raw_logs($course, $start, $end, $groupid, $useridfilter, $empty);
        }

        $cache = \cache::make('local_datcursoheatmap', 'reportdata');
        $cachekey = sha1(json_encode([
            'matrix', $course->id, $start, $end, $groupid, $cohort, state::get('aggrevision', 0),
        ]));
        $cached = $cache->get($cachekey);
        if ($cached !== false) {
            return $cached;
        }

        $data = self::compute_matrix($course, $start, $end, $groupid, $useridfilter, $empty);
        $cache->set($cachekey, $data);
        return $data;
    }

    /**
     * Aggregate daily rows, grouped by (cmid, userid), into the DD14 matrix output shape.
     *
     * Deliberately does NOT filter by {@see \core_course\cm_info::$uservisible}: unlike
     * {@see self::get_data()} (built for an in-DOM overlay of the viewing teacher's own rendered
     * course), the map built from this data is the report's own structure
     * ({@see \local_datcursoheatmap\local\course_map}), so a hidden/restricted activity's data
     * must still reach the teacher (spec P1/Hidden-restricted activities remain visible).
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

        [$insql, $inparams] = $DB->get_in_or_equal($trackable, SQL_PARAMS_NAMED, 'user');
        $params = array_merge($inparams, [
            'courseid' => $course->id,
            'end' => $end,
            'periodstart' => $start - DAYSECS,
        ]);
        $sql = "SELECT cmid, userid,
                       SUM(clicks) AS clicks,
                       SUM(seconds) AS seconds,
                       MAX(maxscroll) AS maxscroll,
                       SUM(views) AS views,
                       SUM(rageclicks) AS rageclicks,
                       SUM(deadclicks) AS deadclicks
                  FROM {local_datcursoheatmap_daily}
                 WHERE courseid = :courseid AND day < :end AND day > :periodstart AND userid $insql
              GROUP BY cmid, userid";
        // B10 bugfix: get_records_sql() keys its return array by the first selected column, which
        // must be unique across the whole resultset or Moodle silently drops every row but the
        // last one sharing that key (with only a debugging() warning, never a fatal) -- `cmid` is
        // NOT unique here (this query groups by cmid AND userid), so on any course with more than
        // one trackable user per cm this silently discarded every user's row but one per cm,
        // corrupting reach/seconds/views for every metric derived from this matrix (including the
        // new B10 findings). get_recordset_sql() has no such uniqueness requirement.
        $recordset = $DB->get_recordset_sql($sql, $params);

        $modinfo = get_fast_modinfo($course);
        $metrics = self::fold_matrix_rows($recordset, $modinfo, true);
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

        [$insql, $inparams] = $DB->get_in_or_equal($trackable, SQL_PARAMS_NAMED, 'user');
        $params = array_merge($inparams, ['courseid' => $course->id, 'starttime' => $start, 'endtime' => $end]);
        $sql = "SELECT COALESCE(l.cmid, 0) AS cmid, l.userid,
                       SUM(CASE WHEN l.event_type = 'click' THEN 1 ELSE 0 END) AS clicks,
                       SUM(CASE WHEN l.event_type = 'time' THEN l.value ELSE 0 END) AS seconds,
                       MAX(CASE WHEN l.event_type = 'scroll' THEN l.value ELSE 0 END) AS maxscroll,
                       0 AS views, 0 AS rageclicks, 0 AS deadclicks
                  FROM {local_datcursoheatmap_logs} l
                 WHERE l.courseid = :courseid AND l.timecreated >= :starttime AND l.timecreated < :endtime
                       AND l.userid $insql
              GROUP BY COALESCE(l.cmid, 0), l.userid";
        // Same get_records_sql()-key-collision bugfix as compute_matrix() above: cmid is not
        // unique across this (cmid, userid) grain either.
        $recordset = $DB->get_recordset_sql($sql, $params);

        $modinfo = get_fast_modinfo($course);
        $metrics = self::fold_matrix_rows($recordset, $modinfo, false);
        $recordset->close();
        return ['population' => count($trackable), 'suppressed' => false, 'metrics' => $metrics];
    }

    /**
     * Fold (cmid, userid) grain records into per-cm totals plus a distinct "reach" (touched-by)
     * count, skipping a non-course-page cmid no longer present in modinfo.
     *
     * @param iterable $records Rows with cmid, clicks, seconds, maxscroll, views, rageclicks, deadclicks.
     * @param \course_modinfo $modinfo Course module info, used only to drop stale cmids.
     * @param bool $hasfrustration Whether rageclicks/deadclicks columns carry real data.
     * @return array Per-cmid metrics: views, seconds, scroll, clicks, frustration, reach.
     */
    private static function fold_matrix_rows(iterable $records, \course_modinfo $modinfo, bool $hasfrustration): array {
        $byrow = [];
        foreach ($records as $record) {
            $cmid = (int) $record->cmid;
            if ($cmid && !isset($modinfo->cms[$cmid])) {
                continue;
            }
            if (!isset($byrow[$cmid])) {
                $byrow[$cmid] = ['views' => 0, 'seconds' => 0.0, 'scroll' => 0.0, 'clicks' => 0,
                    'frustration' => 0, 'reach' => 0, 'frustrationreach' => 0];
            }
            $views = (int) $record->views;
            $seconds = (float) $record->seconds;
            $clicks = (int) $record->clicks;
            $frustration = $hasfrustration ? ((int) $record->rageclicks + (int) $record->deadclicks) : 0;
            $byrow[$cmid]['views'] += $views;
            $byrow[$cmid]['seconds'] += $seconds;
            $byrow[$cmid]['scroll'] = max($byrow[$cmid]['scroll'], (float) $record->maxscroll);
            $byrow[$cmid]['clicks'] += $clicks;
            $byrow[$cmid]['frustration'] += $frustration;
            if ($views > 0 || $seconds > 0 || $clicks > 0) {
                $byrow[$cmid]['reach']++;
            }
            // B14 fix (known B13 defect): `reach` above (views/seconds/clicks only) is the
            // engagement-reach denominator used by lowreach/cohortgap/dropoff/regression — it must
            // stay that way, since a student who ONLY rage/dead-clicks never had "time on task" to
            // average. The High Frustration finding, though, needs its own denominator: a student
            // whose only signal on this activity is frustration must still count as "contributing"
            // (spec P2/Finding — High Frustration says "per active student" / "contributing
            // students", not "per reach"). Tracked separately so the other rules' semantics don't
            // shift.
            if ($views > 0 || $seconds > 0 || $clicks > 0 || $frustration > 0) {
                $byrow[$cmid]['frustrationreach']++;
            }
        }
        return $byrow;
    }

    /**
     * Validate a before/after comparison's two ranges (spec P2/Before-After Comparison — Invalid
     * or Overlapping Ranges): each range must itself be non-empty (end after start), and the two
     * ranges (treated as half-open [start, end) intervals, consistent with every other range in
     * this class) must not overlap. Called before any aggregation query runs, per the spec's own
     * wording ("no query runs").
     *
     * @param array{start:int,end:int} $rangea First range.
     * @param array{start:int,end:int} $rangeb Second range.
     * @return void
     * @throws \moodle_exception If either range is invalid or the two ranges overlap.
     */
    public static function validate_compare_ranges(array $rangea, array $rangeb): void {
        if ($rangea['end'] <= $rangea['start'] || $rangeb['end'] <= $rangeb['start']) {
            throw new \moodle_exception('invalidcomparerange', 'local_datcursoheatmap');
        }
        // Half-open intervals overlap iff each starts before the other ends.
        if ($rangea['start'] < $rangeb['end'] && $rangeb['start'] < $rangea['end']) {
            throw new \moodle_exception('invalidcomparerange', 'local_datcursoheatmap');
        }
    }

    /**
     * Before/after comparison (spec P2, DD9): two independently cached {@see self::matrix()} calls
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
    public static function compare(\stdClass $course, array $rangea, array $rangeb, int $groupid = 0, string $cohort = 'all'): array {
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
