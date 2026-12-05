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

namespace local_datacurso_heatmap\output;

/**
 * Tests for unavailable_notice.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\output\unavailable_notice
 */
final class unavailable_notice_test extends \advanced_testcase {
    /**
     * Export without configure capability has no settings link.
     *
     * Case: MDL-INT-012.
     */
    public function test_export_without_configure_capability_has_no_settings_link(): void {
        $this->resetAfterTest();
        global $PAGE;
        $notice = new unavailable_notice(false);

        $context = $notice->export_for_template($PAGE->get_renderer('core'));

        $this->assertArrayNotHasKey('settingsurl', $context);
        $this->assertNotEmpty($context['title']);
        $this->assertNotEmpty($context['body']);
    }

    /**
     * Export with configure capability includes settings link.
     *
     * Case: MDL-INT-012.
     */
    public function test_export_with_configure_capability_includes_settings_link(): void {
        $this->resetAfterTest();
        global $PAGE;
        $notice = new unavailable_notice(true);

        $context = $notice->export_for_template($PAGE->get_renderer('core'));

        $this->assertArrayHasKey('settingsurl', $context);
        $this->assertStringContainsString('local_datacurso_heatmap', $context['settingsurl']);
    }

    /**
     * The notice title says the heatmap is not available in this course.
     *
     * Case: MDL-INT-012.
     * Case: MDL-E2E-003.
     */
    public function test_notice_title_says_the_heatmap_is_not_available(): void {
        global $PAGE;
        $context = (new unavailable_notice(false))->export_for_template($PAGE->get_renderer('core'));

        $this->assertSame(get_string('notavailable:title', 'local_datacurso_heatmap'), $context['title']);
        $this->assertStringContainsString('not available in this course', $context['title']);
    }

    /**
     * The notice title is an alert heading sized for an alert, not a page heading.
     */
    public function test_notice_title_is_an_alert_heading(): void {
        global $OUTPUT, $PAGE;
        $PAGE->set_url('/');
        $context = (new unavailable_notice(false))->export_for_template($PAGE->get_renderer('core'));
        $html = $OUTPUT->render_from_template('local_datacurso_heatmap/unavailable_notice', $context);

        $this->assertMatchesRegularExpression('~<h4 class="alert-heading h5">~', $html);
        $this->assertStringNotContainsString('<h3', $html);
    }

    /**
     * The administrator's link opens the settings on the Availability tab.
     *
     * Case: MDL-INT-012.
     */
    public function test_settings_link_opens_the_availability_tab(): void {
        global $PAGE;
        $context = (new unavailable_notice(true))->export_for_template($PAGE->get_renderer('core'));

        $url = new \moodle_url($context['settingsurl']);
        $this->assertSame('local_datacurso_heatmap', $url->get_param('section'));
        // Boost opens the tab named by the fragment.
        $this->assertStringEndsWith('#local_datacurso_heatmap_availability', $context['settingsurl']);
    }
}
