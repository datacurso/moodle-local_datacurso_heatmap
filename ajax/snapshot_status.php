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
 * Poll endpoint for a "Calculando…" tab: whether the adhoc build queued
 * by {@see \local_datacurso_heatmap\local\snapshot::fetch()} has finished yet.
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
    $groupidparam = optional_param('groupid', 0, PARAM_INT);
    $since = required_param('since', PARAM_INT);
    $keys = required_param_array('keys', PARAM_RAW);

    $course = get_course($courseid);
    require_login($course, false, null, false, true);
    require_sesskey();
    // Pending-inline fix: release the session write lock BEFORE any capability check or the
    // (possibly multi-second) inline build below. This endpoint never writes to $SESSION, so
    // holding the lock only serialises every other request from the same user (another tab poll,
    // a page load) behind this one -- reproducing the exact "stuck" symptom this branch fixes.
    \core\session\manager::write_close();
    \local_datacurso_heatmap\local\availability::require_enabled($courseid, (int) $course->category);

    // Input validation moved to a plain, unit-testable class -- runs after
    // auth/sesskey/availability, on the raw request values (never the resolved group filter).
    \local_datacurso_heatmap\local\snapshot_status_endpoint::validate(array_values($keys), $since, $groupidparam);

    $filter = \local_datacurso_heatmap\local\report::group_filter($course, $groupidparam);
    if ($filter['empty']) {
        // A separate-groups teacher without any group sees no data on any tab, so there is
        // nothing to wait for: never let the poll compute the whole course on their behalf.
        $result = ['success' => true, 'ready' => true, 'retryafter' => 0];
    } else {
        $result = \local_datacurso_heatmap\local\snapshot::status(
            $courseid,
            $filter['groupid'],
            array_values($keys),
            $since,
            \core_date::get_user_timezone_object(),
            current_language()
        );
    }
    echo json_encode($result);
} catch (\Throwable $exception) {
    [$statuscode, $body] = \local_datacurso_heatmap\local\snapshot_status_endpoint::error_response($exception);
    http_response_code($statuscode);
    echo json_encode($body);
}
