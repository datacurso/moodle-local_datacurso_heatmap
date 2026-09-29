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
 * Upgrade steps for DataCurso Heatmap.
 *
 * @package    local_datacurso_heatmap
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Run every pending upgrade step for this plugin.
 *
 * The component was renamed in 2026100100 (0.7.0). Every earlier step belonged to the legacy
 * component and can never run for this one: a site coming from the legacy install gets them
 * replayed at install time by {@see \local_datacurso_heatmap\local\legacy_adoption}. New steps
 * start above 2026100100.
 *
 * @param int $oldversion The version the site is upgrading from.
 * @return bool Always true.
 */
function xmldb_local_datacurso_heatmap_upgrade(int $oldversion): bool {
    return true;
}
