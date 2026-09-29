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
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle. If not, see <http://www.gnu.org/licenses/>.

namespace local_datacurso_heatmap;

use local_datacurso_heatmap\local\config;
use local_datacurso_heatmap\local\state;

/**
 * Upgrade step behaviour: table creation is idempotent and the P0 retention-default rules (DD10)
 * distinguish a genuinely fresh install from a site that already had this plugin installed.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers ::xmldb_local_datacurso_heatmap_upgrade
 */
final class upgrade_test extends \advanced_testcase {
    /** Load the upgrade step function once per process. */
    public static function setUpBeforeClass(): void {
        global $CFG;
        // A real site upgrade always has upgradelib.php loaded already (by admin/cli/upgrade.php
        // or the install process) before xmldb_<component>_upgrade() ever runs, so
        // upgrade_plugin_savepoint() is guaranteed to exist. Calling the upgrade function directly
        // here, outside that real upgrade flow, does not have that guarantee, so this test file
        // loads it explicitly.
        require_once($CFG->libdir . '/upgradelib.php');
        require_once($CFG->dirroot . '/local/datacurso_heatmap/db/upgrade.php');
        parent::setUpBeforeClass();
    }

    /**
     * Invoke the upgrade step, first rolling the plugin's RECORDED version back to $oldversion.
     *
     * {@see upgrade_plugin_savepoint()} validates its target version against the version already
     * stored in `config_plugins`, not against the `$oldversion` argument passed to
     * `xmldb_local_datacurso_heatmap_upgrade()` itself. PHPUnit's `init.php` installs this plugin
     * fresh at version.php's own version — now the same 2026092600 the (only) upgrade step
     * targets, since B6's live lock window bumped it to match — so a bare, direct call to the
     * upgrade function throws `downgrade_exception: Cannot downgrade ... from 2026092600 to
     * 2026092600` on every test, regardless of which $oldversion is passed: it is not simulating a
     * real upgrade (installed version genuinely predating the code) at all without this. Rolling
     * `config_plugins`'s stored version back first restores that real-upgrade precondition.
     *
     * @param int $oldversion The version to simulate upgrading from.
     * @return bool The upgrade step's own return value.
     */
    private function run_upgrade_from(int $oldversion): bool {
        set_config('version', $oldversion, 'local_datacurso_heatmap');
        return \xmldb_local_datacurso_heatmap_upgrade($oldversion);
    }

    /**
     * A brand-new install (oldversion 0) does not force retentiondays: the new
     * DEFAULT_RETENTION_DAYS constant (14) applies through config::retention_days(), while
     * aggretentiondays is explicitly seeded to its own default.
     */
    public function test_fresh_install_gets_new_defaults(): void {
        $this->resetAfterTest();
        // settings.php declares DEFAULT_RETENTION_DAYS (14) as the admin_setting default, which
        // admin_apply_default_settings() already wrote into config_plugins when the plugin was
        // installed (before any test ran). Explicitly unset it so this assertion reflects the
        // upgrade step's own behaviour rather than that pre-existing default.
        unset_config('retentiondays', 'local_datacurso_heatmap');

        $this->assertTrue($this->run_upgrade_from(0));

        $this->assertFalse(get_config('local_datacurso_heatmap', 'retentiondays'));
        $this->assertSame(14, config::retention_days());
        $this->assertSame(365, config::aggretentiondays());
    }

    /**
     * A site that already had this plugin installed, and already had an explicit retentiondays
     * of 90, keeps 90: the upgrade must never silently lower or "helpfully" change a value the
     * admin already has.
     */
    public function test_existing_site_keeps_its_admin_set_value(): void {
        $this->resetAfterTest();
        set_config('retentiondays', 90, 'local_datacurso_heatmap');

        $this->assertTrue($this->run_upgrade_from(2026092500));

        $this->assertSame(90, config::retention_days());
    }

    /**
     * A site that already had this plugin installed, but somehow never stored retentiondays
     * explicitly, is upgraded to the OLD default (90) rather than silently adopting the new one
     * (14) — DD10's guard against an unannounced 76-day data loss.
     */
    public function test_existing_site_without_stored_value_is_pinned_to_old_default(): void {
        $this->resetAfterTest();
        // settings.php declares DEFAULT_RETENTION_DAYS (14) as the admin_setting default, which
        // admin_apply_default_settings() already wrote into config_plugins when the plugin was
        // installed (before any test ran). Explicitly unset it to simulate the genuinely-never-
        // stored case this test is about; otherwise get_config() below would never be false.
        unset_config('retentiondays', 'local_datacurso_heatmap');
        $this->assertFalse(get_config('local_datacurso_heatmap', 'retentiondays'));

        $this->assertTrue($this->run_upgrade_from(2026092500));

        $this->assertSame(90, config::retention_days());
        $this->assertSame('90', get_config('local_datacurso_heatmap', 'retentiondays'));
    }

    /** flushinterval moves an existing site off the old explicit default (20). */
    public function test_flushinterval_moves_old_default_forward(): void {
        $this->resetAfterTest();
        set_config('flushinterval', 20, 'local_datacurso_heatmap');

        $this->assertTrue($this->run_upgrade_from(2026092500));

        $this->assertSame('60', get_config('local_datacurso_heatmap', 'flushinterval'));
    }

    /** flushinterval leaves a value the admin already customized untouched. */
    public function test_flushinterval_leaves_custom_value_untouched(): void {
        $this->resetAfterTest();
        set_config('flushinterval', 45, 'local_datacurso_heatmap');

        $this->assertTrue($this->run_upgrade_from(2026092500));

        $this->assertSame('45', get_config('local_datacurso_heatmap', 'flushinterval'));
    }

    /** The three P0 tables exist after the step, and running it twice does not error. */
    public function test_tables_created_idempotently(): void {
        global $DB;
        $this->resetAfterTest();

        $this->assertTrue($this->run_upgrade_from(0));
        // A real second invocation would receive the savepoint the first call just wrote (a site
        // never calls the upgrade function twice with the same pre-upgrade oldversion): passing 0
        // again would make upgrade_plugin_savepoint() see a same-to-same "downgrade" and throw.
        $this->assertTrue($this->run_upgrade_from(2026092600));

        $this->assertTrue($DB->get_manager()->table_exists('local_datacurso_heatmap_daily'));
        $this->assertTrue($DB->get_manager()->table_exists('local_datacurso_heatmap_hourly'));
        $this->assertTrue($DB->get_manager()->table_exists('local_datacurso_heatmap_state'));
    }

    /** Every watermark/counter name the aggregator relies on is seeded, and re-running the step
     *  does not clobber a value the aggregator may already have advanced. */
    public function test_watermarks_seeded_and_not_clobbered_on_rerun(): void {
        $this->resetAfterTest();
        $this->assertTrue($this->run_upgrade_from(0));

        foreach (['wm_rawid', 'wm_logid', 'wm_rawts', 'wm_logts', 'aggrevision',
                'lastrun', 'lastrunduration', 'lastpurge', 'lastpurgerows', 'backfilldone'] as $name) {
            $this->assertSame(0, state::get($name, -1), "Expected $name to be seeded at 0");
        }
        // wm_hour is seeded to the current hour boundary (UTC), not 0, so the first hourly stage
        // run starts from "now" instead of replaying all of history through the hourly path.
        $this->assertNotSame(-1, state::get('wm_hour', -1), 'Expected wm_hour to be seeded');
        $this->assertSame(0, state::get('wm_hour', -1) % HOURSECS, 'wm_hour must be hour-aligned');

        state::set('wm_rawid', 12345);
        // See test_tables_created_idempotently: a real rerun would pass the just-written
        // savepoint, not 0 again (which upgrade_plugin_savepoint() would treat as a downgrade).
        $this->assertTrue($this->run_upgrade_from(2026092600));
        $this->assertSame(12345, state::get('wm_rawid', -1));
    }

    /**
     * B13's step (design DD8/DD9): from a site that already ran the B1 step but never the B2
     * one, `element_kind`, the three new tables, and the daily table's standalone `day` purge
     * index all get created, and {@see config::frustration_schema_ready()} flips true the moment
     * this step runs -- with no further code change, exactly as B12 documented it would.
     */
    public function test_frustration_schema_created_from_scratch(): void {
        global $DB;
        $this->resetAfterTest();
        $dbman = $DB->get_manager();

        // PHPUnit's own init already installs the FULL install.xml (this batch's schema
        // included), so this test must first tear that down to genuinely simulate an
        // already-upgraded-to-B1-only site.
        $dbman->drop_field(new \xmldb_table('local_datacurso_heatmap_logs'), new \xmldb_field('element_kind'));
        $dbman->drop_table(new \xmldb_table('local_datacurso_heatmap_frustkind'));
        $dbman->drop_table(new \xmldb_table('local_datacurso_heatmap_intrecip'));
        $dbman->drop_table(new \xmldb_table('local_datacurso_heatmap_interventions'));
        $dailytable = new \xmldb_table('local_datacurso_heatmap_daily');
        $dailydayindex = new \xmldb_index('day', XMLDB_INDEX_NOTUNIQUE, ['day']);
        if ($dbman->index_exists($dailytable, $dailydayindex)) {
            $dbman->drop_index($dailytable, $dailydayindex);
        }

        try {
            $this->assertFalse(config::frustration_schema_ready());

            $this->assertTrue($this->run_upgrade_from(2026092600));

            $this->assertTrue($dbman->field_exists('local_datacurso_heatmap_logs', 'element_kind'));
            $this->assertTrue($dbman->table_exists('local_datacurso_heatmap_frustkind'));
            $this->assertTrue($dbman->table_exists('local_datacurso_heatmap_interventions'));
            $this->assertTrue($dbman->table_exists('local_datacurso_heatmap_intrecip'));
            $this->assertTrue($dbman->index_exists($dailytable, $dailydayindex));
            $this->assertTrue(config::frustration_schema_ready());

            // A retried CLI upgrade (or this test's own PHPUnit init on a later run) must not
            // error against schema this same step already created.
            $this->assertTrue($this->run_upgrade_from(2026092700));
        } finally {
            // Same DDL-implicit-commit concern documented throughout this suite: restore
            // everything before any later test in this process runs, regardless of outcome above.
            $this->restore_field_from_install_xml('local_datacurso_heatmap_logs', 'element_kind');
            $this->restore_table_from_install_xml('local_datacurso_heatmap_frustkind');
            $this->restore_table_from_install_xml('local_datacurso_heatmap_interventions');
            $this->restore_table_from_install_xml('local_datacurso_heatmap_intrecip');
        }
    }

    /**
     * Report snapshots step (2026092900): from a site already at 2026092800, both
     * `local_datacurso_heatmap_snap` and `local_datacurso_heatmap_crev` get created with exactly the
     * schema db/install.xml declares, {@see \local_datacurso_heatmap\local\snapshot::available()}'s
     * table precondition flips true, and a retried run of the same step against the tables it just
     * created is a clean no-op.
     */
    public function test_snapshot_tables_created_idempotently(): void {
        global $DB;
        $this->resetAfterTest();
        $dbman = $DB->get_manager();

        // PHPUnit's own init already installs the FULL install.xml (these two tables included),
        // so drop them first to genuinely simulate a site upgraded only as far as 2026092800.
        $dbman->drop_table(new \xmldb_table('local_datacurso_heatmap_snap'));
        $dbman->drop_table(new \xmldb_table('local_datacurso_heatmap_crev'));

        try {
            $this->assertFalse($dbman->table_exists('local_datacurso_heatmap_snap'));
            $this->assertFalse($dbman->table_exists('local_datacurso_heatmap_crev'));

            $this->assertTrue($this->run_upgrade_from(2026092800));

            $this->assertTrue($dbman->table_exists('local_datacurso_heatmap_snap'));
            $this->assertTrue($dbman->table_exists('local_datacurso_heatmap_crev'));
            $this->assertSame('2026092900', get_config('local_datacurso_heatmap', 'version'));

            $snap = new \xmldb_table('local_datacurso_heatmap_snap');
            $this->assertTrue($dbman->index_exists($snap, new \xmldb_index('courseid-groupid-viewkey-variant',
                XMLDB_INDEX_UNIQUE, ['courseid', 'groupid', 'viewkey', 'variant'])));
            $this->assertTrue($dbman->index_exists($snap, new \xmldb_index('builtat', XMLDB_INDEX_NOTUNIQUE, ['builtat'])));
            $crev = new \xmldb_table('local_datacurso_heatmap_crev');
            $this->assertTrue($dbman->index_exists($crev, new \xmldb_index('lastviewed', XMLDB_INDEX_NOTUNIQUE, ['lastviewed'])));

            // The upgrade-built schema must be indistinguishable from the install.xml one.
            $this->assertSame([], $this->schema_diff_against_install_xml(
                ['local_datacurso_heatmap_snap', 'local_datacurso_heatmap_crev']));

            // One row per course: the foreign-unique key must actually enforce uniqueness.
            $course = $this->getDataGenerator()->create_course();
            $row = ['courseid' => $course->id, 'datarev' => 0, 'dirty' => 1, 'gradefp' => '',
                'lastviewed' => 0, 'lastbuilt' => 0, 'timemodified' => time()];
            $DB->insert_record('local_datacurso_heatmap_crev', (object) $row);
            try {
                $DB->insert_record('local_datacurso_heatmap_crev', (object) $row);
                $this->fail('A second crev row for the same course must be rejected');
            } catch (\dml_write_exception $exception) {
                $this->assertInstanceOf(\dml_write_exception::class, $exception);
            }

            // A retried CLI upgrade re-enters the step with the tables already there.
            $this->assertTrue($this->run_upgrade_from(2026092800));
            $this->assertSame(1, $DB->count_records('local_datacurso_heatmap_crev', ['courseid' => $course->id]));
            $this->assertSame([], $this->schema_diff_against_install_xml(
                ['local_datacurso_heatmap_snap', 'local_datacurso_heatmap_crev']));
        } finally {
            // DDL implicitly commits, so restore both tables before any later test runs.
            $this->restore_table_from_install_xml('local_datacurso_heatmap_snap');
            $this->restore_table_from_install_xml('local_datacurso_heatmap_crev');
        }
    }

    /**
     * Compare the live schema of the given tables with their db/install.xml definitions.
     *
     * @param string[] $tablenames Plugin tables to compare.
     * @return array Errors reported by {@see \database_manager::check_database_schema()}, keyed by
     *      table name; empty when the live tables match install.xml exactly.
     */
    private function schema_diff_against_install_xml(array $tablenames): array {
        global $DB;
        $xmldbfile = new \xmldb_file(\core_component::get_component_directory('local_datacurso_heatmap') . '/db/install.xml');
        $xmldbfile->loadXMLStructure();
        $full = $xmldbfile->getStructure();
        $subset = new \xmldb_structure('local_datacurso_heatmap_snapshots');
        foreach ($tablenames as $tablename) {
            $table = $full->getTable($tablename);
            $this->assertNotNull($table, "install.xml must declare $tablename");
            $subset->addTable($table);
        }
        return $DB->get_manager()->check_database_schema($subset, ['extratables' => false]);
    }

    /** Recreate a fully-dropped plugin table from db/install.xml. */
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

    /** Recreate a single dropped field on an existing table from db/install.xml. */
    private function restore_field_from_install_xml(string $tablename, string $fieldname): void {
        global $DB;
        $dbman = $DB->get_manager();
        $table = new \xmldb_table($tablename);
        $field = new \xmldb_field($fieldname);
        if ($dbman->field_exists($table, $field)) {
            return;
        }
        $xmldbfile = new \xmldb_file(\core_component::get_component_directory('local_datacurso_heatmap') . '/db/install.xml');
        $xmldbfile->loadXMLStructure();
        $sourcefield = $xmldbfile->getStructure()->getTable($tablename)->getField($fieldname);
        $dbman->add_field($table, $sourcefield);
    }
}
