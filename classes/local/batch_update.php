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
 * Updates several rows of one table with a single statement.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class batch_update {
    /**
     * Update several rows of one table with a single statement: each column is set from a CASE
     * on the row id. Every value is numeric and written as a literal, never user input.
     *
     * @param string $table Table name, without prefix.
     * @param array $rows Row id => column => new value; every row carries the same columns.
     *      Shape: array<int,array<string,int|float>>.
     * @return void
     */
    public static function by_id(string $table, array $rows): void {
        global $DB;
        if (!$rows) {
            return;
        }
        $first = reset($rows);
        $sets = [];
        foreach (array_keys($first) as $column) {
            $sets[] = self::column_case($column, $rows);
        }
        $ids = array_keys($rows);
        [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'updid');
        $assignments = implode(', ', $sets);
        $DB->execute('UPDATE {' . $table . '} SET ' . $assignments . " WHERE id $insql", $params);
    }

    /**
     * One "column = CASE id WHEN ... THEN ... END" assignment.
     *
     * @param string $column Column name.
     * @param array $rows Row id => column => new value.
     *      Shape: array<int,array<string,int|float>>.
     * @return string
     */
    private static function column_case(string $column, array $rows): string {
        $cases = '';
        foreach ($rows as $id => $values) {
            $value = $values[$column];
            $literal = sprintf('%.2F', $value);
            if (is_int($value)) {
                $literal = (string) $value;
            }
            $cases .= ' WHEN ' . (int) $id . ' THEN ' . $literal;
        }
        return "$column = CASE id$cases END";
    }
}
