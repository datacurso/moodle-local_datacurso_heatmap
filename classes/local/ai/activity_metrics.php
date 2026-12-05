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

use local_datacurso_heatmap\local\report;

/**
 * The figures of one activity, from one {@see report::matrix()} row, computed like the course
 * map computes them: reach over the population, average active time over the students the
 * tracker measured, median scroll depth over the students with a scroll sample and frustration
 * events per measured student.
 *
 * A figure nobody measured is null ("no data"), never 0.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class activity_metrics {
    /** @var string[] Metric names accepted from the AI => the report's own metric name. */
    public const METRICS = [
        'reach' => 'alcance',
        'time' => 'tiempo',
        'scroll' => 'scroll',
        'frustration' => 'frustracion',
        'alcance' => 'alcance',
        'tiempo' => 'tiempo',
        'frustracion' => 'frustracion',
    ];

    /**
     * The figures of one activity.
     *
     * @param array|null $row Matrix row of the activity, or null when nobody opened it.
     * @param int $population Students the figures count.
     * @param bool $hasfrustration Whether the course has frustration data at all.
     * @return array{reachcount: int, reachpct: int, views: int, avgtimeseconds: ?int, scrollpct: ?int,
     *      frustration: ?float}
     */
    public static function from_row(?array $row, int $population, bool $hasfrustration): array {
        $values = $row;
        if ($values === null) {
            $values = [];
        }
        $reach = (int) ($values['reach'] ?? 0);
        $share = report::reach_share($reach, $population);
        return [
            'reachcount' => $reach,
            'reachpct' => (int) round($share),
            'views' => (int) ($values['views'] ?? 0),
            'avgtimeseconds' => self::avg_time($values),
            'scrollpct' => self::scroll($values),
            'frustration' => self::frustration($values, $hasfrustration),
        ];
    }

    /**
     * Average active seconds per measured student, or null when nobody was measured.
     *
     * @param array $row Matrix row (may be empty).
     * @return int|null
     */
    public static function avg_time(array $row): ?int {
        $timereach = (int) ($row['timereach'] ?? 0);
        $seconds = (float) ($row['seconds'] ?? 0);
        if ($timereach <= 0 || $seconds <= 0) {
            return null;
        }
        return (int) round($seconds / $timereach);
    }

    /**
     * Median scroll depth in percent, or null without any scroll sample.
     *
     * @param array $row Matrix row (may be empty).
     * @return int|null
     */
    private static function scroll(array $row): ?int {
        if ((int) ($row['scrollreach'] ?? 0) <= 0) {
            return null;
        }
        $depth = (int) round((float) ($row['scroll'] ?? 0));
        return max(0, min(100, $depth));
    }

    /**
     * Frustration events per measured student, or null when the course has no frustration data
     * or nobody was measured.
     *
     * @param array $row Matrix row (may be empty).
     * @param bool $hasfrustration Whether the course has frustration data at all.
     * @return float|null
     */
    private static function frustration(array $row, bool $hasfrustration): ?float {
        $timereach = (int) ($row['timereach'] ?? 0);
        if (!$hasfrustration || $timereach <= 0) {
            return null;
        }
        return round((float) ($row['frustration'] ?? 0) / $timereach, 1);
    }

    /**
     * Whether any activity of a matrix was opened by at least one student: without it the period has no data at all.
     *
     * @param array $metrics Matrix metrics, cmid => row.
     * @return bool
     */
    public static function has_activity(array $metrics): bool {
        foreach ($metrics as $row) {
            if (($row['reach'] ?? 0) > 0 || ($row['views'] ?? 0) > 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether any activity of a matrix has frustration data (the map then offers that metric).
     *
     * @param array $metrics Matrix metrics, cmid => row.
     * @return bool
     */
    public static function has_frustration(array $metrics): bool {
        foreach ($metrics as $row) {
            if (($row['frustration'] ?? 0) > 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * The value an activity is ordered by for one metric, worst first: lowest reach, time or
     * scroll first, highest frustration first. A figure without data counts as the worst.
     *
     * @param array $activity Activity figures from {@see self::from_row()}.
     * @param string $metric Report metric name (alcance, tiempo, scroll, frustracion).
     * @return float Sort key, ascending.
     */
    public static function sort_key(array $activity, string $metric): float {
        if ($metric === 'tiempo') {
            return (float) ($activity['avgtimeseconds'] ?? -1);
        }
        if ($metric === 'scroll') {
            return (float) ($activity['scrollpct'] ?? -1);
        }
        if ($metric === 'frustracion') {
            $frustration = $activity['frustration'] ?? 0.0;
            return -1 * (float) $frustration;
        }
        return (float) $activity['reachpct'];
    }
}
