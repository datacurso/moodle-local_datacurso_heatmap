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
 * Trackable population: enrolled `track` holders minus `viewreport` holders, memoized.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\population
 */
final class population_test extends \advanced_testcase {
    /**
     * {@see population::$cache} is a process-lifetime static cache, keyed only by "courseid:
     * groupid", with no natural per-test invalidation (in production it is reset once per
     * {@see \local_datacurso_heatmap\local\aggregator::run()}; every other caller — this test class
     * and {@see \local_datacurso_heatmap\local\report}'s direct callers — relies on courseids never
     * repeating). Moodle's PHPUnit framework deliberately resets each table's auto_increment to a
     * deterministic per-test baseline, so two different tests' "first course created" can end up
     * with the exact same numeric id, and a stale cache entry from an earlier test would otherwise
     * leak into this one. Clearing it here, outside any single test's control, is what
     * resetAfterTest()'s own DB rollback does NOT cover (this cache lives in PHP memory, not the
     * database).
     */
    protected function setUp(): void {
        parent::setUp();
        population::reset_cache();
    }

    /**
     * An enrolled student (holder of the default `track` capability) is trackable.
     *
     * Case: MDL-INT-008.
     */
    public function test_trackable_userids_includes_enrolled_student(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');

        $trackable = population::trackable_userids($course->id);

        $this->assertContains((int) $student->id, $trackable);
    }

    /**
     * A teacher/manager is excluded even if a misconfigured role grants them `track` directly:
     * holding `viewreport` always disqualifies someone from the trackable population.
     *
     * Case: MDL-INT-008.
     * Case: MDL-INT-007.
     */
    public function test_trackable_userids_excludes_viewreport_holder_even_if_track_granted(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');

        $context = \context_course::instance($course->id);
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability('local/datacurso_heatmap:track', CAP_ALLOW, $roleid, $context->id, true);
        $context->mark_dirty();
        accesslib_clear_all_caches_for_unit_testing();

        $trackable = population::trackable_userids($course->id);

        $this->assertNotContains((int) $teacher->id, $trackable);
    }

    /**
     * A student with no override never appears, matching the capability's own archetypes.
     *
     * Case: MDL-INT-008.
     */
    public function test_trackable_userids_excludes_teacher_by_default_archetype(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');

        $trackable = population::trackable_userids($course->id);

        $this->assertSame([], $trackable);
    }

    /**
     * The result is memoized per (courseid, groupid) until reset_cache() is called.
     */
    public function test_trackable_userids_memoizes_and_reset_clears_cache(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');

        $first = population::trackable_userids($course->id);
        $this->assertContains((int) $student->id, $first);

        // Remove the enrolment without resetting the cache: the memoized result must not change yet.
        // The rows are deleted directly because the unenrolment events reset the cache on purpose
        // (observer::enrolment_changed()), and this test is about the memoization alone.
        global $DB;
        $instanceids = array_keys(enrol_get_instances($course->id, true));
        $DB->delete_records_list('user_enrolments', 'enrolid', $instanceids);
        $DB->delete_records('role_assignments', ['userid' => $student->id]);

        $stillcached = population::trackable_userids($course->id);
        $this->assertContains(
            (int) $student->id,
            $stillcached,
            'Memoized result must not reflect the unenrolment yet.'
        );

        population::reset_cache();
        $fresh = population::trackable_userids($course->id);
        $this->assertNotContains((int) $student->id, $fresh);
    }

    /**
     * raw/logstore telemetry can outlive the course it references (deletion never
     * retroactively cleans up a logstore row this plugin does not own, and the hourly-backfill
     * fix means the hourly stage can now reach years-old rows predating a course deletion). Before
     * the fix, {@see \context_course::instance()} threw `dml_missing_record_exception` for that
     * phantom courseid, which population::compute() left uncaught. A deleted course has no one
     * left to track, so `[]` is the correct, safe answer, not a fatal.
     */
    public function test_trackable_userids_returns_empty_for_deleted_course(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $deletedcourseid = $course->id;
        $this->assertTrue(delete_course($course, false));

        $trackable = population::trackable_userids($deletedcourseid);

        $this->assertSame([], $trackable);
    }
}
