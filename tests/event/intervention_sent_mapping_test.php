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

namespace local_datacurso_heatmap\event;

/**
 * {@see intervention_sent} declares how its ids map when course logs are restored from a backup.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\event\intervention_sent
 */
final class intervention_sent_mapping_test extends \advanced_testcase {
    /**
     * The intervention row is not part of course backups, so its id is not mapped on restore.
     *
     * Case: MDL-INT-029.
     */
    public function test_objectid_is_not_mapped(): void {
        $this->assertSame(
            ['db' => 'local_datacurso_heatmap_interventions', 'restore' => \core\event\base::NOT_MAPPED],
            intervention_sent::get_objectid_mapping()
        );
        $this->assertDebuggingNotCalled();
    }

    /**
     * The target activity id in `other` maps to the restored course module.
     *
     * Case: MDL-INT-029.
     */
    public function test_other_cmid_maps_to_course_module(): void {
        $mapping = intervention_sent::get_other_mapping();

        $this->assertEquals(['db' => 'course_modules', 'restore' => 'course_module'], (array) $mapping['cmid']);
        $this->assertArrayNotHasKey('criterion', $mapping);
        $this->assertArrayNotHasKey('recipientcount', $mapping);
        $this->assertDebuggingNotCalled();
    }
}
