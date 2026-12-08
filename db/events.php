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
 * Core events observed by DataCurso Heatmap.
 *
 * The two `tool_policy` observers below were added by the student-consent change (0.8.0,
 * 2026100200) and registered here.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$observers = [
    [
        'eventname' => '\\core\\event\\course_deleted',
        'callback' => '\\local_datacurso_heatmap\\observer::course_deleted',
    ],
    // Consent scope drift: a course or category moved into or out of a selected category, or a
    // selected category deleted, changes who the gate covers without anyone saving the scope card.
    [
        'eventname' => '\\core\\event\\course_updated',
        'callback' => '\\local_datacurso_heatmap\\observer::course_updated',
    ],
    [
        'eventname' => '\\core\\event\\course_category_deleted',
        'callback' => '\\local_datacurso_heatmap\\observer::course_category_deleted',
    ],
    [
        'eventname' => '\\core\\event\\course_category_updated',
        'callback' => '\\local_datacurso_heatmap\\observer::course_category_updated',
    ],
    [
        'eventname' => '\\core\\event\\course_category_created',
        'callback' => '\\local_datacurso_heatmap\\observer::course_category_created',
    ],
    // Group views count the group's members: a membership change marks that group's views for
    // rebuild, and a deleted group's views are dropped.
    [
        'eventname' => '\\core\\event\\group_member_added',
        'callback' => '\\local_datacurso_heatmap\\observer::group_membership_changed',
    ],
    [
        'eventname' => '\\core\\event\\group_member_removed',
        'callback' => '\\local_datacurso_heatmap\\observer::group_membership_changed',
    ],
    [
        'eventname' => '\\core\\event\\group_deleted',
        'callback' => '\\local_datacurso_heatmap\\observer::group_deleted',
    ],
    // Enrolments and course roles decide who the figures count: any change drops the course's
    // prepared views so a story never mixes an old population with today's active students.
    [
        'eventname' => '\\core\\event\\user_enrolment_created',
        'callback' => '\\local_datacurso_heatmap\\observer::enrolment_changed',
    ],
    [
        'eventname' => '\\core\\event\\user_enrolment_updated',
        'callback' => '\\local_datacurso_heatmap\\observer::enrolment_changed',
    ],
    [
        'eventname' => '\\core\\event\\user_enrolment_deleted',
        'callback' => '\\local_datacurso_heatmap\\observer::enrolment_changed',
    ],
    [
        'eventname' => '\\core\\event\\role_assigned',
        'callback' => '\\local_datacurso_heatmap\\observer::enrolment_changed',
    ],
    [
        'eventname' => '\\core\\event\\role_unassigned',
        'callback' => '\\local_datacurso_heatmap\\observer::enrolment_changed',
    ],
    // Consent withdrawal: tool_policy has no decline/revoke event of its own, both show up as
    // an acceptance with status 0. Run after commit, the callback only queues an ad-hoc task.
    [
        'eventname' => '\\tool_policy\\event\\acceptance_created',
        'callback' => '\\local_datacurso_heatmap\\observer::consent_acceptance_changed',
        'internal' => false,
    ],
    [
        'eventname' => '\\tool_policy\\event\\acceptance_updated',
        'callback' => '\\local_datacurso_heatmap\\observer::consent_acceptance_changed',
        'internal' => false,
    ],
];
