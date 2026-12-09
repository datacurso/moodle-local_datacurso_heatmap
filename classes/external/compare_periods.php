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
 * Two periods of a Heatmap report compared activity by activity (before / after).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class compare_periods extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => structures::courseid(),
            'from' => new external_value(PARAM_ALPHANUMEXT, 'First day of the period to compare, YYYY-MM-DD'),
            'to' => new external_value(PARAM_ALPHANUMEXT, 'Last day of the period to compare, YYYY-MM-DD'),
            'comparefrom' => structures::date('First day of the other period (default: the period of the same '
                . 'length right before)'),
            'compareto' => structures::date('Last day of the other period'),
            'groupid' => structures::groupid(),
            'cohort' => structures::cohort(),
            'limit' => structures::limit(),
        ]);
    }

    /**
     * Compare the two periods.
     *
     * @param int $courseid Course id.
     * @param string $from First day, YYYY-MM-DD.
     * @param string $to Last day, YYYY-MM-DD.
     * @param string $comparefrom First day of the other period, or ''.
     * @param string $compareto Last day of the other period, or ''.
     * @param int $groupid Group id, 0 for the default.
     * @param string $cohort all, high or risk.
     * @param int $limit Maximum number of rows.
     * @return array
     */
    public static function execute(
        int $courseid,
        string $from,
        string $to,
        string $comparefrom = '',
        string $compareto = '',
        int $groupid = 0,
        string $cohort = 'all',
        int $limit = 50
    ): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid, 'from' => $from, 'to' => $to, 'comparefrom' => $comparefrom,
            'compareto' => $compareto, 'groupid' => $groupid, 'cohort' => $cohort, 'limit' => $limit,
        ]);
        $context = \context_course::instance($params['courseid']);
        self::validate_context($context);
        require_capability('local/datacurso_heatmap:viewreport', $context);
        $filters = [
            'from' => $params['from'], 'to' => $params['to'], 'comparefrom' => $params['comparefrom'],
            'compareto' => $params['compareto'], 'groupid' => $params['groupid'], 'cohort' => $params['cohort'],
        ];
        return report_tools::compare_periods($params['courseid'], $filters, $params['limit']);
    }

    /**
     * One period.
     *
     * @param string $which Which period.
     * @return external_single_structure
     */
    private static function period(string $which): external_single_structure {
        return new external_single_structure([
            'from' => new external_value(PARAM_TEXT, 'First day, YYYY-MM-DD'),
            'to' => new external_value(PARAM_TEXT, 'Last day, YYYY-MM-DD'),
            'population' => new external_value(PARAM_INT, 'Students counted; 0 when fewer than the minimum'),
            'suppressed' => new external_value(PARAM_BOOL, 'True when fewer students than the minimum group size'),
            'empty' => new external_value(PARAM_BOOL, 'True when the period has no students or no activity data, so no '
                . 'change against it is given'),
        ], $which);
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'meta' => structures::meta(),
            'before' => self::period('The earlier period'),
            'after' => self::period('The later period'),
            'activities' => new external_multiple_structure(new external_single_structure([
                'cmid' => new external_value(PARAM_INT, 'Course module id'),
                'name' => new external_value(PARAM_TEXT, 'Activity name'),
                'type' => new external_value(PARAM_ALPHANUMEXT, 'Activity type'),
                'section' => new external_value(PARAM_TEXT, 'Course section'),
                'visible' => new external_value(PARAM_BOOL, 'Whether the activity is visible to students'),
                'reachpctbefore' => new external_value(PARAM_INT, 'Students reached in the earlier period, percent'),
                'reachpctafter' => new external_value(PARAM_INT, 'Students reached in the later period, percent'),
                'deltareachpp' => new external_value(PARAM_FLOAT, 'Change of reach, percentage points'),
                'viewsbefore' => new external_value(PARAM_INT, 'Views in the earlier period'),
                'viewsafter' => new external_value(PARAM_INT, 'Views in the later period'),
                'deltaviews' => new external_value(PARAM_INT, 'Change of views'),
                'avgtimebefore' => structures::nullable_int('Average active seconds per measured student, earlier'),
                'avgtimeafter' => structures::nullable_int('Average active seconds per measured student, later'),
                'changestatus' => new external_value(PARAM_ALPHA, 'Change of reach: up, down, same (less than 3 points) '
                    . 'or new (no figures in the earlier period)', VALUE_OPTIONAL),
                'changepoints' => new external_value(PARAM_INT, 'Size of the change of reach in points (the difference '
                    . 'of two percentages), without sign; 0 for same and new', VALUE_OPTIONAL),
            ]), 'Activities with data in either period, biggest reach change first'),
            'trendfindings' => structures::findings('Trend findings: activities whose reach or time changed a lot'),
        ]);
    }
}
