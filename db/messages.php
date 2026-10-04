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
 * Message providers for DataCurso Heatmap.
 *
 * Registers the 'intervention' provider so it appears as a configurable,
 * registered message provider from the moment this schema bump lands — even though nothing sends
 * this message yet. An
 * unregistered `message_send()` call would otherwise be silently rejected by core.
 *
 * 'weeklydigest' is the weekly teacher summary sent by
 * {@see \local_datacurso_heatmap\local\digest}; it is limited to viewreport holders.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$messageproviders = [
    'intervention' => [
        'defaults' => [
            'popup' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
            'email' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
        ],
    ],
    // Weekly teacher digest: one aggregated notification per teacher per ISO week.
    // Only offered to users who hold viewreport somewhere; each can opt out in their preferences.
    'weeklydigest' => [
        'capability' => 'local/datacurso_heatmap:viewreport',
        'defaults' => [
            'popup' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
            'email' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
        ],
    ],
];
