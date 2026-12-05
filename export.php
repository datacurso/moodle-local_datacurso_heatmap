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
 * Excel/PDF export of the active heatmap tab (report-export change), byte-for-byte matching
 * view.php's own {@see \local_datacurso_heatmap\local\view_state} for the same querystring.
 *
 * Security mirrors view.php: require_login(), the viewreport capability, and
 * {@see \local_datacurso_heatmap\local\availability::require_enabled()} -- all BEFORE anything is
 * read, plus the session key, since a download builds data and logs an event (the download
 * buttons post to a URL that carries it). Everything past that point (group-scope gate, serve-only building, the actual file) lives
 * in {@see \local_datacurso_heatmap\local\export\request::handle()}, so it can be exercised without
 * a real HTTP request.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/filelib.php'); // Needed by send_file() below.

use local_datacurso_heatmap\local\export\request;
use local_datacurso_heatmap\local\view_state;

$courseid = required_param('courseid', PARAM_INT);
$tab = required_param('tab', PARAM_ALPHA);
$format = required_param('format', PARAM_ALPHA);

if (!array_key_exists($tab, view_state::TABS)) {
    throw new moodle_exception('invalidrequest', 'local_datacurso_heatmap');
}
if (!in_array($format, ['xlsx', 'pdf'], true)) {
    throw new moodle_exception('invalidrequest', 'local_datacurso_heatmap');
}

$course = get_course($courseid);
require_login($course);
// A download builds report data and logs an event: never on a request forged from another site.
require_sesskey();
$context = context_course::instance($courseid);
require_capability('local/datacurso_heatmap:viewreport', $context);

$PAGE->set_url(new moodle_url(
    '/local/datacurso_heatmap/export.php',
    ['courseid' => $courseid, 'tab' => $tab, 'format' => $format],
));
$PAGE->set_context($context);

$result = request::handle($course, $tab, $format);

if (isset($result['redirect'])) {
    redirect($result['redirect'], $result['message'], null, $result['level']);
}

send_file($result['path'], $result['filename'], 0, 0, false, true, $result['mimetype']);
