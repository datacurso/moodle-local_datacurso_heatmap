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
use core_external\external_single_structure;
use core_external\external_value;
use local_datacurso_heatmap\local\ai\report_tools;

/**
 * One activity of a Heatmap report in detail: its figures, the previous period, the grade levels
 * and the findings that name it.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_activity_detail extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => structures::courseid(),
            'cmid' => new external_value(PARAM_INT, 'Course module id of the activity (cmid of the course map)'),
            'from' => structures::date('First day of the period'),
            'to' => structures::date('Last day of the period'),
            'groupid' => structures::groupid(),
        ]);
    }

    /**
     * Read one activity.
     *
     * @param int $courseid Course id.
     * @param int $cmid Course module id.
     * @param string $from First day, YYYY-MM-DD, or ''.
     * @param string $to Last day, YYYY-MM-DD, or ''.
     * @param int $groupid Group id, 0 for the default.
     * @return array
     */
    public static function execute(int $courseid, int $cmid, string $from = '', string $to = '', int $groupid = 0): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid, 'cmid' => $cmid, 'from' => $from, 'to' => $to, 'groupid' => $groupid,
        ]);
        $context = \context_course::instance($params['courseid']);
        self::validate_context($context);
        require_capability('local/datacurso_heatmap:viewreport', $context);
        $filters = ['from' => $params['from'], 'to' => $params['to'], 'groupid' => $params['groupid']];
        return report_tools::activity_detail($params['courseid'], $params['cmid'], $filters);
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        $activity = structures::activity_fields();
        $activity['notyetcount'] = new external_value(PARAM_INT, 'Students who have not opened it yet');
        return new external_single_structure([
            'meta' => structures::meta(),
            'activity' => new external_single_structure($activity, 'The activity and its figures'),
            'previous' => new external_single_structure([
                'available' => new external_value(PARAM_BOOL, 'Whether the previous period has figures'),
                'from' => new external_value(PARAM_TEXT, 'First day of the previous period, YYYY-MM-DD'),
                'to' => new external_value(PARAM_TEXT, 'Last day of the previous period, YYYY-MM-DD'),
                'reachpct' => structures::nullable_int('Students reached in the previous period, percent'),
                'deltareachpp' => structures::nullable_float('Change of reach against the previous period, points'),
            ], 'The previous period of the same length'),
            'levels' => new external_single_structure([
                'available' => new external_value(PARAM_BOOL, 'Whether both grade levels have enough students'),
                'highreachpct' => structures::nullable_int('High grades level: students reached, percent'),
                'riskreachpct' => structures::nullable_int('At risk level: students reached, percent'),
                'highavgtimeseconds' => structures::nullable_int('High grades level: average active seconds'),
                'riskavgtimeseconds' => structures::nullable_int('At risk level: average active seconds'),
            ], 'High grades against students at risk'),
            'findings' => structures::findings('Findings of the period about this activity'),
        ]);
    }
}
