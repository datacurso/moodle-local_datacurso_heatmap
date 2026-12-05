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

namespace local_datacurso_heatmap\external;

/**
 * Every web service function states its capability right after validate_context().
 *
 * The deeper layers already enforce the same capability; the explicit call keeps the check next to
 * the entry point where a reader (or a static scanner) looks for it. Behaviour for users without
 * the capability is covered by the function tests of each area.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class external_capability_guard_test extends \advanced_testcase {
    /**
     * Function class => capability its execute path must require.
     *
     * @return array
     */
    public static function functions_provider(): array {
        $viewreport = 'local/datacurso_heatmap:viewreport';
        $rows = [];
        foreach (
            [
                'compare_periods', 'get_activity_calendar', 'get_activity_detail', 'get_course_map', 'get_course_story',
                'get_findings', 'get_report_overview', 'get_refresh_status', 'request_refresh', 'get_snapshot_status',
            ] as $name
        ) {
            $rows[$name] = [$name, "'$viewreport'"];
        }
        $rows['get_intervention_recipients'] = ['get_intervention_recipients', "'local/datacurso_heatmap:intervene'"];
        $rows['send_intervention'] = ['send_intervention', "'local/datacurso_heatmap:intervene'"];
        $rows['save_visits'] = ['save_visits', "'local/datacurso_heatmap:track'"];
        $rollup = '\\local_datacurso_heatmap\\local\\institutional\\rollup::CAPABILITY';
        $rows['get_institutional_summary'] = ['get_institutional_summary', $rollup];
        return $rows;
    }

    /**
     * The capability is required after validate_context() and before anything is read.
     *
     * @dataProvider functions_provider
     * @param string $name Function class file name.
     * @param string $capability Expected capability expression.
     */
    public function test_the_function_requires_its_capability_after_validate_context(string $name, string $capability): void {
        $source = file_get_contents(__DIR__ . "/../../classes/external/$name.php");
        $validate = strpos($source, 'self::validate_context(');
        $this->assertNotFalse($validate, 'validate_context() is called');
        $require = strpos($source, 'require_capability(' . $capability, $validate);
        $this->assertNotFalse($require, "require_capability($capability) follows validate_context()");
        $this->assertLessThan(400, $require - $validate, 'and sits right after it');
    }
}
