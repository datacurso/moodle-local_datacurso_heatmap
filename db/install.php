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
 * Post-install hooks: adopt a legacy install of this plugin, if the site has one.
 *
 * @package    local_datacurso_heatmap
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Runs right after db/install.xml created the plugin tables.
 *
 * @return bool Always true; a failed guard throws instead and aborts the install untouched.
 */
function xmldb_local_datacurso_heatmap_install(): bool {
    \local_datacurso_heatmap\local\legacy_adoption::run();
    return true;
}

/**
 * Runs when a previous install attempt was interrupted (installrunning is still set).
 *
 * The adoption is idempotent, so it simply runs again and converges.
 *
 * @return bool Always true.
 */
function xmldb_local_datacurso_heatmap_install_recovery(): bool {
    \local_datacurso_heatmap\local\legacy_adoption::run();
    return true;
}
