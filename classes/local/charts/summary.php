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

use local_datacurso_heatmap\local\ai\activity_metrics;
use local_datacurso_heatmap\local\config;
use local_datacurso_heatmap\local\report;
use local_datacurso_heatmap\local\snapshot_pending;
use local_datacurso_heatmap\local\story\active_students;
use local_datacurso_heatmap\local\story\ranking;

/**
 * The figures of the Summary tab of the course report: how many students took part, how many
 * activities they opened, the average reach, what nobody opened and the change against the
 * previous period of the same length, plus the series of the charts.
 *
 * The figures come from the views the other tabs read ({@see report::matrix()} of the period and of
 * the previous one) and from the daily rows ({@see series}), for the group the report shows, so the
 * Summary never says something different from the map. Only counts and names of activities leave
 * this class, and under the minimum group size ({@see config::min_cohort_size()}) no figure does.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class summary {
    /** @var int Activities in each list of the ranking. */
    private const RANKING_LENGTH = 5;

    /**
     * Build the Summary of one period.
     *
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Group id; 0 = whole course.
     * @return array{suppressed: bool, population: int, figures: ?array, top: ?string, days: int, from: string, to: string,
     *      activeseries: array, types: array, ranking: array, monthly: array, sparklines: array}
     *      `figures` is null when the population or the students that took part are under the minimum group size.
     * @throws snapshot_pending While a view of the period is being prepared.
     * @throws \moodle_exception When the user may not see the group.
     */
    public static function build(\stdClass $course, int $start, int $end, int $groupid): array {
        report::require_group_scope($course, $groupid);
        $earlier = report::previous_period($start, $end);
        $pending = [];
        $matrix = self::attempt(fn() => report::matrix($course, $start, $end, $groupid), $pending);
        $previous = self::attempt(fn() => report::matrix($course, $earlier['start'], $earlier['end'], $groupid), $pending);
        if ($pending) {
            throw new snapshot_pending(array_values(array_unique($pending)));
        }
        $summary = self::header($start, $end);
        $active = active_students::count($course, $start, $end, $groupid);
        if ($matrix['suppressed'] || $active === null) {
            return $summary + self::empty_charts(true, (int) $matrix['population']);
        }

        $floor = config::min_cohort_size();
        $population = (int) $matrix['population'];
        $activities = ranking::activities($course, $matrix);
        $figures = self::figures($activities, $active);
        $before = null;
        if (!$previous['suppressed'] && activity_metrics::has_activity($previous['metrics'])) {
            $beforeactive = active_students::count($course, $earlier['start'], $earlier['end'], $groupid);
            $before = self::figures(ranking::activities($course, $previous), (int) $beforeactive);
        }
        $figures['previous'] = $before;

        $now = series::load($course, $start, $end, $groupid);
        $then = series::load($course, $earlier['start'], $earlier['end'], $groupid);
        $ranked = chart_data::ranking($activities, self::RANKING_LENGTH, $floor);
        $top = $ranked['most'] && $ranked['most'][0]['value'] !== null ? $ranked['most'][0]['name'] : null;

        return $summary + [
            'suppressed' => false,
            'population' => $population,
            'figures' => ($active > 0 && $active < $floor) ? null : $figures,
            'top' => $top,
            'activeseries' => [
                'day' => chart_data::active_series(self::points($now['days']), self::points($then['days']), $floor),
                'week' => chart_data::active_series($now['blocks'], $then['blocks'], $floor),
            ],
            'types' => chart_data::by_type($activities, $floor),
            'ranking' => $ranked,
            'monthly' => chart_data::monthly($now['months'], $floor),
            'sparklines' => self::sparklines($now['blocks'], $population, $figures['total'], $floor),
        ];
    }

    /**
     * Run one view, collecting its keys when it is still being prepared.
     *
     * @param callable $view Zero-argument callable that reads one view.
     * @param string[] $pending Pending view keys so far, passed by reference.
     * @return array|null The view, or null when it is pending.
     */
    private static function attempt(callable $view, array &$pending): ?array {
        try {
            return $view();
        } catch (snapshot_pending $exception) {
            $pending = array_merge($pending, $exception->keys);
            return null;
        }
    }

    /**
     * The first and last day (viewer's time zone) and the length of the period.
     *
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @return array{from: string, to: string, days: int}
     */
    private static function header(int $start, int $end): array {
        return [
            'from' => userdate($start, '%Y-%m-%d', 99, false),
            'to' => userdate($end - 1, '%Y-%m-%d', 99, false),
            'days' => max(1, (int) round(($end - $start) / DAYSECS)),
        ];
    }

    /**
     * The result when nothing may be told.
     *
     * @param bool $suppressed Whether the population is under the minimum group size.
     * @param int $population Students of the population.
     * @return array
     */
    private static function empty_charts(bool $suppressed, int $population): array {
        $none = ['labels' => [], 'current' => [], 'previous' => [], 'hidden' => 0];
        return [
            'suppressed' => $suppressed, 'population' => $population, 'figures' => null, 'top' => null,
            'activeseries' => ['day' => $none, 'week' => $none], 'types' => [],
            'ranking' => ['most' => [], 'least' => [], 'hidden' => 0],
            'monthly' => ['labels' => [], 'visits' => [], 'active' => [], 'hidden' => 0],
            'sparklines' => ['active' => [], 'visited' => [], 'reach' => [], 'unvisited' => []],
        ];
    }

    /**
     * The five figures of a period.
     *
     * @param array[] $activities Activities of the map with their reach ({@see ranking::activities()}).
     * @param int $active Students that took part.
     * @return array{active: int, total: int, visited: int, unvisited: int, reach: int}
     */
    private static function figures(array $activities, int $active): array {
        $visible = array_filter($activities, fn(array $activity): bool => $activity['visible']);
        $visited = count(array_filter($visible, fn(array $activity): bool => $activity['reachcount'] > 0));
        $reach = $visible ? array_sum(array_column($visible, 'reachpct')) / count($visible) : 0;
        return [
            'active' => $active,
            'total' => count($visible),
            'visited' => $visited,
            'unvisited' => count($visible) - $visited,
            'reach' => (int) round($reach),
        ];
    }

    /**
     * Points of a daily series, as {@see chart_data::active_series()} reads them.
     *
     * @param array[] $days Days of {@see series::from_rows()}.
     * @return array[]
     */
    private static function points(array $days): array {
        return array_map(fn(array $day): array => ['label' => $day['date'], 'count' => $day['active']], $days);
    }

    /**
     * The trend of each card, one value per week (a block of seven days). Most single days of a small
     * course fall under the privacy floor, so a daily line would be mostly gaps; a week with only a
     * few students is hidden.
     *
     * @param array[] $blocks Blocks of {@see series::from_rows()}.
     * @param int $population Students of the population.
     * @param int $total Visible activities.
     * @param int $floor Minimum group size.
     * @return array{active: array, visited: array, reach: array, unvisited: array}
     */
    private static function sparklines(array $blocks, int $population, int $total, int $floor): array {
        $lines = ['active' => [], 'visited' => [], 'reach' => [], 'unvisited' => []];
        foreach ($blocks as $week) {
            $shown = chart_data::floor((int) $week['count'], $floor) !== null;
            $visited = min($total, (int) $week['visited']);
            $lines['active'][] = $shown ? (int) $week['count'] : null;
            $lines['visited'][] = $shown ? $visited : null;
            $lines['unvisited'][] = $shown ? $total - $visited : null;
            $share = ($population > 0 && $total > 0) ? $week['pairs'] / ($population * $total) * 100 : 0;
            $lines['reach'][] = $shown ? (int) round($share) : null;
        }
        return $lines;
    }
}
