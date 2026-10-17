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

use local_datacurso_heatmap\local\config;

/**
 * Defaults, clamping and type-filtering behaviour of the admin-configurable settings.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\config
 */
final class config_test extends \advanced_testcase {
    /**
     * An unconfigured site behaves as fully enabled with every default value.
     */
    public function test_defaults_without_any_stored_setting(): void {
        $this->resetAfterTest();
        $this->assertTrue(config::is_enabled());
        $this->assertSame(14, config::retention_days());
        $this->assertSame(60, config::flush_interval());
        $this->assertSame(30, config::idle_timeout());
        $this->assertSame(600, config::rate_limit());
        $this->assertEqualsCanonicalizing(['click', 'scroll', 'time'], config::track_types());
        $this->assertSame(365, config::aggretentiondays());
        // Defaults raised from 20000/60 -- see the docblocks on
        // config::DEFAULT_AGGREGATE_BATCH / DEFAULT_AGGREGATE_TIMELIMIT for why.
        $this->assertSame(50000, config::aggregate_batch());
        $this->assertSame(120, config::aggregate_timelimit());
    }

    /**
     * Frustration capture stays off when the setting was never stored, even with its schema present.
     */
    public function test_frustration_off_by_default_with_schema(): void {
        global $DB;
        $this->resetAfterTest();
        $dbman = $DB->get_manager();
        $table = new \xmldb_table('local_datacurso_heatmap_logs');
        $field = new \xmldb_field('element_kind', XMLDB_TYPE_CHAR, '20', null, false, false, null, 'value');
        $addedhere = false;
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
            $addedhere = true;
        }
        try {
            unset_config('tracktypes', 'local_datacurso_heatmap');
            $this->assertTrue(config::frustration_schema_ready());
            $this->assertNotContains('frustration', config::track_types());
        } finally {
            if ($addedhere) {
                $dbman->drop_field($table, $field);
            }
        }
    }

    /**
     * The global kill switch reads the stored checkbox value.
     */
    public function test_enabled_reads_stored_value(): void {
        $this->resetAfterTest();
        set_config('enabled', 0, 'local_datacurso_heatmap');
        $this->assertFalse(config::is_enabled());
        set_config('enabled', 1, 'local_datacurso_heatmap');
        $this->assertTrue(config::is_enabled());
    }

    /**
     * A value inside its bounds is returned unchanged.
     */
    public function test_values_within_range_are_unchanged(): void {
        $this->resetAfterTest();
        set_config('retentiondays', 30, 'local_datacurso_heatmap');
        set_config('flushinterval', 45, 'local_datacurso_heatmap');
        set_config('idletimeout', 120, 'local_datacurso_heatmap');
        set_config('ratelimit', 1000, 'local_datacurso_heatmap');
        $this->assertSame(30, config::retention_days());
        $this->assertSame(45, config::flush_interval());
        $this->assertSame(120, config::idle_timeout());
        $this->assertSame(1000, config::rate_limit());
    }

    /**
     * Values below the minimum are clamped up, not left invalid or ignored.
     */
    public function test_values_below_minimum_are_clamped_up(): void {
        $this->resetAfterTest();
        set_config('retentiondays', -5, 'local_datacurso_heatmap');
        set_config('flushinterval', 0, 'local_datacurso_heatmap');
        set_config('idletimeout', 1, 'local_datacurso_heatmap');
        set_config('ratelimit', 1, 'local_datacurso_heatmap');
        $this->assertSame(1, config::retention_days());
        $this->assertSame(5, config::flush_interval());
        $this->assertSame(5, config::idle_timeout());
        $this->assertSame(60, config::rate_limit());
    }

    /**
     * Values above the maximum are clamped down.
     */
    public function test_values_above_maximum_are_clamped_down(): void {
        $this->resetAfterTest();
        set_config('retentiondays', 999999, 'local_datacurso_heatmap');
        set_config('flushinterval', 999999, 'local_datacurso_heatmap');
        set_config('idletimeout', 999999, 'local_datacurso_heatmap');
        set_config('ratelimit', 999999, 'local_datacurso_heatmap');
        $this->assertSame(3650, config::retention_days());
        $this->assertSame(300, config::flush_interval());
        $this->assertSame(600, config::idle_timeout());
        $this->assertSame(10000, config::rate_limit());
    }

    /**
     * A blank stored value behaves like an unset one, not like zero.
     */
    public function test_blank_stored_value_falls_back_to_default(): void {
        $this->resetAfterTest();
        set_config('retentiondays', '', 'local_datacurso_heatmap');
        $this->assertSame(config::DEFAULT_RETENTION_DAYS, config::retention_days());
    }

    /**
     * aggretentiondays is clamped within its own bounds like the other integer settings.
     */
    public function test_aggretentiondays_clamped_within_range(): void {
        $this->resetAfterTest();
        set_config('retentiondays', 1, 'local_datacurso_heatmap');
        set_config('aggretentiondays', 999999, 'local_datacurso_heatmap');
        $this->assertSame(3650, config::aggretentiondays());
    }

    /** aggretentiondays never returns less than the current raw retention window, even if a
     *  stale or directly-written value would otherwise be lower (defense in depth alongside the
     *  save-time validator). */
    public function test_aggretentiondays_floor_is_retention_days(): void {
        $this->resetAfterTest();
        set_config('retentiondays', 200, 'local_datacurso_heatmap');
        set_config('aggretentiondays', 30, 'local_datacurso_heatmap');
        $this->assertSame(200, config::aggretentiondays());
    }

    /**
     * aggregate_batch and aggregate_timelimit are read and clamped like the other integer settings, defaulting to the
     * P0 batching design values when unset.
     */
    public function test_aggregate_batch_and_timelimit_clamped(): void {
        $this->resetAfterTest();
        set_config('aggregatebatch', 500, 'local_datacurso_heatmap');
        set_config('aggregatetimelimit', 1, 'local_datacurso_heatmap');
        $this->assertSame(1000, config::aggregate_batch());
        $this->assertSame(10, config::aggregate_timelimit());

        set_config('aggregatebatch', 999999999, 'local_datacurso_heatmap');
        set_config('aggregatetimelimit', 999999, 'local_datacurso_heatmap');
        $this->assertSame(200000, config::aggregate_batch());
        $this->assertSame(300, config::aggregate_timelimit());
    }

    /**
     * The weekly digest is on by default and reads the stored checkbox value.
     */
    public function test_digest_enabled_defaults_on_and_reads_stored_value(): void {
        $this->resetAfterTest();
        $this->assertTrue(config::digest_enabled());
        set_config('digestenabled', 0, 'local_datacurso_heatmap');
        $this->assertFalse(config::digest_enabled());
        set_config('digestenabled', 1, 'local_datacurso_heatmap');
        $this->assertTrue(config::digest_enabled());
    }

    /**
     * The digest collection time budget defaults to 60 s and is clamped to 10-300.
     */
    public function test_digest_timelimit_default_and_clamp(): void {
        $this->resetAfterTest();
        $this->assertSame(60, config::digest_timelimit());
        set_config('digesttimelimit', 1, 'local_datacurso_heatmap');
        $this->assertSame(10, config::digest_timelimit());
        set_config('digesttimelimit', 999999, 'local_datacurso_heatmap');
        $this->assertSame(300, config::digest_timelimit());
        set_config('digesttimelimit', 45, 'local_datacurso_heatmap');
        $this->assertSame(45, config::digest_timelimit());
    }

    /**
     * The institutional view is on by default and reads the stored checkbox value (kill switch).
     */
    public function test_institutional_enabled_defaults_on_and_reads_stored_value(): void {
        $this->resetAfterTest();
        $this->assertTrue(config::institutional_enabled());
        set_config('institutionalenabled', 0, 'local_datacurso_heatmap');
        $this->assertFalse(config::institutional_enabled());
        set_config('institutionalenabled', '', 'local_datacurso_heatmap');
        $this->assertTrue(config::institutional_enabled());
    }

    /**
     * The institutional batch defaults to 50 courses per page and is clamped to 1-1000.
     */
    public function test_institutional_batch_default_and_clamp(): void {
        $this->resetAfterTest();
        $this->assertSame(50, config::institutional_batch());
        set_config('institutionalbatch', 0, 'local_datacurso_heatmap');
        $this->assertSame(1, config::institutional_batch());
        set_config('institutionalbatch', 999999, 'local_datacurso_heatmap');
        $this->assertSame(1000, config::institutional_batch());
        set_config('institutionalbatch', 120, 'local_datacurso_heatmap');
        $this->assertSame(120, config::institutional_batch());
    }

    /**
     * The institutional build time budget defaults to 60 s and is clamped to 10-300.
     */
    public function test_institutional_timelimit_default_and_clamp(): void {
        $this->resetAfterTest();
        $this->assertSame(60, config::institutional_timelimit());
        set_config('institutionaltimelimit', 1, 'local_datacurso_heatmap');
        $this->assertSame(10, config::institutional_timelimit());
        set_config('institutionaltimelimit', 999999, 'local_datacurso_heatmap');
        $this->assertSame(300, config::institutional_timelimit());
        set_config('institutionaltimelimit', 90, 'local_datacurso_heatmap');
        $this->assertSame(90, config::institutional_timelimit());
    }

    /**
     * The save-time validator rejects a candidate value below the current retention_days().
     */
    public function test_validate_aggretentiondays_rejects_value_below_retention_days(): void {
        $this->resetAfterTest();
        set_config('retentiondays', 90, 'local_datacurso_heatmap');
        $this->assertNotSame('', config::validate_aggretentiondays('5'));
    }

    /**
     * The save-time validator accepts a candidate value at or above retention_days().
     */
    public function test_validate_aggretentiondays_accepts_value_at_or_above_retention_days(): void {
        $this->resetAfterTest();
        set_config('retentiondays', 90, 'local_datacurso_heatmap');
        $this->assertSame('', config::validate_aggretentiondays('90'));
        $this->assertSame('', config::validate_aggretentiondays('400'));
    }

    /**
     * Only the recorded, valid types are returned, in a stable known set.
     */
    public function test_track_types_reads_stored_subset(): void {
        $this->resetAfterTest();
        set_config('tracktypes', 'click,time', 'local_datacurso_heatmap');
        $this->assertEqualsCanonicalizing(['click', 'time'], config::track_types());
    }

    /**
     * Explicitly saving no checkbox means no type is tracked; this is not the same as unset.
     */
    public function test_track_types_empty_string_means_none_enabled(): void {
        $this->resetAfterTest();
        set_config('tracktypes', '', 'local_datacurso_heatmap');
        $this->assertSame([], config::track_types());
    }

    /**
     * Unknown stored values never leak into the returned set.
     */
    public function test_track_types_ignores_unknown_values(): void {
        $this->resetAfterTest();
        set_config('tracktypes', 'click,bogus,time', 'local_datacurso_heatmap');
        $this->assertEqualsCanonicalizing(['click', 'time'], config::track_types());
    }

    /**
     * The closed vocabulary a frustration event's element_kind must belong to.
     */
    public function test_valid_element_kinds_is_the_expected_closed_vocabulary(): void {
        $this->assertEqualsCanonicalizing(
            ['link', 'button', 'image', 'media', 'heading', 'text', 'formfield', 'embed', 'other'],
            config::VALID_ELEMENT_KINDS
        );
    }

    /**
     * A FRESH PHPUnit site already carries
     * `element_kind` from install -- there is no longer a fresh-install state where the column is
     * absent. The gate this test protects only still matters for an EXISTING site that has not
     * yet been upgraded, so the "not ready" state has to be produced here the same way
     * {@see \local_datacurso_heatmap\local\aggregator_test} already does for its own schema-absent
     * tests: drop the column for the duration of the test, restore it in `finally` (DDL commits
     * implicitly on MySQL/MariaDB, so `resetAfterTest()`'s rollback would not undo a bare drop).
     */
    public function test_frustration_schema_not_ready_before_the_column_exists(): void {
        global $DB;
        $this->resetAfterTest();
        $dbman = $DB->get_manager();
        $table = new \xmldb_table('local_datacurso_heatmap_logs');
        $field = new \xmldb_field('element_kind', XMLDB_TYPE_CHAR, '20', null, false, false, null, 'value');
        $dbman->drop_field($table, $field);
        try {
            $this->assertFalse(config::frustration_schema_ready());
        } finally {
            $dbman->add_field($table, $field);
        }
    }

    /**
     * Even an administrator explicitly enabling 'frustration' cannot make track_types() return it
     * while the schema is not there -- the gate is unconditional, not merely a suggested default.
     * Same schema-absent simulation as the test above (see its docblock).
     */
    public function test_track_types_excludes_frustration_until_schema_ready(): void {
        global $DB;
        $this->resetAfterTest();
        $dbman = $DB->get_manager();
        $table = new \xmldb_table('local_datacurso_heatmap_logs');
        $field = new \xmldb_field('element_kind', XMLDB_TYPE_CHAR, '20', null, false, false, null, 'value');
        $dbman->drop_field($table, $field);
        try {
            set_config('tracktypes', 'click,frustration', 'local_datacurso_heatmap');
            $this->assertEqualsCanonicalizing(['click'], config::track_types());
        } finally {
            $dbman->add_field($table, $field);
        }
    }

    /**
     * The unset ("everything enabled") branch of track_types() must also honour the schema gate:
     * an unconfigured site must not suddenly start reporting 'frustration' just because it is
     * listed in VALID_TRACK_TYPES.
     */
    public function test_track_types_default_excludes_frustration_when_unset(): void {
        $this->resetAfterTest();
        $this->assertEqualsCanonicalizing(['click', 'scroll', 'time'], config::track_types());
    }

    /**
     * Once the schema genuinely exists, track_types() must include 'frustration' again when
     * configured, with no code change or redeploy needed. A fresh PHPUnit site already has
     * `element_kind` from install.xml, so the column needs no transient add here --
     * unlike the pair above, which have to DROP it to reach the "not ready" state, this test's own
     * baseline already IS "schema exists" on the current install.xml. A `field_exists()` guard
     * keeps this test correct even if a later batch changes that baseline back (e.g. a
     * still-unmigrated site running this same test suite against an older install.xml).
     */
    public function test_track_types_includes_frustration_once_schema_exists(): void {
        global $DB;

        $this->resetAfterTest();
        $dbman = $DB->get_manager();
        $table = new \xmldb_table('local_datacurso_heatmap_logs');
        $field = new \xmldb_field('element_kind', XMLDB_TYPE_CHAR, '20', null, false, false, null, 'value');
        $addedhere = false;
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
            $addedhere = true;
        }
        try {
            $this->assertTrue(config::frustration_schema_ready());
            set_config('tracktypes', 'click,frustration', 'local_datacurso_heatmap');
            $this->assertEqualsCanonicalizing(['click', 'frustration'], config::track_types());
        } finally {
            if ($addedhere) {
                $dbman->drop_field($table, $field);
            }
        }
    }
}
