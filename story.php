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
 * - a plain link (`from`, `to`, `groupid`, `format`), given by the AI assistant's story tool and
 *   opened with a GET. It carries no secret (the session key must never reach the AI model) and
 *   gives only what the logged-in user could already download from the report.
 * {@see \local_datacurso_heatmap\local\story\request} checks the report access again on every
 * download.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/filelib.php'); // Needed by send_file() below.

use local_datacurso_heatmap\local\story\request;

$courseid = required_param('courseid', PARAM_INT);
$format = optional_param('format', '', PARAM_ALPHA);

$course = get_course($courseid);
require_login($course);
$PAGE->set_url(new moodle_url('/local/datacurso_heatmap/story.php', ['courseid' => $courseid]));
$PAGE->set_context(context_course::instance($courseid));

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    // The button builds a file and logs an event: never on a request forged from another site.
    require_sesskey();
    // An unknown or missing format returns to the report with a notice (request::from_form()).
    $result = request::from_form($course, $format);
} else {
    // A link carries only plain values: request::from_link() validates every one of them.
    $from = optional_param('from', '', PARAM_RAW_TRIMMED);
    $to = optional_param('to', '', PARAM_RAW_TRIMMED);
    $groupid = optional_param('groupid', 0, PARAM_INT);
    $result = request::from_link($course, $from, $to, $groupid, $format);
}

if (isset($result['redirect'])) {
    redirect($result['redirect'], $result['message'], null, $result['level']);
}

send_file($result['path'], $result['filename'], 0, 0, false, true, $result['mimetype']);
