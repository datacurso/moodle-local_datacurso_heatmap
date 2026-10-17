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

use local_datacurso_heatmap\output\unavailable_notice;

/**
 * Tests for unavailable_notice.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\output\unavailable_notice
 */
final class unavailable_notice_test extends \advanced_testcase {
    public function test_export_without_configure_capability_has_no_settings_link(): void {
        $this->resetAfterTest();
        global $PAGE;
        $notice = new unavailable_notice(false);

        $context = $notice->export_for_template($PAGE->get_renderer('core'));

        $this->assertArrayNotHasKey('settingsurl', $context);
        $this->assertNotEmpty($context['title']);
        $this->assertNotEmpty($context['body']);
    }

    public function test_export_with_configure_capability_includes_settings_link(): void {
        $this->resetAfterTest();
        global $PAGE;
        $notice = new unavailable_notice(true);

        $context = $notice->export_for_template($PAGE->get_renderer('core'));

        $this->assertArrayHasKey('settingsurl', $context);
        $this->assertStringContainsString('local_datacurso_heatmap', $context['settingsurl']);
    }
}
