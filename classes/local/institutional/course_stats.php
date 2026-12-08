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
use local_datacurso_heatmap\local\config;
use local_datacurso_heatmap\local\course_map;
use local_datacurso_heatmap\local\findings;
use local_datacurso_heatmap\local\population;
use local_datacurso_heatmap\local\viewkey;

/**
 * Per-course numbers of the institutional view.
 *
 * One daily-table scan covers prev30 and last30 and is folded into both windows in PHP, through
 * the trackable population as a hash set (never a userid IN list). Each window gets exactly one
 * status; only `noactivity` and `active` carry numbers, every other status is stored as the
 * status alone so no suppressed figure can ever leave this class. Payloads hold course and
 * activity aggregates only: no userid, and nothing about who teaches the course.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class course_stats {
    /** @var string[] Every status, in evaluation order (first match wins). */
    public const STATUSES = ['notracked', 'outofperiod', 'nostudents', 'privacy', 'fewstudents', 'noactivity', 'active'];

    /** @var string[] The only statuses that may enter numeric totals (R3). */
    public const AGGREGABLE = ['noactivity', 'active'];

    /** @var string[] Windows built per course, as viewkey ids. */
    public const WINDOWS = ['last30', 'prev30'];

    /** @var int Longest cold list stored per course and window. */
    public const MAX_COLD = 50;

    /** @var array<string,string> Window id => column prefix in the scan. */
    private const PREFIX = ['last30' => 'l', 'prev30' => 'p'];

    /**
     * Build both windows for one course.
     *
     * @param \stdClass $course Course record.
     * @param \DateTimeZone $tz Explicit build timezone (the server one, never the cron user's).
     * @return array{last30: array, prev30: array} One payload per window.
     */
    public static function build(\stdClass $course, \DateTimeZone $tz): array {
        $windows = [];
        foreach (self::WINDOWS as $id) {
            $windows[$id] = viewkey::window($course, $id, $tz);
        }
        $tracked = availability::is_enabled((int) $course->id, (int) $course->category);
        $ids = $tracked ? population::trackable_userids((int) $course->id) : [];
        $excluded = $tracked ? population::excluded_count((int) $course->id) : 0;

        $folded = self::needs_scan($tracked, count($ids)) ? self::scan($course, $windows, $ids) : null;
        $map = $folded ? course_map::build($course) : null;

        $out = [];
        foreach ($windows as $id => $window) {
            $active = $folded ? $folded[$id]['active'] : 0;
            $status = self::status(
                $tracked,
                self::in_period($course, $window),
                count($ids),
                $excluded,
                $active,
                config::min_cohort_size()
            );
            $out[$id] = in_array($status, self::AGGREGABLE, true)
                ? self::payload($status, count($ids), $folded[$id], $map)
                : ['status' => $status];
        }
        return $out;
    }

    /**
     * The status of one course in one window (R2): the first matching entry of {@see self::STATUSES}.
     *
     * @param bool $tracked Whether the heatmap is available for the course.
     * @param bool $inperiod Whether the course is visible and running in the window.
     * @param int $population Trackable population.
     * @param int $excluded Students left out by the consent gate.
     * @param int $activeusers Distinct active trackable students in the window.
     * @param int $k k-anonymity floor.
     * @return string One of {@see self::STATUSES}.
     */
    public static function status(
        bool $tracked,
        bool $inperiod,
        int $population,
        int $excluded,
        int $activeusers,
        int $k
    ): string {
        if (!$tracked) {
            return 'notracked';
        }
        if (!$inperiod) {
            return 'outofperiod';
        }
        if ($population < $k) {
            return self::under_k_status($population, $excluded);
        }
        return $activeusers > 0 ? 'active' : 'noactivity';
    }

    /**
     * The status of a course that was never computed (no inst rows): tracking off, out of the
     * window's period, or else what its students allow. No population is computed, so the payload
     * carries the status alone and never enters a numeric total (R03). It follows the same k floor
     * and consent rule as {@see self::status()}: no students, students the consent gate leaves out
     * (privacy), too few of them (fewstudents), and only a course whose consenting students reach
     * the floor reads noactivity.
     *
     * @param \stdClass $course Course record (id, category, visible, startdate, enddate).
     * @param array $window Half-open window.
     *      Shape: array{start:int,end:int}.
     * @param ?array $withstudents Student counts of the courses ({@see self::with_students()}),
     *      resolved once for a whole list; null asks the database for this course alone.
     *      Shape: array<int,array{total:int,trackable:int}>.
     * @return array{status:string}
     */
    public static function quick_payload(\stdClass $course, array $window, ?array $withstudents = null): array {
        if (!availability::is_enabled((int) $course->id, (int) $course->category)) {
            return ['status' => 'notracked'];
        }
        if (!self::in_period($course, $window)) {
            return ['status' => 'outofperiod'];
        }
        $withstudents ??= population::student_counts([(int) $course->id]);
        $counts = $withstudents[(int) $course->id] ?? ['total' => 0, 'trackable' => 0];
        return ['status' => self::status(
            true,
            true,
            $counts['trackable'],
            max(0, $counts['total'] - $counts['trackable']),
            0,
            config::min_cohort_size()
        )];
    }

    /**
     * The student counts of the courses of a list, resolved in one query for the whole list, to pass
     * to {@see self::quick_payload()} for each of them (any window). Courses with tracking off never
     * reach that check, so they are left out of the query.
     *
     * @param \stdClass[] $courses Course records (id, category).
     * @return array<int,array{total:int,trackable:int}> Students, and those the consent gate keeps,
     *      by course id; a course without students is absent.
     */
    public static function with_students(array $courses): array {
        $ids = [];
        foreach ($courses as $course) {
            if (availability::is_enabled((int) $course->id, (int) $course->category)) {
                $ids[] = (int) $course->id;
            }
        }
        return population::student_counts($ids);
    }

    /**
     * The SQL conditions of the statuses {@see self::quick_payload()} derives from the students of a
     * course, following {@see self::status()}: no students, enough consenting students (noactivity),
     * some left out by the consent gate while under the floor (privacy), or just too few
     * (fewstudents). Each is a standalone condition, exclusive of the others, and uses each
     * subquery at most once, so a WHERE filter stays cheap. Returned in the order of a CASE.
     *
     * @param string $alias Course table alias.
     * @return array{0:array<string,string>,1:array} [SQL condition by status, named params].
     */
    private static function students_conditions(string $alias): array {
        [$any, $anyparams] = population::student_exists_sql($alias, 'instquickany');
        [$declined, $declinedparams] = population::student_exists_sql($alias, 'instquickdec', true);
        [$consented, $consentedparams] = population::student_count_sql($alias, 'instquickcon', true);
        $under = "$consented < :instquickk";
        $conditions = [
            'nostudents' => "NOT $any",
            'noactivity' => "$consented >= :instquickk",
            'privacy' => "$under AND $declined",
            'fewstudents' => "$under AND $any AND NOT $declined",
        ];
        return [$conditions, $anyparams + $declinedparams + $consentedparams + ['instquickk' => config::min_cohort_size()]];
    }

    /**
     * SQL matching the courses whose {@see self::quick_payload()} status is $status.
     *
     * @param string $status One of {@see self::STATUSES}.
     * @param array $window Half-open window.
     *      Shape: array{start:int,end:int}.
     * @param string $alias Course table alias.
     * @return array{0:string,1:array} [SQL fragment, named params].
     */
    public static function quick_status_sql(string $status, array $window, string $alias = 'c'): array {
        [$avsql, $params] = availability::sql_filter("$alias.id", 'instquick');
        $inperiod = "($alias.visible = 1 AND $alias.startdate < :instquickend"
            . " AND ($alias.enddate = 0 OR $alias.enddate >= :instquickstart))";
        $periodparams = ['instquickend' => $window['end'], 'instquickstart' => $window['start']];
        switch ($status) {
            case 'notracked':
                return ["NOT ($avsql)", $params];
            case 'outofperiod':
                return ["($avsql) AND NOT $inperiod", $params + $periodparams];
            case 'noactivity':
            case 'nostudents':
            case 'privacy':
            case 'fewstudents':
                [$conditions, $studentsparams] = self::students_conditions($alias);
                return [
                    "($avsql) AND $inperiod AND ({$conditions[$status]})",
                    $params + $periodparams + $studentsparams,
                ];
            default:
                return ['1 = 0', []];
        }
    }

    /**
     * One SQL CASE expression giving the {@see self::quick_payload()} status of every course, for a
     * query that lists many courses at once (the Report Builder course table): tracking off,
     * out of the window's period, or what its students allow (none, consent-excluded, under the
     * k floor, or enough with no activity data). Every parameter is renamed with $paramname, so two
     * copies in one query never clash.
     *
     * @param array $window Half-open window.
     *      Shape: array{start:int,end:int}.
     * @param string $alias Course table alias.
     * @param callable $paramname Returns a new unique parameter name (Report Builder's
     *      {@see \core_reportbuilder\local\helpers\database::generate_param_name()}).
     * @return array{0:string,1:array} [CASE expression, named params].
     */
    public static function status_case_sql(array $window, string $alias, callable $paramname): array {
        [$avsql, $params] = availability::sql_filter("$alias.id", 'instquick');
        [$any, $anyparams] = population::student_exists_sql($alias, 'instquickany');
        [$declined, $declinedparams] = population::student_exists_sql($alias, 'instquickdec', true);
        [$consented, $consentedparams] = population::student_count_sql($alias, 'instquickcon', true);
        $studentsparams = $anyparams + $declinedparams + $consentedparams + ['instquickk' => config::min_cohort_size()];
        $sql = "CASE WHEN NOT ($avsql) THEN 'notracked'"
            . " WHEN NOT ($alias.visible = 1 AND $alias.startdate < :instquickend"
            . " AND ($alias.enddate = 0 OR $alias.enddate >= :instquickstart)) THEN 'outofperiod'";
        // Sequential WHENs: each one only has to tell its status from the ones that follow it.
        $sql .= " WHEN NOT {$any} THEN 'nostudents'"
            . " WHEN {$consented} >= :instquickk THEN 'noactivity'"
            . " WHEN {$declined} THEN 'privacy'"
            . " ELSE 'fewstudents' END";
        $params += ['instquickend' => $window['end'], 'instquickstart' => $window['start']] + $studentsparams;
        $names = [];
        $rename = function (string $name) use (&$names, $paramname): string {
            return $names[$name] ??= $paramname();
        };
        return \core_reportbuilder\local\helpers\database::sql_replace_parameters($sql, $params, $rename);
    }

    /**
     * SQL matching the courses the builder computes: tracked, with daily data in the 60-day
     * range covering prev30 and last30.
     *
     * @param \DateTimeZone $tz Build timezone.
     * @param string $alias Course table alias.
     * @return array{0:string,1:array} [SQL fragment, named params].
     */
    public static function candidate_sql(\DateTimeZone $tz, string $alias = 'c'): array {
        $site = (object) ['startdate' => 0];
        [$avsql, $params] = availability::sql_filter("$alias.id", 'instcand');
        $sql = "($avsql) AND EXISTS (SELECT 1 FROM {local_datacurso_heatmap_daily} d
                                      WHERE d.courseid = $alias.id AND d.day > :instcandfrom AND d.day < :instcandto)";
        return [$sql, $params + [
            'instcandfrom' => viewkey::window($site, 'prev30', $tz)['start'] - DAYSECS,
            'instcandto' => viewkey::window($site, 'last30', $tz)['end'],
        ]];
    }

    /**
     * Whether a course is visible and running at some point of a window.
     *
     * @param \stdClass $course Course record (visible, startdate, enddate).
     * @param array $window Half-open window.
     *      Shape: array{start:int,end:int}.
     * @return bool
     */
    public static function in_period(\stdClass $course, array $window): bool {
        if (empty($course->visible)) {
            return false;
        }
        if ((int) $course->startdate >= $window['end']) {
            return false;
        }
        return empty($course->enddate) || (int) $course->enddate >= $window['start'];
    }

    /**
     * Status of a course under the k floor: consent explains it (privacy), or it is just small.
     *
     * @param int $population Trackable population.
     * @param int $excluded Consent-excluded count.
     * @return string
     */
    private static function under_k_status(int $population, int $excluded): string {
        if ($excluded > 0) {
            return 'privacy';
        }
        return $population === 0 ? 'nostudents' : 'fewstudents';
    }

    /**
     * Whether the daily scan can matter: only a tracked course at or above k can be aggregable.
     *
     * @param bool $tracked Availability.
     * @param int $population Trackable population.
     * @return bool
     */
    private static function needs_scan(bool $tracked, int $population): bool {
        return $tracked && $population >= config::min_cohort_size();
    }

    /**
     * One daily-table scan over prev30 and last30, folded into both windows.
     *
     * The per-window day predicate is exactly {@see \local_datacurso_heatmap\local\report}'s own
     * (`day > start - 1 day AND day < end`), so cold parity with the findings holds by construction.
     *
     * @param \stdClass $course Course record.
     * @param array $windows Window id => window.
     *      Shape: array<string,array{start:int,end:int}>.
     * @param int[] $ids Trackable user ids.
     * @return array<string,array{views: array<int,int>, active: int}>
     */
    private static function scan(\stdClass $course, array $windows, array $ids): array {
        global $DB;
        $last = $windows['last30'];
        $prev = $windows['prev30'];
        $params = ['courseid' => $course->id, 'from' => $prev['start'] - DAYSECS, 'to' => $last['end']];
        // The scan range already bounds last30 from above and prev30 from below; each window
        // only needs its other edge. Moodle named params may appear once each, hence one per column.
        $edges = ['l' => ['>', $last['start'] - DAYSECS], 'p' => ['<', $prev['end']]];
        $columns = [];
        foreach ($edges as $prefix => [$op, $bound]) {
            foreach (['rows' => '1', 'views' => 'views', 'seconds' => 'seconds', 'clicks' => 'clicks'] as $name => $expr) {
                $param = $prefix . $name . 'edge';
                $columns[] = "SUM(CASE WHEN day $op :$param THEN $expr ELSE 0 END) AS $prefix$name";
                $params[$param] = $bound;
            }
        }
        $sql = 'SELECT cmid, userid, ' . implode(', ', $columns) . '
                  FROM {local_datacurso_heatmap_daily}
                 WHERE courseid = :courseid AND day > :from AND day < :to
              GROUP BY cmid, userid';
        $recordset = $DB->get_recordset_sql($sql, $params);
        $folded = self::fold($recordset, array_flip($ids), get_fast_modinfo($course)->cms);
        $recordset->close();
        return $folded;
    }

    /**
     * Fold (cmid, userid) scan rows into per-window cm views and distinct active users.
     *
     * A cm enters a window's views only when it has at least one row in that window (the same
     * presence rule as the report matrix); a cmid gone from modinfo is dropped, cmid 0 (the
     * course page) counts toward activity only.
     *
     * @param iterable $records Scan rows (cmid, userid, {l,p}{rows,views,seconds,clicks}).
     * @param array $trackable Trackable userids as a hash set.
     *      Shape: array<int,int>.
     * @param array $knowncms Current modinfo cms keyed by cmid.
     * @return array<string,array{views: array<int,int>, active: int}>
     */
    public static function fold(iterable $records, array $trackable, array $knowncms): array {
        $acc = array_fill_keys(array_keys(self::PREFIX), ['views' => [], 'users' => []]);
        foreach ($records as $record) {
            $cmid = (int) $record->cmid;
            if (!isset($trackable[(int) $record->userid]) || ($cmid && !isset($knowncms[$cmid]))) {
                continue;
            }
            foreach (self::PREFIX as $id => $prefix) {
                self::fold_row($acc[$id], $record, $prefix, $cmid);
            }
        }
        $out = [];
        foreach ($acc as $id => $window) {
            $out[$id] = ['views' => $window['views'], 'active' => count($window['users'])];
        }
        return $out;
    }

    /**
     * Add one scan row to one window's accumulator.
     *
     * @param array $acc Accumulator {views, users}, by reference.
     * @param \stdClass $record Scan row.
     * @param string $prefix Column prefix of the window.
     * @param int $cmid Row cmid.
     * @return void
     */
    private static function fold_row(array &$acc, \stdClass $record, string $prefix, int $cmid): void {
        if ((int) $record->{$prefix . 'rows'} === 0) {
            return;
        }
        $views = (int) $record->{$prefix . 'views'};
        if ($cmid) {
            $acc['views'][$cmid] = ($acc['views'][$cmid] ?? 0) + $views;
        }
        if ($views > 0 || (float) $record->{$prefix . 'seconds'} > 0 || (int) $record->{$prefix . 'clicks'} > 0) {
            $acc['users'][(int) $record->userid] = true;
        }
    }

    /**
     * The numeric payload of an aggregable window.
     *
     * @param string $status 'noactivity' or 'active'.
     * @param int $population Trackable population.
     * @param array $window Folded window.
     *      Shape: array{views: array<int,int>, active: int}.
     * @param array $map Course map ({@see course_map::build()}).
     * @return array
     */
    private static function payload(string $status, int $population, array $window, array $map): array {
        $trackable = array_filter($map['cms'], fn(array $cm): bool => (bool) $cm['trackable']);
        $views = array_intersect_key($window['views'], $trackable);
        ksort($views);
        $cold = findings::cold_rule($views, $population)['cold'];
        return [
            'status' => $status,
            'population' => $population,
            'activeusers' => $window['active'],
            'reachpct' => round($window['active'] / $population * 100, 1),
            'trackablecms' => count($trackable),
            'coldcount' => count($cold),
            'cold' => self::cold_list($cold, $trackable),
            'bymod' => self::bymod($trackable, $cold),
        ];
    }

    /**
     * The stored cold list: cmid, module, name and pct of the median, capped at {@see self::MAX_COLD}.
     *
     * @param array $cold Cold cmid => unrounded pct.
     *      Shape: array<int,float>.
     * @param array $cms Trackable course-map cms keyed by cmid.
     * @return array[]
     */
    private static function cold_list(array $cold, array $cms): array {
        $list = [];
        foreach (array_slice($cold, 0, self::MAX_COLD, true) as $cmid => $pct) {
            $list[] = [
                'cmid' => (int) $cmid,
                'modname' => (string) $cms[$cmid]['modname'],
                'name' => (string) $cms[$cmid]['name'],
                'pct' => round($pct, 1),
            ];
        }
        return $list;
    }

    /**
     * Trackable and cold cm counts per module type.
     *
     * @param array $cms Trackable course-map cms keyed by cmid.
     * @param array $cold Cold cmid => pct.
     *      Shape: array<int,float>.
     * @return array<string,array{cms:int,cold:int}>
     */
    private static function bymod(array $cms, array $cold): array {
        $bymod = [];
        foreach ($cms as $cmid => $cm) {
            $mod = (string) $cm['modname'];
            $bymod[$mod] = $bymod[$mod] ?? ['cms' => 0, 'cold' => 0];
            $bymod[$mod]['cms']++;
            $bymod[$mod]['cold'] += isset($cold[$cmid]) ? 1 : 0;
        }
        ksort($bymod);
        return $bymod;
    }
}
