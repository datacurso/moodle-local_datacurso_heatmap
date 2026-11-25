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

namespace local_datacurso_heatmap\local\institutional;

use core_reportbuilder\local\helpers\database;
use local_datacurso_heatmap\local\viewkey;

/**
 * The cheap status of a course as one SQL CASE expression, for the Report Builder course table.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\institutional\course_stats
 */
final class course_stats_status_case_test extends \advanced_testcase {
    /**
     * The CASE gives every course the same status as quick_payload(): with and without students,
     * hidden, and with tracking off. Its parameters carry Report Builder names.
     */
    public function test_case_matches_quick_payload(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $category = $gen->create_category();
        $old = ['category' => $category->id, 'startdate' => time() - 120 * DAYSECS, 'enddate' => 0];
        $withstudent = $gen->create_course($old);
        $gen->create_and_enrol($withstudent, 'student');
        $gen->create_course($old);
        $hidden = $gen->create_course(['visible' => 0] + $old);
        $gen->create_and_enrol($hidden, 'student');
        $untracked = $gen->create_course($old);
        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', (string) $untracked->id, 'local_datacurso_heatmap');
        builder::reset();
        $window = viewkey::window((object) ['startdate' => 0], 'last30', builder::timezone());

        [$casesql, $params] = course_stats::status_case_sql($window, 'c', [database::class, 'generate_param_name']);

        $this->assertTrue(database::validate_params($params));
        $rows = $DB->get_records_sql(
            "SELECT c.id, c.category, c.visible, c.startdate, c.enddate, $casesql AS quickstatus
               FROM {course} c
              WHERE c.category = :categoryid",
            $params + ['categoryid' => $category->id]
        );
        $this->assertCount(4, $rows);
        foreach ($rows as $row) {
            $this->assertSame(course_stats::quick_payload($row, $window)['status'], $row->quickstatus, "Course {$row->id}");
        }
        $statuses = array_column($rows, 'quickstatus');
        sort($statuses);
        $this->assertSame(['noactivity', 'nostudents', 'notracked', 'outofperiod'], $statuses);
    }

    /**
     * Two copies of the CASE in one query never share a parameter name (the column and the
     * status filter both use it).
     */
    public function test_two_copies_have_distinct_parameter_names(): void {
        $this->resetAfterTest();
        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', '5', 'local_datacurso_heatmap');
        builder::reset();
        $window = ['start' => 0, 'end' => 10];
        $paramname = [database::class, 'generate_param_name'];

        [, $first] = course_stats::status_case_sql($window, 'c', $paramname);
        [, $second] = course_stats::status_case_sql($window, 'c', $paramname);

        $this->assertNotEmpty($first);
        $this->assertSame([], array_intersect_key($first, $second));
    }
}
