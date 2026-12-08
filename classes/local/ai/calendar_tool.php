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

namespace local_datacurso_heatmap\local\ai;

use local_datacurso_heatmap\local\calendar;
use local_datacurso_heatmap\local\snapshot_pending;

/**
 * The Activity per hour tab for the AI, summarised instead of the 7x24 grid of every day: active
 * students added up per hour of the day and per weekday in the user's timezone, plus the distinct
 * active students of each day. Up to 31 days, like the tab; under the minimum group size nothing.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class calendar_tool {
    /** @var string[] ISO weekday number => English name. */
    private const WEEKDAYS = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday',
        6 => 'Saturday', 7 => 'Sunday'];

    /**
     * Build the calendar answer.
     *
     * @param int $courseid Course id.
     * @param array $filters Unprefixed filters (from, to, groupid).
     * @return array{meta: array, timezone: string, hours: array[], weekdays: array[], days: array[]}
     */
    public static function run(int $courseid, array $filters): array {
        $request = course_request::open($courseid, 'calendar', $filters);
        $response = $request->response();
        $timezone = \core_date::get_user_timezone_object();
        $summary = ['hours' => [], 'weekdays' => [], 'days' => []];
        if (!$request->noaccess()) {
            $summary = self::summary($request, $timezone);
        }
        return [
            'meta' => $response->export(),
            'timezone' => $timezone->getName(),
            'hours' => $summary['hours'],
            'weekdays' => $summary['weekdays'],
            'days' => $summary['days'],
        ];
    }

    /**
     * Hours, weekdays and days of the request's period.
     *
     * @param course_request $request Request.
     * @param \DateTimeZone $timezone User timezone.
     * @return array{hours: array[], weekdays: array[], days: array[]}
     */
    private static function summary(course_request $request, \DateTimeZone $timezone): array {
        $empty = ['hours' => [], 'weekdays' => [], 'days' => []];
        $course = $request->course();
        $dates = $request->tab()['dates'];
        $groupid = $request->groupid();
        try {
            $payload = calendar::grid_payload($course, $dates['start'], $dates['end'], $groupid);
            $trend = calendar::daily_trend($course, $dates['start'], $dates['end'], $groupid);
        } catch (snapshot_pending $exception) {
            $request->response()->mark_pending();
            return $empty;
        }
        if (empty($payload['available'])) {
            return $empty;
        }
        $request->response()->set_population((int) $payload['population'], !empty($payload['suppressed']));
        if ($request->response()->suppressed()) {
            return $empty;
        }
        if ($request->response()->mark_empty_population()) {
            return $empty;
        }
        $hours = $payload['hours'] ?? [];
        if (!self::has_activity($hours, $trend)) {
            $request->response()->mark_nodata();
            return $empty;
        }
        return [
            'hours' => self::by_hour($hours, $timezone),
            'weekdays' => self::by_weekday($hours, $timezone),
            'days' => self::days($trend),
        ];
    }

    /**
     * Whether any student was active in the period, in the hours or in the days.
     *
     * @param array $hours [hourstart, activeusers] pairs.
     * @param array $trend {@see calendar::daily_trend()} result.
     * @return bool
     */
    private static function has_activity(array $hours, array $trend): bool {
        foreach ($hours as [, $activeusers]) {
            if ((int) $activeusers > 0) {
                return true;
            }
        }
        foreach (($trend['days'] ?? []) as $day) {
            if ((int) $day['count'] > 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Active students added up per hour of the day (0-23), every hour listed.
     *
     * @param array $hours [hourstart, activeusers] pairs.
     * @param \DateTimeZone $timezone User timezone.
     * @return array[] {hour, activestudenthours}.
     */
    private static function by_hour(array $hours, \DateTimeZone $timezone): array {
        $zero = array_fill(0, 24, 0);
        $totals = self::buckets($hours, $timezone, 'G', $zero);
        $keys = array_keys($totals);
        return array_map(
            fn(int $hour, int $total): array => ['hour' => $hour, 'activestudenthours' => $total],
            $keys,
            $totals
        );
    }

    /**
     * Active students added up per weekday, Monday (1) to Sunday (7).
     *
     * @param array $hours [hourstart, activeusers] pairs.
     * @param \DateTimeZone $timezone User timezone.
     * @return array[] {weekday, name, activestudenthours}.
     */
    private static function by_weekday(array $hours, \DateTimeZone $timezone): array {
        $zero = array_fill(1, 7, 0);
        $totals = self::buckets($hours, $timezone, 'N', $zero);
        $keys = array_keys($totals);
        return array_map(fn(int $weekday, int $total): array => [
            'weekday' => $weekday,
            'name' => self::WEEKDAYS[$weekday],
            'activestudenthours' => $total,
        ], $keys, $totals);
    }

    /**
     * Add up active students into local-time buckets.
     *
     * @param array $hours [hourstart, activeusers] pairs.
     * @param \DateTimeZone $timezone User timezone.
     * @param string $format Date format of the bucket key: G (hour) or N (ISO weekday).
     * @param array $totals Zero totals keyed by bucket.
     * @return array<int,int> Bucket => total.
     */
    private static function buckets(array $hours, \DateTimeZone $timezone, string $format, array $totals): array {
        foreach ($hours as [$hourstart, $activeusers]) {
            $local = (new \DateTimeImmutable('@' . (int) $hourstart))->setTimezone($timezone);
            $key = (int) $local->format($format);
            $totals[$key] += (int) $activeusers;
        }
        return $totals;
    }

    /**
     * Distinct active students of each day.
     *
     * @param array $trend {@see calendar::daily_trend()} result.
     * @return array[] {date, activestudents}.
     */
    private static function days(array $trend): array {
        if (empty($trend['available']) || !empty($trend['suppressed'])) {
            return [];
        }
        $rows = [];
        foreach ($trend['days'] as $day) {
            $rows[] = ['date' => (string) $day['date'], 'activestudents' => (int) $day['count']];
        }
        return $rows;
    }
}
