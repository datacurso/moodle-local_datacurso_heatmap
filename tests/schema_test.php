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


namespace local_datacurso_heatmap;

/**
 * Database schema convention: db/install.xml is the only schema definition.
 *
 * The plugin ships no upgrade steps. A release that changes the schema is installed by
 * reinstalling the plugin, so the tables must always match db/install.xml exactly.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class schema_test extends \advanced_testcase {
    /**
     * There is no db/upgrade.php: the schema lives in db/install.xml only.
     */
    public function test_no_upgrade_steps(): void {
        $dir = \core_component::get_component_directory('local_datacurso_heatmap');
        $this->assertFileDoesNotExist($dir . '/db/upgrade.php');
    }

    /**
     * The installed tables match db/install.xml: fields, keys and indexes.
     */
    public function test_installed_tables_match_install_xml(): void {
        global $DB;
        $file = new \xmldb_file(\core_component::get_component_directory('local_datacurso_heatmap') . '/db/install.xml');
        $file->loadXMLStructure();
        $errors = $DB->get_manager()->check_database_schema($file->getStructure(), ['extratables' => false]);
        $this->assertSame([], $errors);
    }
}
