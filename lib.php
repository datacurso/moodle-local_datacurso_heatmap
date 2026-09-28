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
    if (!\local_datcursoheatmap\local\config::is_enabled()) {
        return;
    }
    $types = \local_datcursoheatmap\local\config::track_types();
    if (!$types) {
        return;
    }
    if (!\local_datcursoheatmap\local\availability::is_enabled((int) $COURSE->id, (int) ($COURSE->category ?? 0))) {
        return;
    }

    // D10/B8 (1.10): the tracker only ever runs on a single activity's own page now, with the
    // cmid injected server-side. A course overview listing (course-view-*) is no longer a
    // tracked page at all: tracker.js's own click handler stopped resolving "which OTHER module
    // on the page was clicked" back in B4/D10, and the report's own map (course_map.php) is built
    // entirely from modinfo/aggregates, never from a live, in-DOM course rendering to compare
    // against.
    if (!str_starts_with($PAGE->pagetype, 'mod-') || !$PAGE->cm) {
        return;
    }

    $context = context_course::instance($COURSE->id);
    if (is_role_switched($COURSE->id) || !is_enrolled($context, $USER, '', true) ||
            !has_capability('local/datcursoheatmap:track', $context) ||
            has_capability('local/datcursoheatmap:viewreport', $context)) {
        return;
    }

    $cm = $PAGE->cm;
    if (!$cm->uservisible || $cm->deletioninprogress) {
        return;
    }

    $PAGE->requires->js_call_amd('local_datcursoheatmap/tracker', 'init', [[
        'courseid' => (int)$COURSE->id,
        'cmid' => (int)$cm->id,
        'sesskey' => sesskey(),
        'endpoint' => (new moodle_url('/local/datcursoheatmap/ajax/save_batch.php'))->out(false),
        'interval' => \local_datcursoheatmap\local\config::flush_interval() * 1000,
        'idle' => \local_datcursoheatmap\local\config::idle_timeout() * 1000,
        'types' => $types,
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
    if (!\local_datcursoheatmap\local\availability::is_enabled((int) $course->id, (int) ($course->category ?? 0))) {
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
