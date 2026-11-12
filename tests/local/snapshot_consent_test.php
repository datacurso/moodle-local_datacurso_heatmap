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

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/consent_fixtures.php');

/**
 * Snapshot settings hash under the consent gate.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\snapshot
 */
final class snapshot_consent_test extends \advanced_testcase {
    use \local_datacurso_heatmap\consent_fixtures;

    protected function tearDown(): void {
        consent::reset_cache();
        parent::tearDown();
    }

    /**
     * The hash changes when the gate turns on, on a mode change and on a new policy version.
     *
     * Case: MDL-INT-013.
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

    /**
     * A row built under another consent scope is computed again instead of being served.
     *
     * @return void
     */
    public function test_row_built_under_another_scope_is_not_served(): void {
        $this->resetAfterTest();
        snapshot::reset_request_state();
        $course = $this->getDataGenerator()->create_course();
        $window = viewkey::window($course, 'last30', \core_date::get_user_timezone_object());
        $this->enable_consent('required', (int) $this->create_consent_policy()->get('policyid'));
        $sitehash = snapshot::settings_hash();
        snapshot::fetch('matrix', $course, $window['start'], $window['end'], 0, fn() => ['population' => 9]);

        $this->set_consent_scope('selected', [(int) $course->id]);
        snapshot::reset_request_state();
        $calls = 0;
        $result = snapshot::fetch('matrix', $course, $window['start'], $window['end'], 0, function () use (&$calls) {
            $calls++;
            return ['population' => 4];
        });

        $this->assertNotSame($sitehash, snapshot::settings_hash());
        $this->assertSame(1, $calls);
        $this->assertSame(['population' => 4], $result);
    }

    /**
     * A row built under other consent settings is never served stale: the students it counts no
     * longer match the ones the gate lets in, so it is computed again like a missing row. Checked
     * when the gate turns on, on a mode change and on a policy change.
     *
     * Case: MDL-INT-013.
     */
    public function test_row_built_under_other_consent_settings_is_not_served(): void {
        $this->resetAfterTest();
        snapshot::reset_request_state();
        $course = $this->getDataGenerator()->create_course();
        $window = viewkey::window($course, 'last30', \core_date::get_user_timezone_object());
        $first = (int) $this->create_consent_policy()->get('policyid');
        $second = (int) $this->create_consent_policy()->get('policyid');
        snapshot::fetch('matrix', $course, $window['start'], $window['end'], 0, fn() => ['population' => 9]);

        $changes = [
            'gate on' => fn() => $this->enable_consent('required', $first),
            'mode change' => fn() => $this->enable_consent('objection', $first),
            'policy change' => fn() => $this->enable_consent('objection', $second),
        ];
        foreach ($changes as $label => $change) {
            $change();
            snapshot::reset_request_state();
            $calls = 0;
            $result = snapshot::fetch('matrix', $course, $window['start'], $window['end'], 0, function () use (&$calls) {
                $calls++;
                return ['population' => 4];
            });

            $this->assertSame(1, $calls, $label);
            $this->assertSame(['population' => 4], $result, $label);
            $this->assertFalse(snapshot::served()['matrix:last30']['stale'], $label);
        }
    }
}
