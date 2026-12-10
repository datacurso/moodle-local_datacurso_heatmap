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

use local_datacurso_heatmap\local\institutional\rollup;
use local_datacurso_heatmap\reportbuilder\local\systemreports\institutional_categories;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/report_rows.php');

/**
 * The institutional subcategory table: only the permitted direct children, by name, 20 per page,
 * each with the figures of its permitted subtree, and no figures under the minimum group size.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\reportbuilder\local\systemreports\institutional_categories
 * @covers \local_datacurso_heatmap\reportbuilder\local\entities\inst_category
 */
final class institutional_categories_test extends \advanced_testcase {
    use report_rows;

    /**
     * The site-level subcategory table offers Report Builder's own download, like the course table.
     */
    public function test_subcategories_can_be_downloaded(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $report = $this->create_report(institutional_categories::class, 0);
        $this->assertTrue($report->is_downloadable());
        $this->assertSame(get_string('inst:rb:categories', 'local_datacurso_heatmap'), $report->get_downloadfilename());
    }

    /**
     * Only the children the viewer may see, by name; a prohibited one never appears.
     */
    public function test_only_permitted_children_by_name(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $parent = $gen->create_category();
        $zeta = $gen->create_category(['parent' => $parent->id, 'name' => 'Zeta']);
        $alfa = $gen->create_category(['parent' => $parent->id, 'name' => 'Alfa']);
        $hidden = $gen->create_category(['parent' => $parent->id, 'name' => 'Oculta']);
        foreach ([$parent, $zeta, $alfa, $hidden] as $category) {
            $this->insert_catsnap((int) $category->id, rollup::course_sums(self::agg(10, 5), self::agg(10, 5)));
        }
        $manager = $gen->create_user();
        $managerrole = (int) $DB->get_field('role', 'id', ['shortname' => 'manager']);
        role_assign($managerrole, $manager->id, \context_coursecat::instance($parent->id));
        assign_capability(rollup::CAPABILITY, CAP_PROHIBIT, $managerrole, \context_coursecat::instance($hidden->id));
        $this->setUser($manager);

        $report = $this->create_report(institutional_categories::class, (int) $parent->id);
        $rows = $this->report_rows($report, (int) $parent->id)['rows'];

        $this->assertSame(['Alfa', 'Zeta'], array_map(fn(array $row): string => strip_tags($row['name']), $rows));
        $this->assertStringContainsString('categoryid=' . $alfa->id, $rows[0]['name']);
        foreach ($report->get_active_columns() as $column) {
            $this->assertSame($column->get_name() === 'name', $column->get_is_sortable(), $column->get_name());
        }
    }

    /**
     * A row adds up its permitted subtree; a row under the minimum group size shows no figure.
     */
    public function test_figures_are_the_subtree_sums_and_hidden_under_k(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $parent = $gen->create_category();
        $big = $gen->create_category(['parent' => $parent->id, 'name' => 'Grande']);
        $grandchild = $gen->create_category(['parent' => $big->id]);
        $small = $gen->create_category(['parent' => $parent->id, 'name' => 'Chica']);
        $this->insert_catsnap((int) $parent->id, rollup::zero());
        $this->insert_catsnap((int) $big->id, rollup::course_sums(self::agg(10, 8), self::agg(10, 8)));
        $this->insert_catsnap((int) $grandchild->id, rollup::course_sums(self::agg(10, 2), self::agg(10, 2)));
        $this->insert_catsnap((int) $small->id, rollup::course_sums(self::agg(3, 3), self::agg(3, 3)));
        $this->setAdminUser();

        $report = $this->create_report(institutional_categories::class, (int) $parent->id);
        $rows = array_column(array_map(function (array $row): array {
            $row['plain'] = strip_tags($row['name']);
            return $row;
        }, $this->report_rows($report, (int) $parent->id)['rows']), null, 'plain');

        // 10 of 20 enrolments active in the subtree of "Grande"; mean reach (80 + 20) / 2.
        $this->assertSame('50.0%', $rows['Grande']['participation']);
        $this->assertStringContainsString('50.0%', $rows['Grande']['reach']);
        $this->assertSame(get_string('inst:fewdata', 'local_datacurso_heatmap'), $rows['Chica']['participation']);
        $this->assertSame(get_string('nodata', 'local_datacurso_heatmap'), $rows['Chica']['reach']);
    }

    /**
     * Sixty subcategories are paged 20 at a time.
     */
    public function test_sixty_children_make_three_pages(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $parent = $gen->create_category();
        $this->insert_catsnap((int) $parent->id, rollup::zero());
        for ($i = 0; $i < 60; $i++) {
            $child = $gen->create_category(['parent' => $parent->id, 'name' => sprintf('Sub %02d', $i)]);
            $this->insert_catsnap((int) $child->id, rollup::zero());
        }
        $this->setAdminUser();

        $report = $this->create_report(institutional_categories::class, (int) $parent->id);
        $result = $this->report_rows($report, (int) $parent->id, [], '', $report->get_default_per_page());

        $this->assertSame(20, $report->get_default_per_page());
        $this->assertSame(60, $result['total']);
        $this->assertCount(20, $result['rows']);
        $this->assertSame('Sub 00', strip_tags($result['rows'][0]['name']));
    }

    /**
     * An aggregable window payload.
     *
     * @param int $pop Population.
     * @param int $active Active users.
     * @return array
     */
    private static function agg(int $pop, int $active): array {
        return [
            'status' => 'active', 'population' => $pop, 'activeusers' => $active,
            'reachpct' => round($active / $pop * 100, 1), 'trackablecms' => 4, 'coldcount' => 1,
            'cold' => [], 'bymod' => ['page' => ['cms' => 4, 'cold' => 1]],
        ];
    }

    /**
     * Insert one catsnap row the way the rollup writes it.
     *
     * @param int $categoryid Category id.
     * @param array $data Payload data.
     * @return void
     */
    private function insert_catsnap(int $categoryid, array $data): void {
        global $DB;
        $DB->insert_record('local_datacurso_heatmap_catsnap', (object) [
            'categoryid' => $categoryid, 'viewkey' => rollup::VIEWKEY,
            'variant' => \core_date::get_server_timezone_object()->getName(),
            'windowstart' => 0, 'windowend' => 1, 'settingshash' => 'x',
            'payload' => \local_datacurso_heatmap\local\snapshot::encode($data), 'builtat' => time(), 'lastviewed' => time(),
        ]);
    }
}
