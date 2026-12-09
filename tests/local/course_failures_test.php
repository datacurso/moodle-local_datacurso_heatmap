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
 * The store of the courses that failed to calculate.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\course_failures
 */
final class course_failures_test extends \advanced_testcase {
    /**
     * Recording the same failure twice counts two consecutive failures.
     */
    public function test_recording_twice_counts_two(): void {
        $this->resetAfterTest();
        course_failures::record_failure('inst', 7);
        course_failures::record_failure('inst', 7);

        $list = course_failures::list();
        $this->assertCount(1, $list);
        $this->assertSame(7, $list[0]['courseid']);
        $this->assertSame('inst', $list[0]['calc']);
        $this->assertSame(2, $list[0]['count']);
        $this->assertGreaterThan(0, $list[0]['lastfailed']);
    }

    /**
     * Clearing removes the entry of that calculation only.
     */
    public function test_clear_removes_only_that_calculation(): void {
        $this->resetAfterTest();
        course_failures::record_failure('inst', 7);
        course_failures::record_failure('snap', 7);
        course_failures::clear('inst', 7);

        $list = course_failures::list();
        $this->assertCount(1, $list);
        $this->assertSame('snap', $list[0]['calc']);
        course_failures::clear('snap', 7);
        $this->assertSame([], course_failures::list());
    }

    /**
     * Clearing a course that never failed is harmless.
     */
    public function test_clear_without_failure_is_a_noop(): void {
        $this->resetAfterTest();
        course_failures::clear('snap', 99);
        $this->assertSame([], course_failures::list());
    }

    /**
     * The newest failure comes first and the list is capped.
     */
    public function test_list_is_newest_first_and_capped(): void {
        $this->resetAfterTest();
        course_failures::record_failure('inst', 1);
        state::set('failat_inst_1', 1000);
        course_failures::record_failure('inst', 2);
        state::set('failat_inst_2', 3000);
        course_failures::record_failure('snap', 3);
        state::set('failat_snap_3', 2000);

        $this->assertSame([2, 3, 1], array_column(course_failures::list(), 'courseid'));
        $this->assertCount(2, course_failures::list(2));
    }

    /**
     * Deleting a course removes its failure entries, so they never fill the list.
     */
    public function test_deleting_a_course_clears_its_failures(): void {
        $this->resetAfterTest();
        $gone = $this->getDataGenerator()->create_course();
        $kept = $this->getDataGenerator()->create_course();
        foreach ([$gone, $kept] as $course) {
            course_failures::record_failure('inst', (int) $course->id);
            course_failures::record_failure('snap', (int) $course->id);
        }

        delete_course($gone, false);

        $this->assertSame([(int) $kept->id, (int) $kept->id], array_column(course_failures::list(), 'courseid'));
    }
}
