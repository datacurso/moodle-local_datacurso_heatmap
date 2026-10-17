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

use local_datacurso_heatmap\local\consent;
use local_datacurso_heatmap\local\snapshot;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/consent_fixtures.php');

/**
 * Snapshot settings hash under the consent gate.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\snapshot
 */
final class snapshot_consent_test extends \advanced_testcase {
    use consent_fixtures;

    protected function tearDown(): void {
        consent::reset_cache();
        parent::tearDown();
    }

    /**
     * The hash changes when the gate turns on, on a mode change and on a new policy version.
     */
    public function test_hash_follows_fingerprint(): void {
        $this->resetAfterTest();
        $off = snapshot::settings_hash();
        $version = $this->create_consent_policy();
        $policyid = (int) $version->get('policyid');

        $this->enable_consent('required', $policyid);
        $required = snapshot::settings_hash();
        $this->assertNotSame($off, $required);

        $this->enable_consent('objection', $policyid);
        $objection = snapshot::settings_hash();
        $this->assertNotSame($required, $objection);

        $this->publish_new_version($policyid);
        consent::reset_cache();
        $this->assertNotSame($objection, snapshot::settings_hash());

        set_config('consentenabled', 0, 'local_datacurso_heatmap');
        consent::reset_cache();
        $this->assertSame($off, snapshot::settings_hash(), 'Off is byte-identical to the pre-feature hash.');
    }
}
