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
 * When students are active in a course: per hour of the day, per weekday and per day.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_activity_calendar extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => structures::courseid(),
            'from' => structures::date('First day of the period (at most 31 days)'),
            'to' => structures::date('Last day of the period'),
            'groupid' => structures::groupid(),
        ]);
    }

    /**
     * Read the activity calendar.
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
        return report_tools::activity_calendar($params['courseid'], $filters);
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'meta' => structures::meta(),
            'timezone' => new external_value(PARAM_TEXT, 'Timezone of the hours and weekdays'),
            'measuredfrom' => new external_value(PARAM_TEXT, 'Start of the measured hours (ISO 8601), null when nothing '
                . 'was measured', VALUE_REQUIRED, null, NULL_ALLOWED),
            'measuredto' => new external_value(PARAM_TEXT, 'End of the measured hours (ISO 8601), null when nothing was '
                . 'measured', VALUE_REQUIRED, null, NULL_ALLOWED),
            'hours' => new external_multiple_structure(new external_single_structure([
                'hour' => new external_value(PARAM_INT, 'Hour of the day, 0-23'),
                'activestudenthours' => new external_value(PARAM_INT, 'Active students in that hour, added up over '
                    . 'the days of the period'),
            ]), 'Every hour of the day'),
            'weekdays' => new external_multiple_structure(new external_single_structure([
                'weekday' => new external_value(PARAM_INT, 'Weekday, 1 Monday to 7 Sunday'),
                'name' => new external_value(PARAM_ALPHA, 'Weekday name'),
                'activestudenthours' => new external_value(PARAM_INT, 'Active students per hour, added up over that '
                    . 'weekday'),
            ]), 'Every weekday'),
            'days' => new external_multiple_structure(new external_single_structure([
                'date' => new external_value(PARAM_TEXT, 'Day, YYYY-MM-DD'),
                'activestudents' => new external_value(PARAM_INT, 'Distinct students active that day, null when the '
                    . 'day was not measured', VALUE_REQUIRED, null, NULL_ALLOWED),
            ]), 'Every day of the period'),
        ]);
    }
}
