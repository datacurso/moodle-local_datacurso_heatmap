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
use local_datacurso_heatmap\local\consent;
use local_datacurso_heatmap\local\population;
use local_datacurso_heatmap\local\viewkey;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../../fixtures/consent_fixtures.php');

/**
 * The cheap status of a course as one SQL CASE expression, for the Report Builder course table.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\institutional\course_stats
 */
final class course_stats_status_case_test extends \advanced_testcase {
    use \local_datacurso_heatmap\consent_fixtures;

    protected function setUp(): void {
        parent::setUp();
        population::reset_cache();
        consent::reset_cache();
    }

    /**
     * Enrol $n students in a course.
     *
     * @param \stdClass $course Course.
     * @param int $n How many.
     * @return int[] Their ids.
     */
    private function students(\stdClass $course, int $n): array {
        $ids = [];
        for ($i = 0; $i < $n; $i++) {
            $user = $this->getDataGenerator()->create_and_enrol($course, 'student');
            $ids[] = (int) $user->id;
        }
        return $ids;
    }

    /**
     * Status of every course of a category through quick_payload() and through the CASE, which must agree.
     *
     * @param int $categoryid Category id.
     * @return array<int,string> Status by course id.
     */
    private function quick_statuses(int $categoryid): array {
        global $DB;
        $window = viewkey::window((object) ['startdate' => 0], 'last30', builder::timezone());
        [$casesql, $params] = course_stats::status_case_sql($window, 'c', [database::class, 'generate_param_name']);
        $rows = $DB->get_records_sql(
            "SELECT c.id, c.category, c.visible, c.startdate, c.enddate, $casesql AS quickstatus
               FROM {course} c
              WHERE c.category = :categoryid",
            $params + ['categoryid' => $categoryid]
        );
        $withstudents = course_stats::with_students($rows);
        $statuses = [];
        foreach ($rows as $row) {
            $this->assertSame(course_stats::quick_payload($row, $window)['status'], $row->quickstatus, "Course {$row->id}");
            $this->assertSame(
                course_stats::quick_payload($row, $window, $withstudents)['status'],
                $row->quickstatus,
                "Course {$row->id} (batched)"
            );
            $statuses[(int) $row->id] = $row->quickstatus;
        }
        foreach (array_unique($statuses) as $status) {
            [$sql, $filterparams] = course_stats::quick_status_sql($status, $window);
            $ids = $DB->get_fieldset_sql(
                "SELECT c.id FROM {course} c WHERE c.category = :categoryid AND $sql",
                $filterparams + ['categoryid' => $categoryid]
            );
            $expected = array_keys(array_filter($statuses, fn(string $s): bool => $s === $status));
            sort($ids);
            sort($expected);
            $this->assertEquals($expected, $ids, "Filter $status");
        }
        return $statuses;
    }

    /**
     * An uncomputed course with students under the k floor is not "no activity": it reads
     * fewstudents, and only a course reaching the floor reads noactivity.
     */
    public function test_students_under_floor_are_not_noactivity(): void {
        $this->resetAfterTest();
        set_config('mincohortsize', 5, 'local_datacurso_heatmap');
        $gen = $this->getDataGenerator();
        $category = $gen->create_category();
        $old = ['category' => $category->id, 'startdate' => time() - 120 * DAYSECS, 'enddate' => 0];
        $few = $gen->create_course($old);
        $this->students($few, 1);
        $enough = $gen->create_course($old);
        $this->students($enough, 5);

        $statuses = $this->quick_statuses((int) $category->id);

        $this->assertSame('fewstudents', $statuses[(int) $few->id]);
        $this->assertSame('noactivity', $statuses[(int) $enough->id]);
        $this->assertSame(1, count(array_keys($statuses, 'noactivity', true)));
    }

    /**
     * Where nobody consented the course reads privacy (as the computed status does), and a course
     * whose consenting students reach the floor reads noactivity.
     */
    public function test_consent_exclusion_reads_privacy_not_noactivity(): void {
        $this->resetAfterTest();
        set_config('mincohortsize', 3, 'local_datacurso_heatmap');
        $gen = $this->getDataGenerator();
        $category = $gen->create_category();
        $old = ['category' => $category->id, 'startdate' => time() - 120 * DAYSECS, 'enddate' => 0];
        $nobody = $gen->create_course($old);
        $this->students($nobody, 4);
        $mixed = $gen->create_course($old);
        $mixedids = $this->students($mixed, 5);
        $version = $this->create_consent_policy();
        foreach (array_slice($mixedids, 0, 3) as $userid) {
            $this->accept_policy($version->get('id'), $userid);
        }
        $this->enable_consent('required', (int) $version->get('policyid'));

        $statuses = $this->quick_statuses((int) $category->id);

        $this->assertSame('privacy', $statuses[(int) $nobody->id]);
        $this->assertSame('noactivity', $statuses[(int) $mixed->id]);
    }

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
        $this->students($withstudent, 5);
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
