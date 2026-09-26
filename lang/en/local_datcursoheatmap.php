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
 * English strings for DataCurso Heatmap.
 *
 * @package    local_datcursoheatmap
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
defined('MOODLE_INTERNAL') || die();

$string['ainotconfigured'] = 'DataCurso IA is not connected yet. Implement the provider to enable analysis.';
$string['analysisbutton'] = 'Request DataCurso IA analysis';
$string['analysisheading'] = 'DataCurso IA analysis';
$string['applyfilters'] = 'Apply filters';
$string['clicks'] = 'Activity clicks';
$string['datcursoheatmap:track'] = 'Record own course interactions';
$string['datcursoheatmap:viewreport'] = 'View aggregated course heatmaps';
$string['datefrom'] = 'From';
$string['dateto'] = 'To';
$string['errorbusy'] = 'Another batch is being processed. Please try again shortly.';
$string['errorratelimit'] = 'The interaction limit has been reached. Please try again shortly.';
$string['frameempty'] = 'There are no activities to display in this course.';
$string['frameloading'] = 'Loading activity map…';
$string['frameunavailable'] = 'The activity map could not be displayed. The course format, theme or security policy may not support this view.';
$string['groupfilter'] = 'Group';
$string['heathigh'] = 'High';
$string['heatlegend'] = 'Relative click intensity';
$string['heatlow'] = 'Low / no recorded clicks';
$string['iframetitle'] = 'Activity map';
$string['invaliddates'] = 'Choose valid dates in YYYY-MM-DD format, in order, covering no more than 366 days.';
$string['invalidgroup'] = 'You do not have access to the selected group.';
$string['invalidrequest'] = 'The request is invalid.';
$string['maxscroll'] = 'Maximum document depth (%)';
$string['metricnotice'] = 'Time counts visible, focused pages until 30 seconds of inactivity. Course-page time and scrolling are not assigned to individual activities. Browser delivery is best effort.';
$string['nogroups'] = 'No accessible groups. No interaction data is shown.';
$string['pluginname'] = 'DataCurso Heatmap';
$string['previewnotice'] = 'Course sections and activities visible to you as a teacher. Colours show recorded clicks, not student performance. Activities cannot be opened from this map.';
$string['reporttitle'] = 'DataCurso Heatmap report';
$string['summaryheading'] = 'Interaction summary';
$string['visibletime'] = 'Estimated active seconds';
$string['privacy:metadata:logs'] = 'Interaction events collected for aggregate course heatmaps.';
$string['privacy:metadata:logs:courseid'] = 'The course in which the interaction took place.';
$string['privacy:metadata:logs:userid'] = 'The authenticated learner who performed the interaction.';
$string['privacy:metadata:logs:cmid'] = 'The activity identifier, or no activity for course-page metrics.';
$string['privacy:metadata:logs:eventid'] = 'A random event identifier used to deduplicate network retries.';
$string['privacy:metadata:logs:event_type'] = 'The interaction type: click, scroll or time.';
$string['privacy:metadata:logs:element_selector'] = 'A canonical activity or page identifier; never arbitrary page content.';
$string['privacy:metadata:logs:value'] = 'The click count, maximum scroll percentage or estimated active seconds.';
$string['privacy:metadata:logs:timecreated'] = 'The server receipt time of the event.';
$string['privacy:export:logs'] = 'Course interactions';
$string['task:purge_logs'] = 'Delete interaction logs older than 90 days';
