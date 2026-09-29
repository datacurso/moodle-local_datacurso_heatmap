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
 * Automatic retention schedule.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$tasks = [
    [
        'classname' => '\\local_datacurso_heatmap\\task\\purge_logs',
        'blocking' => 0,
        'minute' => 'R',
        'hour' => '3',
        'day' => '*',
        'month' => '*',
        'dayofweek' => '*',
    ],
    [
        // Re-added now that classes/task/aggregate_task.php exists (B2). It was removed after B1
        // because it referenced a class that did not exist yet, which would have broken any
        // PHPUnit init on the shared site that instantiates every scheduled task class.
        'classname' => '\\local_datacurso_heatmap\\task\\aggregate_task',
        'blocking' => 0,
        'minute' => '*/15',
        'hour' => '*',
        'day' => '*',
        'month' => '*',
        'dayofweek' => '*',
    ],
    [
        // Weekly teacher digest (backlog #5): Monday morning, site timezone. It only collects and
        // queues one deduped send per teacher; the actual work is bounded by digesttimelimit.
        'classname' => '\\local_datacurso_heatmap\\task\\weekly_digest_task',
        'blocking' => 0,
        'minute' => 'R',
        'hour' => '6',
        'day' => '*',
        'month' => '*',
        'dayofweek' => '1',
    ],
    [
        // Institutional view (backlog #7): nightly rebuild of the categories a manager opened
        // recently. Bounded by institutionaltimelimit and the shared compute slots; any remainder
        // continues through a deduped institutional_build_adhoc.
        'classname' => '\\local_datacurso_heatmap\\task\\institutional_build_task',
        'blocking' => 0,
        'minute' => '15',
        'hour' => '3',
        'day' => '*',
        'month' => '*',
        'dayofweek' => '*',
    ],
];
