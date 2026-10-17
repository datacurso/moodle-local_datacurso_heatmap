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

use local_datacurso_heatmap\local\state;

/**
 * The lazily-rendered "Data health" admin_setting.
 *
 * The whole point of {@see setting_health} is that settings.php (parsed on almost every admin
 * page, to build the tree and to answer admin search) never pays for
 * {@see \local_datacurso_heatmap\local\health::summary()}'s database reads -- only an actual render
 * of THIS setting's output_html() does. These tests assert the cheap/no-op surface directly
 * ({@see self::test_get_setting_and_write_setting_are_cheap_noops()},
 * {@see self::test_is_related_never_needs_the_schema()}) and the actual render surface separately
 * ({@see self::test_output_html_renders_the_panel()}). The live DB-read-count smoke test proving
 * admin_get_root()/locate()/search() truly cost zero extra reads for this setting lives outside
 * PHPUnit (a CLI script against the live site, per the task's validation instructions) since
 * PHPUnit's own query counters are not part of this plugin's public API.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\admin\setting_health
 */
final class admin_setting_health_test extends \advanced_testcase {
    /**
     * {@see setting_health} extends `\admin_setting`, which is only defined once
     * lib/adminlib.php is included -- unlike most core libs, it is NOT loaded by Moodle's normal
     * PHPUnit bootstrap. Without this, PHP's autoloader fails to declare
     * `local_datacurso_heatmap\admin\setting_health` at all (its parent class is missing at
     * declaration time), which surfaces simply as "Class ... not found", not as a parent-class
     * error. Same convention {@see \local_datacurso_heatmap\admin\setting_configtext_validated_test}
     * and {@see \local_datacurso_heatmap\local\upgrade_test} already use for their own core libs.
     */
    public static function setUpBeforeClass(): void {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        parent::setUpBeforeClass();
    }

    /**
     * get_setting()/write_setting() never touch config: both are cheap, stable no-ops.
     */
    public function test_get_setting_and_write_setting_are_cheap_noops(): void {
        $this->resetAfterTest();
        $setting = $this->make_setting();

        $this->assertTrue($setting->nosave);
        $this->assertSame('', $setting->get_setting());
        $this->assertSame('', $setting->write_setting('anything, ignored'));
        $this->assertSame('', $setting->write_setting(null));

        // Nothing was ever stored under this (or any) key for this plugin.
        $this->assertFalse(get_config('local_datacurso_heatmap', 'healthpanel'));
    }

    /**
     * is_related() only ever looks at the setting's own name/visiblename, and gives correct
     * answers even with the plugin's schema absent -- proof it never falls through to
     * get_setting()/output_html() (which health::summary() would need the schema for).
     */
    public function test_is_related_never_needs_the_schema(): void {
        global $DB;
        $this->resetAfterTest();
        $dbman = $DB->get_manager();
        $dbman->drop_table(new \xmldb_table('local_datacurso_heatmap_state'));

        try {
            $setting = $this->make_setting();

            $this->assertTrue($setting->is_related('data health'));
            $this->assertTrue($setting->is_related('healthpanel'));
            $this->assertFalse($setting->is_related('some unrelated search term'));
        } finally {
            $this->restore_table_from_install_xml('local_datacurso_heatmap_state');
        }
    }

    /**
     * output_html() is the one place that lazily calls health::summary() and renders its result.
     */
    public function test_output_html_renders_the_panel(): void {
        $this->resetAfterTest();
        state::set('lastrun', time() - 60);
        state::set('wm_rawts', time() - 60);
        state::set('backfilldone', 1);

        $html = $this->make_setting()->output_html('', '');

        $this->assertStringContainsString('local-datacurso-heatmap-health', $html);
        $this->assertStringContainsString(
            get_string('health:label:rawrows', 'local_datacurso_heatmap'),
            $html
        );
    }

    /**
     * With the schema absent, output_html() still degrades gracefully (matches health::summary()).
     */
    public function test_output_html_degrades_gracefully_without_schema(): void {
        global $DB;
        $this->resetAfterTest();
        $dbman = $DB->get_manager();
        $dbman->drop_table(new \xmldb_table('local_datacurso_heatmap_state'));

        try {
            $html = $this->make_setting()->output_html('', '');

            $this->assertStringContainsString(
                get_string('health:warning:schemapending', 'local_datacurso_heatmap'),
                $html
            );
        } finally {
            $this->restore_table_from_install_xml('local_datacurso_heatmap_state');
        }
    }

    /**
     * Build the setting under test.
     *
     * @return setting_health A fresh instance, as settings.php constructs it.
     */
    private function make_setting(): setting_health {
        return new setting_health(
            'local_datacurso_heatmap/healthpanel',
            get_string('setting:tab:health', 'local_datacurso_heatmap')
        );
    }

    /**
     * Recreate a plugin table from db/install.xml after a test intentionally dropped it.
     */
    private function restore_table_from_install_xml(string $tablename): void {
        global $DB;
        $dbman = $DB->get_manager();
        $table = new \xmldb_table($tablename);
        if ($dbman->table_exists($table)) {
            return;
        }
        $xmldbfile = new \xmldb_file(\core_component::get_component_directory('local_datacurso_heatmap') . '/db/install.xml');
        $xmldbfile->loadXMLStructure();
        $dbman->create_table($xmldbfile->getStructure()->getTable($tablename));
    }
}
