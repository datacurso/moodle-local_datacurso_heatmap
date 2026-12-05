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
 *   opened with a GET. It carries no secret (the session key must never reach the AI model), so
 *   the GET only shows a confirmation page; its Download button posts the same values with the
 *   session key, and that POST is what builds the file. It gives only what the logged-in user
 *   could already download from the report.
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

if (request::is_form_submission()) {
    // The button and the confirmation page build a file and log an event: never on a request
    // forged from another site.
    require_sesskey();
    require_capability('local/datacurso_heatmap:viewreport', context_course::instance($courseid));
    if (request::is_confirmed_link()) {
        // The POST of the confirmation page: the link's own values, checked again in full.
        $from = optional_param('from', '', PARAM_RAW_TRIMMED);
        $to = optional_param('to', '', PARAM_RAW_TRIMMED);
        $groupid = optional_param('groupid', 0, PARAM_INT);
        $result = request::from_link($course, $from, $to, $groupid, $format);
    } else {
        // An unknown or missing format returns to the report with a notice (request::from_form()).
        $result = request::from_form($course, $format);
    }
} else {
    // A plain link opened with GET only shows what it would download. A GET never builds the file
    // nor logs the export (a page of another site could trigger it), so the user confirms with a
    // POST that carries the session key. request::preview() validates every value of the link.
    require_capability('local/datacurso_heatmap:viewreport', context_course::instance($courseid));
    $from = optional_param('from', '', PARAM_RAW_TRIMMED);
    $to = optional_param('to', '', PARAM_RAW_TRIMMED);
    $groupid = optional_param('groupid', 0, PARAM_INT);
    $result = request::preview($course, $from, $to, $groupid, $format);
    if (!isset($result['redirect'])) {
        $PAGE->set_url(new moodle_url('/local/datacurso_heatmap/story.php', ['courseid' => $courseid]));
        $PAGE->set_pagelayout('incourse');
        $title = get_string('story:confirm:title', 'local_datacurso_heatmap');
        $PAGE->set_title($title);
        $PAGE->set_heading(format_string($course->fullname));
        echo $OUTPUT->header();
        echo $OUTPUT->heading($title);
        echo $OUTPUT->render_from_template(
            'local_datacurso_heatmap/story_confirm',
            request::confirmation_context($course, $result, $from, $to, $groupid)
        );
        echo $OUTPUT->footer();
        return;
    }
}

if (isset($result['redirect'])) {
    redirect($result['redirect'], $result['message'], null, $result['level']);
}

send_file($result['path'], $result['filename'], 0, 0, false, true, $result['mimetype']);
