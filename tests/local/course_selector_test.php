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

namespace local_datacurso_heatmap\local;

/**
 * Course/category selection matching shared by availability and the consent scope.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\course_selector
 */
final class course_selector_test extends \advanced_testcase {
    /**
     * A listed course matches; an unlisted course in an unselected category does not.
     *
     * @return void
     */
    public function test_matches_a_listed_course(): void {
        $this->resetAfterTest();
        $listed = $this->getDataGenerator()->create_course();
        $other = $this->getDataGenerator()->create_course();

        $this->assertTrue(course_selector::matches((int) $listed->id, (int) $listed->category, [(int) $listed->id], []));
        $this->assertFalse(course_selector::matches((int) $other->id, (int) $other->category, [(int) $listed->id], []));
    }

    /**
     * A selected category matches its own courses and the courses of its subcategories, never a sibling's.
     *
     * @return void
     */
    public function test_matches_courses_on_the_category_path(): void {
        $this->resetAfterTest();
        $parent = $this->getDataGenerator()->create_category();
        $child = $this->getDataGenerator()->create_category(['parent' => $parent->id]);
        $sibling = $this->getDataGenerator()->create_category();

        $this->assertTrue(course_selector::matches(999, (int) $parent->id, [], [(int) $parent->id]));
        $this->assertTrue(course_selector::matches(999, (int) $child->id, [], [(int) $parent->id]));
        $this->assertFalse(course_selector::matches(999, (int) $sibling->id, [], [(int) $parent->id]));
        $this->assertFalse(course_selector::matches(999, (int) $parent->id, [], [(int) $child->id]));
    }

    /**
     * The category path of a missing category is empty.
     *
     * @return void
     */
    public function test_category_path_of_a_missing_category_is_empty(): void {
        $this->resetAfterTest();
        $parent = $this->getDataGenerator()->create_category();
        $child = $this->getDataGenerator()->create_category(['parent' => $parent->id]);

        $this->assertSame([(int) $parent->id, (int) $child->id], course_selector::category_path_ids((int) $child->id));
        $this->assertSame([], course_selector::category_path_ids(0));
        $this->assertSame([], course_selector::category_path_ids((int) $child->id + 1000));
    }

    /**
     * The SQL fragment selects exactly the courses the PHP check matches.
     *
     * @dataProvider selection_provider
     * @param bool $usecourses Whether a course is listed.
     * @param bool $usecategories Whether a category is selected.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('selection_provider')]
    public function test_sql_and_php_parity(bool $usecourses, bool $usecategories): void {
        global $DB;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $parent = $generator->create_category();
        $child = $generator->create_category(['parent' => $parent->id]);
        $sibling = $generator->create_category();
        $courses = [
            $generator->create_course(['category' => $parent->id]),
            $generator->create_course(['category' => $child->id]),
            $generator->create_course(['category' => $sibling->id]),
            $generator->create_course(['category' => $sibling->id]),
        ];
        $courseids = $usecourses ? [(int) $courses[3]->id] : [];
        $categoryids = $usecategories ? [(int) $parent->id] : [];

        $php = [];
        foreach ($courses as $course) {
            if (course_selector::matches((int) $course->id, (int) $course->category, $courseids, $categoryids)) {
                $php[] = (int) $course->id;
            }
        }
        [$sql, $params] = course_selector::sql_match('c.id', $courseids, $categoryids, 'tcs');
        [$insql, $inparams] = $DB->get_in_or_equal(array_column($courses, 'id'), SQL_PARAMS_NAMED, 'tcsall');
        $matched = array_map('intval', $DB->get_fieldset_sql(
            "SELECT c.id FROM {course} c WHERE c.id $insql AND $sql ORDER BY c.id",
            $inparams + $params
        ));

        $this->assertSame($php, $matched);
        // The listed course sits in the sibling category; the selected category holds two courses.
        $this->assertCount(($usecourses ? 1 : 0) + ($usecategories ? 2 : 0), $matched);
    }

    /**
     * Every combination of listed courses and selected categories.
     *
     * @return array
     */
    public static function selection_provider(): array {
        return [
            'nothing selected' => [false, false],
            'one course' => [true, false],
            'one category with a subcategory' => [false, true],
            'both' => [true, true],
        ];
    }
}
