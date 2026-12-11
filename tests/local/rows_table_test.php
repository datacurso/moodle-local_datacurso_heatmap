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

namespace local_datacurso_heatmap\local;

/**
 * Tests for the temporary table behind the Report Builder system reports.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\rows_table
 */
final class rows_table_test extends \advanced_testcase {
    /** @var string Table used by these tests. */
    private const TABLE = 'local_datacurso_heatmap_tst';

    /**
     * Filling again replaces the rows of the previous fill.
     */
    public function test_fill_again_replaces_the_rows(): void {
        global $DB;
        $this->resetAfterTest();

        rows_table::fill(self::TABLE, ['name' => rows_table::CHAR], [['name' => 'a'], ['name' => 'b']]);
        rows_table::fill(self::TABLE, ['name' => rows_table::CHAR], [['name' => 'c']]);

        $this->assertSame(['c'], array_values($DB->get_fieldset_select(self::TABLE, 'name', '1 = 1')));
        rows_table::drop(self::TABLE);
    }

    /**
     * A temporary table that Moodle still lists but the database already lost (PostgreSQL drops
     * temporary tables when a transaction is rolled back) is created again, not dropped twice.
     */
    public function test_fill_recreates_a_table_the_database_already_lost(): void {
        global $DB, $CFG;
        $this->resetAfterTest();
        rows_table::fill(self::TABLE, ['name' => rows_table::CHAR], [['name' => 'a']]);
        // Drop the real table behind Moodle's back: its list of temporary tables still names it.
        $DB->change_database_structure('DROP TABLE ' . $CFG->prefix . self::TABLE);
        $this->assertTrue($DB->get_manager()->table_exists(self::TABLE));

        rows_table::fill(self::TABLE, ['name' => rows_table::CHAR], [['name' => 'b']]);

        $this->assertSame(['b'], array_values($DB->get_fieldset_select(self::TABLE, 'name', '1 = 1')));
        rows_table::drop(self::TABLE);
    }

    /**
     * Dropping a table that is already gone does nothing.
     */
    public function test_drop_of_a_table_already_gone_does_nothing(): void {
        global $DB;
        $this->resetAfterTest();

        rows_table::drop(self::TABLE);

        $this->assertFalse($DB->get_manager()->table_exists(self::TABLE));
    }
}
