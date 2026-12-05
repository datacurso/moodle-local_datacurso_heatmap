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
use local_datacurso_heatmap\local\intervention;
use local_datacurso_heatmap\local\report;

/**
 * Follow-up recipients: the students who match a criterion on one activity, by name only, so the
 * teacher can review them before sending. The only path of the plugin that resolves an
 * aggregate criterion back to individual names, gated by the intervene capability.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_intervention_recipients extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        $parameters = intervention_parameters::criterion();
        $parameters['groupid'] = structures::groupid();
        $parameters['cohort'] = structures::cohort();
        return new external_function_parameters($parameters);
    }

    /**
     * List the recipients and the default message.
     *
     * @param int $courseid Course id.
     * @param int $cmid Course module id.
     * @param string $criterion Criterion id.
     * @param string $from First day, YYYY-MM-DD.
     * @param string $to Last day, YYYY-MM-DD.
     * @param int $groupid Group id, 0 for every group the teacher can access.
     * @param string $cohort all, high or risk.
     * @return array{recipients: array, defaultsubject: string, defaultbody: string}
     * @throws \moodle_exception With a client error code of {@see error_mapper}.
     */
    public static function execute(
        int $courseid,
        int $cmid,
        string $criterion,
        string $from,
        string $to,
        int $groupid = 0,
        string $cohort = 'all'
    ): array {
        try {
            $params = self::validate_parameters(self::execute_parameters(), [
                'courseid' => $courseid, 'cmid' => $cmid, 'criterion' => $criterion, 'from' => $from, 'to' => $to,
                'groupid' => $groupid, 'cohort' => $cohort,
            ]);
            return self::recipients($params);
        } catch (\Throwable $exception) {
            throw error_mapper::client_exception($exception, [], 'recipientsfailed');
        }
    }

    /**
     * Check the request and list the recipients.
     *
     * @param array $params Validated parameters.
     * @return array{recipients: array, defaultsubject: string, defaultbody: string}
     */
    private static function recipients(array $params): array {
        $course = get_course($params['courseid']);
        $context = \context_course::instance($course->id);
        self::validate_context($context);
        require_capability('local/datacurso_heatmap:intervene', $context);
        $range = report::date_filters($params['from'], $params['to']);
        $recipients = intervention::candidates(
            $course,
            $params['cmid'],
            $params['criterion'],
            $range['start'],
            $range['end'],
            $params['groupid'],
            $params['cohort']
        );
        $texts = intervention::default_texts($course, $params['cmid']);
        return [
            'recipients' => $recipients,
            'defaultsubject' => $texts['subject'],
            'defaultbody' => $texts['body'],
        ];
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'recipients' => new external_multiple_structure(
                new external_single_structure([
                    'id' => new external_value(PARAM_INT, 'User id'),
                    'fullname' => new external_value(PARAM_TEXT, 'Full name'),
                ]),
                'Students who match the criterion, sorted by name'
            ),
            'defaultsubject' => new external_value(PARAM_TEXT, 'Default subject, plain text'),
            'defaultbody' => new external_value(PARAM_TEXT, 'Default message, plain text'),
        ]);
    }
}
