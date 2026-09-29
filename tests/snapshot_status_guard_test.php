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
 * Source-order guard for ajax/snapshot_status.php (design/Enforcement #11): this AJAX_SCRIPT
 * entry point cannot be bootstrapped inside PHPUnit (same constraint documented in
 * {@see save_batch_guard_test}), so this test inspects the source text directly and asserts the
 * required statement order: `require_sesskey()` BEFORE `availability::require_enabled(...)`, which
 * itself must run before the group filter / snapshot status lookup.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\availability
 */
final class snapshot_status_guard_test extends \advanced_testcase {
    /** availability::require_enabled() must run after require_sesskey() and before the status lookup. */
    public function test_availability_checked_after_sesskey_before_status_lookup(): void {
        $source = $this->source();
        $sesskeyposition = strpos($source, 'require_sesskey()');
        $availabilityposition = strpos($source, 'availability::require_enabled(');
        $statusposition = strpos($source, 'availability::status(') !== false
            ? strpos($source, 'availability::status(')
            : strpos($source, '\local_datacurso_heatmap\local\snapshot::status(');

        $this->assertNotFalse($sesskeyposition, 'snapshot_status.php must call require_sesskey()');
        $this->assertNotFalse($availabilityposition, 'snapshot_status.php must call availability::require_enabled()');
        $this->assertNotFalse($statusposition, 'snapshot_status.php must call snapshot::status()');
        $this->assertLessThan($availabilityposition, $sesskeyposition,
            'require_sesskey() must run before the availability check');
        $this->assertLessThan($statusposition, $availabilityposition,
            'availability::require_enabled() must run before the status lookup');
    }

    /**
     * Read the endpoint's source once.
     *
     * @return string Raw PHP source of ajax/snapshot_status.php.
     */
    private function source(): string {
        return file_get_contents(__DIR__ . '/../ajax/snapshot_status.php');
    }
}
