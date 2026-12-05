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
 * Excel/PDF export of the institutional view (institutional-view change), for one category
 * subtree (categoryid 0 = the whole site).
 *
 * Security mirrors the institutional page: require_login(), then
 * {@see \local_datacurso_heatmap\local\export\institutional_exporter::handle()} checks the
 * `viewinstitutional` capability at the category context (system context for categoryid 0, R1)
 * and the kill switch, BEFORE reading anything. Everything past that -- serve-only building (never
 * inline compute, R9), the actual file, the event -- lives in that same method, so it can be
 * exercised without a real HTTP request.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/filelib.php'); // Needed by send_file() below.

use local_datacurso_heatmap\local\export\institutional_exporter;
use local_datacurso_heatmap\local\institutional\rollup;

$categoryid = optional_param('categoryid', 0, PARAM_INT);
$format = required_param('format', PARAM_ALPHA);

if (!in_array($format, ['xlsx', 'pdf'], true)) {
    throw new moodle_exception('invalidrequest', 'local_datacurso_heatmap');
}

require_login();
// A download builds data and logs an event: never on a request forged from another site.
require_sesskey();

// Capability first, so a missing category is refused like a real one without permission.
$context = $categoryid > 0 ? context_coursecat::instance($categoryid, IGNORE_MISSING) : context_system::instance();
require_capability(rollup::CAPABILITY, $context ?: context_system::instance());
if (!core_course_category::get($categoryid, IGNORE_MISSING, true)) {
    throw new moodle_exception('invalidcategoryid');
}
$PAGE->set_url(new moodle_url(
    '/local/datacurso_heatmap/institutional_export.php',
    ['categoryid' => $categoryid, 'format' => $format],
));
$PAGE->set_context($context);

$result = institutional_exporter::handle($categoryid, $format);

if (isset($result['redirect'])) {
    redirect($result['redirect'], $result['message'], null, $result['level']);
}

send_file($result['path'], $result['filename'], 0, 0, false, true, $result['mimetype']);
