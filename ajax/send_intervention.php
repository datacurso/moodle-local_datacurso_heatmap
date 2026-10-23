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

/**
 * Send a follow-up intervention: full server-side revalidation against the CURRENT
 * database state happens inside {@see \local_datacurso_heatmap\local\intervention::send()}, never
 * here -- this endpoint only decodes the request and translates the resulting exceptions into
 * response codes, same shape as every other endpoint in this directory.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('AJAX_SCRIPT', true);

require_once(__DIR__ . '/../../../config.php');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'errorcode' => 'methodnotallowed']);
    exit;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

try {
    $courseid = required_param('courseid', PARAM_INT);
    $cmid = required_param('cmid', PARAM_INT);
    $criterion = required_param('criterion', PARAM_ALPHA);
    $groupid = optional_param('groupid', 0, PARAM_INT);
    $from = required_param('from', PARAM_RAW_TRIMMED);
    $to = required_param('to', PARAM_RAW_TRIMMED);
    $subject = required_param('subject', PARAM_TEXT);
    $body = required_param('body', PARAM_TEXT);
    $userids = required_param_array('userids', PARAM_INT);

    $course = get_course($courseid);
    require_login($course, false, null, false, true);
    require_sesskey();

    $range = \local_datacurso_heatmap\local\report::date_filters($from, $to);
    $result = \local_datacurso_heatmap\local\intervention::send(
        $course,
        $cmid,
        $criterion,
        $range['start'],
        $range['end'],
        $groupid,
        $userids,
        $subject,
        $body
    );

    $result['nextallowedtext'] = userdate($result['nextallowed'], get_string('strftimedatetimeshort', 'langconfig'));
    echo json_encode(['success' => true] + $result);
} catch (\required_capability_exception $exception) {
    http_response_code(403);
    echo json_encode(['success' => false, 'errorcode' => 'accessdenied']);
} catch (moodle_exception $exception) {
    // Do not disclose SQL, exception messages or enrolment details: only a closed list of codes
    // reaches the client, each with its own localized message (rate limit, empty recipient list,
    // message too long...); anything else is a generic invalid request.
    $errorcode = in_array($exception->errorcode, \local_datacurso_heatmap\local\intervention::CLIENT_ERRORCODES, true)
        ? $exception->errorcode : 'invalidrequest';
    $retryable = in_array($errorcode, [
        'interventioncooldown', 'toomanyinterventionstoday', 'toomanyinterventionrecipients',
    ], true);
    http_response_code($retryable ? 429 : 400);
    echo json_encode(['success' => false, 'errorcode' => $errorcode]);
} catch (\Throwable $exception) {
    http_response_code(500);
    echo json_encode(['success' => false, 'errorcode' => 'sendfailed']);
}
