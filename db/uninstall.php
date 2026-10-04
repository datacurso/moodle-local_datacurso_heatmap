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
 * Uninstall steps for DataCurso Heatmap.
 *
 * Core drops every table declared in db/install.xml on its own, but never touches a plain
 * `user_preferences` row: {@see \local_datacurso_heatmap\local\digest} sets one per user
 * ({@see \local_datacurso_heatmap\local\digest::PREF}) to remember the last ISO week a weekly
 * digest was sent, and it would otherwise survive a full uninstall/reinstall cycle.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Remove state this plugin owns that core's own uninstall process does not clean up.
 *
 * @return bool Always true.
 */
function xmldb_local_datacurso_heatmap_uninstall(): bool {
    global $DB;

    $DB->delete_records('user_preferences', ['name' => \local_datacurso_heatmap\local\digest::PREF]);

    return true;
}
