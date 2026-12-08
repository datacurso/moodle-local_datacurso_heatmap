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
use local_datacurso_heatmap\local\snapshot_pending;

/**
 * The course map for the AI: every activity of the map with its figures for the chosen period,
 * group and grade level, ordered worst first by the chosen metric and cut to a size limit.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class map_tool {
    /** @var string[] Report metric name => the name the AI uses. */
    private const PUBLIC_NAMES = ['alcance' => 'reach', 'tiempo' => 'time', 'scroll' => 'scroll', 'frustracion' => 'frustration'];

    /**
     * Build the course map answer.
     *
     * @param int $courseid Course id.
     * @param array $filters Unprefixed filters (from, to, groupid, cohort, metric).
     * @param int $limit Maximum number of activities.
     * @return array{meta: array, metric: string, activities: array[]}
     */
    public static function run(int $courseid, array $filters, int $limit): array {
        $request = course_request::open($courseid, 'map', $filters);
        $response = $request->response();
        $requested = (string) ($filters['metric'] ?? '');
        $metric = self::metric($requested, $response);
        $activities = [];
        if (!$request->noaccess()) {
            $activities = self::activities($request, $metric);
        }
        $activities = $response->limit($activities, $limit);
        return [
            'meta' => $response->export(),
            'metric' => self::PUBLIC_NAMES[$metric],
            'activities' => $activities,
        ];
    }

    /**
     * The report metric to order by; an unknown one falls back to reach with a notice.
     *
     * @param string $requested Requested metric.
     * @param response $response Response.
     * @return string Report metric name.
     */
    private static function metric(string $requested, response $response): string {
        $name = strtolower(trim($requested));
        if ($name === '') {
            return 'alcance';
        }
        if (!isset(activity_metrics::METRICS[$name])) {
            $response->add_notice('invalidmetric');
            return 'alcance';
        }
        return activity_metrics::METRICS[$name];
    }

    /**
     * Every activity of the map with its figures, worst first.
     *
     * @param course_request $request Request.
     * @param string $metric Report metric name.
     * @return array[]
     */
    private static function activities(course_request $request, string $metric): array {
        $dates = $request->tab()['dates'];
        $course = $request->course();
        try {
            $matrix = report::matrix($course, $dates['start'], $dates['end'], $request->groupid(), $request->cohort());
        } catch (snapshot_pending $exception) {
            $request->response()->mark_pending();
            return [];
        }
        $request->response()->set_population((int) $matrix['population'], (bool) $matrix['suppressed']);
        if ($request->response()->suppressed()) {
            return [];
        }
        if ($request->response()->mark_empty_population()) {
            return [];
        }
        if (!activity_metrics::has_activity($matrix['metrics'])) {
            $request->response()->mark_nodata();
            return [];
        }
        $rows = self::rows($course, $matrix);
        usort($rows, fn(array $a, array $b): int => activity_metrics::sort_key($a, $metric)
            <=> activity_metrics::sort_key($b, $metric));
        return $rows;
    }

    /**
     * One row per activity of the map, in course order.
     *
     * @param \stdClass $course Course record.
     * @param array $matrix {@see report::matrix()} result.
     * @return array[]
     */
    private static function rows(\stdClass $course, array $matrix): array {
        $hasfrustration = activity_metrics::has_frustration($matrix['metrics']);
        $population = (int) $matrix['population'];
        $rows = [];
        foreach (activity_catalog::build($course) as $cmid => $activity) {
            $row = $matrix['metrics'][$cmid] ?? null;
            $figures = activity_metrics::from_row($row, $population, $hasfrustration);
            $rows[] = $activity + $figures;
        }
        return $rows;
    }
}
