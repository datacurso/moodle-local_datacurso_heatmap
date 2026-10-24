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
 * Data token of a course report ({@see \local_datacurso_heatmap\local\refresh::data_token()}):
 * the report checks it after "Refresh now", or while its data is updated in the background, and
 * reloads itself once the new data is there.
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
    // The groups the page shows: their views are rebuilt on their own, outside the course build.
    $groupids = optional_param_array('groupids', [], PARAM_INT);
    $course = get_course($courseid);
    require_login($course, false, null, false, true);
    require_sesskey();

    echo json_encode(['success' => true, 'token' => \local_datacurso_heatmap\local\refresh::data_token($courseid, $groupids)]);
} catch (\required_capability_exception $exception) {
    // Do not disclose why access was denied.
    http_response_code(403);
    echo json_encode(['success' => false, 'errorcode' => 'accessdenied']);
} catch (moodle_exception $exception) {
    http_response_code(400);
    echo json_encode(['success' => false, 'errorcode' => 'invalidrequest']);
} catch (\Throwable $exception) {
    http_response_code(500);
    echo json_encode(['success' => false, 'errorcode' => 'refreshstatusfailed']);
}
