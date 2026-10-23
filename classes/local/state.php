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
 * Named watermarks and run bookkeeping for the aggregation task, backed by one row per name.
 *
 * Deliberately NOT stored via {@see set_config()}/{@see get_config()}: the plugin config cache is
 * invalidated site-wide on every write and is not transactional with the aggregator's merge, while
 * this table's rows are updated in the very same DB transaction that merges aggregate data, which
 * is what makes the aggregator idempotent.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class state {
    /** @var string Table storing one row per named counter/watermark. */
    private const TABLE = 'local_datacurso_heatmap_state';

    /**
     * Read a named value, or a caller-supplied default if it was never written.
     *
     * @param string $name Watermark/counter name, e.g. 'wm_rawid'.
     * @param int $default Value returned when the row does not exist yet.
     * @return int The stored value, or $default.
     */
    public static function get(string $name, int $default = 0): int {
        global $DB;
        $value = $DB->get_field(self::TABLE, 'value', ['name' => $name]);
        return $value === false ? $default : (int) $value;
    }

    /**
     * Write (or create) a named value, replacing whatever was stored before.
     *
     * @param string $name Watermark/counter name.
     * @param int $value New value to store.
     * @return void
     */
    public static function set(string $name, int $value): void {
        global $DB;
        $existing = $DB->get_record(self::TABLE, ['name' => $name], 'id');
        if ($existing) {
            $DB->set_field(self::TABLE, 'value', $value, ['id' => $existing->id]);
        } else {
            $DB->insert_record(self::TABLE, ['name' => $name, 'value' => $value]);
        }
    }

    /**
     * Read several named values in one query.
     *
     * @param string[] $names Watermark/counter names.
     * @param int $default Value returned for a name that was never written.
     * @return array<string,int> Name => stored value, or $default.
     */
    public static function get_many(array $names, int $default = 0): array {
        global $DB;
        $stored = $DB->get_records_list(self::TABLE, 'name', $names, '', 'name, value');
        $values = [];
        foreach ($names as $name) {
            $values[$name] = isset($stored[$name]) ? (int) $stored[$name]->value : $default;
        }
        return $values;
    }

    /**
     * Write (or create) several named values with one UPDATE statement for the existing rows.
     *
     * @param array $values Name => new value.
     *      Shape: array<string,int>.
     * @return void
     */
    public static function set_many(array $values): void {
        global $DB;
        if (!$values) {
            return;
        }
        $existing = $DB->get_records_list(self::TABLE, 'name', array_keys($values), '', 'name, id');
        $update = array_intersect_key($values, $existing);
        if ($update) {
            $cases = '';
            $params = [];
            $index = 0;
            foreach ($update as $name => $value) {
                // An integer literal, not a bound parameter: PostgreSQL types a CASE of bound
                // parameters as text and refuses to store it in the bigint column.
                $cases .= " WHEN :name{$index} THEN " . (int) $value;
                $params['name' . $index] = $name;
                $index++;
            }
            [$insql, $inparams] = $DB->get_in_or_equal(array_keys($update), SQL_PARAMS_NAMED, 'setname');
            $DB->execute(
                'UPDATE {' . self::TABLE . "} SET value = CASE name$cases END WHERE name $insql",
                $params + $inparams
            );
        }
        foreach (array_diff_key($values, $existing) as $name => $value) {
            $DB->insert_record(self::TABLE, ['name' => $name, 'value' => (int) $value]);
        }
    }

    /**
     * Atomically add a delta to a named counter, creating it at 0 first if needed.
     *
     * Uses a single `value = value + :delta` UPDATE statement inside a delegated transaction so
     * the increment is a single atomic write at the storage engine level: two concurrent callers
     * incrementing the same name serialize on that row instead of racing a read-modify-write in
     * PHP, which is what a plain get()+set() pair would do.
     *
     * @param string $name Watermark/counter name.
     * @param int $delta Amount to add; may be negative.
     * @return int The counter's new value after the increment.
     */
    public static function increment(string $name, int $delta = 1): int {
        global $DB;
        $transaction = $DB->start_delegated_transaction();
        if (!$DB->record_exists(self::TABLE, ['name' => $name])) {
            $DB->insert_record(self::TABLE, ['name' => $name, 'value' => 0]);
        }
        $DB->execute(
            'UPDATE {' . self::TABLE . '} SET value = value + :delta WHERE name = :name',
            ['delta' => $delta, 'name' => $name]
        );
        $newvalue = (int) $DB->get_field(self::TABLE, 'value', ['name' => $name]);
        $transaction->allow_commit();
        return $newvalue;
    }

    /**
     * The instant the data behind a built view is current as of.
     *
     * A view is only as fresh as the older of two things: when it was built, and when the
     * aggregation last completed a merge (`lastrun`). A view built today from aggregates that cron
     * has not refreshed for days is days old, whatever its build time says.
     *
     * @param int $builtat When the view was built.
     * @return int Unix timestamp, or 0 when no aggregation has completed yet.
     */
    public static function data_current_as_of(int $builtat): int {
        $lastrun = self::get('lastrun', 0);
        return $lastrun > 0 ? min($builtat, $lastrun) : 0;
    }
}
