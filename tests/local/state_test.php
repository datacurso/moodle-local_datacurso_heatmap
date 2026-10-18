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
 * The named-row watermark/counter store the aggregator uses to stay idempotent.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\state
 */
final class state_test extends \advanced_testcase {
    /**
     * A name that was never written returns the caller's default.
     */
    public function test_get_returns_default_when_unset(): void {
        $this->resetAfterTest();
        $this->assertSame(-1, state::get('wm_rawid', -1));
        $this->assertSame(0, state::get('wm_rawid'));
    }

    /**
     * set() then get() round-trips the exact value, including on an update of an existing row.
     */
    public function test_set_then_get_roundtrip(): void {
        $this->resetAfterTest();
        state::set('wm_rawid', 42);
        $this->assertSame(42, state::get('wm_rawid'));

        state::set('wm_rawid', 99);
        $this->assertSame(99, state::get('wm_rawid'));
    }

    /**
     * Two independently named rows do not interfere with each other.
     */
    public function test_names_are_independent(): void {
        $this->resetAfterTest();
        state::set('wm_rawid', 5);
        state::set('wm_logid', 7);
        $this->assertSame(5, state::get('wm_rawid'));
        $this->assertSame(7, state::get('wm_logid'));
    }

    /**
     * increment() on a name that does not exist yet creates it starting from the delta.
     */
    public function test_increment_creates_row_starting_from_delta(): void {
        global $DB;
        $this->resetAfterTest();
        $this->assertFalse($DB->record_exists('local_datacurso_heatmap_state', ['name' => 'aggrevision']));

        $result = state::increment('aggrevision', 3);

        $this->assertSame(3, $result);
        $this->assertSame(3, state::get('aggrevision'));
    }

    /**
     * Repeated increments accumulate exactly, with no lost updates: this is what a single
     * `value = value + :delta` UPDATE inside a transaction buys over a read-then-write pair,
     * which would be vulnerable to two overlapping callers both reading the same starting value.
     */
    public function test_increment_accumulates_without_losing_updates(): void {
        $this->resetAfterTest();
        state::set('aggrevision', 0);

        for ($i = 0; $i < 25; $i++) {
            state::increment('aggrevision', 1);
        }

        $this->assertSame(25, state::get('aggrevision'));
    }

    /**
     * increment() returns the post-increment value, not the delta or the pre-increment value.
     */
    public function test_increment_return_value_is_the_new_total(): void {
        $this->resetAfterTest();
        state::set('lastpurgerows', 100);
        $this->assertSame(150, state::increment('lastpurgerows', 50));
        $this->assertSame(140, state::increment('lastpurgerows', -10));
    }

    /**
     * increment() works correctly when called from inside an already-open delegated transaction
     * (the aggregator's merge runs the watermark advance in the same transaction as the data
     * merge) — Moodle transactions nest via savepoints, so this must not double-seed the row.
     */
    public function test_increment_nests_inside_an_outer_transaction(): void {
        global $DB;
        $this->resetAfterTest();

        $outer = $DB->start_delegated_transaction();
        $first = state::increment('wm_hour', 3600);
        $second = state::increment('wm_hour', 3600);
        $outer->allow_commit();

        $this->assertSame(3600, $first);
        $this->assertSame(7200, $second);
        $this->assertSame(7200, state::get('wm_hour'));
    }

    /**
     * Several values are read and written together, creating the missing ones.
     */
    public function test_get_many_and_set_many(): void {
        $this->resetAfterTest();
        state::set('wm_rawts', 5);
        state::set_many(['wm_rawts' => 10, 'wm_rawid' => 20]);
        $this->assertSame(
            ['wm_rawts' => 10, 'wm_rawid' => 20, 'missing' => 7],
            state::get_many(['wm_rawts', 'wm_rawid', 'missing'], 7)
        );
        state::set_many([]);
        $this->assertSame(10, state::get('wm_rawts'));
    }
}
