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
 * Send a follow-up message. {@see intervention::send()} revalidates everything against the
 * current data (recipients, rate limits, the course lock); this function only checks the request
 * and answers a closed list of error codes.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class send_intervention extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        $parameters = intervention_parameters::criterion();
        $parameters['subject'] = new external_value(PARAM_TEXT, 'Subject, plain text');
        $parameters['body'] = new external_value(PARAM_TEXT, 'Message, plain text');
        $parameters['userids'] = new external_multiple_structure(
            new external_value(PARAM_INT, 'User id'),
            'Recipients the teacher left selected'
        );
        $parameters['groupid'] = structures::groupid();
        return new external_function_parameters($parameters);
    }

    /**
     * Send the message.
     *
     * @param int $courseid Course id.
     * @param int $cmid Course module id.
     * @param string $criterion Criterion id.
     * @param string $from First day, YYYY-MM-DD.
     * @param string $to Last day, YYYY-MM-DD.
     * @param string $subject Subject.
     * @param string $body Message.
     * @param int[] $userids Selected recipients.
     * @param int $groupid Group id, 0 for every group the teacher can access.
     * @return array{interventionid: int, sent: int, nextallowed: int, nextallowedtext: string}
     * @throws \moodle_exception With a client error code of {@see error_mapper}.
     */
    public static function execute(
        int $courseid,
        int $cmid,
        string $criterion,
        string $from,
        string $to,
        string $subject,
        string $body,
        array $userids,
        int $groupid = 0
    ): array {
        try {
            $params = self::validate_parameters(self::execute_parameters(), [
                'courseid' => $courseid, 'cmid' => $cmid, 'criterion' => $criterion, 'from' => $from, 'to' => $to,
                'subject' => $subject, 'body' => $body, 'userids' => $userids, 'groupid' => $groupid,
            ]);
            return self::send($params);
        } catch (\Throwable $exception) {
            throw error_mapper::client_exception($exception, intervention::CLIENT_ERRORCODES, 'sendfailed');
        }
    }

    /**
     * Check the request and send.
     *
     * @param array $params Validated parameters.
     * @return array{interventionid: int, sent: int, nextallowed: int, nextallowedtext: string}
     */
    private static function send(array $params): array {
        $course = get_course($params['courseid']);
        $context = \context_course::instance($course->id);
        self::validate_context($context);
        require_capability('local/datacurso_heatmap:intervene', $context);
        $range = report::date_filters($params['from'], $params['to']);
        $result = intervention::send(
            $course,
            $params['cmid'],
            $params['criterion'],
            $range['start'],
            $range['end'],
            $params['groupid'],
            $params['userids'],
            $params['subject'],
            $params['body']
        );
        $format = get_string('strftimedatetimeshort', 'langconfig');
        $result['nextallowedtext'] = userdate($result['nextallowed'], $format);
        return $result;
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'interventionid' => new external_value(PARAM_INT, 'Id of the recorded follow-up'),
            'sent' => new external_value(PARAM_INT, 'How many recipients received the message'),
            'nextallowed' => new external_value(PARAM_INT, 'Time the next follow-up about this activity is possible'),
            'nextallowedtext' => new external_value(PARAM_TEXT, 'That time, formatted for the user'),
        ]);
    }
}
