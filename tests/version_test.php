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
 * 1.0.2 release metadata (version.php).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class version_test extends \advanced_testcase {
    /**
     * version.php declares a stable 1.0.2 release, supported on Moodle 4.5 and 5.1.
     *
     * Case: MDL-INT-001.
     */
    public function test_version_declares_stable_1_0_2_release(): void {
        $plugin = new \stdClass();
        require(\core_component::get_component_directory('local_datacurso_heatmap') . '/version.php');

        $this->assertSame('local_datacurso_heatmap', $plugin->component);
        $this->assertSame('1.0.2', $plugin->release);
        $this->assertSame(MATURITY_STABLE, $plugin->maturity);
        // The build number moves with every bump, so only its format and lower bound are pinned.
        $this->assertIsInt($plugin->version);
        $this->assertMatchesRegularExpression('/^20\d{8}$/', (string) $plugin->version);
        $this->assertGreaterThanOrEqual(2026101700, $plugin->version);
        $this->assertSame(2024100700, $plugin->requires);
        $this->assertSame([405, 501], $plugin->supported);
    }
}
