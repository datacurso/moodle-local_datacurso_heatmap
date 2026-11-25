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
 * Download of the course story (PDF or Excel).
 *
 * Two ways in, both after require_login():
 * - the report's button posts the map's applied filters with the session key;
 * - a signed link (`token`), created for one user by the AI assistant's story tool, opened with a
 *   plain GET. The signature, the user, the course and the expiry stand in for the session key,
 *   which must never reach the AI model.
 * {@see \local_datacurso_heatmap\local\story\request} checks the report access again on every
 * download.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/filelib.php'); // Needed by send_file() below.

use local_datacurso_heatmap\local\story\link;
use local_datacurso_heatmap\local\story\request;

$courseid = required_param('courseid', PARAM_INT);
$token = optional_param('token', '', PARAM_RAW_TRIMMED);

$course = get_course($courseid);
require_login($course);
$PAGE->set_url(new moodle_url('/local/datacurso_heatmap/story.php', ['courseid' => $courseid]));
$PAGE->set_context(context_course::instance($courseid));

if ($token !== '') {
    $result = request::from_token($course, $token, (int) $USER->id);
} else {
    // The button builds a file and logs an event: never on a request forged from another site.
    require_sesskey();
    $format = required_param('format', PARAM_ALPHA);
    if (!in_array($format, link::FORMATS, true)) {
        throw new moodle_exception('invalidrequest', 'local_datacurso_heatmap');
    }
    $result = request::from_form($course, $format);
}

if (isset($result['redirect'])) {
    redirect($result['redirect'], $result['message'], null, $result['level']);
}

send_file($result['path'], $result['filename'], 0, 0, false, true, $result['mimetype']);
