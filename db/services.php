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
        'description' => 'Heatmap course engagement report overview: the period, the groups the teacher can '
            . 'see, how many students the report counts (studentscounted, NOT participants), how '
            . 'many of them had any activity in the period (activestudents) and what percentage '
            . 'that is (activepercent), whether the high grades and at risk grade levels can be '
            . 'used and the longest period of each part. Use it when a teacher asks how the '
            . 'course or a group is doing, about student activity, engagement, participation or '
            . 'what percentage of the students took part in a period (participación, estudiantes '
            . 'activos, porcentaje, grupo): call it first, with the period and the group id, and '
            . 'give activepercent (and activestudents out of studentscounted). The reach of the '
            . 'activities of the course map is not the participation of the students. Never give '
            . 'students as participants. Does not list activities, hours or findings, and gives '
            . 'no figures per student. Keywords: overview, resumen, engagement, participation, '
            . 'participación, active students, estudiantes activos, percentage, porcentaje, '
            . 'group, grupo, period, periodo, how is the course doing, cómo va el curso.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'local/datacurso_heatmap:viewreport',
    ],
    'local_datacurso_heatmap_get_course_map' => [
        'classname' => 'local_datacurso_heatmap\external\get_course_map',
        'description' => 'Heatmap course map: for every activity and resource of the course, the students '
            . 'reached (how many students opened it), views, average active time, scroll depth '
            . 'and frustration, worst first. Use it when a teacher asks which activities or '
            . 'resources students visit least, skip, do not open, read too little, abandon or '
            . 'struggle with, or wants the visits, reach, time or frustration of each activity '
            . '(visitas, alcance, tiempo, frustración, recursos, actividades menos vistas). Order '
            . 'it by reach, time, scroll or frustration. Does not give figures per student, hours '
            . 'of the day, a comparison of periods or the findings with causes. Keywords: course '
            . 'map, mapa del curso, activities, actividades, resources, recursos, visits, '
            . 'visitas, views, vistas, reach, alcance, students reached, estudiantes, active '
            . 'time, tiempo, scroll, frustration, frustración, least visited, menos visitadas.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'local/datacurso_heatmap:viewreport',
    ],
    'local_datacurso_heatmap_get_findings' => [
        'classname' => 'local_datacurso_heatmap\external\get_findings',
        'description' => 'Heatmap findings of a course: activities with low reach (cold activities), '
            . 'sections where students drop, gaps between high grades and students at risk, '
            . 'shallow reading, high frustration and assignments submitted without opening the '
            . 'material, each with possible causes. Use it when a teacher asks what is wrong in '
            . 'the course, what to review first, why students do not take part, which sections '
            . 'lose students or what problems the report found (hallazgos, problemas, qué '
            . 'revisar, causas, riesgo, notas altas). Does not list every activity with its '
            . 'figures (that is the course map), does not compare periods and gives no figures '
            . 'per student. Keywords: findings, hallazgos, problems, problemas, causes, causas, '
            . 'cold activities, actividades frías, sections drop, secciones, review first, qué '
            . 'revisar, students at risk, estudiantes en riesgo, high grades, notas altas, '
            . 'assignments without opening material, tareas.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'local/datacurso_heatmap:viewreport',
    ],
    'local_datacurso_heatmap_compare_periods' => [
        'classname' => 'local_datacurso_heatmap\external\compare_periods',
        'description' => 'Heatmap compare periods (before and after): course engagement of two date ranges '
            . 'activity by activity, with the change of students reached, views and active time, '
            . 'and the trend findings. Use it when a teacher wants to compare two periods, this '
            . 'month with last month, one week with the previous one, or see whether a change in '
            . 'the course improved student activity (comparar, antes y después, mejoró, cambio, '
            . 'tendencia, mes anterior). Does not describe one period alone (use the course map '
            . 'or the overview), has no hours of the day and gives no figures per student. '
            . 'Keywords: compare, comparar, periods, periodos, before after, antes después, '
            . 'versus, vs, last month, mes anterior, last week, semana anterior, change, cambio, '
            . 'improved, mejoró, trend, tendencia.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'local/datacurso_heatmap:viewreport',
    ],
    'local_datacurso_heatmap_get_activity_calendar' => [
        'classname' => 'local_datacurso_heatmap\external\get_activity_calendar',
        'description' => 'Heatmap activity calendar of a course: when students are active, per hour of the '
            . 'day, per weekday and per day (up to 31 days). Use it when a teacher asks at what '
            . 'hour or on which days students study or connect, peak hours, weekends, or when to '
            . 'publish, announce or schedule something (hora, horario, días de la semana, fin de '
            . 'semana, cuándo publicar, cuándo anunciar). Does not say which activities are '
            . 'visited, gives no findings and no figures per student. Keywords: calendar, '
            . 'calendario, hour, hora, hours, horas, time of day, weekday, día de la semana, '
            . 'weekend, fin de semana, peak hours, horas pico, when students study, cuándo '
            . 'estudian, schedule, programar, publish, publicar, announce, anunciar.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'local/datacurso_heatmap:viewreport',
    ],
    'local_datacurso_heatmap_get_activity_detail' => [
        'classname' => 'local_datacurso_heatmap\external\get_activity_detail',
        'description' => 'Heatmap detail of one course activity: students reached and not reached yet, '
            . 'views, active time, scroll depth, change against the previous period, high grades '
            . 'against students at risk and the findings about it. Use it when a teacher asks '
            . 'about one specific activity or resource (a quiz, forum, assignment, page, video): '
            . 'how many students opened it, how many have not yet, how it changed or what is '
            . 'wrong with it (detalle de una actividad, cuántos abrieron, quiz, foro, tarea). It '
            . 'needs the activity (course module id). Does not cover the whole course (use the '
            . 'course map) and does not name the students: counts only. Keywords: activity '
            . 'detail, detalle de la actividad, one activity, una actividad, quiz, forum, foro, '
            . 'assignment, tarea, resource, recurso, students reached, not reached, cuántos '
            . 'abrieron, opened, views, active time.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'local/datacurso_heatmap:viewreport',
    ],
    'local_datacurso_heatmap_get_institutional_summary' => [
        'classname' => 'local_datacurso_heatmap\external\get_institutional_summary',
        'description' => 'Heatmap institutional view of a course category or the whole site for the last 30 '
            . 'days: student participation, average reach, courses by status, activities with low '
            . 'reach by type, subcategories and the courses listed by name. Use it when a manager '
            . 'or coordinator asks how a category, a program or the whole site is doing, which '
            . 'courses have little activity or how many courses are healthy (categoría, '
            . 'institución, sitio completo, cursos con poca actividad, resumen institucional). '
            . 'Does not give the detail of one course, hours or findings of a course and is not a '
            . 'ranking: do not compare or rank teachers. Keywords: institutional, institucional, '
            . 'category, categoría, site-wide, whole site, todo el sitio, courses, cursos, '
            . 'program, programa, summary, resumen, low activity, poca actividad, participation, '
            . 'participación, manager, coordinador.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'local/datacurso_heatmap:viewinstitutional',
    ],
    'local_datacurso_heatmap_get_course_story' => [
        'classname' => 'local_datacurso_heatmap\external\get_course_story',
        'description' => 'Heatmap course story: builds the "story of the course" report (PDF or Excel) of a '
            . 'period from the fixed templates of the plugin, and returns a short summary and a '
            . 'download link for the current teacher. Use it when the teacher asks for the course '
            . 'report, the story of the course (historia del curso), a summary or an export as a '
            . 'file, in PDF or Excel (informe, descargar, archivo). Always give the teacher the '
            . 'downloadurl exactly as it is, as a Markdown link written '
            . '[downloadlabel](downloadurl), with the downloadlabel text exactly as it is (it is '
            . 'already in the language of the user: never translate or reword it); never change '
            . 'the link and never recalculate or reword the figures of the file. Each link is for '
            . 'one format, period and group only: whenever the teacher asks for another format, '
            . 'period or group, call this function again with the new values and give the new '
            . 'downloadurl; never build, edit or reuse a link from an earlier answer. When '
            . 'meta.pending is true the data is still being prepared: call it again in a minute. '
            . 'Does not answer a question in the chat with figures: use the other functions for '
            . 'that. Keywords: course story, historia del curso, report, informe, PDF, Excel, '
            . 'xlsx, download, descargar, export, exportar, file, archivo, summary of the course, '
            . 'resumen del curso, coordinator.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'local/datacurso_heatmap:viewreport',
    ],

    // Course report page (core/ajax).
    'local_datacurso_heatmap_request_refresh' => [
        'classname' => 'local_datacurso_heatmap\external\request_refresh',
        'description' => 'Page only: queues "Refresh now" of the Heatmap course report, at most once every '
            . 'five minutes per course. An assistant must not call it: it changes nothing a '
            . 'teacher asks about. Use it when the report page button "Refresh now" is pressed. '
            . 'Does not answer questions and returns no figures. Keywords: refresh now, '
            . 'actualizar ahora, queue, report page, página del informe.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'local/datacurso_heatmap:viewreport',
    ],
    'local_datacurso_heatmap_get_refresh_status' => [
        'classname' => 'local_datacurso_heatmap\external\get_refresh_status',
        'description' => 'Page only: returns the token of the data the Heatmap course report shows; the page '
            . 'reloads itself when the token changes. An assistant must not call it: it holds no '
            . 'figures. Use it when the report page polls whether a refresh finished. Does not '
            . 'return figures or findings. Keywords: refresh token, token de actualización, '
            . 'polling, report page, página del informe.',
        'type' => 'read',
        'ajax' => true,
        'readonlysession' => true,
        'capabilities' => 'local/datacurso_heatmap:viewreport',
    ],
    'local_datacurso_heatmap_get_snapshot_status' => [
        'classname' => 'local_datacurso_heatmap\external\get_snapshot_status',
        'description' => 'Page only: tells whether the views a Heatmap report tab waits for are ready. An '
            . 'assistant must not call it: it holds no figures. Use it when a report page tab '
            . 'polls whether its data is prepared. Does not return figures or findings. Keywords: '
            . 'snapshot ready, datos listos, tab, pestaña, report page, página del informe.',
        'type' => 'read',
        'ajax' => true,
        'readonlysession' => true,
        'capabilities' => 'local/datacurso_heatmap:viewreport',
    ],
    'local_datacurso_heatmap_get_intervention_recipients' => [
        'classname' => 'local_datacurso_heatmap\external\get_intervention_recipients',
        'description' => 'Page only: the follow-up panel of the Heatmap report page lists, by name, the '
            . 'people who match a follow-up criterion on one activity, with the default message. '
            . 'An assistant must not call it: it names people and a teacher asks the report page '
            . 'for it. Use it when the teacher opens the follow-up panel of an activity in the '
            . 'report. Does not run in a chat, does not send anything and is not a source of '
            . 'figures. Keywords: follow-up, seguimiento, recipients, destinatarios, message, '
            . 'mensaje, panel, report page, página del informe.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'local/datacurso_heatmap:intervene',
    ],
    'local_datacurso_heatmap_send_intervention' => [
        'classname' => 'local_datacurso_heatmap\external\send_intervention',
        'description' => 'Page only: the follow-up panel of the Heatmap report page sends a follow-up '
            . 'message to the people the teacher selected on one activity. An assistant must not '
            . 'call it: the teacher confirms every send on the page. Use it when the teacher '
            . 'presses Send in the follow-up panel of the report. Does not choose the recipients, '
            . 'does not run in a chat and returns no figures. Keywords: send follow-up, enviar '
            . 'seguimiento, message, mensaje, panel, report page, página del informe.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'local/datacurso_heatmap:intervene',
    ],

    // Visit tracking: the browser tracker of an activity page sends its visit summaries here.
    'local_datacurso_heatmap_save_visits' => [
        'classname' => 'local_datacurso_heatmap\external\save_visits',
        'description' => 'Page only: stores the visit summaries that the tracker of an activity page sends '
            . 'for the current user (a browser script, not a report). An assistant must not call '
            . 'it: it only writes tracking data. Use it when the tracker script of an activity '
            . 'page reports a visit. Does not read or return anything and is not a source of '
            . 'figures. Keywords: tracker, rastreador, visit summaries, activity page, página de '
            . 'la actividad.',
        'type' => 'write',
        'ajax' => true,
        'loginrequired' => true,
        'readonlysession' => true,
        'capabilities' => 'local/datacurso_heatmap:track',
    ],
];
