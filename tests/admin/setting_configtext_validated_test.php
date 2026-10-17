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

namespace local_datacurso_heatmap\admin;

use local_datacurso_heatmap\local\config;

/**
 * Wires an arbitrary validator into a plain {@see \admin_setting_configtext}, since core's own
 * class has no `set_validate_function()` (unlike admin_setting_configselect/configduration).
 * Used to finally connect {@see config::validate_aggretentiondays()} -- documented from the start, but never actually
 * called from any admin_setting until this class existed.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\admin\setting_configtext_validated
 */
final class setting_configtext_validated_test extends \advanced_testcase {
    /**
     * `\admin_setting_configtext` (the parent this file's own SUT class extends) is only
     * defined once lib/adminlib.php is included -- unlike most core libs, it is NOT loaded by
     * Moodle's normal PHPUnit bootstrap. Without this, PHP's autoloader fails to declare
     * `local_datacurso_heatmap\admin\setting_configtext_validated` at all (its parent class is
     * missing at declaration time), which surfaced simply as "Class ... not found", not as a
     * parent-class error. Same convention {@see \local_datacurso_heatmap\local\upgrade_test} already
     * uses for upgradelib.php.
     */
    public static function setUpBeforeClass(): void {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        parent::setUpBeforeClass();
    }

    /**
     * A value the validator rejects is never written to config; the setting reports the error.
     *
     * `aggretentiondays` is a real, registered admin_setting (settings.php), so a fresh
     * site already has `admin_apply_default_settings()`'s own default (365,
     * {@see config::DEFAULT_AGGREGATE_RETENTION_DAYS}) written to config from install -- this test
     * predates that registration ever actually running through PHPUnit and assumed "never written to config" meant
     * `get_config()` returns false/unset. The
     * correct assertion is that a rejected write leaves the value exactly where it already was
     * (the real default), never advancing to the rejected one.
     */
    public function test_rejected_value_is_not_saved(): void {
        $this->resetAfterTest();
        set_config('retentiondays', 14, 'local_datacurso_heatmap');
        $setting = $this->make_aggretentiondays_setting();

        $error = $setting->write_setting('5');

        $this->assertNotSame('', $error);
        $this->assertEquals(
            config::DEFAULT_AGGREGATE_RETENTION_DAYS,
            get_config('local_datacurso_heatmap', 'aggretentiondays')
        );
    }

    /**
     * A value the validator accepts is written through to config normally.
     */
    public function test_accepted_value_is_saved(): void {
        $this->resetAfterTest();
        set_config('retentiondays', 14, 'local_datacurso_heatmap');
        $setting = $this->make_aggretentiondays_setting();

        $error = $setting->write_setting('400');

        $this->assertSame('', $error);
        $this->assertEquals(400, get_config('local_datacurso_heatmap', 'aggretentiondays'));
    }

    /**
     * Build the aggregate retention setting.
     *
     * @return setting_configtext_validated As wired in settings.php for aggretentiondays.
     */
    private function make_aggretentiondays_setting(): setting_configtext_validated {
        return new setting_configtext_validated(
            'local_datacurso_heatmap/aggretentiondays',
            'Aggregate retention (days)',
            'desc',
            config::DEFAULT_AGGREGATE_RETENTION_DAYS,
            PARAM_INT,
            [config::class, 'validate_aggretentiondays']
        );
    }
}
