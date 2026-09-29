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
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle. If not, see <http://www.gnu.org/licenses/>.

/**
 * Intervention recipient preview (spec P4/Visible, Deselectable Recipient List): resolves student
 * IDENTITIES (name only) for a criterion, so the teacher can review/deselect them before sending.
 * This is the ONLY path in the whole plugin that ever resolves an aggregate criterion back to
 * individual names -- gated by `local/datacurso_heatmap:intervene`, never reachable from the
 * aggregate report data itself (spec P4/Capability Required to Intervene).
 *
 * A plain ajax/*.php endpoint, not a db/services.php external function (project rule this batch:
 * a new external function requires a version bump; an ajax endpoint does not).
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

    $course = get_course($courseid);
    require_login($course, false, null, false, true);
    require_sesskey();

    $range = \local_datacurso_heatmap\local\report::date_filters($from, $to);
    $candidates = \local_datacurso_heatmap\local\intervention::candidates(
        $course, $cmid, $criterion, $range['start'], $range['end'], $groupid
    );

    $modinfo = get_fast_modinfo($course);
    $activityname = isset($modinfo->cms[$cmid]) ? $modinfo->cms[$cmid]->get_formatted_name() : '';

    echo json_encode([
        'success' => true,
        'recipients' => $candidates,
        'defaultsubject' => get_string('intervention:defaultsubject', 'local_datacurso_heatmap', $activityname),
        'defaultbody' => get_string('intervention:defaultbody', 'local_datacurso_heatmap', (object) [
            'activity' => $activityname,
            'course' => format_string($course->fullname),
        ]),
    ]);
} catch (\required_capability_exception $exception) {
    http_response_code(403);
    echo json_encode(['success' => false, 'errorcode' => 'accessdenied']);
} catch (moodle_exception $exception) {
    http_response_code(400);
    echo json_encode(['success' => false, 'errorcode' => 'invalidrequest']);
} catch (\Throwable $exception) {
    http_response_code(500);
    echo json_encode(['success' => false, 'errorcode' => 'recipientsfailed']);
}
