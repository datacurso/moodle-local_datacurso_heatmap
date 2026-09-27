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
     * Build the 7x24 grid for a course/group over a date range, averaged per (day-of-week, hour)
     * slot and converted to the current user's timezone (spec P2/Teacher timezone rendering).
     *
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Requested group ID; 0 = whole course.
     * @return array{available: bool, suppressed: bool, population: int, timezone: string, grid: array}
     */
    public static function build(\stdClass $course, int $start, int $end, int $groupid = 0): array {
        global $DB;

        $empty = [
            'available' => false,
            'suppressed' => false,
            'population' => 0,
            'timezone' => '',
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

        $max = 0.0;
        foreach ($buckets as $bucket) {
            $max = max($max, $bucket['sum'] / $bucket['count']);
        }

        $grid = [];
        for ($dow = 0; $dow < self::DAYS_PER_WEEK; $dow++) {
            $cells = [];
            for ($hour = 0; $hour < self::HOURS_PER_DAY; $hour++) {
                $bucket = $buckets[$dow . ':' . $hour] ?? null;
                if ($bucket === null) {
                    $cells[] = ['dow' => $dow, 'hour' => $hour, 'nodata' => true, 'avg' => 0.0, 'level' => 0];
                    continue;
                }
                $avg = $bucket['sum'] / $bucket['count'];
                $level = $max > 0 ? (int) round(min(100, $avg / $max * 100)) : 0;
                $cells[] = ['dow' => $dow, 'hour' => $hour, 'nodata' => false, 'avg' => round($avg, 1), 'level' => $level];
            }
            $grid[] = ['dow' => $dow, 'cells' => $cells];
        }

        return [
            'available' => true,
            'suppressed' => false,
            'population' => $population,
            'timezone' => $timezone->getName(),
            'grid' => $grid,
        ];
    }
}
