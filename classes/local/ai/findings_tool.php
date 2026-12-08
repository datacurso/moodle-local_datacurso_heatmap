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
use local_datacurso_heatmap\local\population;
use local_datacurso_heatmap\local\report;
use local_datacurso_heatmap\local\snapshot_pending;

/**
 * The findings of the period for the AI, the same ones the Findings tab lists: each rule already
 * skips activities, sections and grade levels under the minimum group size, and a grade level
 * under the minimum group size inside the group gets no finding at all.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class findings_tool {
    /**
     * Build the findings answer.
     *
     * @param int $courseid Course id.
     * @param array $filters Unprefixed filters (from, to, groupid, cohort).
     * @param int $limit Maximum number of findings.
     * @return array{meta: array, findings: array[]}
     */
    public static function run(int $courseid, array $filters, int $limit): array {
        $request = course_request::open($courseid, 'findings', $filters);
        $response = $request->response();
        $rows = [];
        if (!$request->noaccess()) {
            $rows = self::rows($request);
        }
        return [
            'meta' => $response->export(),
            'findings' => $response->limit($rows, $limit),
        ];
    }

    /**
     * The findings of the request's period and group, narrowed to its grade level.
     *
     * A grade level counts its own students inside the group: under the minimum group size, or
     * without students, no finding is returned. The findings computed over every student of the
     * group stay, as in the Findings tab, but each row says so and a notice tells it.
     *
     * @param course_request $request Request.
     * @return array[]
     */
    public static function rows(course_request $request): array {
        $course = $request->course();
        if (!self::population_allows($request)) {
            return [];
        }
        $dates = $request->tab()['dates'];
        try {
            $structs = findings::compute($course, $dates['start'], $dates['end'], $request->groupid());
        } catch (snapshot_pending $exception) {
            $request->response()->mark_pending();
            return [];
        }
        $structs = self::for_cohort($structs, $request->cohort(), $request->response());
        return finding_rows::export($structs, $course);
    }

    /**
     * Set the response population: every trackable student of the group, or the students of the
     * requested grade level inside the group, as the course map counts them.
     *
     * @param course_request $request Request.
     * @return bool Whether findings may be returned.
     */
    private static function population_allows(course_request $request): bool {
        $course = $request->course();
        $groupid = $request->groupid();
        $cohort = $request->cohort();
        $response = $request->response();
        if ($cohort === 'all') {
            $trackable = population::trackable_userids((int) $course->id, $groupid);
            $response->set_population(count($trackable), false);
            return !$response->mark_empty_population() && !$response->suppressed();
        }
        $dates = $request->tab()['dates'];
        try {
            $matrix = report::matrix($course, $dates['start'], $dates['end'], $groupid, $cohort);
        } catch (snapshot_pending $exception) {
            $response->mark_pending();
            return false;
        }
        $population = (int) $matrix['population'];
        $response->set_population($population, (bool) $matrix['suppressed']);
        $response->mark_empty_population();
        return !$response->suppressed() && $population > 0;
    }

    /**
     * Keep the findings of a grade level: its own and those computed over every student, which
     * the response then notices.
     *
     * @param array $structs Finding structs.
     * @param string $cohort all, high or risk.
     * @param response $response Response.
     * @return array
     */
    private static function for_cohort(array $structs, string $cohort, response $response): array {
        if ($cohort === 'all') {
            return $structs;
        }
        $kept = array_filter($structs, fn(array $finding): bool => $finding['cohort'] === null
            || $finding['cohort'] === $cohort);
        $allstudents = array_filter($kept, fn(array $finding): bool => $finding['cohort'] === null);
        if ($allstudents) {
            $response->add_notice('allstudentsfindings');
        }
        return $kept;
    }
}
