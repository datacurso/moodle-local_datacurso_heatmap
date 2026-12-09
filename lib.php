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
 * Course integration for DataCurso Heatmap.
 *
 * @package    local_datacurso_heatmap
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Include the tracker only in a course view or one of its activity pages.
 *
 * Called by the supported output hook, not the deprecated
 * local_datacurso_heatmap_before_standard_html_head callback.
 */
function local_datacurso_heatmap_inject_tracker(): void {
    global $COURSE, $PAGE, $USER;

    if (during_initial_install() || !isloggedin() || isguestuser() || empty($COURSE->id) || $COURSE->id == SITEID) {
        return;
    }
    // A "Log in as" session is someone else acting as the student: never record it as theirs.
    if (\core\session\manager::is_loggedinas()) {
        return;
    }
    if (!\local_datacurso_heatmap\local\config::is_enabled()) {
        return;
    }
    $types = \local_datacurso_heatmap\local\config::track_types();
    if (!$types) {
        return;
    }
    if (!\local_datacurso_heatmap\local\availability::is_enabled((int) $COURSE->id, (int) ($COURSE->category ?? 0))) {
        return;
    }

    // The tracker only ever runs on a single activity's own page now, with the
    // cmid injected server-side. A course overview listing (course-view-*) is no longer a
    // tracked page at all: tracker.js's own click handler stopped resolving "which OTHER module
    // on the page was clicked" earlier, and the report's own map (course_map.php) is built
    // entirely from modinfo/aggregates, never from a live, in-DOM course rendering to compare
    // against.
    if (!str_starts_with($PAGE->pagetype, 'mod-') || !$PAGE->cm) {
        return;
    }

    $context = context_course::instance($COURSE->id);
    if (
        is_role_switched($COURSE->id) || !is_enrolled($context, $USER, '', true) ||
            !has_capability('local/datacurso_heatmap:track', $context) ||
            has_capability('local/datacurso_heatmap:viewreport', $context)
    ) {
        return;
    }

    $cm = $PAGE->cm;
    if (!$cm->uservisible || $cm->deletioninprogress) {
        return;
    }
    // Consent gate (student-consent): zero reads while the admin switch is off; courses outside the
    // consent scope track without asking.
    $categoryid = (int) ($COURSE->category ?? 0);
    if (!\local_datacurso_heatmap\local\consent::is_consented((int) $USER->id, (int) $COURSE->id, $categoryid)) {
        return;
    }

    $PAGE->requires->js_call_amd('local_datacurso_heatmap/tracker', 'init', [[
        'courseid' => (int)$COURSE->id,
        'cmid' => (int)$cm->id,
        'chapterid' => local_datacurso_heatmap_book_chapter($cm),
        // Only keys the browser-side copy of unsent summaries; the server never trusts it.
        'userid' => (int)$USER->id,
        'sesskey' => sesskey(),
        'interval' => \local_datacurso_heatmap\local\config::flush_interval() * 1000,
        'idle' => \local_datacurso_heatmap\local\config::idle_timeout() * 1000,
        'types' => $types,
    ]]);
}

/**
 * The book chapter on screen, so the tracker can keep time and scroll per chapter.
 *
 * mod/book/view.php names the chapter in the page address; without one it opens the first
 * chapter the student can see, in book order.
 *
 * @param cm_info $cm Activity of the current page.
 * @return int Chapter id, 0 when the page is not a book chapter.
 */
function local_datacurso_heatmap_book_chapter(cm_info $cm): int {
    global $DB, $PAGE;

    if ($cm->modname !== 'book' || $PAGE->pagetype !== 'mod-book-view') {
        return 0;
    }
    $chapterid = (int) $PAGE->url->get_param('chapterid');
    if ($chapterid) {
        return $chapterid;
    }
    $first = $DB->get_records('book_chapters', ['bookid' => $cm->instance, 'hidden' => 0], 'pagenum ASC', 'id', 0, 1);
    return $first ? (int) array_key_first($first) : 0;
}

/**
 * Add the report to the course navigation for authorised teachers.
 *
 * @param navigation_node $navigation Course navigation.
 * @param stdClass $course Course record.
 * @param context_course $context Course context.
 */
function local_datacurso_heatmap_extend_navigation_course(
    navigation_node $navigation,
    stdClass $course,
    context_course $context
): void {
    if ($course->id == SITEID || !has_capability('local/datacurso_heatmap:viewreport', $context)) {
        return;
    }
    if (!\local_datacurso_heatmap\local\availability::is_enabled((int) $course->id, (int) ($course->category ?? 0))) {
        return;
    }
    $navigation->add(
        get_string('pluginname', 'local_datacurso_heatmap'),
        new moodle_url('/local/datacurso_heatmap/view.php', ['courseid' => $course->id]),
        navigation_node::TYPE_CUSTOM,
        null,
        'local_datacurso_heatmap',
        new pix_icon('i/report', '')
    );
}

/**
 * Add the institutional view to a category's own settings navigation. Off entirely while the kill switch is off, or
 * for anyone without
 * {@see \local_datacurso_heatmap\local\institutional\rollup::CAPABILITY} in that category context
 * -- which, until the release commit registers the capability, is nobody: {@see has_capability()}
 * returns false for an unknown capability, so this node stays hidden pre-release without any extra
 * schema-readiness check here.
 *
 * @param navigation_node $navigation Category settings navigation.
 * @param context_coursecat $context Category context.
 */
function local_datacurso_heatmap_extend_navigation_category_settings(
    navigation_node $navigation,
    context_coursecat $context
): void {
    if (!\local_datacurso_heatmap\local\config::institutional_enabled()) {
        return;
    }
    if (!has_capability(\local_datacurso_heatmap\local\institutional\rollup::CAPABILITY, $context)) {
        return;
    }
    $navigation->add(
        get_string('inst:title', 'local_datacurso_heatmap'),
        new moodle_url('/local/datacurso_heatmap/institutional.php', ['categoryid' => $context->instanceid]),
        navigation_node::TYPE_CUSTOM,
        null,
        'local_datacurso_heatmap_institutional',
        new pix_icon('i/report', '')
    );
}

/**
 * User preferences the report's scripts may save through the core web service.
 *
 * The map's "Change vs previous period" view: 1 when the teacher chose to see it, 0 for the figure
 * only. The activity-per-hour view: 1 for "By date", 0 for the typical week. They are integers because
 * the core preference route does not round-trip PARAM_BOOL.
 *
 * @return array[]
 */
function local_datacurso_heatmap_user_preferences(): array {
    return [
        \local_datacurso_heatmap\output\report_page::CHANGE_PREFERENCE => [
            'type' => PARAM_INT,
            'null' => NULL_NOT_ALLOWED,
            'default' => 0,
            'choices' => [0, 1],
        ],
        \local_datacurso_heatmap\output\report_page::CALENDAR_VIEW_PREFERENCE => [
            'type' => PARAM_INT,
            'null' => NULL_NOT_ALLOWED,
            'default' => 0,
            'choices' => [0, 1],
        ],
    ];
}
