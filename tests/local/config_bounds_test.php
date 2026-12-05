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
 * Settings reject out-of-range values on save with the bounds config already clamps to (3199 QA
 * follow-up), and the aggregate retention message reads well for one day.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\config
 */
final class config_bounds_test extends \advanced_testcase {
    /**
     * Admin setting classes are not loaded by the PHPUnit bootstrap.
     */
    public static function setUpBeforeClass(): void {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        parent::setUpBeforeClass();
    }

    /**
     * Values inside the bounds pass; values outside, or not whole numbers, are rejected.
     */
    public function test_int_setting_validation(): void {
        $this->assertSame('', config::validate_int_setting('idletimeout', '5'));
        $this->assertSame('', config::validate_int_setting('idletimeout', '600'));
        $this->assertSame('', config::validate_int_setting('cohorthighpct', '0'));

        $error = config::validate_int_setting('idletimeout', '99999');
        $this->assertSame(get_string('error:outofrange', 'local_datacurso_heatmap', (object) ['min' => 5, 'max' => 600]), $error);
        $this->assertNotSame('', config::validate_int_setting('idletimeout', '4'));
        $this->assertNotSame('', config::validate_int_setting('retentiondays', '0'));
        $this->assertNotSame('', config::validate_int_setting('retentiondays', '12.5'));
        $this->assertNotSame('', config::validate_int_setting('retentiondays', 'abc'));
    }

    /**
     * Every bounded setting has a lower bound not above its upper bound and a default inside them.
     */
    public function test_bounds_contain_the_defaults(): void {
        $bounds = config::int_setting_bounds();
        $this->assertSame([5, 600], $bounds['idletimeout']);
        $this->assertSame([1, 3650], $bounds['retentiondays']);
        $this->assertSame([300, 30 * DAYSECS], $bounds['interventioncooldown']);
        $this->assertSame([60, 3600], $bounds['purgetimelimit']);
        $defaults = [
            'idletimeout' => config::DEFAULT_IDLE_TIMEOUT,
            'retentiondays' => config::DEFAULT_RETENTION_DAYS,
            'aggregatebatch' => config::DEFAULT_AGGREGATE_BATCH,
            'interventioncooldown' => config::DEFAULT_INTERVENTION_COOLDOWN_SECONDS,
            'purgetimelimit' => config::DEFAULT_PURGE_TIMELIMIT,
        ];
        foreach ($defaults as $name => $default) {
            [$min, $max] = $bounds[$name];
            $this->assertTrue($min <= $default && $default <= $max, $name);
        }
    }

    /**
     * A duration outside its bounds is rejected with the limits written as durations.
     */
    public function test_duration_setting_validation(): void {
        $this->assertSame('', config::validate_duration_setting('purgetimelimit', 300));
        $error = config::validate_duration_setting('purgetimelimit', 30);
        $this->assertSame(get_string('error:durationoutofrange', 'local_datacurso_heatmap', (object) [
            'min' => duration::format(60), 'max' => duration::format(3600),
        ]), $error);
        $this->assertStringContainsString('1 minute ', $error, 'the singular, never "1 minutes"');
        $this->assertNotSame('', config::validate_duration_setting('interventioncooldown', 31 * DAYSECS));
    }

    /**
     * Aggregate retention 0 with a raw retention of 1 day used to say "(1 days)": the range check
     * now answers first, and a floor of one day can never be the reason for a rejection.
     */
    public function test_aggregate_retention_checks_the_range_before_the_floor(): void {
        $this->resetAfterTest();
        set_config('retentiondays', 1, 'local_datacurso_heatmap');
        set_config('aggretentiondays', 5, 'local_datacurso_heatmap');

        $this->assertSame(
            get_string('error:outofrange', 'local_datacurso_heatmap', (object) ['min' => 1, 'max' => 3650]),
            config::validate_aggretentiondays('0')
        );
        set_config('retentiondays', 2, 'local_datacurso_heatmap');
        $this->assertSame(
            get_string('error:aggretentiondaystoolow', 'local_datacurso_heatmap', 2),
            config::validate_aggretentiondays('1')
        );
        $this->assertSame('', config::validate_aggretentiondays('2'));
    }

    /**
     * The real settings page rejects an out-of-range value and keeps the stored one.
     */
    public function test_settings_page_rejects_out_of_range_values(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('idletimeout', 30, 'local_datacurso_heatmap');
        set_config('retentiondays', 14, 'local_datacurso_heatmap');
        set_config('purgetimelimit', 300, 'local_datacurso_heatmap');
        $page = admin_get_root(true, false)->locate('local_datacurso_heatmap');

        $settings = [];
        foreach ($page->settings as $setting) {
            $settings[$setting->name] = $setting;
        }

        $this->assertNotSame('', $settings['idletimeout']->write_setting('99999'));
        $this->assertNotSame('', $settings['retentiondays']->write_setting('0'));
        $this->assertNotSame('', $settings['purgetimelimit']->write_setting(['v' => 2, 'u' => HOURSECS]));
        $this->assertSame('', $settings['idletimeout']->write_setting('45'));

        $this->assertEquals(45, get_config('local_datacurso_heatmap', 'idletimeout'));
        $this->assertEquals(14, get_config('local_datacurso_heatmap', 'retentiondays'));
        $this->assertEquals(300, get_config('local_datacurso_heatmap', 'purgetimelimit'));

        // Every bounded setting on the page is wired, none left without its range check.
        foreach (array_keys(config::int_setting_bounds()) as $name) {
            $this->assertArrayHasKey($name, $settings, $name);
            $setting = $settings[$name];
            $toolow = $setting instanceof \admin_setting_configduration ? ['v' => 1, 'u' => 1] : '-999999';
            $this->assertNotSame('', $setting->write_setting($toolow), $name);
        }
    }
}
