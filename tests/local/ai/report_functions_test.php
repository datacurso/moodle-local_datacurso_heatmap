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

namespace local_datacurso_heatmap\local\ai;

/**
 * The web service functions the report chat may use.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\ai\report_functions
 */
final class report_functions_test extends \basic_testcase {
    public function test_the_list_holds_the_eight_read_functions(): void {
        $this->assertEqualsCanonicalizing([
            'local_datacurso_heatmap_get_report_overview',
            'local_datacurso_heatmap_get_course_map',
            'local_datacurso_heatmap_get_findings',
            'local_datacurso_heatmap_compare_periods',
            'local_datacurso_heatmap_get_activity_calendar',
            'local_datacurso_heatmap_get_activity_detail',
            'local_datacurso_heatmap_get_institutional_summary',
            'local_datacurso_heatmap_get_course_story',
        ], report_functions::NAMES);
    }

    public function test_functions_that_write_or_return_people_are_never_listed(): void {
        foreach (['get_intervention_recipients', 'send_intervention', 'save_visits', 'request_refresh'] as $excluded) {
            $this->assertNotContains('local_datacurso_heatmap_' . $excluded, report_functions::NAMES);
        }
    }

    public function test_every_listed_function_is_a_declared_read_function(): void {
        $functions = [];
        require(__DIR__ . '/../../../db/services.php');
        foreach (report_functions::NAMES as $name) {
            $this->assertArrayHasKey($name, $functions);
            $this->assertSame('read', $functions[$name]['type']);
        }
    }

    public function test_marking_the_page_without_jedomi_does_nothing(): void {
        if (class_exists(\local_jedomi\public_api::class)) {
            $this->markTestSkipped('local_jedomi is installed.');
        }
        report_functions::mark_report_page();
        $this->assertTrue(true);
    }
}
