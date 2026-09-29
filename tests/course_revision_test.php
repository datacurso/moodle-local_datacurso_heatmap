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
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle. If not, see <http://www.gnu.org/licenses/>.

namespace local_datacurso_heatmap\local;

defined('MOODLE_INTERNAL') || die();

/**
 * Per-course revision and dirty-tracking (design/New classes: course_revision).
 *
 * Runs only once the 2026092900 savepoint has created `local_datacurso_heatmap_crev` (Phase B/C of
 * this change); every production method degrades to a safe no-op before that, exercised instead by
 * {@see \local_datacurso_heatmap\local\snapshot_test}'s kill-switch/pre-bump scenarios.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\course_revision
 */
final class course_revision_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        course_revision::reset_cache();
    }

    /** bump() inserts a fresh row at datarev=1 the first time, then increments on every call after. */
    public function test_bump_inserts_then_increments(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();

        course_revision::bump([$course->id]);
        $this->assertSame(1, course_revision::get($course->id)->datarev);

        course_revision::bump([$course->id]);
        course_revision::bump([$course->id]);
        $this->assertSame(3, course_revision::get($course->id)->datarev);
    }

    /** bump() only touches the courses it was given, never a sibling course. */
    public function test_bump_only_touches_given_courses(): void {
        $this->resetAfterTest();
        $coursea = $this->getDataGenerator()->create_course();
        $courseb = $this->getDataGenerator()->create_course();

        course_revision::bump([$coursea->id]);

        $this->assertSame(1, course_revision::get($coursea->id)->datarev);
        $this->assertSame(0, course_revision::get($courseb->id)->datarev);
    }

    /** clear_dirty_if() clears dirty/lastbuilt only when the datarev it read is still current. */
    public function test_clear_dirty_if_compare_and_clear_race(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        course_revision::bump([$course->id]);
        $readdatarev = course_revision::get($course->id)->datarev;

        // A concurrent merge bumps the course again before the builder finishes.
        course_revision::bump([$course->id]);

        course_revision::clear_dirty_if($course->id, $readdatarev);

        $row = course_revision::get($course->id);
        $this->assertSame(1, (int) $row->dirty, 'stale clear must not win the race');

        // Clearing against the CURRENT datarev succeeds.
        course_revision::clear_dirty_if($course->id, $row->datarev);
        $this->assertSame(0, (int) course_revision::get($course->id)->dirty);
    }

    /** touch_viewed() writes lastviewed once, then throttles a second call within the same hour. */
    public function test_touch_viewed_throttles_to_once_per_hour(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();

        course_revision::touch_viewed($course->id);
        $first = course_revision::get($course->id)->lastviewed;
        $this->assertGreaterThan(0, $first);

        global $DB;
        // Force the stored lastviewed far enough in the past to prove throttling reads the STORED
        // value (not merely "always allow the very first write in a test run").
        $DB->set_field('local_datacurso_heatmap_crev', 'lastviewed', time() - 10, ['courseid' => $course->id]);
        course_revision::reset_cache();
        $before = course_revision::get($course->id)->lastviewed;

        course_revision::touch_viewed($course->id);

        course_revision::reset_cache();
        $this->assertSame($before, course_revision::get($course->id)->lastviewed, 'second call within the hour must be throttled');
    }

    /** A grade change flips the fingerprint and bumps datarev; no change leaves it untouched. */
    public function test_sync_grade_fingerprints_bumps_only_on_actual_grade_change(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $courseitem = \grade_item::fetch_course_item($course->id);
        $courseitem->update_final_grade($student->id, 70, 'test');

        course_revision::sync_grade_fingerprints([$course->id]);
        $afterfirst = course_revision::get($course->id)->datarev;
        $this->assertGreaterThan(0, $afterfirst, 'first sync always establishes a baseline fingerprint');

        // No change: re-running must NOT bump again.
        course_revision::reset_cache();
        course_revision::sync_grade_fingerprints([$course->id]);
        $this->assertSame($afterfirst, course_revision::get($course->id)->datarev);

        // A real grade change: must bump. The fingerprint is sha1(..., MAX(gg.timemodified), ...)
        // (design/Grade dirtiness), second-resolution: without waiting for the clock to tick, this
        // update can land in the SAME second as the first one above and be indistinguishable from
        // "no change" even though the grade value itself changed.
        $this->waitForSecond();
        $courseitem->update_final_grade($student->id, 40, 'test');
        course_revision::reset_cache();
        course_revision::sync_grade_fingerprints([$course->id]);
        $this->assertGreaterThan($afterfirst, course_revision::get($course->id)->datarev);
    }

    /** get() on a course never written returns an always-dirty, datarev=0 default, never a fatal. */
    public function test_get_unknown_course_returns_dirty_default(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();

        $row = course_revision::get($course->id);

        $this->assertSame(0, $row->datarev);
        $this->assertSame(1, (int) $row->dirty);
    }
}
