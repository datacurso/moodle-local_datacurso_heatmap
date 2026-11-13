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
use local_datacurso_heatmap\local\snapshot_pending;

/**
 * The findings of the period for the AI, the same ones the Findings tab lists: each rule already
 * skips activities, sections and grade levels under the minimum group size.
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
     * @param course_request $request Request.
     * @return array[]
     */
    public static function rows(course_request $request): array {
        $course = $request->course();
        $groupid = $request->groupid();
        $trackable = population::trackable_userids((int) $course->id, $groupid);
        $request->response()->set_population(count($trackable), false);
        if ($request->response()->suppressed()) {
            return [];
        }
        $dates = $request->tab()['dates'];
        try {
            $structs = findings::compute($course, $dates['start'], $dates['end'], $groupid);
        } catch (snapshot_pending $exception) {
            $request->response()->mark_pending();
            return [];
        }
        $cohort = $request->cohort();
        if ($cohort !== 'all') {
            $structs = array_filter($structs, fn(array $finding): bool => $finding['cohort'] === null
                || $finding['cohort'] === $cohort);
        }
        return finding_rows::export($structs, $course);
    }
}
