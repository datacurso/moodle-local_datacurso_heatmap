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
 * Course integration for DataCurso Heatmap.
 *
 * @package    local_datcursoheatmap
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
defined('MOODLE_INTERNAL') || die();

/**
 * Include the tracker only in a course view or one of its activity pages.
 *
 * Called by the supported output hook, not the deprecated
 * local_datcursoheatmap_before_standard_html_head callback.
 */
function local_datcursoheatmap_inject_tracker(): void {
    global $COURSE, $PAGE, $USER;

    if (during_initial_install() || !isloggedin() || isguestuser() || empty($COURSE->id) || $COURSE->id == SITEID) {
        return;
    }
    if (optional_param('datcursoheatmappreview', 0, PARAM_BOOL)) {
        return;
    }

    $iscourseview = str_starts_with($PAGE->pagetype, 'course-view-');
    $ismodulepage = str_starts_with($PAGE->pagetype, 'mod-') && $PAGE->cm;
    if (!$iscourseview && !$ismodulepage) {
        return;
    }

    $context = context_course::instance($COURSE->id);
    if (is_role_switched($COURSE->id) || !is_enrolled($context, $USER, '', true) ||
            !has_capability('local/datcursoheatmap:track', $context) ||
            has_capability('local/datcursoheatmap:viewreport', $context)) {
        return;
    }

    $cmids = [];
    $modinfo = get_fast_modinfo($COURSE, $USER->id);
    foreach ($modinfo->get_cms() as $cm) {
        if ($cm->uservisible && !$cm->deletioninprogress) {
            $cmids[] = (int)$cm->id;
        }
    }
    $cmid = $ismodulepage ? (int)$PAGE->cm->id : 0;
    if ($cmid && !in_array($cmid, $cmids, true)) {
        return;
    }

    $PAGE->requires->js_call_amd('local_datcursoheatmap/tracker', 'init', [[
        'courseid' => (int)$COURSE->id,
        'cmid' => $cmid,
        'cmids' => $cmids,
        'sesskey' => sesskey(),
        'endpoint' => (new moodle_url('/local/datcursoheatmap/ajax/save_batch.php'))->out(false),
    ]]);
}

/**
 * Add the report to the course navigation for authorised teachers.
 *
 * @param navigation_node $navigation Course navigation.
 * @param stdClass $course Course record.
 * @param context_course $context Course context.
 */
function local_datcursoheatmap_extend_navigation_course(
    navigation_node $navigation,
    stdClass $course,
    context_course $context
): void {
    if ($course->id == SITEID || !has_capability('local/datcursoheatmap:viewreport', $context)) {
        return;
    }
    $navigation->add(
        get_string('pluginname', 'local_datcursoheatmap'),
        new moodle_url('/local/datcursoheatmap/view.php', ['courseid' => $course->id]),
        navigation_node::TYPE_CUSTOM,
        null,
        'local_datcursoheatmap',
        new pix_icon('i/report', '')
    );
}
