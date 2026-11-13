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
 * Read-only functions an AI assistant (Jedomi) calls to analyse the Heatmap report.
 *
 * Every function checks the report capability, the availability of the heatmap, the AI settings
 * and the groups of the user on its own, and returns only aggregated figures. The descriptions are
 * broad on purpose: the assistant finds the functions by the words of a teacher's question.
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
            . 'how many students the report counts, whether the high grades and at risk grade levels can be used and '
            . 'the longest period of each part. Call it first when a teacher asks about student activity, engagement '
            . 'or participation in a course.',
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
];
