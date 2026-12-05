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
 * Overview of a course Heatmap report: period, groups, students counted and grade levels.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_report_overview extends external_api {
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
        ]);
    }

    /**
     * Read the overview.
     *
     * @param int $courseid Course id.
     * @param string $from First day, YYYY-MM-DD, or ''.
     * @param string $to Last day, YYYY-MM-DD, or ''.
     * @param int $groupid Group id, 0 for the default.
     * @return array
     */
    public static function execute(int $courseid, string $from = '', string $to = '', int $groupid = 0): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid, 'from' => $from, 'to' => $to, 'groupid' => $groupid,
        ]);
        $context = \context_course::instance($params['courseid']);
        self::validate_context($context);
        require_capability('local/datacurso_heatmap:viewreport', $context);
        $filters = ['from' => $params['from'], 'to' => $params['to'], 'groupid' => $params['groupid']];
        return report_tools::overview($params['courseid'], $filters);
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'meta' => structures::meta(),
            'studentscounted' => new external_value(PARAM_INT, 'Students the report counts for the period and group (enrolled '
                . 'students that are tracked), NOT the students who took part; 0 when they are fewer than the minimum '
                . 'group size'),
            'activestudents' => structures::nullable_int('Students of that group (the whole course when no group) with '
                . 'any activity in the period: the students who took part; 0 when nobody did; null when they are fewer '
                . 'than the minimum group size'),
            'activepercent' => structures::nullable_int('Percentage of the students who took part (activestudents out of '
                . 'students), rounded as the report rounds its percentages; null when they are fewer than the minimum '
                . 'group size'),
            'groups' => new external_multiple_structure(new external_single_structure([
                'id' => new external_value(PARAM_INT, 'Group id'),
                'name' => new external_value(PARAM_TEXT, 'Group name'),
            ]), 'Groups the user may choose'),
            'separategroups' => new external_value(PARAM_BOOL, 'True when the user only sees their own groups'),
            'levels' => new external_single_structure([
                'gradebook' => new external_value(PARAM_BOOL, 'Whether the course has a course total to form grade levels'),
                'high' => new external_value(PARAM_BOOL, 'Whether the high grades level can be used (enough students)'),
                'risk' => new external_value(PARAM_BOOL, 'Whether the at risk level can be used (enough students)'),
            ], 'Grade levels'),
            'maxdays' => new external_single_structure([
                'map' => new external_value(PARAM_INT, 'Longest period of the course map, days'),
                'findings' => new external_value(PARAM_INT, 'Longest period of the findings, days'),
                'compare' => new external_value(PARAM_INT, 'Longest period of each side of a comparison, days'),
                'calendar' => new external_value(PARAM_INT, 'Longest period of the activity calendar, days'),
            ], 'Longest period of each part of the report'),
        ]);
    }
}
