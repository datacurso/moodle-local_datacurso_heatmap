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

/**
 * Upgrade step behaviour after the component-rename change: all the schema/config/capability/
 * task migration work that used to live in xmldb_local_datacurso_heatmap_upgrade() (table
 * creation, watermark seeding, retention/flushinterval defaults, the frustration and snapshot
 * schema additions) moved into {@see \local_datacurso_heatmap\local\legacy_adoption::run()},
 * invoked once from db/install.php for both a genuinely fresh install and a site adopted from a
 * pre-rename install (see legacy_adoption::LEGACY). The upgrade step itself is now a plain no-op,
 * so this test only guards that it stays a no-op and keeps returning true regardless of
 * $oldversion.
 *
 * The former per-step tests (fresh defaults, existing-site retention/flushinterval overrides,
 * idempotent table creation, watermark seeding, the frustration and snapshot schema additions)
 * were ported to tests/legacy_adoption_test.php, which exercises the same behaviour through
 * legacy_adoption::run() instead.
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
     * legacy_adoption::run() directly), but calling it with oldversion 0 must still be a safe
     * no-op in case a future upgrade path ever invokes it.
     */
    public function test_fresh_install_oldversion_is_noop(): void {
        $this->resetAfterTest();
        $this->assertTrue(\xmldb_local_datacurso_heatmap_upgrade(0));
    }

    /**
     * A site already at the current version re-entering the upgrade step (e.g. a retried CLI
     * upgrade, or PHPUnit's own init calling it) is equally a no-op: no savepoint, no schema
     * change, nothing left to do.
     */
    public function test_current_version_oldversion_is_noop(): void {
        $this->resetAfterTest();
        $this->assertTrue(\xmldb_local_datacurso_heatmap_upgrade(2026100100));
    }
}
