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

namespace local_datacurso_heatmap\reportbuilder;

use core_reportbuilder\local\filters\select;
use local_datacurso_heatmap\local\institutional\course_stats;
use local_datacurso_heatmap\local\institutional\rollup;
use local_datacurso_heatmap\local\snapshot;
use local_datacurso_heatmap\reportbuilder\local\systemreports\institutional_courses;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/report_rows.php');
require_once(__DIR__ . '/../fixtures/consent_fixtures.php');

/**
 * The institutional course table as a Report Builder system report: sorted by name only, figures
 * only for aggregable courses at the current minimum group size, the status filter, the course
 * report link, the capability check of every AJAX load and a plain-text download.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\reportbuilder\local\systemreports\institutional_courses
 * @covers \local_datacurso_heatmap\reportbuilder\local\entities\inst_course
 */
final class institutional_courses_test extends \advanced_testcase {
    use report_rows;
    use \local_datacurso_heatmap\consent_fixtures;

    /**
     * Courses come by name, and only the name column can be sorted (R8: no ranking).
     */
    public function test_sorted_by_name_and_only_the_name_is_sortable(): void {
        $this->resetAfterTest();
        $category = $this->getDataGenerator()->create_category();
        $this->seed_course((int) $category->id, 'Zeta', 'active', 30, 30);
        $this->seed_course((int) $category->id, 'Alfa', 'active', 30, 3);
        $this->setAdminUser();

        $report = $this->create_report(institutional_courses::class, (int) $category->id);
        $rows = $this->report_rows($report, (int) $category->id)['rows'];

        $this->assertSame(['Alfa', 'Zeta'], array_map(fn(array $row): string => $this->plain_name($row['name']), $rows));
        foreach ($report->get_active_columns() as $column) {
            $this->assertSame($column->get_name() === 'name', $column->get_is_sortable(), $column->get_name());
        }
    }

    /**
     * A course under the current minimum group size shows its status alone, also when it was
     * built as aggregable under a lower minimum; an aggregable course shows its figures with the
     * reach on the heat scale.
     */
    public function test_figures_only_at_the_current_minimum_group_size(): void {
        $this->resetAfterTest();
        $category = $this->getDataGenerator()->create_category();
        $this->seed_course((int) $category->id, 'Grande', 'active', 30, 15);
        $this->seed_course((int) $category->id, 'Mediano', 'active', 7, 5);
        $this->setAdminUser();
        set_config('mincohortsize', 10, 'local_datacurso_heatmap');

        $rows = $this->rows_by_name((int) $category->id);

        $this->assertSame('30', $rows['Grande']['population']);
        $this->assertStringContainsString('data-bucket="4"', $rows['Grande']['reach']);
        $this->assertStringContainsString('50.0%', $rows['Grande']['reach']);
        foreach (['population', 'reach', 'cold'] as $figure) {
            $this->assertSame(get_string('nodata', 'local_datacurso_heatmap'), $rows['Mediano'][$figure], $figure);
        }
    }

    /**
     * A row built under other consent settings is read as no row: cheap status, no figures.
     */
    public function test_row_built_under_other_consent_settings_shows_no_figures(): void {
        $this->resetAfterTest();
        $category = $this->getDataGenerator()->create_category();
        $this->seed_course((int) $category->id, 'Consentido', 'active', 30, 15);
        $this->enable_consent('required', (int) $this->create_consent_policy()->get('policyid'));
        $this->setAdminUser();

        $rows = $this->rows_by_name((int) $category->id);
        \local_datacurso_heatmap\local\consent::reset_cache();

        $this->assertSame(get_string('nodata', 'local_datacurso_heatmap'), $rows['Consentido']['population']);
        $this->assertStringNotContainsString('data-status="active"', $rows['Consentido']['status']);
    }

    /**
     * The status filter finds courses by the status the column shows, including courses
     * without an institutional row (their cheap status).
     */
    public function test_status_filter_matches_stored_and_cheap_statuses(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $category = $gen->create_category();
        $this->seed_course((int) $category->id, 'Activo', 'active', 30, 15);
        $gen->create_course(['category' => $category->id, 'fullname' => 'Vacío']);
        $this->seed_course((int) $category->id, 'Privado', 'privacy');
        $this->setAdminUser();
        $report = $this->create_report(institutional_courses::class, (int) $category->id);

        $filter = fn(string $status): array => array_map(
            fn(array $row): string => $this->plain_name($row['name']),
            $this->report_rows($report, (int) $category->id, [
                'inst_course:status_operator' => select::EQUAL_TO,
                'inst_course:status_value' => $status,
            ])['rows']
        );

        $this->assertSame(['Vacío'], $filter('nostudents'));
        $this->assertSame(['Privado'], $filter('privacy'));
        $this->assertSame(['Activo'], $filter('active'));
    }

    /**
     * The status options carry the number of courses of each status from the rollup.
     */
    public function test_status_options_carry_their_course_count(): void {
        $this->resetAfterTest();
        $category = $this->getDataGenerator()->create_category();
        $this->seed_course((int) $category->id, 'Uno', 'active', 30, 15);
        $this->seed_course((int) $category->id, 'Dos', 'active', 30, 15);
        rollup::fold_category((int) $category->id, \core_date::get_server_timezone_object());
        $this->setAdminUser();

        $report = $this->create_report(institutional_courses::class, (int) $category->id);
        $options = $report->get_filter('inst_course:status')->get_options();

        $label = get_string('inst:status:active', 'local_datacurso_heatmap');
        $this->assertSame("$label (2)", $options['active']);
        $this->assertSame(course_stats::STATUSES, array_keys($options));
    }

    /**
     * "View report" appears for whoever may read the course report, and not for a category
     * manager without that capability in the course.
     */
    public function test_report_link_only_with_the_course_capability(): void {
        global $DB;
        $this->resetAfterTest();
        $category = $this->getDataGenerator()->create_category();
        $course = $this->seed_course((int) $category->id, 'Curso', 'active', 30, 15);
        $manager = $this->getDataGenerator()->create_user();
        $managerrole = (int) $DB->get_field('role', 'id', ['shortname' => 'manager']);
        role_assign($managerrole, $manager->id, \context_coursecat::instance($category->id));
        $this->setUser($manager);
        $viewreport = get_string('inst:viewreport', 'local_datacurso_heatmap');

        $this->assertStringContainsString($viewreport, $this->rows_by_name((int) $category->id)['Curso']['name']);

        assign_capability('local/datacurso_heatmap:viewreport', CAP_PROHIBIT, $managerrole, \context_course::instance($course->id));
        $this->assertStringNotContainsString($viewreport, $this->rows_by_name((int) $category->id)['Curso']['name']);
    }

    /**
     * Every load checks the capability in the category again, and the view switch.
     */
    public function test_can_view_needs_the_capability_and_the_view_on(): void {
        $this->resetAfterTest();
        $category = $this->getDataGenerator()->create_category();
        $this->setAdminUser();
        $report = $this->create_report(institutional_courses::class, (int) $category->id);
        $this->assertTrue($report->can_be_downloaded());

        set_config('institutionalenabled', 0, 'local_datacurso_heatmap');
        $this->assertFalse($report->can_be_downloaded());

        set_config('institutionalenabled', 1, 'local_datacurso_heatmap');
        $this->setUser($this->getDataGenerator()->create_user());
        $this->expectException(\core_reportbuilder\exception\report_access_exception::class);
        $report->require_can_view();
    }

    /**
     * The download writes plain text: no HTML, figures only where the screen shows them.
     */
    public function test_download_cells_are_plain_text(): void {
        $this->resetAfterTest();
        $category = $this->getDataGenerator()->create_category();
        $this->seed_course((int) $category->id, 'Grande', 'active', 30, 15);
        $this->seed_course((int) $category->id, 'Chico', 'fewstudents');
        $this->setAdminUser();

        $report = $this->create_report(institutional_courses::class, (int) $category->id);
        $rows = $this->report_rows($report, (int) $category->id, [], 'csv')['rows'];

        foreach ($rows as $row) {
            foreach ($row as $name => $value) {
                $this->assertSame(strip_tags((string) $value), (string) $value, $name);
            }
        }
        $this->assertSame(['Chico', 'Grande'], array_column($rows, 'name'));
        $this->assertSame(get_string('inst:status:fewstudents', 'local_datacurso_heatmap'), $rows[0]['status']);
        $this->assertSame(get_string('nodata', 'local_datacurso_heatmap'), $rows[0]['population']);
        $this->assertSame('50.0%', $rows[1]['reach']);
    }

    /**
     * The number of reads does not grow with the number of courses in the category.
     */
    public function test_reads_do_not_grow_with_the_category(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $reads = [];
        foreach ([60, 200] as $count) {
            $category = $this->getDataGenerator()->create_category();
            for ($i = 0; $i < $count; $i++) {
                $this->seed_course((int) $category->id, sprintf('Curso %03d', $i), $i % 3 ? 'active' : 'nostudents', 20, 10);
            }
            $report = $this->create_report(institutional_courses::class, (int) $category->id);
            $this->report_rows($report, (int) $category->id);
            $before = $DB->perf_get_reads();
            $this->report_rows($report, (int) $category->id);
            $reads[$count] = $DB->perf_get_reads() - $before;
        }
        $this->assertSame($reads[60], $reads[200]);
    }

    /**
     * Rows of the course table keyed by plain course name.
     *
     * @param int $categoryid Category id.
     * @return array<string, array>
     */
    private function rows_by_name(int $categoryid): array {
        $report = $this->create_report(institutional_courses::class, $categoryid);
        $rows = [];
        foreach ($this->report_rows($report, $categoryid)['rows'] as $row) {
            $rows[$this->plain_name($row['name'])] = $row;
        }
        return $rows;
    }

    /**
     * One course with its last-30-days institutional row.
     *
     * @param int $categoryid Category id.
     * @param string $name Course full name.
     * @param string $status One of {@see course_stats::STATUSES}.
     * @param int $population Trackable population (aggregable statuses only).
     * @param int $active Active users (aggregable statuses only).
     * @return \stdClass
     */
    private function seed_course(int $categoryid, string $name, string $status, int $population = 10, int $active = 5): \stdClass {
        $course = $this->getDataGenerator()->create_course(['category' => $categoryid, 'fullname' => $name]);
        $payload = in_array($status, course_stats::AGGREGABLE, true)
            ? [
                'status' => $status, 'population' => $population, 'activeusers' => $active,
                'reachpct' => round($active / $population * 100, 1), 'trackablecms' => 4, 'coldcount' => 1,
                'cold' => [], 'bymod' => [],
            ]
            : ['status' => $status];
        $tz = \core_date::get_server_timezone_object();
        foreach (['inst:last30', 'inst:prev30'] as $key) {
            snapshot::persist((int) $course->id, 0, $key, $tz->getName(), 0, 1, 0, 0, 'x', $payload);
        }
        return $course;
    }
}
