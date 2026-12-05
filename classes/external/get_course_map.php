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

namespace local_datacurso_heatmap\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_datacurso_heatmap\local\ai\report_tools;

/**
 * The course map of a Heatmap report: the figures of every activity, worst first.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_course_map extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => structures::courseid(),
            'from' => structures::date('First day of the period'),
            'to' => structures::date('Last day of the period'),
            'groupid' => structures::groupid(),
            'cohort' => structures::cohort(),
            'metric' => new external_value(PARAM_ALPHA, 'Metric that orders the activities, worst first: reach, '
                . 'time, scroll or frustration', VALUE_DEFAULT, 'reach'),
            'limit' => structures::limit(),
        ]);
    }

    /**
     * Read the course map.
     *
     * @param int $courseid Course id.
     * @param string $from First day, YYYY-MM-DD, or ''.
     * @param string $to Last day, YYYY-MM-DD, or ''.
     * @param int $groupid Group id, 0 for the default.
     * @param string $cohort all, high or risk.
     * @param string $metric reach, time, scroll or frustration.
     * @param int $limit Maximum number of activities.
     * @return array
     */
    public static function execute(
        int $courseid,
        string $from = '',
        string $to = '',
        int $groupid = 0,
        string $cohort = 'all',
        string $metric = 'reach',
        int $limit = 50
    ): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid, 'from' => $from, 'to' => $to, 'groupid' => $groupid,
            'cohort' => $cohort, 'metric' => $metric, 'limit' => $limit,
        ]);
        $context = \context_course::instance($params['courseid']);
        self::validate_context($context);
        require_capability('local/datacurso_heatmap:viewreport', $context);
        $filters = [
            'from' => $params['from'], 'to' => $params['to'], 'groupid' => $params['groupid'],
            'cohort' => $params['cohort'], 'metric' => $params['metric'],
        ];
        return report_tools::course_map($params['courseid'], $filters, $params['limit']);
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'meta' => structures::meta(),
            'metric' => new external_value(PARAM_ALPHA, 'Metric the activities are ordered by, worst first'),
            'activities' => new external_multiple_structure(
                new external_single_structure(structures::activity_fields()),
                'Activities of the course map with their figures for the period'
            ),
        ]);
    }
}
