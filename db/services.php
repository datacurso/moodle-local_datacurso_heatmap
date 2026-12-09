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
 * Web service functions of the Heatmap.
 *
 * The first block holds the read-only functions a web service client (for example an AI assistant)
 * calls to analyse the report. Every one checks its context, the report capability, the
 * availability of the heatmap and the groups of the user on its own, and returns only aggregated
 * figures. Their descriptions are broad on purpose: an assistant finds the functions by the words
 * of a teacher's question.
 *
 * The second block holds the functions the course report page calls through core/ajax.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$functions = [
    'local_datacurso_heatmap_get_report_overview' => [
        'classname' => 'local_datacurso_heatmap\external\get_report_overview',
        'description' => 'Heatmap course engagement report overview: the period, the groups the teacher can see, '
            . 'how many students the report counts (studentscounted, NOT participants), how many of them had any activity '
            . 'in the period (activestudents) and what percentage that is (activepercent), whether the high grades and '
            . 'at risk grade levels can be used and the longest period of each part. Call it first when a teacher asks '
            . 'about student activity, engagement or participation in a course. It is THE answer to "what percentage '
            . 'of the students (of a group or of the course) participated or took part in a period": call it with the '
            . 'period and the group id and give activepercent (and activestudents out of studentscounted); the reach of the '
            . 'activities of the course map is not the participation of the students. Never give students as '
            . 'participants.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'local/datacurso_heatmap:viewreport',
    ],
    'local_datacurso_heatmap_get_course_map' => [
        'classname' => 'local_datacurso_heatmap\external\get_course_map',
        'description' => 'Heatmap course map: for every activity and resource of the course, the students reached '
            . '(how many students opened it), views, average active time, scroll depth and frustration, worst first. '
            . 'Use it to find activities students skip, do not open, read too little or struggle with.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'local/datacurso_heatmap:viewreport',
    ],
    'local_datacurso_heatmap_get_findings' => [
        'classname' => 'local_datacurso_heatmap\external\get_findings',
        'description' => 'Heatmap findings of a course: activities with low reach (cold activities), sections where '
            . 'students drop, gaps between high grades and students at risk, shallow reading, high frustration and '
            . 'assignments submitted without opening the material, each with possible causes. Use it to decide which '
            . 'activities to review and why.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'local/datacurso_heatmap:viewreport',
    ],
    'local_datacurso_heatmap_compare_periods' => [
        'classname' => 'local_datacurso_heatmap\external\compare_periods',
        'description' => 'Heatmap compare periods (before and after): course engagement of two date ranges activity '
            . 'by activity, with the change of students reached, views and active time, and the trend findings. Use '
            . 'it to see whether a change in the course improved student activity.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'local/datacurso_heatmap:viewreport',
    ],
    'local_datacurso_heatmap_get_activity_calendar' => [
        'classname' => 'local_datacurso_heatmap\external\get_activity_calendar',
        'description' => 'Heatmap activity calendar of a course: when students are active, per hour of the day, per '
            . 'weekday and per day (up to 31 days). Use it to choose when to publish, announce or schedule.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'local/datacurso_heatmap:viewreport',
    ],
    'local_datacurso_heatmap_get_activity_detail' => [
        'classname' => 'local_datacurso_heatmap\external\get_activity_detail',
        'description' => 'Heatmap detail of one course activity: students reached and not reached yet, views, '
            . 'active time, scroll depth, change against the previous period, high grades against students at risk and '
            . 'the findings about it.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'local/datacurso_heatmap:viewreport',
    ],
    'local_datacurso_heatmap_get_institutional_summary' => [
        'classname' => 'local_datacurso_heatmap\external\get_institutional_summary',
        'description' => 'Heatmap institutional view of a course category or the whole site for the last 30 days: '
            . 'student participation, average reach, courses by status, activities with low reach by type, '
            . 'subcategories and the courses listed by name. Not a ranking: do not compare or rank teachers.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'local/datacurso_heatmap:viewinstitutional',
    ],
    'local_datacurso_heatmap_get_course_story' => [
        'classname' => 'local_datacurso_heatmap\external\get_course_story',
        'description' => 'Heatmap course story: builds the "story of the course" report (PDF or Excel) of a period '
            . 'from the fixed templates of the plugin, and returns a short summary and a download link for the current '
            . 'teacher. Use it when the teacher asks for the course report or the story of the course '
            . 'as a file. Always give the teacher the downloadurl exactly as it is, as a Markdown link '
            . 'written [downloadlabel](downloadurl), with the downloadlabel text exactly as it is (it is already in the '
            . 'language of the user: never translate or reword it); never change the link and never recalculate or '
            . 'reword the figures of the file. Each link is for one format, period and group only: whenever the teacher asks '
            . 'for another format, period or group, call this function again with the new values and give the new '
            . 'downloadurl; never build, edit or reuse a link from an earlier answer. '
            . 'When meta.pending is true the data is still being prepared: call it again in a minute.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'local/datacurso_heatmap:viewreport',
    ],

    // Course report page (core/ajax).
    'local_datacurso_heatmap_request_refresh' => [
        'classname' => 'local_datacurso_heatmap\external\request_refresh',
        'description' => 'Queue "Refresh now" of the Heatmap course report, at most once every five minutes per course.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'local/datacurso_heatmap:viewreport',
    ],
    'local_datacurso_heatmap_get_refresh_status' => [
        'classname' => 'local_datacurso_heatmap\external\get_refresh_status',
        'description' => 'Token of the data the Heatmap course report shows; the page reloads itself when it changes.',
        'type' => 'read',
        'ajax' => true,
        'readonlysession' => true,
        'capabilities' => 'local/datacurso_heatmap:viewreport',
    ],
    'local_datacurso_heatmap_get_snapshot_status' => [
        'classname' => 'local_datacurso_heatmap\external\get_snapshot_status',
        'description' => 'Whether the views a Heatmap report tab waits for are ready.',
        'type' => 'read',
        'ajax' => true,
        'readonlysession' => true,
        'capabilities' => 'local/datacurso_heatmap:viewreport',
    ],
    'local_datacurso_heatmap_get_intervention_recipients' => [
        'classname' => 'local_datacurso_heatmap\external\get_intervention_recipients',
        'description' => 'Students who match a follow-up criterion on one activity, by name, and the default message.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'local/datacurso_heatmap:intervene',
    ],
    'local_datacurso_heatmap_send_intervention' => [
        'classname' => 'local_datacurso_heatmap\external\send_intervention',
        'description' => 'Send a follow-up message to the selected students of one activity.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'local/datacurso_heatmap:intervene',
    ],

    // Visit tracking: the browser tracker of an activity page sends its visit summaries here.
    'local_datacurso_heatmap_save_visits' => [
        'classname' => 'local_datacurso_heatmap\external\save_visits',
        'description' => 'Stores the visit summaries (active time, scroll depth and frustration readings) that the '
            . 'tracker of an activity page sends for the current student.',
        'type' => 'write',
        'ajax' => true,
        'loginrequired' => true,
        'readonlysession' => true,
        'capabilities' => 'local/datacurso_heatmap:track',
    ],
];
