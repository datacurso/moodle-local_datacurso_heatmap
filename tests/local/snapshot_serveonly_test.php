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
 * Report export: {@see snapshot::set_serveonly()} must never let a MISSING view be
 * computed inline, however short the window, and must still queue exactly one adhoc rebuild.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\snapshot
 */
final class snapshot_serveonly_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        snapshot::reset_request_state();
        course_revision::reset_cache();
    }

    /**
     * A course with one enrolled student and a minimum group size of one: the snapshot layer never
     * serves a stored row of a course that is under the minimum group size today.
     *
     * @return \stdClass Course record.
     */
    private function course_with_students(): \stdClass {
        $this->resetAfterTest();
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->create_and_enrol($course, 'student');
        \local_datacurso_heatmap\local\population::reset_cache();
        return $course;
    }

    /**
     * Resolve the last 30 days window for a course.
     *
     * @param \stdClass $course Course record.
     * @return array
     */
    private function last30_window(\stdClass $course): array {
        return viewkey::window($course, 'last30', \core_date::get_user_timezone_object());
    }

    /**
     * A MISSING view under serve-only mode never invokes $compute, even for a 1-day window.
     *
     * Case: MDL-INT-011.
     */
    public function test_missing_under_serveonly_never_computes_inline(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->course_with_students();
        $window = $this->last30_window($course);

        snapshot::set_serveonly(true);

        $calls = 0;
        $this->expectException(snapshot_pending::class);
        try {
            snapshot::fetch('matrix', $course, $window['start'], $window['end'], 0, function () use (&$calls) {
                $calls++;
                return ['population' => 1, 'suppressed' => false, 'metrics' => []];
            });
        } finally {
            $this->assertSame(0, $calls, 'serve-only must never invoke $compute inline');
            $this->assertSame(0, snapshot::computecount());
            $this->assertCount(
                1,
                $DB->get_records('task_adhoc', ['classname' => '\\local_datacurso_heatmap\\task\\snapshot_build_adhoc']),
            );
        }
    }

    /**
     * The exact same MISSING window computes inline as normal when serve-only is off.
     */
    public function test_missing_without_serveonly_still_computes_inline(): void {
        $this->resetAfterTest();
        $course = $this->course_with_students();
        $window = $this->last30_window($course);

        $calls = 0;
        $result = snapshot::fetch('matrix', $course, $window['start'], $window['end'], 0, function () use (&$calls) {
            $calls++;
            return ['population' => 1, 'suppressed' => false, 'metrics' => []];
        });

        $this->assertSame(1, $calls);
        $this->assertSame(1, snapshot::computecount());
        $this->assertSame(1, $result['population']);
    }

    /**
     * reset_request_state() clears serve-only mode for the next request.
     */
    public function test_reset_request_state_clears_serveonly(): void {
        $this->resetAfterTest();
        $course = $this->course_with_students();
        $window = $this->last30_window($course);

        snapshot::set_serveonly(true);
        $this->assertTrue(snapshot::serveonly());
        snapshot::reset_request_state();
        $this->assertFalse(snapshot::serveonly());

        $calls = 0;
        snapshot::fetch('matrix', $course, $window['start'], $window['end'], 0, function () use (&$calls) {
            $calls++;
            return ['population' => 1, 'suppressed' => false, 'metrics' => []];
        });
        $this->assertSame(1, $calls, 'serve-only must not leak into the next request');
    }

    /**
     * A STALE row is still served (with its rebuild queued) under serve-only, same as normal.
     *
     * Case: MDL-INT-011.
     */
    public function test_stale_row_still_served_under_serveonly(): void {
        $this->resetAfterTest();
        $course = $this->course_with_students();
        $window = $this->last30_window($course);

        snapshot::fetch(
            'matrix',
            $course,
            $window['start'],
            $window['end'],
            0,
            fn() => ['population' => 1, 'suppressed' => false, 'metrics' => []]
        );
        course_revision::bump([$course->id]);
        snapshot::reset_request_state();
        snapshot::set_serveonly(true);

        $calls = 0;
        $result = snapshot::fetch('matrix', $course, $window['start'], $window['end'], 0, function () use (&$calls) {
            $calls++;
            return ['population' => 9, 'suppressed' => false, 'metrics' => []];
        });

        $this->assertSame(0, $calls, 'a stale row must be served as-is, never recomputed inline');
        $this->assertSame(1, $result['population']);
    }
}
