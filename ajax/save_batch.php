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
 * Same-origin POST endpoint for student visit summaries (fetch and sendBeacon).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('AJAX_SCRIPT', true);

// Ask Moodle to release the session lock as soon as it can, regardless of whether
// $CFG->enable_read_only_sessions is enabled site-wide. This must be defined before
// config.php is included; the explicit write_close() call below (right after sesskey validation)
// is what actually releases the lock even on a site where the setting above is off.
define('READ_ONLY_SESSION', true);

require_once(__DIR__ . '/../../../config.php');

// Reject oversized requests as early as possible; do not log request data.
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'errorcode' => 'methodnotallowed']);
    exit;
}
if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 65536) {
    http_response_code(413);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'errorcode' => 'requesttoolarge']);
    exit;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

try {
    $courseid = required_param('courseid', PARAM_INT);
    $course = get_course($courseid);
    require_login($course, false, null, false, true);
    require_sesskey();
    $context = \local_datacurso_heatmap\local\ingestor::require_tracking_access($courseid);
    $PAGE->set_context($context);

    // The current tracker sends per-visit summaries ('visits'); earlier versions, possibly still
    // cached in a browser, send the per-gesture event list ('events').
    $raw = optional_param('visits', null, PARAM_RAW);
    $isvisits = $raw !== null;
    if (!$isvisits) {
        $raw = required_param('events', PARAM_RAW);
    }
    if (strlen($raw) > 32768) {
        throw new invalid_parameter_exception('Event batch exceeds maximum length.');
    }
    $items = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
    if (!is_array($items) || !str_starts_with(ltrim($raw), '[')) {
        throw new invalid_parameter_exception('Event batch must be a JSON array.');
    }

    // Release Moodle's session lock only after login, sesskey and permission checks.
    // The ingestion service uses its own cross-request lock for idempotency.
    \core\session\manager::write_close();
    $accepted = $isvisits
        ? \local_datacurso_heatmap\local\ingestor::save_visits($courseid, $items)
        : \local_datacurso_heatmap\local\ingestor::save_batch($courseid, $items);
    echo json_encode(['success' => true, 'accepted' => $accepted]);
} catch (\JsonException | invalid_parameter_exception $exception) {
    http_response_code(400);
    echo json_encode(['success' => false, 'errorcode' => 'invalidbatch']);
} catch (dml_exception | coding_exception $exception) {
    // Database failures are retryable, not permission errors.
    http_response_code(500);
    echo json_encode(['success' => false, 'errorcode' => 'savefailed']);
} catch (moodle_exception $exception) {
    // Do not disclose SQL, exception messages, stack traces or enrolment details.
    $retry = in_array($exception->errorcode, ['errorbusy', 'errorratelimit'], true);
    http_response_code($retry ? 429 : 403);
    if ($retry) {
        header('Retry-After: 20');
    }
    echo json_encode(['success' => false, 'errorcode' => $retry ? 'retrylater' : 'accessdenied']);
} catch (\Throwable $exception) {
    http_response_code(500);
    echo json_encode(['success' => false, 'errorcode' => 'savefailed']);
}
