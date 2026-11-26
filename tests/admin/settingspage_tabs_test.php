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

/**
 * The settings page opens on the tab that holds a validation error (3199 QA follow-up).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\admin\settingspage_tabs
 */
final class settingspage_tabs_test extends \advanced_testcase {
    /**
     * The tab classes need lib/adminlib.php and theme_boost's tabs class.
     */
    public static function setUpBeforeClass(): void {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        parent::setUpBeforeClass();
    }

    /**
     * Two tabs: "general" with one text setting and "retention" with another.
     *
     * @return settingspage_tabs The tabbed page.
     */
    private function make_page(): settingspage_tabs {
        $page = new settingspage_tabs('dchm_test', 'Test');
        $general = new \admin_settingpage('dchm_test_general', 'General');
        $general->add(new \admin_setting_configtext('local_datacurso_heatmap/idletimeout', 'Idle', '', 30, PARAM_INT));
        $retention = new \admin_settingpage('dchm_test_retention', 'Retention');
        $retention->add(new \admin_setting_configtext('local_datacurso_heatmap/retentiondays', 'Days', '', 14, PARAM_INT));
        $page->add_tab($general);
        $page->add_tab($retention);
        return $page;
    }

    /**
     * Without errors the requested tab opens, and the first one when none is requested.
     */
    public function test_without_errors_the_requested_or_first_tab_opens(): void {
        $tabs = $this->make_page()->get_tabs();

        $this->assertSame('dchm_test_general', settingspage_tabs::active_tab($tabs, '', []));
        $this->assertSame('dchm_test_retention', settingspage_tabs::active_tab($tabs, 'dchm_test_retention', []));
    }

    /**
     * A validation error opens the tab that holds the failing setting, whatever tab was requested.
     */
    public function test_the_tab_with_the_error_opens(): void {
        $tabs = $this->make_page()->get_tabs();
        $errors = ['s_local_datacurso_heatmap_retentiondays' => (object) ['error' => 'Out of range']];

        $this->assertSame('dchm_test_retention', settingspage_tabs::active_tab($tabs, '', $errors));
        $this->assertSame('dchm_test_retention', settingspage_tabs::active_tab($tabs, 'dchm_test_general', $errors));
    }

    /**
     * The rendered page marks the tab with the error as the active one.
     */
    public function test_rendered_page_marks_the_error_tab_active(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $page = $this->make_page();
        $root = admin_get_root();
        $root->errors = ['s_local_datacurso_heatmap_retentiondays' => (object) [
            'data' => '0', 'id' => 'id_s_local_datacurso_heatmap_retentiondays', 'error' => 'Out of range',
        ]];

        try {
            $html = $page->output_html();
        } finally {
            $root->errors = [];
        }

        $this->assertMatchesRegularExpression('/class="tab-pane\s+active"\s+id="dchm_test_retention"/', $html);
        $this->assertDoesNotMatchRegularExpression('/class="tab-pane\s+active"\s+id="dchm_test_general"/', $html);
    }
}
