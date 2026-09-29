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

namespace local_datacurso_heatmap\local;

defined('MOODLE_INTERNAL') || die();

/**
 * 7x24 activity calendar (spec P2/7x24 Calendar, D8): reads only from
 * `local_datacurso_heatmap_hourly`, which never carries userids (D8) — this class deals purely in
 * distinct-active-user counts already aggregated per (course, group, closed hour) by
 * {@see aggregator::stage_hourly()}. The cohort filter deliberately never applies here (spec
 * P2/Cohort filter does not apply): hourly has no per-user grain to filter by cohort with.
 *
 * UI round 8 (binding decision, replaces UX round 7's two-mode design): the weekday-AVERAGED
 * `weekly` fallback mode is gone entirely -- {@see self::build()} now always returns one row per
 * REAL calendar date (`mode` is always `date`), because the caller ({@see \local_datacurso_heatmap\local\report}
 * date_filters()/view.php) enforces {@see \local_datacurso_heatmap\local\report::MAX_CALENDAR_RANGE_DAYS}
 * (31 days) server-side before this is ever called, so a range needing an averaged fallback should
 * never reach here. {@see self::MAX_RANGE_DAYS} is still enforced defensively HERE too (clamped,
 * never thrown, same "never throw" contract as {@see report::date_filters()}), so a direct/test
 * caller that skips the view's own clamping still gets a bounded, real-dates grid rather than an
 * unreadable wall of rows. This class stays pure data (never resolves day names or per-cell
 * accessible labels -- {@see \local_datacurso_heatmap\output\report_page::export_calendar()} does
 * that, same division of responsibility as before this round).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class calendar {
    /** @var int Hours per day. */
    private const HOURS_PER_DAY = 24;

    /**
     * @var int Longest range (in days, inclusive) this class will ever build as one row per real
     * date (UI round 8: kept here too as a defensive ceiling, mirroring
     * {@see \local_datacurso_heatmap\local\report::MAX_CALENDAR_RANGE_DAYS}, the actual single source
     * of truth view.php enforces before calling in).
     */
    public const MAX_RANGE_DAYS = 31;

    /**
     * Build the 7x24 grid for a course/group over a date range, in the current user's timezone
     * (spec P2/Teacher timezone rendering). Always one row per REAL calendar date (UI round 8: the
     * old weekday-averaged fallback is gone); a range longer than {@see self::MAX_RANGE_DAYS} is
     * clamped to that many days, ending at $end, rather than thrown or averaged away.
     *
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Requested group ID; 0 = whole course.
     * @return array{available: bool, suppressed: bool, population: int, timezone: string, mode: string, grid: array}
     */
    public static function build(\stdClass $course, int $start, int $end, int $groupid = 0): array {
        $empty = [
            'available' => false,
            'suppressed' => false,
            'population' => 0,
            'timezone' => '',
            'mode' => 'date',
            'grid' => [],
        ];
        $payload = self::grid_payload($course, $start, $end, $groupid);
        if (empty($payload['available'])) {
            return $empty;
        }
        if (!empty($payload['suppressed'])) {
            // Spec P2/Small group hidden: suppress rather than show partial/inferred data. Applied
            // uniformly to groupid=0 too, since a tiny course is exactly as identifying as a tiny
            // group (k-anonymity does not care which filter produced the small population).
            return [
                'available' => true,
                'suppressed' => true,
                'population' => (int) $payload['population'],
                'timezone' => '',
                'mode' => 'date',
                'grid' => [],
            ];
        }

        $rows = [];
        foreach ($payload['hours'] as [$hourstart, $activeusers]) {
            $rows[] = (object) ['hourstart' => (int) $hourstart, 'activeusers' => (int) $activeusers];
        }
        $timezone = \core_date::get_user_timezone_object();
        // Report-snapshots (design/Calendar payload): the grid itself is rendered HERE, at view time,
        // with the viewer's own timezone and the LIVE aggregation watermark, so a persisted payload
        // never freezes "no data" cells that have since been aggregated.
        $coveredto = (int) state::get('wm_hour', 0);

        return [
            'available' => true,
            'suppressed' => false,
            'population' => (int) $payload['population'],
            'timezone' => $timezone->getName(),
            'mode' => 'date',
            'grid' => self::build_date_grid($rows, (int) $payload['start'], (int) $payload['end'], $timezone,
                (int) $payload['coveredfrom'], $coveredto),
        ];
    }

    /**
     * Report-snapshots change: the raw, timezone-independent data behind {@see self::build()} --
     * exactly what a `calgrid:*` snapshot row stores (design/Calendar payload: the raw
     * `hourstart -> activeusers` list + coveredfrom + population, never the rendered grid). Routed
     * through {@see snapshot::fetch()} once the snapshot layer is available; before that (or with
     * the kill switch off) computed directly, so {@see self::build()}'s output is unchanged.
     *
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Requested group ID; 0 = whole course.
     * @return array{available: bool, suppressed: bool, population: int, start?: int, end?: int,
     *      coveredfrom?: int, hours?: array}
     */
    public static function grid_payload(\stdClass $course, int $start, int $end, int $groupid = 0): array {
        // Report-snapshots: clamp BEFORE routing through snapshot::fetch(), never inside the
        // uncached compute closure -- fetch()'s own custom-range classification (design/Staleness
        // policy: a custom range over MAX_INLINE_CUSTOM_DAYS always goes adhoc) must see the SAME
        // bounded window this method actually builds, or a raw caller skipping view.php's own
        // clamp (report::MAX_CALENDAR_RANGE_DAYS) would get routed to "always adhoc" for a range
        // that is, once clamped, well within the inline-compute limit.
        report::require_group_scope($course, $groupid);
        if ($end - $start > self::MAX_RANGE_DAYS * DAYSECS) {
            $start = $end - self::MAX_RANGE_DAYS * DAYSECS;
        }
        if (!snapshot::available() && !snapshot::building()) {
            return self::grid_payload_uncached($course, $start, $end, $groupid);
        }
        return snapshot::fetch('calgrid', $course, $start, $end, $groupid,
            fn() => self::grid_payload_uncached($course, $start, $end, $groupid));
    }

    /**
     * {@see self::grid_payload()}'s actual computation (hourly table only, never userids).
     *
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Requested group ID; 0 = whole course.
     * @return array
     */
    private static function grid_payload_uncached(\stdClass $course, int $start, int $end, int $groupid): array {
        global $DB;

        if (!$DB->get_manager()->table_exists('local_datacurso_heatmap_hourly')) {
            return ['available' => false, 'suppressed' => false, 'population' => 0];
        }

        $population = count(population::trackable_userids($course->id, $groupid));
        if ($population < config::min_cohort_size()) {
            return ['available' => true, 'suppressed' => true, 'population' => $population];
        }

        if ($end - $start > self::MAX_RANGE_DAYS * DAYSECS) {
            $start = $end - self::MAX_RANGE_DAYS * DAYSECS;
        }

        $rows = $DB->get_records_select(
            'local_datacurso_heatmap_hourly',
            'courseid = :courseid AND groupid = :groupid AND hourstart >= :start AND hourstart < :end',
            ['courseid' => $course->id, 'groupid' => $groupid, 'start' => $start, 'end' => $end],
            '',
            'id, hourstart, activeusers'
        );
        $hours = [];
        foreach ($rows as $row) {
            $hours[] = [(int) $row->hourstart, (int) $row->activeusers];
        }

        // An hour with no hourly row is a real 0 once the aggregator has processed it; it is only
        // "no data" before the course's first aggregated hour or at/after the aggregation watermark
        // (the latter is read live in build(), never persisted).
        $coveredfrom = (int) $DB->get_field_sql(
            'SELECT MIN(hourstart) FROM {local_datacurso_heatmap_hourly} WHERE courseid = :courseid',
            ['courseid' => $course->id]
        );

        return [
            'available' => true,
            'suppressed' => false,
            'population' => $population,
            'start' => $start,
            'end' => $end,
            'coveredfrom' => $coveredfrom,
            'hours' => $hours,
        ];
    }

    /**
     * Distinct active-student daily trend (UI round 8): one point per REAL calendar day in
     * [$start, $end), counting DISTINCT trackable user ids active that day from
     * {@see \local_datacurso_heatmap_daily} (D3/D6 aggregate, never raw logs). Group scoping reuses
     * the exact same access rules as everywhere else in this report -- {@see population
     * ::trackable_userids()} already resolves "who counts" for this (course, group) pair, and this
     * method intersects it against the daily rows in PHP, rather than re-deriving a group filter in
     * SQL. A day with genuinely zero active students still gets an explicit `count: 0` entry (never
     * a gap), so the trend chart never silently skips a quiet day.
     *
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp (same range as {@see self::build()}).
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Requested group ID; 0 = whole course.
     * @return array{available: bool, suppressed: bool, population: int, days: array}
     *              `days` is a list of {date: 'Y-m-d', count: int}, one per calendar day in range,
     *              in ascending order.
     */
    public static function daily_trend(\stdClass $course, int $start, int $end, int $groupid = 0): array {
        // Report-snapshots: same reason as {@see self::grid_payload()} -- clamp BEFORE fetch()
        // classifies the range, not inside the uncached compute closure.
        report::require_group_scope($course, $groupid);
        if ($end - $start > self::MAX_RANGE_DAYS * DAYSECS) {
            $start = $end - self::MAX_RANGE_DAYS * DAYSECS;
        }
        if (!snapshot::available() && !snapshot::building()) {
            return self::daily_trend_uncached($course, $start, $end, $groupid);
        }
        return snapshot::fetch('caltrend', $course, $start, $end, $groupid,
            fn() => self::daily_trend_uncached($course, $start, $end, $groupid));
    }

    /**
     * {@see self::daily_trend()}'s actual computation; its output is UTC-day keyed and language
     * independent, so it is persisted as-is in a `caltrend:*` snapshot row.
     *
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Requested group ID; 0 = whole course.
     * @return array{available: bool, suppressed: bool, population: int, days: array}
     */
    private static function daily_trend_uncached(\stdClass $course, int $start, int $end, int $groupid): array {
        global $DB;

        $empty = ['available' => false, 'suppressed' => false, 'population' => 0, 'days' => []];
        if (!$DB->get_manager()->table_exists('local_datacurso_heatmap_daily')) {
            return $empty;
        }

        $trackable = population::trackable_userids($course->id, $groupid);
        $population = count($trackable);
        if ($population < config::min_cohort_size()) {
            return ['available' => true, 'suppressed' => true, 'population' => $population, 'days' => []];
        }

        if ($end - $start > self::MAX_RANGE_DAYS * DAYSECS) {
            $start = $end - self::MAX_RANGE_DAYS * DAYSECS;
        }
        $trackableset = array_flip($trackable);

        // Bugfix (calendar_build_test coverage): $start/$end are half-open Unix timestamps aligned
        // to LOCAL-timezone midnights ({@see \local_datacurso_heatmap\local\report::date_filters()}).
        // Both are shifted by the exact same timezone offset, so ($end - $start) is always an EXACT
        // multiple of DAYSECS regardless of that offset -- the day COUNT must be derived from that
        // difference, never from comparing a UTC-realigned $cursor against the still
        // offset-shifted $end (the old `for ($cursor = ...; $cursor < $end; ...)` loop re-aligned
        // only the start to UTC midnight and then compared against the untouched, locally-shifted
        // $end, which silently added one extra day for any non-UTC timezone with a positive offset).
        // $aligned (UTC midnight of $start's own calendar day) is <= $start whenever the offset is
        // non-zero, so it must ALSO be the query's lower bound below -- querying with the original,
        // still-offset $start would silently exclude that first UTC-aligned day's own row(s)
        // (`day` >= a timestamp a few hours AFTER that row's own `day` value).
        $numdays = (int) round(($end - $start) / DAYSECS);
        $aligned = $start - ($start % DAYSECS);

        // `day` is midnight UTC (see aggregator::stage_daily()'s own $dayexpr), so days are keyed
        // and iterated in UTC here too, same convention every other daily-table reader in this
        // plugin already relies on -- never re-derived per the teacher's own timezone, which the
        // hourly-based grid above (a DIFFERENT table) already handles separately.
        $recordset = $DB->get_recordset_sql(
            'SELECT DISTINCT day, userid FROM {local_datacurso_heatmap_daily}
              WHERE courseid = :courseid AND day >= :start AND day < :end',
            ['courseid' => $course->id, 'start' => $aligned, 'end' => $end]
        );
        $byday = [];
        foreach ($recordset as $row) {
            $userid = (int) $row->userid;
            if (!isset($trackableset[$userid])) {
                continue;
            }
            $byday[(int) $row->day][$userid] = true;
        }
        $recordset->close();

        $days = [];
        for ($i = 0; $i < $numdays; $i++) {
            $cursor = $aligned + ($i * DAYSECS);
            $days[] = [
                'date' => gmdate('Y-m-d', $cursor),
                'count' => isset($byday[$cursor]) ? count($byday[$cursor]) : 0,
            ];
        }

        return ['available' => true, 'suppressed' => false, 'population' => $population, 'days' => $days];
    }

    /**
     * Build one row per REAL calendar date in [$start, $end) (UX round 7 `date` mode): every cell
     * is the EXACT `activeusers` recorded for that date+hour (never averaged), so a teacher looking
     * at "the last 7 days" sees those 7 actual dates, in order, each with its own real numbers.
     *
     * @param iterable $rows Raw {@see \local_datacurso_heatmap_hourly} rows (id, hourstart, activeusers).
     * @param int $start Inclusive Unix timestamp (range start, same as {@see self::build()}).
     * @param int $end Exclusive Unix timestamp (range end).
     * @param \DateTimeZone $timezone Teacher's own timezone.
     * @param int $coveredfrom First aggregated hour of the course (0 = nothing aggregated yet).
     * @param int $coveredto Aggregation watermark: hours at or after it are not aggregated yet.
     * @return array List of {date: 'Y-m-d', dow: int, cells: {hour: int, nodata: bool, count: int}[]}.
     */
    private static function build_date_grid(iterable $rows, int $start, int $end, \DateTimeZone $timezone,
            int $coveredfrom = 0, int $coveredto = 0): array {
        $bydate = [];
        foreach ($rows as $row) {
            $moment = (new \DateTimeImmutable('@' . $row->hourstart))->setTimezone($timezone);
            $datekey = $moment->format('Y-m-d');
            $hour = (int) $moment->format('G');
            $bydate[$datekey][$hour] = ($bydate[$datekey][$hour] ?? 0) + (int) $row->activeusers;
        }

        $grid = [];
        $cursor = (new \DateTimeImmutable('@' . $start))->setTimezone($timezone);
        $enddate = (new \DateTimeImmutable('@' . $end))->setTimezone($timezone);
        while ($cursor < $enddate) {
            $datekey = $cursor->format('Y-m-d');
            $cells = [];
            for ($hour = 0; $hour < self::HOURS_PER_DAY; $hour++) {
                $count = $bydate[$datekey][$hour] ?? null;
                $hourstart = $cursor->setTime($hour, 0)->getTimestamp();
                $covered = $coveredfrom > 0 && $hourstart >= $coveredfrom && $hourstart < $coveredto;
                $cells[] = [
                    'hour' => $hour,
                    'nodata' => $count === null && !$covered,
                    'count' => $count ?? 0,
                ];
            }
            $grid[] = ['date' => $datekey, 'dow' => (int) $cursor->format('w'), 'cells' => $cells];
            $cursor = $cursor->modify('+1 day');
        }
        return $grid;
    }
}
