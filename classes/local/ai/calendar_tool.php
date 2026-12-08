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
use local_datacurso_heatmap\local\state;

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
     * @return array{meta: array, timezone: string, measuredfrom: ?string, measuredto: ?string, hours: array[],
     *     weekdays: array[], days: array[]}
     */
    public static function run(int $courseid, array $filters): array {
        $request = course_request::open($courseid, 'calendar', $filters);
        $response = $request->response();
        $timezone = \core_date::get_user_timezone_object();
        $summary = ['hours' => [], 'weekdays' => [], 'days' => [], 'measuredfrom' => null, 'measuredto' => null];
        if (!$request->noaccess()) {
            $summary = self::summary($request, $timezone);
        }
        return [
            'meta' => $response->export(),
            'timezone' => $timezone->getName(),
            'measuredfrom' => $summary['measuredfrom'],
            'measuredto' => $summary['measuredto'],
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
     * @return array{hours: array[], weekdays: array[], days: array[], measuredfrom: ?string, measuredto: ?string}
     */
    private static function summary(course_request $request, \DateTimeZone $timezone): array {
        $empty = ['hours' => [], 'weekdays' => [], 'days' => [], 'measuredfrom' => null, 'measuredto' => null];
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
        // The measured range [coveredfrom, coveredto): coveredto is the live hourly watermark, as in calendar::build().
        $coveredfrom = (int) $payload['coveredfrom'];
        $coveredto = (int) state::get('wm_hour', 0);
        $measured = $coveredfrom > 0 && $coveredto > $coveredfrom;
        if (self::is_partial($dates, $coveredfrom, $coveredto)) {
            $request->response()->mark_calendar_partial();
        }
        return [
            'hours' => self::by_hour($hours, $timezone),
            'weekdays' => self::by_weekday($hours, $timezone),
            'days' => self::days($trend, $coveredfrom, $coveredto),
            'measuredfrom' => $measured ? self::iso($coveredfrom, $timezone) : null,
            'measuredto' => $measured ? self::iso($coveredto, $timezone) : null,
        ];
    }

    /**
     * Whether some hour of the period (up to the current hour) was not measured.
     *
     * @param array $dates Period with `start` and `end` timestamps.
     * @param int $coveredfrom First measured hour (0 = nothing measured).
     * @param int $coveredto Hourly aggregation watermark.
     * @return bool
     */
    private static function is_partial(array $dates, int $coveredfrom, int $coveredto): bool {
        if ($coveredfrom <= 0) {
            return true;
        }
        // Hours that have not happened yet are not "unmeasured", nor is the last closed hour: the
        // hourly aggregation always runs one hour behind the clock, so only a longer lag counts.
        $end = min((int) $dates['end'], intdiv(time(), HOURSECS) * HOURSECS - HOURSECS);
        return (int) $dates['start'] < $coveredfrom || $end > $coveredto;
    }

    /**
     * A timestamp as an ISO 8601 date and time in the user's timezone.
     *
     * @param int $timestamp Unix timestamp.
     * @param \DateTimeZone $timezone User timezone.
     * @return string
     */
    private static function iso(int $timestamp, \DateTimeZone $timezone): string {
        return (new \DateTimeImmutable('@' . $timestamp))->setTimezone($timezone)->format('c');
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
     * @param int $coveredfrom First measured hour (0 = nothing measured).
     * @param int $coveredto Hourly aggregation watermark.
     * @return array[] {date, activestudents}; activestudents is null for a day that was not measured at all.
     */
    private static function days(array $trend, int $coveredfrom, int $coveredto): array {
        if (empty($trend['available']) || !empty($trend['suppressed'])) {
            return [];
        }
        $rows = [];
        foreach ($trend['days'] as $day) {
            // Day keys are UTC days; a day is unmeasured only when it lies entirely outside the measured range.
            $daystart = (int) strtotime($day['date'] . ' UTC');
            $unmeasured = $coveredfrom <= 0 || $daystart + DAYSECS <= $coveredfrom || $daystart >= $coveredto;
            $rows[] = ['date' => (string) $day['date'], 'activestudents' => $unmeasured ? null : (int) $day['count']];
        }
        return $rows;
    }
}
