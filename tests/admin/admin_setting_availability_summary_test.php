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

use local_datacurso_heatmap\local\availability;

/**
 * Tests for the server-rendered availability summary on the settings page.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\admin\setting_availability_summary
 */
final class admin_setting_availability_summary_test extends \advanced_testcase {
    public static function setUpBeforeClass(): void {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        parent::setUpBeforeClass();
    }

    protected function tearDown(): void {
        availability::reset_cache();
        parent::tearDown();
    }

    /**
     * The summary names the selected categories on the first render, as the picker labels them.
     *
     * Case: MDL-E2E-003.
     */
    public function test_output_html_names_the_selected_categories(): void {
        $this->resetAfterTest();
        $parent = $this->getDataGenerator()->create_category(['name' => 'Faculty']);
        $child = $this->getDataGenerator()->create_category(['name' => 'Category A', 'parent' => $parent->id]);
        $course = $this->getDataGenerator()->create_course(['category' => $child->id]);
        set_config('coursemode', 'only', 'local_datacurso_heatmap');
        set_config('courseids', (string) $course->id, 'local_datacurso_heatmap');
        set_config('categorymode', 'hide', 'local_datacurso_heatmap');
        set_config('categoryids', (string) $child->id, 'local_datacurso_heatmap');
        availability::reset_cache();

        $setting = new setting_availability_summary('local_datacurso_heatmap/availabilitysummary', 'Summary');
        $html = $setting->output_html(null);

        $this->assertStringContainsString('Hidden in the categories: Faculty / Category A.', $html);
    }
}
