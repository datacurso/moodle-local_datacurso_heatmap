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
 * PENDING copy (student-consent): the bump window moves this file over db/events.php together with
 * the version bump. Until then the consent observers below are not registered on any site.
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
    // Consent withdrawal (D8): tool_policy has no decline/revoke event of its own, both show up as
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
