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
     *
     * Case: MDL-INT-044.
     */
    public function test_no_upgrade_steps(): void {
        $dir = \core_component::get_component_directory('local_datacurso_heatmap');
        $this->assertFileDoesNotExist($dir . '/db/upgrade.php');
    }

    /**
     * The installed tables match db/install.xml: fields, keys and indexes.
     *
     * Case: MDL-INT-001.
     */
    public function test_installed_tables_match_install_xml(): void {
        global $DB;
        $file = new \xmldb_file(\core_component::get_component_directory('local_datacurso_heatmap') . '/db/install.xml');
        $file->loadXMLStructure();
        $errors = $DB->get_manager()->check_database_schema($file->getStructure(), ['extratables' => false]);
        $this->assertSame([], $errors);
    }

    /**
     * A book keeps its figures per chapter: the visit and the daily aggregate both carry the
     * chapter (0 = none), and the daily unique key tells chapters apart.
     *
     * Case: MDL-INT-041.
     */
    public function test_visits_and_daily_aggregates_carry_the_book_chapter(): void {
        global $DB;
        $dbman = $DB->get_manager();
        foreach (['local_datacurso_heatmap_logs', 'local_datacurso_heatmap_daily'] as $table) {
            $this->assertTrue($dbman->field_exists($table, 'chapterid'), "$table.chapterid");
            $this->assertEquals(0, $DB->get_columns($table)['chapterid']->default_value, "$table.chapterid default");
        }
        $this->assertTrue($dbman->index_exists(
            new \xmldb_table('local_datacurso_heatmap_daily'),
            new \xmldb_index(
                'courseid-day-cmid-chapterid-userid',
                XMLDB_INDEX_UNIQUE,
                ['courseid', 'day', 'cmid', 'chapterid', 'userid']
            )
        ));
    }

    /**
     * The student's last time report (the elapsed-time cap of every ingested batch) is read
     * through an index that leads with the user and orders by the receipt time, instead of
     * scanning every visit the user ever made.
     */
    public function test_last_time_report_lookup_is_indexed(): void {
        global $DB;
        $this->assertTrue($DB->get_manager()->index_exists(
            new \xmldb_table('local_datacurso_heatmap_logs'),
            new \xmldb_index('userid-timemodified', XMLDB_INDEX_NOTUNIQUE, ['userid', 'timemodified'])
        ));
    }

    /**
     * Data nobody reads is not stored: the per-kind frustration table, the element selector and
     * the columns no report, download or task reads.
     */
    public function test_unused_tables_and_columns_are_gone(): void {
        global $DB;
        $dbman = $DB->get_manager();
        $this->assertFalse($dbman->table_exists('local_datacurso_heatmap_frustkind'));
        $unused = [
            'local_datacurso_heatmap_logs' => 'element_selector',
            'local_datacurso_heatmap_hourly' => 'seconds',
            'local_datacurso_heatmap_daily' => 'timemodified',
            'local_datacurso_heatmap_crev' => 'timemodified',
            'local_datacurso_heatmap_snap' => 'buildms',
            'local_datacurso_heatmap_catsnap' => 'buildms',
        ];
        foreach ($unused as $table => $field) {
            $this->assertFalse($dbman->field_exists($table, $field), "$table.$field");
        }
    }

    /**
     * No index is redundant: none is a leading prefix of another index or key of its table,
     * counting the index a foreign key gets from the database layer.
     */
    public function test_no_redundant_indexes(): void {
        $file = new \xmldb_file(\core_component::get_component_directory('local_datacurso_heatmap') . '/db/install.xml');
        $file->loadXMLStructure();
        foreach ($file->getStructure()->getTables() as $table) {
            $fieldsets = [];
            foreach ($table->getKeys() as $key) {
                if ($key->getType() !== XMLDB_KEY_PRIMARY) {
                    $fieldsets[$key->getName()] = $key->getFields();
                }
            }
            foreach ($table->getIndexes() as $index) {
                $fieldsets[$index->getName()] = $index->getFields();
            }
            foreach ($fieldsets as $name => $fields) {
                foreach ($fieldsets as $othername => $otherfields) {
                    if ($name !== $othername && count($fields) < count($otherfields)) {
                        $this->assertNotSame(
                            $fields,
                            array_slice($otherfields, 0, count($fields)),
                            $table->getName() . ": $name is covered by $othername"
                        );
                    }
                }
            }
        }
    }
}
