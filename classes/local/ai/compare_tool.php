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

use local_datacurso_heatmap\local\findings;
use local_datacurso_heatmap\local\period_change;
use local_datacurso_heatmap\local\report;
use local_datacurso_heatmap\local\snapshot_pending;

/**
 * Two periods side by side for the AI, like the Before / after tab: the population of each, the
 * change of every activity (reach in percentage points, views and average time) and the trend
 * findings. The earlier period is always "before", whichever of the two was asked first. When
 * either period is under the minimum group size there are no activity rows.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class compare_tool {
    /**
     * Build the comparison answer.
     *
     * @param int $courseid Course id.
     * @param array $filters Unprefixed filters (from, to, comparefrom, compareto, groupid, cohort).
     * @param int $limit Maximum number of activity rows.
     * @return array{meta: array, before: array, after: array, activities: array[], trendfindings: array[]}
     */
    public static function run(int $courseid, array $filters, int $limit): array {
        $request = course_request::open($courseid, 'compare', $filters);
        $response = $request->response();
        $periods = self::periods($request);
        $result = ['activities' => [], 'trendfindings' => []];
        if (!$request->noaccess() && $periods !== null) {
            $result = self::compare($request, $periods);
        }
        $before = $result['before'] ?? self::period_summary($periods[0] ?? null, null);
        $after = $result['after'] ?? self::period_summary($periods[1] ?? null, null);
        return [
            'meta' => $response->export(),
            'before' => $before,
            'after' => $after,
            'activities' => $response->limit($result['activities'], $limit),
            'trendfindings' => $response->limit($result['trendfindings'], $limit),
        ];
    }

    /**
     * The two periods in time order, or null when the comparison range is invalid.
     *
     * @param course_request $request Request.
     * @return array|null [earlier, later], each a resolved dates array.
     */
    private static function periods(course_request $request): ?array {
        $compare = $request->state()->compare();
        $own = $request->tab()['dates'];
        if ($compare['dates'] === null || $compare['error'] !== '') {
            $request->response()->add_notice('invalidcomparerange');
            return null;
        }
        $other = $compare['dates'];
        if ($other['start'] < $own['start']) {
            return [$other, $own];
        }
        return [$own, $other];
    }

    /**
     * Compare the two periods.
     *
     * @param course_request $request Request.
     * @param array $periods [earlier, later].
     * @return array{before: array, after: array, activities: array[], trendfindings: array[]}
     */
    private static function compare(course_request $request, array $periods): array {
        $course = $request->course();
        $groupid = $request->groupid();
        $cohort = $request->cohort();
        $before = ['start' => $periods[0]['start'], 'end' => $periods[0]['end']];
        $after = ['start' => $periods[1]['start'], 'end' => $periods[1]['end']];
        try {
            $raw = report::compare($course, $before, $after, $groupid, $cohort);
            $trend = findings::trend($course, $before, $after, $groupid, $cohort);
        } catch (snapshot_pending $exception) {
            $request->response()->mark_pending();
            return ['activities' => [], 'trendfindings' => []];
        } catch (\moodle_exception $exception) {
            if ($exception->errorcode !== 'invalidcomparerange') {
                throw $exception;
            }
            $request->response()->add_notice('invalidcomparerange');
            return ['activities' => [], 'trendfindings' => []];
        }
        self::set_population($request, $raw);
        // One period without students or data: its deltas are growth from (or a fall to) 0%, so none are given.
        $onesideempty = $raw['beforeempty'] !== $raw['afterempty'];
        if (!$request->response()->suppressed() && !$request->response()->mark_empty_population()) {
            if ($onesideempty) {
                $request->response()->mark_compareemptyside();
            } else if (!$raw['rows']) {
                $request->response()->mark_nodata();
            }
        }
        return [
            'before' => self::period_summary($periods[0], $raw['before']) + ['empty' => $raw['beforeempty']],
            'after' => self::period_summary($periods[1], $raw['after']) + ['empty' => $raw['afterempty']],
            'activities' => $onesideempty ? [] : self::rows($course, $raw),
            'trendfindings' => finding_rows::export($trend, $course),
        ];
    }

    /**
     * The response population: the smaller of the two periods, suppressed when either is.
     *
     * @param course_request $request Request.
     * @param array $raw {@see report::compare()} result.
     * @return void
     */
    private static function set_population(course_request $request, array $raw): void {
        $suppressed = $raw['before']['suppressed'] || $raw['after']['suppressed'];
        $population = min((int) $raw['before']['population'], (int) $raw['after']['population']);
        $request->response()->set_population($population, $suppressed);
    }

    /**
     * One period: its dates and its population, hidden under the minimum group size.
     *
     * @param array|null $dates Resolved dates, or null when unknown.
     * @param array|null $matrix {@see report::matrix()} result of the period, or null.
     * @return array{from: string, to: string, population: int, suppressed: bool}
     */
    private static function period_summary(?array $dates, ?array $matrix): array {
        $summary = ['from' => '', 'to' => '', 'population' => 0, 'suppressed' => false];
        if ($dates !== null) {
            $summary['from'] = (string) $dates['from'];
            $summary['to'] = (string) $dates['to'];
        }
        if ($matrix === null) {
            return $summary;
        }
        $summary['suppressed'] = (bool) $matrix['suppressed'];
        if (!$summary['suppressed']) {
            $summary['population'] = (int) $matrix['population'];
        }
        return $summary;
    }

    /**
     * One row per activity with data in either period, biggest reach change first.
     *
     * @param \stdClass $course Course record.
     * @param array $raw {@see report::compare()} result.
     * @return array[]
     */
    private static function rows(\stdClass $course, array $raw): array {
        $catalog = activity_catalog::build($course);
        $rows = [];
        foreach ($raw['rows'] as $cmid => $change) {
            if (!isset($catalog[$cmid])) {
                continue;
            }
            $rows[] = $catalog[$cmid] + self::change($change, $raw);
        }
        usort($rows, fn(array $a, array $b): int => abs($b['deltareachpp']) <=> abs($a['deltareachpp']));
        return $rows;
    }

    /**
     * The figures of one activity in both periods and their change.
     *
     * @param array $change One {@see report::compare()} row.
     * @param array $raw {@see report::compare()} result.
     * @return array
     */
    private static function change(array $change, array $raw): array {
        $before = $change['before'] ?? [];
        $after = $change['after'] ?? [];
        $reachbefore = report::reach_share((int) ($before['reach'] ?? 0), (int) $raw['before']['population']);
        $reachafter = report::reach_share((int) ($after['reach'] ?? 0), (int) $raw['after']['population']);
        $read = period_change::activity($change, (int) $raw['before']['population'], (int) $raw['after']['population']);
        return [
            'changestatus' => $read['status'],
            'changepoints' => $read['points'],
            'reachpctbefore' => (int) round($reachbefore),
            'reachpctafter' => (int) round($reachafter),
            'deltareachpp' => round((float) $change['deltareachpp'], 1),
            'viewsbefore' => (int) ($before['views'] ?? 0),
            'viewsafter' => (int) ($after['views'] ?? 0),
            'deltaviews' => (int) $change['deltaviews'],
            'avgtimebefore' => activity_metrics::avg_time($before),
            'avgtimeafter' => activity_metrics::avg_time($after),
        ];
    }
}
