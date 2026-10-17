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

/**
 * Upgrade step behaviour.
 *
 * After the component-rename change, all the schema/config/capability/task migration work that
 * used to live in xmldb_local_datacurso_heatmap_upgrade() (table creation, watermark seeding,
 * retention/flushinterval defaults, the frustration and snapshot schema additions) moved into
 * {@see \local_datacurso_heatmap\local\legacy_adoption::run()}, invoked once from db/install.php
 * for both a genuinely fresh install and a site adopted from a pre-rename install (see
 * legacy_adoption::LEGACY). Steps 2026100200 (0.8.0) and 2026100300 (0.9.0) added no schema, so
 * the function stayed a total no-op across that range.
 *
 * 2026100400 (0.10.0, institutional view) breaks that streak: it creates the
 * local_datacurso_heatmap_catsnap table for a site upgrading from before it. A fresh install (and
 * PHPUnit's own test install) already has the table from install.xml, so
 * {@see test_fresh_install_oldversion_is_noop()} and {@see test_current_version_oldversion_is_noop()}
 * guard that re-entering the step with an old $oldversion when the table is already there changes
 * nothing. {@see test_step_2026100400_creates_missing_catsnap_table()} and
 * {@see test_step_2026100400_is_idempotent()} exercise the real upgrade path: table missing,
 * step recreates it exactly per install.xml, and running it again is a no-op.
 *
 * The former per-step tests for the pre-rename schema (fresh defaults, existing-site
 * retention/flushinterval overrides, idempotent table creation, watermark seeding, the
 * frustration and snapshot schema additions) were ported to tests/local/legacy_adoption_test.php, which
 * exercises the same behaviour through legacy_adoption::run() instead.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers ::xmldb_local_datacurso_heatmap_upgrade
 */
final class upgrade_test extends \advanced_testcase {
    /** @var string Table created by the 2026100400 step. */
    private const CATSNAP = 'local_datacurso_heatmap_catsnap';

    /**
     * Load the upgrade step function once per process.
     */
    public static function setUpBeforeClass(): void {
        global $CFG;
        // A real site upgrade always has upgradelib.php loaded already (by admin/cli/upgrade.php
        // or the install process) before xmldb_<component>_upgrade() ever runs, so any Moodle
        // upgrade helper it might still call is guaranteed to exist. Calling the upgrade function
        // directly here, outside that real upgrade flow, does not have that guarantee, so this
        // test file loads it explicitly.
        require_once($CFG->libdir . '/upgradelib.php');
        require_once($CFG->dirroot . '/local/datacurso_heatmap/db/upgrade.php');
        parent::setUpBeforeClass();
    }

    /**
     * A brand-new install never reaches this function at all (db/install.php calls
     * legacy_adoption::run() directly), but calling it with oldversion 0 must still be safe: the
     * catsnap table already exists (from install.xml on the PHPUnit test install), so the
     * table_exists() guard inside the 2026100400 step turns table creation into a no-op.
     *
     * The stored config version is set below 2026100400 first: a real upgrade always has
     * $oldversion strictly below the new version being stamped (core reads $oldversion from that
     * same config value before this function runs), so calling upgrade_plugin_savepoint() with the
     * config still equal to the current version -- as it is on a fully-installed PHPUnit site --
     * would itself throw downgrade_exception. This is purely an artifact of calling the upgrade
     * step directly, outside a real upgrade run.
     */
    public function test_fresh_install_oldversion_is_noop(): void {
        global $DB;
        $this->resetAfterTest();

        $this->assertTrue($DB->get_manager()->table_exists(new \xmldb_table(self::CATSNAP)));
        set_config('version', 0, 'local_datacurso_heatmap');
        $this->assertTrue(\xmldb_local_datacurso_heatmap_upgrade(0));
        $this->assertSame([], $this->schema_errors());
    }

    /**
     * A site upgrading from the legacy-rename boundary version (2026100100), which added no
     * schema of its own, is equally harmless once 2026100400 is reached: the table already
     * exists, so nothing is created, and the schema stays exactly as install.xml defines it. See
     * {@see test_fresh_install_oldversion_is_noop()} for why the stored version is lowered first.
     */
    public function test_current_version_oldversion_is_noop(): void {
        global $DB;
        $this->resetAfterTest();

        $this->assertTrue($DB->get_manager()->table_exists(new \xmldb_table(self::CATSNAP)));
        set_config('version', 2026100100, 'local_datacurso_heatmap');
        $this->assertTrue(\xmldb_local_datacurso_heatmap_upgrade(2026100100));
        $this->assertSame([], $this->schema_errors());
    }

    /**
     * 2026100400 (institutional view): a site upgrading from before this step is missing
     * local_datacurso_heatmap_catsnap. Dropping it and calling the step with an oldversion below
     * 2026100400 must recreate it with exactly the install.xml definition (fields, keys and
     * indexes), and stamp the config savepoint.
     */
    public function test_step_2026100400_creates_missing_catsnap_table(): void {
        global $DB;
        $this->resetAfterTest();

        $dbman = $DB->get_manager();
        $table = new \xmldb_table(self::CATSNAP);
        $this->assertTrue($dbman->table_exists($table), 'catsnap must exist from a fresh test install.');
        $dbman->drop_table($table);
        $this->assertFalse($dbman->table_exists($table));

        set_config('version', 2026100300, 'local_datacurso_heatmap');

        $this->assertTrue(\xmldb_local_datacurso_heatmap_upgrade(2026100300));

        $this->assertTrue($dbman->table_exists($table), 'the step must recreate catsnap.');
        $this->assertSame(
            [],
            $this->schema_errors(),
            'the recreated table must match install.xml exactly: fields, keys and indexes.'
        );
        $this->assertEquals(2026100400, get_config('local_datacurso_heatmap', 'version'));
    }

    /**
     * Re-running the step once the table already exists (a retried CLI upgrade after a crash
     * before the savepoint was reached, or a second call in the same request) must not error,
     * must not touch the table, and must leave the schema exactly as install.xml defines it.
     *
     * The stored version is put back to 2026100300 before the second call: that is exactly the
     * retry scenario this guards (the previous attempt died before its savepoint landed, so the
     * site is still recorded as being on the old version), and it is what keeps the second
     * savepoint call a genuine forward move rather than a same-version downgrade_exception (see
     * {@see test_fresh_install_oldversion_is_noop()}).
     */
    public function test_step_2026100400_is_idempotent(): void {
        global $DB;
        $this->resetAfterTest();

        $dbman = $DB->get_manager();
        $table = new \xmldb_table(self::CATSNAP);
        $dbman->drop_table($table);
        set_config('version', 2026100300, 'local_datacurso_heatmap');

        $this->assertTrue(\xmldb_local_datacurso_heatmap_upgrade(2026100300));
        $this->assertTrue($dbman->table_exists($table));
        $this->assertEquals(2026100400, get_config('local_datacurso_heatmap', 'version'));

        // Second run: the table is already there, so this must be a pure no-op on the schema.
        set_config('version', 2026100300, 'local_datacurso_heatmap');
        $this->assertTrue(\xmldb_local_datacurso_heatmap_upgrade(2026100300));

        $this->assertTrue($dbman->table_exists($table));
        $this->assertSame([], $this->schema_errors());
        $this->assertEquals(2026100400, get_config('local_datacurso_heatmap', 'version'));
    }

    /**
     * Compare the plugin tables against install.xml.
     *
     * @return array check_database_schema() errors of the plugin tables against install.xml.
     */
    private function schema_errors(): array {
        global $DB;
        return $DB->get_manager()->check_database_schema($this->install_structure(), ['extratables' => false]);
    }

    /**
     * Load the parsed db/install.xml.
     *
     * @return \xmldb_structure Parsed db/install.xml.
     */
    private function install_structure(): \xmldb_structure {
        $file = new \xmldb_file(\core_component::get_component_directory('local_datacurso_heatmap') . '/db/install.xml');
        $file->loadXMLStructure();
        return $file->getStructure();
    }
}
