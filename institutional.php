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
 * Institutional view: per-category rollup of course status and reach.
 * A thin controller: capability and the kill switch gate access, everything else (the subtree
 * rollup, the summary cards, the pending state, the two Report Builder tables) is built by
 * {@see \local_datacurso_heatmap\output\institutional_page}. The page never computes; with no
 * catsnap row yet it queues one deduped adhoc build and shows the pending notice (R9).
 *
 * categoryid 0 is the whole site, checked in the system context; any other id is checked in that
 * category's own context. There is deliberately no `sort` param: the Report Builder tables sort
 * by name only (R8) and offer a status filter instead of a numeric sort.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_datacurso_heatmap\local\institutional\rollup;
use local_datacurso_heatmap\local\ai\report_functions;
use local_datacurso_heatmap\output\institutional_page;

$categoryid = optional_param('categoryid', 0, PARAM_INT);

require_login();
// Check the capability before anything reveals whether the category exists: a missing category
// is refused with the same exception a real category without permission gives.
$context = $categoryid > 0 ? context_coursecat::instance($categoryid, IGNORE_MISSING) : context_system::instance();
require_capability(rollup::CAPABILITY, $context ?: context_system::instance());
$category = core_course_category::get($categoryid, IGNORE_MISSING, true);
if (!$category) {
    // A category that does not exist (an old or mistyped link): Moodle's normal page with the
    // error and a way back to the site view, answered as 404, never an exception or a query.
    http_response_code(404);
    $PAGE->set_url(new moodle_url('/local/datacurso_heatmap/institutional.php', ['categoryid' => $categoryid]));
    $PAGE->set_context(context_system::instance());
    $PAGE->set_pagelayout('admin');
    $PAGE->set_title(get_string('inst:title', 'local_datacurso_heatmap'));
    $PAGE->set_heading(get_string('inst:title', 'local_datacurso_heatmap'));
    echo $OUTPUT->header();
    echo $OUTPUT->notification(get_string('invalidcategoryid', 'error'), \core\output\notification::NOTIFY_ERROR, false);
    echo $OUTPUT->continue_button(new moodle_url('/local/datacurso_heatmap/institutional.php'));
    echo $OUTPUT->footer();
    return;
}

$url = new moodle_url('/local/datacurso_heatmap/institutional.php', array_filter(['categoryid' => $categoryid]));
$PAGE->set_url($url);
$PAGE->requires->js_call_amd('local_datacurso_heatmap/institutional_links', 'init', [$url->out(false)]);
$PAGE->requires->js_call_amd('local_datacurso_heatmap/institutional_perpage', 'init');
$PAGE->set_context($context);
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('inst:title', 'local_datacurso_heatmap'));
$PAGE->set_heading($categoryid ? $category->get_formatted_name() : get_string('inst:title', 'local_datacurso_heatmap'));

$institutionalpage = new institutional_page($category, (int) $USER->id);
/** @var \local_datacurso_heatmap\output\renderer $renderer */
$renderer = $PAGE->get_renderer('local_datacurso_heatmap');
$data = $institutionalpage->export_page($renderer);

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_datacurso_heatmap/institutional', $data);
report_functions::mark_report_page();
echo $OUTPUT->footer();
