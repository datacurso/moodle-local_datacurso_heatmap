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
 * Institutional view: per-category rollup of course status and reach (backlog #7, institutional-view
 * R1-R11). A thin controller: capability and the kill switch gate access, everything else (the
 * subtree rollup, the paginated own-course list, the pending state) is built by
 * {@see \local_datacurso_heatmap\output\institutional_page}. The page never computes; with no
 * catsnap row yet it queues one deduped adhoc build and shows the pending notice (R9).
 *
 * categoryid 0 is the whole site, checked in the system context; any other id is checked in that
 * category's own context. There is deliberately no `sort` param: courses are always ordered by
 * fullname ascending (R8) and a status filter is offered instead of a numeric sort.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use local_datacurso_heatmap\local\institutional\rollup;
use local_datacurso_heatmap\output\institutional_page;

$categoryid = optional_param('categoryid', 0, PARAM_INT);
$page = optional_param('page', 0, PARAM_INT);
$status = optional_param('status', '', PARAM_ALPHA);

require_login();
$context = $categoryid > 0 ? context_coursecat::instance($categoryid) : context_system::instance();
require_capability(rollup::CAPABILITY, $context);

$category = core_course_category::get($categoryid, MUST_EXIST, true);

$url = new moodle_url('/local/datacurso_heatmap/institutional.php', array_filter([
    'categoryid' => $categoryid,
    'page' => $page,
    'status' => $status,
]));
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('inst:title', 'local_datacurso_heatmap'));
$PAGE->set_heading($categoryid ? $category->get_formatted_name() : get_string('inst:title', 'local_datacurso_heatmap'));

$institutionalpage = new institutional_page($category, (int) $USER->id, $page, $status);
/** @var \local_datacurso_heatmap\output\renderer $renderer */
$renderer = $PAGE->get_renderer('local_datacurso_heatmap');
$data = $institutionalpage->export_for_template($renderer);

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_datacurso_heatmap/institutional', $data);
echo $OUTPUT->footer();
