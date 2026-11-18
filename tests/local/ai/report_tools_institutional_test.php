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

use local_datacurso_heatmap\local\institutional\rollup;
use local_datacurso_heatmap\local\snapshot;

/**
 * The institutional view for the AI: same figures as the page, courses by name, no ranking.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\ai\institutional_tool
 * @covers \local_datacurso_heatmap\local\ai\report_tools
 */
final class report_tools_institutional_test extends \advanced_testcase {
    /**
     * Create one course with both institutional rows persisted.
     *
     * @param int $categoryid Category id.
     * @param string $name Course full name.
     * @param int $population Trackable population.
     * @param int $active Active students.
     * @return \stdClass
     */
    private function seed_course(int $categoryid, string $name, int $population, int $active): \stdClass {
        $course = $this->getDataGenerator()->create_course(['category' => $categoryid, 'fullname' => $name]);
        $payload = [
            'status' => 'active', 'population' => $population, 'activeusers' => $active,
            'reachpct' => round($active / $population * 100, 1), 'trackablecms' => 4, 'coldcount' => 1,
            'cold' => [], 'bymod' => ['page' => ['cms' => 4, 'cold' => 1]],
        ];
        $timezone = \core_date::get_server_timezone_object()->getName();
        foreach (['inst:last30', 'inst:prev30'] as $key) {
            snapshot::persist((int) $course->id, 0, $key, $timezone, 0, 1, 0, 0, 'x', $payload);
        }
        return $course;
    }

    /**
     * A category with three courses, one of them under the minimum group size, already built.
     *
     * @return \core_course_category Category.
     */
    private function built_category(): \core_course_category {
        $this->resetAfterTest();
        set_config('aiinstitutionalenabled', 1, 'local_datacurso_heatmap');
        set_config('mincohortsize', 5, 'local_datacurso_heatmap');
        $category = $this->getDataGenerator()->create_category();
        $this->seed_course((int) $category->id, 'Zoology', 20, 15);
        $this->seed_course((int) $category->id, 'Algebra', 10, 2);
        $this->seed_course((int) $category->id, 'Botany', 3, 3);
        set_config('mincohortsize', 4, 'local_datacurso_heatmap');
        rollup::fold_category((int) $category->id, \core_date::get_server_timezone_object());
        set_config('mincohortsize', 5, 'local_datacurso_heatmap');
        return $category;
    }

    public function test_summary_lists_courses_by_name_with_numbers_only_above_the_minimum(): void {
        $category = $this->built_category();
        $this->setAdminUser();

        $answer = report_tools::institutional_summary((int) $category->id);

        $this->assertTrue($answer['enabled']);
        $this->assertFalse($answer['pending']);
        $this->assertSame(['pending' => false], $answer['meta'], 'A ready answer tells the assistant not to ask again.');
        $names = array_column($answer['courses'], 'name');
        $this->assertSame(['Algebra', 'Botany', 'Zoology'], $names, 'Courses are listed by name, never by a number.');
        $botany = $answer['courses'][1];
        $this->assertNull($botany['population']);
        $this->assertNull($botany['reachpct']);
        $this->assertSame(20, $answer['courses'][2]['population']);
        $this->assertSame(3, $answer['coursestotal']);
        $this->assertFalse($answer['truncated']);
        $this->assertNotNull($answer['kpis']['participationpct']);
        $statuses = array_column($answer['statuscounts'], 'courses', 'status');
        $this->assertSame(3, $statuses['active']);
        $this->assertSame([['type' => 'page', 'activities' => 12, 'cold' => 3]], $answer['coldbymodule']);
    }

    public function test_summary_needs_the_capability_and_the_institutional_setting(): void {
        $category = $this->built_category();
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        try {
            report_tools::institutional_summary((int) $category->id);
            $this->fail('Without viewinstitutional the category is refused.');
        } catch (\required_capability_exception $exception) {
            $this->assertSame('nopermissions', $exception->errorcode);
        }

        $managerrole = (int) \core\di::get(\moodle_database::class)->get_field('role', 'id', ['shortname' => 'manager']);
        role_assign($managerrole, $user->id, \context_coursecat::instance((int) $category->id));
        set_config('aiinstitutionalenabled', 0, 'local_datacurso_heatmap');
        set_config('aicourseenabled', 1, 'local_datacurso_heatmap');
        $this->expectExceptionMessage(get_string('ai:disabled', 'local_datacurso_heatmap'));
        report_tools::institutional_summary((int) $category->id);
    }

    public function test_summary_of_a_category_not_built_yet_is_pending(): void {
        $this->resetAfterTest();
        $category = $this->getDataGenerator()->create_category();
        $this->setAdminUser();

        $answer = report_tools::institutional_summary((int) $category->id);

        $this->assertTrue($answer['pending']);
        $this->assertSame(['pending' => true], $answer['meta'], 'The assistant retries on meta.pending, as for the course tools.');
        $this->assertContains('pending', $answer['notices']);
        $this->assertSame([], $answer['courses']);
        $this->assertNull($answer['kpis']['participationpct']);
    }

    public function test_summary_says_when_the_institutional_view_is_off(): void {
        $category = $this->built_category();
        set_config('institutionalenabled', 0, 'local_datacurso_heatmap');
        $this->setAdminUser();

        $answer = report_tools::institutional_summary((int) $category->id);

        $this->assertFalse($answer['enabled']);
        $this->assertSame(['pending' => false], $answer['meta'], 'A disabled view is not worth asking again.');
        $this->assertContains('disabled', $answer['notices']);
        $this->assertSame([], $answer['courses']);
    }
}
