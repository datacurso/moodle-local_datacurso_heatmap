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
 * The figures behind the charts of the activity-per-hour tab, shaped for the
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
}
