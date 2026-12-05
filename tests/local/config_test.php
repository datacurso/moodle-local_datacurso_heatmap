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
     *
     * Case: MDL-UNIT-001.
     * Case: MDL-UNIT-003.
     */
    public function test_defaults_without_any_stored_setting(): void {
        $this->resetAfterTest();
        $this->assertTrue(config::is_enabled());
        $this->assertSame(14, config::retention_days());
        $this->assertSame(60, config::flush_interval());
        $this->assertSame(30, config::idle_timeout());
        $this->assertSame(600, config::rate_limit());
        $this->assertEqualsCanonicalizing(['scroll', 'time'], config::track_types());
        $this->assertSame(365, config::aggretentiondays());
        // Defaults raised from 20000/60 -- see the docblocks on
        // config::DEFAULT_AGGREGATE_BATCH / DEFAULT_AGGREGATE_TIMELIMIT for why.
        $this->assertSame(50000, config::aggregate_batch());
        $this->assertSame(120, config::aggregate_timelimit());
    }

    /**
     * The purge time budget is 5 minutes unless an admin set a value between 1 minute and
     * 1 hour; a value outside that range (or 0) falls back to the default.
     */
    public function test_purge_time_limit_default_and_out_of_range_fallback(): void {
        $this->resetAfterTest();
        $this->assertSame(300, config::purge_timelimit());
        foreach ([60 => 60, 900 => 900, 3600 => 3600, 0 => 300, 59 => 300, 3601 => 300, -5 => 300] as $stored => $expected) {
            set_config('purgetimelimit', $stored, 'local_datacurso_heatmap');
            $this->assertSame($expected, config::purge_timelimit(), "Stored $stored");
        }
        set_config('purgetimelimit', '', 'local_datacurso_heatmap');
        $this->assertSame(300, config::purge_timelimit());
    }

    /**
     * Frustration capture stays off when the setting was never stored.

     * Case: MDL-UNIT-002.
     */
    public function test_frustration_off_by_default(): void {
        $this->resetAfterTest();
        unset_config('tracktypes', 'local_datacurso_heatmap');
        $this->assertNotContains('frustration', config::track_types());
    }

    /**
     * The global kill switch reads the stored checkbox value.

     * Case: MDL-UNIT-001.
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

     * Case: MDL-UNIT-001.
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

     * Case: MDL-UNIT-001.

     * Case: MDL-UNIT-003.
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

     * Case: MDL-UNIT-001.

     * Case: MDL-UNIT-003.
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

     * Case: MDL-UNIT-001.
     */
    public function test_blank_stored_value_falls_back_to_default(): void {
        $this->resetAfterTest();
        set_config('retentiondays', '', 'local_datacurso_heatmap');
        $this->assertSame(config::DEFAULT_RETENTION_DAYS, config::retention_days());
    }

    /**
     * aggretentiondays is clamped within its own bounds like the other integer settings.

     * Case: MDL-UNIT-003.
     */
    public function test_aggretentiondays_clamped_within_range(): void {
        $this->resetAfterTest();
        set_config('retentiondays', 1, 'local_datacurso_heatmap');
        set_config('aggretentiondays', 999999, 'local_datacurso_heatmap');
        $this->assertSame(3650, config::aggretentiondays());
    }

    /**
     * aggretentiondays never returns less than the current raw retention window, even if a
     * stale or directly-written value would otherwise be lower (defense in depth alongside the
     * save-time validator).

     * Case: MDL-UNIT-003.

     * Case: MDL-INT-046.
     */
    public function test_aggretentiondays_floor_is_retention_days(): void {
        $this->resetAfterTest();
        set_config('retentiondays', 200, 'local_datacurso_heatmap');
        set_config('aggretentiondays', 30, 'local_datacurso_heatmap');
        $this->assertSame(200, config::aggretentiondays());
    }

    /**
     * aggregate_batch and aggregate_timelimit are read and clamped like the other integer settings, defaulting to the
     * P0 batching design values when unset.

     * Case: MDL-UNIT-003.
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

     * Case: MDL-UNIT-001.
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

     * Case: MDL-UNIT-001.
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

     * Case: MDL-UNIT-001.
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

     * Case: MDL-UNIT-001.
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

     * Case: MDL-UNIT-001.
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

     * Case: MDL-INT-046.
     */
    public function test_validate_aggretentiondays_rejects_value_below_retention_days(): void {
        $this->resetAfterTest();
        set_config('retentiondays', 90, 'local_datacurso_heatmap');
        $this->assertNotSame('', config::validate_aggretentiondays('5'));
    }

    /**
     * The save-time validator accepts a candidate value at or above retention_days().

     * Case: MDL-INT-046.
     */
    public function test_validate_aggretentiondays_accepts_value_at_or_above_retention_days(): void {
        $this->resetAfterTest();
        set_config('retentiondays', 90, 'local_datacurso_heatmap');
        $this->assertSame('', config::validate_aggretentiondays('90'));
        $this->assertSame('', config::validate_aggretentiondays('400'));
    }

    /**
     * Only the recorded, valid types are returned, in a stable known set.

     * Case: MDL-UNIT-002.
     */
    public function test_track_types_reads_stored_subset(): void {
        $this->resetAfterTest();
        set_config('tracktypes', 'scroll,time', 'local_datacurso_heatmap');
        $this->assertEqualsCanonicalizing(['scroll', 'time'], config::track_types());
    }

    /**
     * Explicitly saving no checkbox means no type is tracked; this is not the same as unset.

     * Case: MDL-UNIT-002.
     */
    public function test_track_types_empty_string_means_none_enabled(): void {
        $this->resetAfterTest();
        set_config('tracktypes', '', 'local_datacurso_heatmap');
        $this->assertSame([], config::track_types());
    }

    /**
     * Unknown stored values never leak into the returned set, including 'click', a type the
     * tracker no longer captures that an older configuration may still hold.

     * Case: MDL-UNIT-002.
     */
    public function test_track_types_ignores_unknown_values(): void {
        $this->resetAfterTest();
        set_config('tracktypes', 'click,bogus,time', 'local_datacurso_heatmap');
        $this->assertEqualsCanonicalizing(['time'], config::track_types());
        $this->assertNotContains('click', config::VALID_TRACK_TYPES);
    }

    /**
     * The closed vocabulary a frustration event's element_kind must belong to.

     * Case: MDL-UNIT-017.
     */
    public function test_valid_element_kinds_is_the_expected_closed_vocabulary(): void {
        $this->assertEqualsCanonicalizing(
            ['link', 'button', 'image', 'media', 'heading', 'text', 'formfield', 'embed', 'other'],
            config::VALID_ELEMENT_KINDS
        );
    }

    /**
     * The unset ("everything enabled") branch of track_types() must also honour the schema gate:
     * an unconfigured site must not suddenly start reporting 'frustration' just because it is
     * listed in VALID_TRACK_TYPES.

     * Case: MDL-UNIT-002.
     */
    public function test_track_types_default_excludes_frustration_when_unset(): void {
        $this->resetAfterTest();
        $this->assertEqualsCanonicalizing(['scroll', 'time'], config::track_types());
    }

    /**
     * track_types() includes 'frustration' when configured.

     * Case: MDL-UNIT-002.
     */
    public function test_track_types_includes_frustration_when_configured(): void {
        $this->resetAfterTest();
        set_config('tracktypes', 'time,frustration', 'local_datacurso_heatmap');
        $this->assertEqualsCanonicalizing(['time', 'frustration'], config::track_types());
    }

    /**
     * Every numeric setting of the General, Retention and Grade levels tabs: config name, getter,
     * default, minimum and maximum, exactly as the scope documents them.
     *
     * @return array Rows of [name, getter, default, min, max].
     */
    public static function numeric_settings_provider(): array {
        return [
            'flushinterval' => ['flushinterval', 'flush_interval', 60, 5, 300],
            'idletimeout' => ['idletimeout', 'idle_timeout', 30, 5, 600],
            'ratelimit' => ['ratelimit', 'rate_limit', 600, 60, 10000],
            'digesttimelimit' => ['digesttimelimit', 'digest_timelimit', 60, 10, 300],
            'institutionalbatch' => ['institutionalbatch', 'institutional_batch', 50, 1, 1000],
            'institutionaltimelimit' => ['institutionaltimelimit', 'institutional_timelimit', 60, 10, 300],
            'retentiondays' => ['retentiondays', 'retention_days', 14, 1, 3650],
            'aggregatebatch' => ['aggregatebatch', 'aggregate_batch', 50000, 1000, 200000],
            'aggregatetimelimit' => ['aggregatetimelimit', 'aggregate_timelimit', 120, 10, 300],
            'computeslots' => ['computeslots', 'compute_slots', 2, 1, 8],
            'snapshotkeepdays' => ['snapshotkeepdays', 'snapshot_keepdays', 14, 1, 365],
            'cohorthighpct' => ['cohorthighpct', 'cohort_high_pct', 80, 0, 100],
            'cohortriskpct' => ['cohortriskpct', 'cohort_risk_pct', 60, 0, 100],
            'mincohortsize' => ['mincohortsize', 'min_cohort_size', 5, 1, 1000],
        ];
    }

    /**
     * Each numeric setting uses its default when unset or blank, keeps the exact limits, and
     * clamps a value below the minimum or above the maximum to the nearest limit.
     *
     * Case: MDL-UNIT-001.
     * Case: MDL-UNIT-003.
     * Case: MDL-UNIT-005.
     *
     * @dataProvider numeric_settings_provider
     * @param string $name Config name.
     * @param string $getter Static getter of the config class.
     * @param int $default Documented default.
     * @param int $min Documented minimum.
     * @param int $max Documented maximum.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('numeric_settings_provider')]
    public function test_numeric_setting_default_limits_and_clamping(
        string $name,
        string $getter,
        int $default,
        int $min,
        int $max
    ): void {
        $this->resetAfterTest();
        $read = fn(): int => config::$getter();

        unset_config($name, 'local_datacurso_heatmap');
        $this->assertSame($default, $read(), 'unset');
        set_config($name, '', 'local_datacurso_heatmap');
        $this->assertSame($default, $read(), 'blank');
        set_config($name, $min, 'local_datacurso_heatmap');
        $this->assertSame($min, $read(), 'exact minimum');
        set_config($name, $max, 'local_datacurso_heatmap');
        $this->assertSame($max, $read(), 'exact maximum');
        set_config($name, $min - 1, 'local_datacurso_heatmap');
        $this->assertSame($min, $read(), 'below minimum');
        set_config($name, $max + 1, 'local_datacurso_heatmap');
        $this->assertSame($max, $read(), 'above maximum');
    }

    /**
     * The aggregate retention keeps its exact limits once the raw retention allows them.
     *
     * Case: MDL-UNIT-003.
     */
    public function test_aggretentiondays_default_and_exact_limits(): void {
        $this->resetAfterTest();
        set_config('retentiondays', 1, 'local_datacurso_heatmap');
        unset_config('aggretentiondays', 'local_datacurso_heatmap');
        $this->assertSame(365, config::aggretentiondays());
        set_config('aggretentiondays', 1, 'local_datacurso_heatmap');
        $this->assertSame(1, config::aggretentiondays());
        set_config('aggretentiondays', 0, 'local_datacurso_heatmap');
        $this->assertSame(1, config::aggretentiondays());
        set_config('aggretentiondays', 3650, 'local_datacurso_heatmap');
        $this->assertSame(3650, config::aggretentiondays());
        set_config('aggretentiondays', 3651, 'local_datacurso_heatmap');
        $this->assertSame(3650, config::aggretentiondays());
    }

    /**
     * Report snapshots are on by default, and the switches of the General tab are on when unset.
     *
     * Case: MDL-UNIT-001.
     * Case: MDL-UNIT-003.
     */
    public function test_switches_are_on_when_unset(): void {
        $this->resetAfterTest();
        foreach (['enabled', 'digestenabled', 'institutionalenabled', 'snapshotsenabled'] as $name) {
            unset_config($name, 'local_datacurso_heatmap');
        }
        $this->assertTrue(config::is_enabled());
        $this->assertTrue(config::digest_enabled());
        $this->assertTrue(config::institutional_enabled());
        $this->assertTrue(config::snapshots_enabled());
        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');
        $this->assertFalse(config::snapshots_enabled());
    }

    /**
     * Only the three known event types are recognised: unchecking all of them leaves none active,
     * and with nothing stored scroll and time are active while frustration is not.
     *
     * Case: MDL-UNIT-002.
     */
    public function test_valid_track_types_are_exactly_scroll_time_and_frustration(): void {
        $this->resetAfterTest();
        $this->assertEqualsCanonicalizing(['scroll', 'time', 'frustration'], config::VALID_TRACK_TYPES);
        unset_config('tracktypes', 'local_datacurso_heatmap');
        $this->assertEqualsCanonicalizing(['scroll', 'time'], config::track_types());
        set_config('tracktypes', 'scroll,time,frustration,click,heatmap', 'local_datacurso_heatmap');
        $this->assertEqualsCanonicalizing(['scroll', 'time', 'frustration'], config::track_types());
        set_config('tracktypes', '', 'local_datacurso_heatmap');
        $this->assertSame([], config::track_types());
    }
}
