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

namespace local_datacurso_heatmap\local\charts;

/**
 * The figures behind the charts of the Summary and of the activity-per-hour tabs, shaped for the
 * chart code and for its accessible table.
 *
 * Nothing here is per person. A value that comes from fewer students than the minimum group size
 * is left empty (null) and counted in `hidden`, so the chart can say "Hidden for privacy"; a zero
 * stays a zero because it says nobody was there. The functions are pure: the caller reads the data.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class chart_data {
    /** @var int Hours of a day. */
    private const HOURS = 24;

    /** @var int Days of a week. */
    private const WEEKDAYS = 7;

    /**
     * A figure counting students, or null when it is under the minimum group size.
     *
     * @param int|float $value The figure.
     * @param int $floor Minimum group size.
     * @return int|float|null The figure; null when it lies between zero and the minimum.
     */
    public static function floor(int|float $value, int $floor): int|float|null {
        return ($value > 0 && $value < $floor) ? null : $value;
    }

    /**
     * The active students of a period and of the previous one, point by point. The previous
     * period is lined up by position, so its first point sits under the first point of the period.
     *
     * @param array $current Points of the period. Shape: list of {label: string, count: int}.
     * @param array $previous Points of the previous period, same shape; may be shorter or empty.
     * @param int $floor Minimum group size.
     * @return array{labels: string[], current: array, previous: array, hidden: int}
     */
    public static function active_series(array $current, array $previous, int $floor): array {
        $labels = [];
        $values = [];
        $before = [];
        $hidden = 0;
        $previous = array_values($previous);
        foreach (array_values($current) as $index => $point) {
            $labels[] = (string) $point['label'];
            $value = self::floor((int) $point['count'], $floor);
            $values[] = $value;
            $hidden += $value === null ? 1 : 0;
            if (!isset($previous[$index])) {
                $before[] = null;
                continue;
            }
            $earlier = self::floor((int) $previous[$index]['count'], $floor);
            $before[] = $earlier;
            $hidden += $earlier === null ? 1 : 0;
        }
        return ['labels' => $labels, 'current' => $values, 'previous' => $before, 'hidden' => $hidden];
    }

    /**
     * The views of each type of activity, biggest first. A type that students opened is listed;
     * its value is empty when no more than a few students opened any of its activities.
     *
     * @param array[] $activities Activities with type, visible, reachcount and views.
     * @param int $floor Minimum group size.
     * @return array[] List of {type: string, value: ?int}.
     */
    public static function by_type(array $activities, int $floor): array {
        $types = [];
        foreach ($activities as $activity) {
            if (!$activity['visible'] || (int) $activity['reachcount'] <= 0) {
                continue;
            }
            $type = (string) $activity['type'];
            $types[$type] ??= ['type' => $type, 'views' => 0, 'reach' => 0];
            $types[$type]['views'] += (int) $activity['views'];
            $types[$type]['reach'] = max($types[$type]['reach'], (int) $activity['reachcount']);
        }
        uasort($types, fn(array $a, array $b): int => $b['views'] <=> $a['views']);
        return array_values(array_map(
            fn(array $row): array => [
                'type' => $row['type'],
                'value' => self::floor($row['reach'], $floor) === null ? null : $row['views'],
            ],
            $types
        ));
    }

    /**
     * The most and the least visited activities students can see, by the share of students that
     * reached them. An activity never appears in both lists.
     *
     * @param array[] $activities Activities in course order with name, visible, reachcount and reachpct.
     * @param int $limit Longest list.
     * @param int $floor Minimum group size.
     * @return array{most: array[], least: array[], hidden: int} Items are {name: string, value: ?int}.
     */
    public static function ranking(array $activities, int $limit, int $floor): array {
        $visible = array_values(array_filter($activities, fn(array $activity): bool => (bool) $activity['visible']));
        // PHP sorts are stable: equal reach keeps the course order.
        $bymost = $visible;
        usort($bymost, fn(array $a, array $b): int => $b['reachcount'] <=> $a['reachcount']);
        $most = array_slice($bymost, 0, min($limit, (int) ceil(count($visible) / 2)));
        $mostcmids = array_column($most, 'cmid');
        $rest = array_values(array_filter($visible, fn(array $activity): bool => !in_array($activity['cmid'], $mostcmids, true)));
        usort($rest, fn(array $a, array $b): int => $a['reachcount'] <=> $b['reachcount']);
        $least = array_slice($rest, 0, $limit);
        $hidden = 0;
        $item = function (array $activity) use ($floor, &$hidden): array {
            $shown = self::floor((int) $activity['reachcount'], $floor);
            $hidden += $shown === null ? 1 : 0;
            return ['name' => (string) $activity['name'], 'value' => $shown === null ? null : (int) $activity['reachpct']];
        };
        return ['most' => array_map($item, $most), 'least' => array_map($item, $least), 'hidden' => $hidden];
    }

    /**
     * Visits and active students per month. A month with only a few students is left empty in
     * both series.
     *
     * @param array[] $months List of {label: string, active: int, views: int}.
     * @param int $floor Minimum group size.
     * @return array{labels: string[], visits: array, active: array, hidden: int}
     */
    public static function monthly(array $months, int $floor): array {
        $result = ['labels' => [], 'visits' => [], 'active' => [], 'hidden' => 0];
        foreach ($months as $month) {
            $active = self::floor((int) $month['active'], $floor);
            $result['labels'][] = (string) $month['label'];
            $result['active'][] = $active;
            $result['visits'][] = $active === null ? null : (int) $month['views'];
            $result['hidden'] += $active === null ? 1 : 0;
        }
        return $result;
    }

    /**
     * The average of active students per day for each weekday, Monday first.
     *
     * @param array[] $days List of {label: Y-m-d, count: int}.
     * @param int $floor Minimum group size.
     * @return array{values: array, hidden: int} Seven values; null for a weekday that is hidden
     *      or that the period does not contain.
     */
    public static function weekday(array $days, int $floor): array {
        $groups = array_fill(1, self::WEEKDAYS, []);
        foreach ($days as $day) {
            $groups[(int) gmdate('N', (int) strtotime($day['label'] . ' UTC'))][] = (int) $day['count'];
        }
        return self::averages($groups, $floor);
    }

    /**
     * The average of active students per hour of the day, over the dates of the grid. An hour
     * without data is left out of its average.
     *
     * @param array $grid Rows of {@see \local_datacurso_heatmap\local\calendar::build()}.
     * @param int $floor Minimum group size.
     * @return array{values: array, hidden: int} Twenty-four values.
     */
    public static function hours(array $grid, int $floor): array {
        $groups = array_fill(0, self::HOURS, []);
        foreach ($grid as $row) {
            foreach ($row['cells'] as $cell) {
                if (!$cell['nodata']) {
                    $groups[(int) $cell['hour']][] = (int) $cell['count'];
                }
            }
        }
        return self::averages($groups, $floor);
    }

    /**
     * The average of active students for each weekday and hour of the day, over the dates of the
     * grid: one cell per weekday (Monday first) and hour. An hour without data is left out of its
     * average; a weekday the period does not contain, and an average from only a few students, are
     * left empty (null).
     *
     * @param array $grid Rows of {@see \local_datacurso_heatmap\local\calendar::build()}.
     * @param int $floor Minimum group size.
     * @return array{cells: array[], max: int|float, hidden: int} Cells are [hour, row, value|null]; row 0 is Monday.
     */
    public static function weekday_hour(array $grid, int $floor): array {
        $groups = [];
        foreach ($grid as $row) {
            $weekday = ((int) $row['dow'] + 6) % self::WEEKDAYS;
            foreach ($row['cells'] as $cell) {
                if (!$cell['nodata']) {
                    $groups[$weekday][(int) $cell['hour']][] = (int) $cell['count'];
                }
            }
        }
        $cells = [];
        $max = 0;
        $hidden = 0;
        for ($weekday = 0; $weekday < self::WEEKDAYS; $weekday++) {
            for ($hour = 0; $hour < self::HOURS; $hour++) {
                $counts = $groups[$weekday][$hour] ?? [];
                $value = $counts ? self::floor(self::average($counts), $floor) : null;
                $hidden += ($counts && $value === null) ? 1 : 0;
                $max = max($max, (int) ceil((float) $value));
                $cells[] = [$hour, $weekday, $value];
            }
        }
        return ['cells' => $cells, 'max' => $max, 'hidden' => $hidden];
    }

    /**
     * Averages of groups of counts, hiding those under the minimum.
     *
     * @param array[] $groups Counts per group.
     * @param int $floor Minimum group size.
     * @return array{values: array, hidden: int}
     */
    private static function averages(array $groups, int $floor): array {
        $values = [];
        $hidden = 0;
        foreach ($groups as $counts) {
            if (!$counts) {
                $values[] = null;
                continue;
            }
            $shown = self::floor(self::average($counts), $floor);
            $values[] = $shown;
            $hidden += $shown === null ? 1 : 0;
        }
        return ['values' => $values, 'hidden' => $hidden];
    }

    /**
     * The average of some counts, one decimal, an integer when it has no decimals.
     *
     * @param int[] $counts Counts, not empty.
     * @return int|float
     */
    private static function average(array $counts): int|float {
        $average = round(array_sum($counts) / count($counts), 1);
        return $average == (int) $average ? (int) $average : $average;
    }

    /**
     * The path of a small trend line (a sparkline) for an SVG of the given size. A hidden value
     * breaks the line; a lone point is a zero-length stroke, which a round line cap draws as a dot.
     *
     * @param array $values Values in order; null = hidden.
     * @param int $width Width of the drawing.
     * @param int $height Height of the drawing.
     * @param int $pad Margin kept free on every side, so a stroke on the edge is never cut.
     * @return string[] One path (`M x y L x y ...`) per run of shown values.
     */
    public static function sparkline(array $values, int $width, int $height, int $pad = 0): array {
        $values = array_values($values);
        $shown = array_filter($values, fn($value): bool => $value !== null);
        if (!$shown) {
            return [];
        }
        $lowest = min($shown);
        $range = max($shown) - $lowest;
        $last = max(1, count($values) - 1);
        $drawn = max(1, $width - 2 * $pad);
        $high = max(1, $height - 2 * $pad);
        $format = fn(float $number): string => rtrim(rtrim(number_format($number, 1, '.', ''), '0'), '.');
        $runs = [];
        $run = [];
        foreach ($values as $index => $value) {
            if ($value === null) {
                $runs[] = $run;
                $run = [];
                continue;
            }
            $top = $range > 0 ? $pad + $high - ($value - $lowest) / $range * $high : $height / 2;
            $run[] = $format($pad + $index / $last * $drawn) . ' ' . $format($top);
        }
        $runs[] = $run;
        return array_values(array_map(
            fn(array $points): string => 'M' . implode(' L', count($points) === 1 ? [$points[0], $points[0]] : $points),
            array_filter($runs)
        ));
    }
}
