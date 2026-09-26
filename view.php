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
 * Teacher heatmap report and DataCurso IA extension point.
 *
 * @package local_datcursoheatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_datcursoheatmap\ai\datacurso_provider;
use local_datcursoheatmap\local\report;

$courseid = required_param('courseid', PARAM_INT);
$course = get_course($courseid);
require_login($course);
$context = context_course::instance($courseid);
require_capability('local/datcursoheatmap:viewreport', $context);

$dates = report::date_filters(optional_param('from', '', PARAM_RAW_TRIMMED), optional_param('to', '', PARAM_RAW_TRIMMED));
$groups = report::group_filter($course, optional_param('groupid', 0, PARAM_INT));
$data = report::get_data($course, $dates['start'], $dates['end'], $groups['groupid']);
$url = new moodle_url('/local/datcursoheatmap/view.php', [
    'courseid' => $courseid,
    'from' => $dates['from'],
    'to' => $dates['to'],
    'groupid' => $groups['groupid'],
]);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_course($course);
$PAGE->set_pagelayout('report');
$PAGE->set_title(get_string('reporttitle', 'local_datcursoheatmap'));
$PAGE->set_heading(format_string($course->fullname));

$analysis = '';
$analysissubmitted = optional_param('analysis', false, PARAM_BOOL);
if ($analysissubmitted) {
    if (!data_submitted()) {
        throw new moodle_exception('invalidrequest', 'local_datcursoheatmap');
    }
    require_sesskey();
    $provider = new datacurso_provider();
    $analysis = $provider->get_course_analysis($courseid, $data);
    if ($analysis === null || $analysis === '') {
        $analysis = get_string('ainotconfigured', 'local_datcursoheatmap');
    }
}

$groupoptions = [];
if (!$groups['restricted']) {
    $groupoptions[] = ['value' => 0, 'label' => get_string('allparticipants'), 'selected' => !$groups['groupid']];
}
foreach ($groups['groups'] as $group) {
    $groupoptions[] = [
        'value' => (int) $group->id,
        'label' => format_string($group->name, true, ['context' => $context]),
        'selected' => $groups['groupid'] == $group->id,
    ];
}
$courseurl = new moodle_url('/course/view.php', ['id' => $courseid]);
$iframeurl = new moodle_url('/course/view.php', ['id' => $courseid, 'datcursoheatmappreview' => 1]);
$template = [
    'courseid' => $courseid,
    'formurl' => (new moodle_url('/local/datcursoheatmap/view.php'))->out(false),
    'from' => $dates['from'],
    'to' => $dates['to'],
    'groups' => $groupoptions,
    'groupid' => $groups['groupid'],
    'nogroups' => $groups['empty'],
    'iframeurl' => $iframeurl->out(false),
    'courseurl' => $courseurl->out(false),
    'totalclicks' => $data['totalclicks'],
    'totalseconds' => format_float($data['totalseconds'], 1),
    'scroll' => format_float($data['page']['scroll'], 1),
    'sesskey' => sesskey(),
    'analysis' => $analysis,
    'analysissubmitted' => $analysissubmitted,
];
$PAGE->requires->js_call_amd('local_datcursoheatmap/report', 'init', [[
    'courseid' => $courseid,
    'courseurl' => $courseurl->out(false),
    'modules' => $data['modules'],
    'clicklabel' => get_string('clicks', 'local_datcursoheatmap'),
    'frameerror' => get_string('frameunavailable', 'local_datcursoheatmap'),
]]);

/** @var \local_datcursoheatmap\output\renderer $renderer */
$renderer = $PAGE->get_renderer('local_datcursoheatmap');
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('reporttitle', 'local_datcursoheatmap'));
echo $renderer->report($template);
echo $OUTPUT->footer();
