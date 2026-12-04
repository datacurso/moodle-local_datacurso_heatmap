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
 * Hook callbacks (Moodle 4.5 and later).
 *
 * Jedomi's tool registry hook may not exist on a site (Jedomi missing or older): Moodle keeps the
 * callback and never calls it, so the registration needs no check here.
 *
 * @package    local_datacurso_heatmap
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$callbacks = [
    [
        'hook' => \core\hook\output\before_standard_head_html_generation::class,
        'callback' => [\local_datacurso_heatmap\hook_callbacks::class, 'before_standard_head_html_generation'],
    ],
    [
        'hook' => \local_jedomi\hook\tool_registry::class,
        'callback' => [\local_datacurso_heatmap\local\ai\jedomi_hook::class, 'tool_registry'],
    ],
];
