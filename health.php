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
 * Legacy data-health admin page. The panel itself now lives as the "Salud de datos" tab of
 * the centralized settings page (settings.php), so anyone still holding this URL -- a bookmark,
 * an old link in a doc, `$ADMIN` history -- is sent straight there instead of seeing a 404 or a
 * duplicate copy of the panel.
 *
 * @package    local_datacurso_heatmap
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

require_login();
require_capability('moodle/site:config', context_system::instance());

redirect(new moodle_url('/admin/settings.php', [
    'section' => 'local_datacurso_heatmap',
    // Deep-links straight into the "Salud de datos" tab when theme_boost's tabbed settings page
    // is available; harmless extra query param otherwise (the flat-page fallback ignores it).
    'activetab' => 'local_datacurso_heatmap_health',
]));
