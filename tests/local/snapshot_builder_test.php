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
 * Snapshot bundle builder + bounded cron prebuild stage (design: snapshot_builder.php).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\snapshot_builder
 */
final class snapshot_builder_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        snapshot::reset_request_state();
        course_revision::reset_cache();
        report::reset_request_cache();
    }

    /**
     * build_course() persists every bundle key: 4 matrix, 3 findings, calgrid, caltrend, cohortmeta.
     */
    public function test_build_course_persists_every_bundle_key(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        course_revision::touch_viewed($course->id);

        $ok = snapshot_builder::build_course($course, new \DateTimeZone('UTC'));

        $this->assertTrue($ok);
        $rows = $DB->get_records('local_datacurso_heatmap_snap', ['courseid' => $course->id], '', 'viewkey');
        $keys = array_keys($rows);
        foreach (
            ['matrix:start180', 'matrix:last30', 'matrix:last7', 'matrix:prev30',
                  'findings:start180', 'findings:last30', 'findings:last7',
                  'calgrid:last30', 'caltrend:last30', 'cohortmeta:-'] as $expected
        ) {
            $this->assertContains($expected, $keys, "missing bundle key $expected");
        }
        $this->assertCount(10, $rows);
    }

    /**
     * A built row's payload is byte-identical to what the kill-switch (uncached) path computes.
     *
     * Case: MDL-INT-011.
     */
    public function test_built_payload_matches_kill_switch_compute_equivalence(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $timezone = new \DateTimeZone('UTC');

        snapshot_builder::build_course($course, $timezone);
        $row = $DB->get_record('local_datacurso_heatmap_snap', ['courseid' => $course->id, 'viewkey' => 'matrix:last30']);
        $stored = json_decode($row->payload, true)['data'];

        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');
        snapshot::reset_request_state();
        $window = viewkey::window($course, 'last30', $timezone);

        // The row holds the whole {all,high,risk} bundle (design: "Cohort dimension"); each slice
        // must equal what the legacy per-cohort path computes (spec/Preserved invariants).
        $this->assertSame(['all', 'high', 'risk'], array_keys($stored));
        foreach (['all', 'high', 'risk'] as $cohort) {
            report::reset_request_cache();
            $direct = report::matrix($course, $window['start'], $window['end'], 0, $cohort);
            $this->assertSame($direct, $stored[$cohort], "cohort $cohort must match the legacy path");
        }
    }

    /**
     * Equivalence also holds with real enrolled students, activity and a course grade split.
     */
    public function test_built_bundle_matches_legacy_with_real_cohorts(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/gradelib.php');
        $this->resetAfterTest();
        set_config('mincohortsize', 2, 'local_datacurso_heatmap');
        $timezone = new \DateTimeZone('UTC');
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $page = $generator->create_module('page', ['course' => $course->id]);
        $item = \grade_item::fetch_course_item($course->id);
        $window = viewkey::window($course, 'last30', $timezone);
        $day = $window['end'] - DAYSECS - (($window['end'] - DAYSECS) % DAYSECS);
        $grades = [95, 90, 85, 20, 10, 50];
        foreach ($grades as $index => $grade) {
            $user = $generator->create_user();
            $generator->enrol_user($user->id, $course->id, 'student');
            $DB->insert_record('grade_grades', (object) [
                'itemid' => $item->id, 'userid' => $user->id, 'finalgrade' => $grade,
                'timecreated' => time(), 'timemodified' => time(),
            ]);
            $DB->insert_record('local_datacurso_heatmap_daily', (object) [
                'courseid' => $course->id, 'cmid' => $page->cmid, 'userid' => $user->id, 'day' => $day,
                'clicks' => $index + 1, 'seconds' => 10 * ($index + 1), 'maxscroll' => 50, 'views' => 1,
                'rageclicks' => 0, 'deadclicks' => $index % 2, 'timemodified' => time(),
            ]);
        }
        population::reset_cache();

        snapshot_builder::build_course($course, $timezone);
        $row = $DB->get_record('local_datacurso_heatmap_snap', ['courseid' => $course->id, 'viewkey' => 'matrix:last30']);
        $stored = json_decode($row->payload, true)['data'];

        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');
        snapshot::reset_request_state();
        foreach (['all', 'high', 'risk'] as $cohort) {
            report::reset_request_cache();
            $direct = report::matrix($course, $window['start'], $window['end'], 0, $cohort);
            $this->assertSame($direct, $stored[$cohort], "cohort $cohort must match the legacy path");
        }
        $this->assertNotEmpty($stored['all']['metrics']);
    }

    /**
     * After a build, every cohort's report::matrix() read is served from the row: zero computes.
     */
    public function test_built_row_serves_every_cohort_without_computing(): void {
        $this->resetAfterTest();
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->create_and_enrol($course, 'student');
        population::reset_cache();
        snapshot_builder::build_course($course, \core_date::get_user_timezone_object());
        snapshot::reset_request_state();
        course_revision::reset_cache();

        $window = viewkey::window($course, 'last30', \core_date::get_user_timezone_object());
        foreach (['all', 'high', 'risk'] as $cohort) {
            report::matrix($course, $window['start'], $window['end'], 0, $cohort);
        }

        $this->assertSame(0, snapshot::computecount());
    }

    /**
     * A calgrid row stores the raw hourly payload, never a rendered (timezone-bound) grid.
     */
    public function test_calgrid_row_stores_raw_hours_not_a_grid(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        population::reset_cache();

        snapshot_builder::build_course($course, new \DateTimeZone('UTC'));

        $row = $DB->get_record('local_datacurso_heatmap_snap', ['courseid' => $course->id, 'viewkey' => 'calgrid:last30']);
        $data = json_decode($row->payload, true)['data'];
        $this->assertArrayHasKey('hours', $data);
        $this->assertArrayNotHasKey('grid', $data);
    }

    /**
     * With every compute slot busy, build_course() yields (it holds one slot for the bundle).
     */
    public function test_build_course_yields_when_no_slot_is_free(): void {
        global $DB, $CFG;
        $this->resetAfterTest();
        set_config('computeslots', 1, 'local_datacurso_heatmap');
        // The mysql/mariadb lock factory's GET_LOCK() is reentrant for the SAME connection: a fresh
        // factory instance (compute_guard's own) would silently re-acquire a slot THIS test already
        // holds. Force the row-based factory so the simulated busy slot is a real mutex.
        $CFG->lock_factory = '\core\lock\db_record_lock_factory';
        $course = $this->getDataGenerator()->create_course();
        $held = \core\lock\lock_config::get_lock_factory('local_datacurso_heatmap')->get_lock('computeslot_0', 0);
        $this->assertNotFalse($held);

        try {
            $this->assertFalse(snapshot_builder::build_course($course, new \DateTimeZone('UTC')));
        } finally {
            $held->release();
        }
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $course->id]));
    }

    /**
     * build_course() returns false (does nothing) when another build already holds the lock.
     */
    public function test_build_course_yields_to_an_existing_lock(): void {
        global $DB, $CFG;
        $this->resetAfterTest();
        // See test_build_course_yields_when_no_slot_is_free(): force a non-reentrant lock factory
        // so the simulated "another build already holds this course's lock" is a real mutex.
        $CFG->lock_factory = '\core\lock\db_record_lock_factory';
        $course = $this->getDataGenerator()->create_course();

        $factory = \core\lock\lock_config::get_lock_factory('local_datacurso_heatmap');
        $held = $factory->get_lock('snapc_' . $course->id, 0);
        $this->assertNotFalse($held);

        $ok = snapshot_builder::build_course($course, new \DateTimeZone('UTC'));

        $this->assertFalse($ok);
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $course->id]));
        $held->release();
    }

    /**
     * run_stage() only prebuilds courses viewed within the keepdays window (the prebuild gate).
     *
     * Case: MDL-INT-011.
     */
    public function test_run_stage_skips_courses_not_recently_viewed(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('snapshotkeepdays', 14, 'local_datacurso_heatmap');
        $viewed = $this->getDataGenerator()->create_course();
        $unviewed = $this->getDataGenerator()->create_course();
        course_revision::bump([$viewed->id, $unviewed->id]);
        course_revision::touch_viewed($viewed->id);
        // Note: $unviewed has datarev/dirty but no lastviewed at all: never a prebuild candidate.

        $built = snapshot_builder::run_stage(time() + 60);

        $this->assertSame(1, $built);
        $this->assertGreaterThan(0, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $viewed->id]));
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $unviewed->id]));
    }

    /**
     * Availability: run_stage() never prebuilds a course disabled after it was last viewed.
     *
     * Case: MDL-INT-012.
     */
    public function test_run_stage_skips_disabled_course(): void {
        global $DB;
        $this->resetAfterTest();
        $disabled = $this->getDataGenerator()->create_course();
        $enabled = $this->getDataGenerator()->create_course();
        course_revision::bump([$disabled->id, $enabled->id]);
        course_revision::touch_viewed($disabled->id);
        course_revision::touch_viewed($enabled->id);
        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', (string) $disabled->id, 'local_datacurso_heatmap');
        availability::reset_cache();

        $built = snapshot_builder::run_stage(time() + 60);

        $this->assertSame(1, $built);
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $disabled->id]));
        $this->assertGreaterThan(0, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $enabled->id]));
    }

    /**
     * run_stage() stops starting new courses once the deadline has already passed.
     *
     * Case: MDL-INT-011.
     */
    public function test_run_stage_stops_at_deadline(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        course_revision::bump([$course->id]);
        course_revision::touch_viewed($course->id);

        $built = snapshot_builder::run_stage(time() - 1);

        $this->assertSame(0, $built);
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $course->id]));
    }

    /**
     * cleanup purges custom-range rows older than 1 day.
     */
    public function test_run_stage_cleans_up_old_custom_rows(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $DB->insert_record('local_datacurso_heatmap_snap', (object) [
            'courseid' => $course->id, 'groupid' => 0, 'viewkey' => 'matrix:c:20260101-20260105',
            'variant' => 'UTC', 'windowstart' => 0, 'windowend' => 1, 'datarev' => 0, 'cacherev' => 0,
            'settingshash' => 'x', 'payload' => '{}', 'builtat' => time() - (2 * DAYSECS),
        ]);

        snapshot_builder::run_stage(time() + 60);

        $this->assertSame(0, $DB->count_records(
            'local_datacurso_heatmap_snap',
            ['courseid' => $course->id, 'viewkey' => 'matrix:c:20260101-20260105']
        ));
    }

    /**
     * cleanup removes every row of a course unviewed for 2x keepdays.
     *
     * Case: MDL-INT-011.
     */
    public function test_run_stage_cleans_up_rows_of_long_unviewed_courses(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('snapshotkeepdays', 14, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course();
        course_revision::bump([$course->id]);
        $DB->set_field('local_datacurso_heatmap_crev', 'lastviewed', time() - (30 * DAYSECS), ['courseid' => $course->id]);
        $DB->insert_record('local_datacurso_heatmap_snap', (object) [
            'courseid' => $course->id, 'groupid' => 0, 'viewkey' => 'matrix:last30',
            'variant' => 'UTC', 'windowstart' => 0, 'windowend' => 1, 'datarev' => 0, 'cacherev' => 0,
            'settingshash' => 'x', 'payload' => '{}', 'builtat' => time(),
        ]);

        snapshot_builder::run_stage(time() + 60);

        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $course->id]));
    }

    /**
     * Institutional view (scenario "inst rows survive"): the teacher-view purge of a long-unviewed
     * course keeps its inst rows, which the institutional build owns and purges itself.
     */
    public function test_cleanup_keeps_institutional_rows(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('snapshotkeepdays', 14, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course();
        course_revision::bump([$course->id]);
        $DB->set_field('local_datacurso_heatmap_crev', 'lastviewed', time() - (30 * DAYSECS), ['courseid' => $course->id]);
        foreach (['matrix:last30', 'inst:last30', 'inst:prev30'] as $viewkey) {
            $DB->insert_record('local_datacurso_heatmap_snap', (object) [
                'courseid' => $course->id, 'groupid' => 0, 'viewkey' => $viewkey,
                'variant' => 'UTC', 'windowstart' => 0, 'windowend' => 1, 'datarev' => 0, 'cacherev' => 0,
                'settingshash' => 'x', 'payload' => '{}', 'builtat' => time(),
            ]);
        }

        snapshot_builder::run_stage(time() + 60);

        $left = $DB->get_fieldset_select('local_datacurso_heatmap_snap', 'viewkey', 'courseid = :c', ['c' => $course->id]);
        sort($left);
        $this->assertSame(['inst:last30', 'inst:prev30'], $left);
    }

    // Section: build_single_key(): shared single-key rebuild (fix/pending-inline extracted this out of
    // snapshot_build_adhoc so snapshot::status() can reuse the exact same rebuild inline on-request).

    /**
     * A malformed/missing viewkey is a clean no-op: false, nothing persisted.
     */
    public function test_build_single_key_without_a_viewkey_is_a_noop(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();

        $result = snapshot_builder::build_single_key($course, 0, new \DateTimeZone('UTC'), null, 'en');

        $this->assertFalse($result);
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $course->id]));
    }

    /**
     * A valid key with a free slot is computed and persisted, returning true.
     */
    public function test_build_single_key_persists_and_returns_true(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();

        $result = snapshot_builder::build_single_key($course, 0, new \DateTimeZone('UTC'), 'matrix:last30', 'en');

        $this->assertTrue($result);
        $this->assertSame(1, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $course->id]));
    }

    /**
     * With every compute slot busy, build_single_key() returns null (the caller decides what to do).
     */
    public function test_build_single_key_returns_null_when_no_slot_is_free(): void {
        global $DB, $CFG;
        $this->resetAfterTest();
        set_config('computeslots', 1, 'local_datacurso_heatmap');
        $CFG->lock_factory = '\core\lock\db_record_lock_factory';
        $course = $this->getDataGenerator()->create_course();
        $held = \core\lock\lock_config::get_lock_factory('local_datacurso_heatmap')->get_lock('computeslot_0', 0);
        $this->assertNotFalse($held);

        try {
            $result = snapshot_builder::build_single_key($course, 0, new \DateTimeZone('UTC'), 'matrix:last30', 'en');
        } finally {
            $held->release();
        }

        $this->assertNull($result);
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $course->id]));
    }
}
