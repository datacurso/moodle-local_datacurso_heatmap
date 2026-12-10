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
 * A temporary table of ready-made rows, so a Report Builder system report can sort, page and filter
 * figures that are computed in PHP (the report's snapshots), not stored one row per figure.
 *
 * The table lives only on the database connection of the request, so two users never share one,
 * and it is filled again on every load of the report (Report Builder reloads a table by AJAX for
 * every page, sort and filter), always after the report has checked who may see it.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class rows_table {
    /** @var string Integer column. */
    public const INT = 'int';

    /** @var string Short text column (up to 255 characters). */
    public const CHAR = 'char';

    /** @var string Decimal column (10 digits, one decimal). */
    public const DECIMAL = 'decimal';

    /**
     * Create the temporary table, replacing a copy of the same request, and fill it.
     *
     * @param string $name Table name without prefix (up to 28 characters).
     * @param array<string, string> $fields Column name => {@see self::INT}, {@see self::CHAR} or {@see self::DECIMAL}.
     *      Every column but `id` may be empty (null).
     * @param array<int, array<string, mixed>> $rows Rows keyed by column name.
     * @return void
     */
    public static function fill(string $name, array $fields, array $rows): void {
        global $DB;
        $dbman = $DB->get_manager();
        $table = new \xmldb_table($name);
        if ($dbman->table_exists($table)) {
            $dbman->drop_table($table);
        }
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        foreach ($fields as $field => $type) {
            match ($type) {
                self::INT => $table->add_field($field, XMLDB_TYPE_INTEGER, '10'),
                self::DECIMAL => $table->add_field($field, XMLDB_TYPE_NUMBER, '10, 1'),
                default => $table->add_field($field, XMLDB_TYPE_CHAR, '255'),
            };
        }
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $dbman->create_temp_table($table);
        if ($rows) {
            $DB->insert_records($name, array_map(fn(array $row): \stdClass => (object) $row, $rows));
        }
    }

    /**
     * Text that fits a short text column.
     *
     * @param ?string $text Text.
     * @return ?string
     */
    public static function fit(?string $text): ?string {
        return $text === null ? null : \core_text::substr($text, 0, 255);
    }
}
