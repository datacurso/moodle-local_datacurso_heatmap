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

defined('MOODLE_INTERNAL') || die();

/**
 * 7x24 activity calendar (spec P2/7x24 Calendar, D8): reads only from
 * `local_datcursoheatmap_hourly`, which never carries userids (D8) — this class deals purely in
 * distinct-active-user counts already aggregated per (course, group, closed hour) by
 * {@see aggregator::stage_hourly()}. The cohort filter deliberately never applies here (spec
 * P2/Cohort filter does not apply): hourly has no per-user grain to filter by cohort with.
 *
 * UX round 7 (binding user feedback: "if I choose the last 7 days I expect to see those 7 days up
 * to today, but it shows the same grid with other colours"): a teacher picking a short range wants
 * to see the ACTUAL dates in that range, not a weekday-averaged grid that looks identical no
 * matter which days were selected. {@see self::build()} therefore returns one of two modes:
 * `date` (one row per REAL calendar date in the range, cell = the exact recorded activeusers for
 * that date+hour, no averaging at all) when the range spans at most {@see self::MAX_DATE_MODE_DAYS}
 * days, or `weekly` (the original weekday x hour average) for a longer range, where showing one row
 * per date would either be unreadable (months of rows) or misleadingly implies day-to-day
 * precision an averaged view does not have. This class stays pure data either way (never resolves
 * day names or per-cell accessible labels -- {@see \local_datcursoheatmap\output\report_page
 * ::export_calendar()} does that, same division of responsibility as before this round).
 *
 * @package local_datcursoheatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class calendar {
    /** @var int Days shown per week-row grouping; kept explicit for readability at call sites. */
    private const DAYS_PER_WEEK = 7;

    /** @var int Hours per day. */
    private const HOURS_PER_DAY = 24;

    /**
     * @var int Longest range (in days, inclusive) still shown as one row per real date (UX round
     * 7). A longer range falls back to the weekday-averaged `weekly` mode instead.
     */
    private const MAX_DATE_MODE_DAYS = 31;

    /**
     * Build the 7x24 grid for a course/group over a date range, in the current user's timezone
     * (spec P2/Teacher timezone rendering). Returns real per-date rows (`mode` = `date`) for a
     * range of at most {@see self::MAX_DATE_MODE_DAYS} days, or the original weekday-averaged rows
     * (`mode` = `weekly`) for a longer one (UX round 7, see this class's own docblock for why).
     *
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Requested group ID; 0 = whole course.
     * @return array{available: bool, suppressed: bool, population: int, timezone: string, mode: string, grid: array}
     */
    public static function build(\stdClass $course, int $start, int $end, int $groupid = 0): array {
        global $DB;

        $empty = [
            'available' => false,
            'suppressed' => false,
            'population' => 0,
            'timezone' => '',
            'mode' => 'weekly',
            'grid' => [],
        ];
        if (!$DB->get_manager()->table_exists('local_datcursoheatmap_hourly')) {
            return $empty;
        }

        $population = count(population::trackable_userids($course->id, $groupid));
        if ($population < config::min_cohort_size()) {
            // Spec P2/Small group hidden: suppress rather than show partial/inferred data. Applied
            // uniformly to groupid=0 too, since a tiny course is exactly as identifying as a tiny
            // group (k-anonymity does not care which filter produced the small population).
            return [
                'available' => true,
                'suppressed' => true,
                'population' => $population,
                'timezone' => '',
                'mode' => 'weekly',
                'grid' => [],
            ];
        }

        $rows = $DB->get_records_select(
            'local_datcursoheatmap_hourly',
            'courseid = :courseid AND groupid = :groupid AND hourstart >= :start AND hourstart < :end',
            ['courseid' => $course->id, 'groupid' => $groupid, 'start' => $start, 'end' => $end],
            '',
            'id, hourstart, activeusers'
        );

        $timezone = \core_date::get_user_timezone_object();
        $rangedays = (int) floor(($end - $start) / DAYSECS);

        if ($rangedays > 0 && $rangedays <= self::MAX_DATE_MODE_DAYS) {
            return [
                'available' => true,
                'suppressed' => false,
                'population' => $population,
                'timezone' => $timezone->getName(),
                'mode' => 'date',
                'grid' => self::build_date_grid($rows, $start, $end, $timezone),
            ];
        }

        return [
            'available' => true,
            'suppressed' => false,
            'population' => $population,
            'timezone' => $timezone->getName(),
            'mode' => 'weekly',
            'grid' => self::build_weekly_grid($rows, $timezone),
        ];
    }

    /**
     * Build one row per REAL calendar date in [$start, $end) (UX round 7 `date` mode): every cell
     * is the EXACT `activeusers` recorded for that date+hour (never averaged), so a teacher looking
     * at "the last 7 days" sees those 7 actual dates, in order, each with its own real numbers.
     *
     * @param iterable $rows Raw {@see \local_datcursoheatmap_hourly} rows (id, hourstart, activeusers).
     * @param int $start Inclusive Unix timestamp (range start, same as {@see self::build()}).
     * @param int $end Exclusive Unix timestamp (range end).
     * @param \DateTimeZone $timezone Teacher's own timezone.
     * @return array List of {date: 'Y-m-d', dow: int, cells: {hour: int, nodata: bool, count: int}[]}.
     */
    private static function build_date_grid(iterable $rows, int $start, int $end, \DateTimeZone $timezone): array {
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
                $cells[] = [
                    'hour' => $hour,
                    'nodata' => $count === null,
                    'count' => $count ?? 0,
                ];
            }
            $grid[] = ['date' => $datekey, 'dow' => (int) $cursor->format('w'), 'cells' => $cells];
            $cursor = $cursor->modify('+1 day');
        }
        return $grid;
    }

    /**
     * Build the original weekday x hour AVERAGED grid (`weekly` mode, unchanged since round 3):
     * used only for a range longer than {@see self::MAX_DATE_MODE_DAYS} days, where one row per
     * real date would be unreadable.
     *
     * @param iterable $rows Raw {@see \local_datcursoheatmap_hourly} rows (id, hourstart, activeusers).
     * @param \DateTimeZone $timezone Teacher's own timezone.
     * @return array List of {dow: int, cells: {dow: int, hour: int, nodata: bool, avg: float}[]}.
     */
    private static function build_weekly_grid(iterable $rows, \DateTimeZone $timezone): array {
        $buckets = [];
        foreach ($rows as $row) {
            $moment = (new \DateTimeImmutable('@' . $row->hourstart))->setTimezone($timezone);
            $dow = (int) $moment->format('w');
            $hour = (int) $moment->format('G');
            $key = $dow . ':' . $hour;
            if (!isset($buckets[$key])) {
                $buckets[$key] = ['sum' => 0, 'count' => 0];
            }
            $buckets[$key]['sum'] += (int) $row->activeusers;
            $buckets[$key]['count']++;
        }

        $grid = [];
        for ($dow = 0; $dow < self::DAYS_PER_WEEK; $dow++) {
            $cells = [];
            for ($hour = 0; $hour < self::HOURS_PER_DAY; $hour++) {
                $bucket = $buckets[$dow . ':' . $hour] ?? null;
                if ($bucket === null) {
                    $cells[] = ['dow' => $dow, 'hour' => $hour, 'nodata' => true, 'avg' => 0.0];
                    continue;
                }
                $avg = $bucket['sum'] / $bucket['count'];
                $cells[] = ['dow' => $dow, 'hour' => $hour, 'nodata' => false, 'avg' => round($avg, 1)];
            }
            $grid[] = ['dow' => $dow, 'cells' => $cells];
        }
        return $grid;
    }
}
