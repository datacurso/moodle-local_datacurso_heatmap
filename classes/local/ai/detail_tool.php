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
use local_datacurso_heatmap\local\snapshot;
use local_datacurso_heatmap\local\snapshot_pending;

/**
 * One activity for the AI, like its detail panel: its figures, the change against the previous
 * period of the same length, the two grade levels (only when both reach the minimum group size)
 * and the findings that name it. Only counts and percentages, never who opened it.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class detail_tool {
    /**
     * Build the activity answer.
     *
     * @param int $courseid Course id.
     * @param int $cmid Course module id of an activity of the course map.
     * @param array $filters Unprefixed filters (from, to, groupid).
     * @return array{meta: array, activity: array, previous: array, levels: array, findings: array[]}
     * @throws \moodle_exception When the activity is not on the course map.
     */
    public static function run(int $courseid, int $cmid, array $filters): array {
        unset($filters['cohort']);
        $request = course_request::open($courseid, 'map', $filters);
        $catalog = activity_catalog::build($request->course());
        if (!isset($catalog[$cmid])) {
            throw new \moodle_exception('invalidcoursemodule', 'error');
        }
        $result = [
            'activity' => $catalog[$cmid] + activity_metrics::from_row(null, 0, false) + ['notyetcount' => 0],
            'previous' => self::no_previous(),
            'levels' => self::no_levels(),
            'findings' => [],
        ];
        if (!$request->noaccess()) {
            $result = self::detail($request, $catalog[$cmid], $result);
        }
        return ['meta' => $request->response()->export()] + $result;
    }

    /**
     * Fill the figures of the activity.
     *
     * @param course_request $request Request.
     * @param array $activity Catalog entry.
     * @param array $result Empty result to fill.
     * @return array
     */
    private static function detail(course_request $request, array $activity, array $result): array {
        $course = $request->course();
        $dates = $request->tab()['dates'];
        $groupid = $request->groupid();
        try {
            $bundle = report::matrix_bundle($course, $dates['start'], $dates['end'], $groupid);
        } catch (snapshot_pending $exception) {
            self::queue_the_rest($request);
            $request->response()->mark_pending();
            return $result;
        }
        $all = $bundle['all'];
        $request->response()->set_population((int) $all['population'], (bool) $all['suppressed']);
        if ($request->response()->suppressed()) {
            return $result;
        }
        $cmid = $activity['cmid'];
        $row = $all['metrics'][$cmid] ?? null;
        $population = (int) $all['population'];
        $hasfrustration = activity_metrics::has_frustration($all['metrics']);
        $figures = activity_metrics::from_row($row, $population, $hasfrustration);
        $figures['notyetcount'] = max(0, $population - $figures['reachcount']);
        $result['activity'] = $activity + $figures;
        $result['levels'] = self::levels($bundle, $cmid);
        $result['previous'] = self::previous($request, $cmid, $figures['reachpct']);
        $rows = findings_tool::rows($request);
        $result['findings'] = finding_rows::for_activity($rows, $cmid);
        return $result;
    }

    /**
     * While the period itself is being prepared, also queue what the answer reads once it is ready
     * (the findings of the period and the previous period of the same length), so one background
     * round prepares all of it instead of one more "pending" answer per piece.
     *
     * @param course_request $request Request.
     * @return void
     */
    private static function queue_the_rest(course_request $request): void {
        $course = $request->course();
        $groupid = $request->groupid();
        $dates = $request->tab()['dates'];
        $previous = report::previous_period($dates['start'], $dates['end']);
        $views = [
            ['findings', $dates['start'], $dates['end']],
            ['matrix', $previous['start'], $previous['end']],
        ];
        foreach ($views as [$kind, $start, $end]) {
            if (snapshot::missing($kind, $course, $start, $end, $groupid)) {
                snapshot::queue($kind, $course, $start, $end, $groupid);
            }
        }
    }

    /**
     * The previous period of the same length, right before the request's period.
     *
     * @param course_request $request Request.
     * @param int $cmid Course module id.
     * @param int $reachpct Reach of the activity in the request's period.
     * @return array{available: bool, from: string, to: string, reachpct: ?int, deltareachpp: ?float}
     */
    private static function previous(course_request $request, int $cmid, int $reachpct): array {
        $dates = $request->tab()['dates'];
        $period = report::previous_period($dates['start'], $dates['end']);
        $result = self::no_previous();
        $result['from'] = userdate($period['start'], '%Y-%m-%d', 99, false);
        $result['to'] = userdate($period['end'] - 1, '%Y-%m-%d', 99, false);
        try {
            $matrix = report::matrix($request->course(), $period['start'], $period['end'], $request->groupid());
        } catch (snapshot_pending $exception) {
            $request->response()->add_notice('previouspending');
            return $result;
        }
        if ($matrix['suppressed'] || (int) $matrix['population'] <= 0) {
            return $result;
        }
        $row = $matrix['metrics'][$cmid] ?? [];
        $share = report::reach_share((int) ($row['reach'] ?? 0), (int) $matrix['population']);
        $result['available'] = true;
        $result['reachpct'] = (int) round($share);
        $result['deltareachpp'] = round($reachpct - $share, 1);
        return $result;
    }

    /**
     * The two grade levels, only when both reach the minimum group size.
     *
     * @param array $bundle {@see report::matrix_bundle()} result.
     * @param int $cmid Course module id.
     * @return array
     */
    private static function levels(array $bundle, int $cmid): array {
        $high = $bundle['high'];
        $risk = $bundle['risk'];
        if ($high['suppressed'] || $risk['suppressed'] || $high['population'] <= 0 || $risk['population'] <= 0) {
            return self::no_levels();
        }
        $highrow = $high['metrics'][$cmid] ?? [];
        $riskrow = $risk['metrics'][$cmid] ?? [];
        $highshare = report::reach_share((int) ($highrow['reach'] ?? 0), (int) $high['population']);
        $riskshare = report::reach_share((int) ($riskrow['reach'] ?? 0), (int) $risk['population']);
        return [
            'available' => true,
            'highreachpct' => (int) round($highshare),
            'riskreachpct' => (int) round($riskshare),
            'highavgtimeseconds' => activity_metrics::avg_time($highrow),
            'riskavgtimeseconds' => activity_metrics::avg_time($riskrow),
        ];
    }

    /**
     * An unavailable previous period.
     *
     * @return array
     */
    private static function no_previous(): array {
        return ['available' => false, 'from' => '', 'to' => '', 'reachpct' => null, 'deltareachpp' => null];
    }

    /**
     * Unavailable grade levels.
     *
     * @return array
     */
    private static function no_levels(): array {
        return [
            'available' => false,
            'highreachpct' => null,
            'riskreachpct' => null,
            'highavgtimeseconds' => null,
            'riskavgtimeseconds' => null,
        ];
    }
}
