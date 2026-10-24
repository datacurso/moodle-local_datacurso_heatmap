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
 * {@see snapshot::status()}: the logic backing ajax/snapshot_status.php (design: "The logic lives
 * in snapshot::status() for testability" -- the ajax script itself is a thin
 * param-validate/capability-check/dispatch wrapper, exercised by
 * {@see \local_datacurso_heatmap\local\report_test} conventions for `group_filter()` denial and by
 * `plugin-qa` review of the endpoint's sesskey/capability/PARAM_* checks (A25).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\snapshot::status
 */
final class snapshot_status_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        snapshot::reset_request_state();
        course_revision::reset_cache();
    }

    /**
     * ready=true only once every requested key has a matching, fresh, just-built row.
     *
     * Case: MDL-UNIT-021.
     * Case: MDL-CTR-002.
     */
    public function test_ready_true_only_when_every_key_is_fresh_and_recent(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $timezone = new \DateTimeZone('UTC');
        $since = time();
        snapshot_builder::build_course($course, $timezone);

        $result = snapshot::status($course->id, 0, ['matrix:last30'], $since - 60, $timezone, 'en');

        $this->assertTrue($result['ready']);
        $this->assertSame(0, $result['retryafter']);
    }

    /**
     * A row built BEFORE the poll's own `since` is not "ready" yet, even though it is fresh.
     *
     * Case: MDL-UNIT-021.
     */
    public function test_ready_false_when_row_predates_since(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $timezone = new \DateTimeZone('UTC');
        snapshot_builder::build_course($course, $timezone);

        $result = snapshot::status($course->id, 0, ['matrix:last30'], time() + 3600, $timezone, 'en');

        $this->assertFalse($result['ready']);
        $this->assertSame(5, $result['retryafter']);
    }

    /**
     * A missing row (never built) is not ready.
     *
     * Case: MDL-UNIT-021.
     */
    public function test_ready_false_when_row_missing(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();

        $result = snapshot::status($course->id, 0, ['matrix:last90'], time() - 60, new \DateTimeZone('UTC'), 'en');

        $this->assertFalse($result['ready']);
    }

    /**
     * Several keys: ready only when ALL of them are; one missing key keeps the poll going.
     *
     * Case: MDL-UNIT-021.
     */
    public function test_ready_requires_every_key(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $timezone = new \DateTimeZone('UTC');
        $since = time() - 60;
        snapshot_builder::build_course($course, $timezone);

        $all = snapshot::status($course->id, 0, ['matrix:last30', 'findings:last30', 'cohortmeta:-'], $since, $timezone, 'en');
        $partial = snapshot::status($course->id, 0, ['matrix:last30', 'matrix:last90'], $since, $timezone, 'en');

        $this->assertSame(['success' => true, 'ready' => true, 'retryafter' => 0], $all);
        $this->assertSame(['success' => true, 'ready' => false, 'retryafter' => 5], $partial);
    }

    /**
     * A poll reads the freshness of every key in one query, without the payloads (R11): asking
     * about three fresh keys costs the same reads as asking about one.
     */
    public function test_poll_reads_do_not_grow_with_the_number_of_keys(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $timezone = new \DateTimeZone('UTC');
        $since = time() - 60;
        snapshot_builder::build_course($course, $timezone);
        snapshot::status($course->id, 0, ['matrix:last30'], $since, $timezone, 'en');

        $before = $DB->perf_get_reads();
        snapshot::status($course->id, 0, ['matrix:last30'], $since, $timezone, 'en');
        $one = $DB->perf_get_reads() - $before;
        $before = $DB->perf_get_reads();
        $result = snapshot::status($course->id, 0, ['matrix:last30', 'findings:last30', 'cohortmeta:-'], $since, $timezone, 'en');
        $three = $DB->perf_get_reads() - $before;

        $this->assertTrue($result['ready']);
        $this->assertSame($one, $three);
    }

    /**
     * A datarev bump after the build makes the row not-ready again (it is stale now).
     *
     * Case: MDL-UNIT-021.
     */
    public function test_ready_false_after_datarev_bump(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $timezone = new \DateTimeZone('UTC');
        snapshot_builder::build_course($course, $timezone);
        course_revision::bump([$course->id]);

        $result = snapshot::status($course->id, 0, ['matrix:last30'], time() - 60, $timezone, 'en');

        $this->assertFalse($result['ready']);
    }

    /**
     * With the snapshot layer unavailable, status() degrades to "always ready" (never hangs polling).
     */
    public function test_unavailable_layer_reports_ready(): void {
        $this->resetAfterTest();
        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');
        snapshot::reset_request_state();
        $course = $this->getDataGenerator()->create_course();

        $result = snapshot::status($course->id, 0, ['matrix:last30'], time(), new \DateTimeZone('UTC'), 'en');

        $this->assertTrue($result['ready']);
    }

    // Section, pending-inline fix: a MISSING key gets one inline build attempt right here.

    /**
     * A MISSING row within the inline window (<=31 days), with a free compute slot: status() builds
     * it right here and answers ready=true -- no cron round-trip needed.
     *
     * Case: MDL-INT-011.
     */
    public function test_missing_row_is_built_inline_and_reported_ready(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $timezone = new \DateTimeZone('UTC');
        $since = time() - 5;

        $result = snapshot::status($course->id, 0, ['matrix:last30'], $since, $timezone, 'en');

        $this->assertSame(['success' => true, 'ready' => true, 'retryafter' => 0], $result);
        $row = $DB->get_record('local_datacurso_heatmap_snap', ['courseid' => $course->id, 'viewkey' => 'matrix:last30']);
        $this->assertNotFalse($row, 'the inline build must actually persist the row');
    }

    /**
     * A MISSING row whose window is over MAX_INLINE_CUSTOM_DAYS is never built inline by a poll,
     * same as an inline compute on fetch() -- it stays not-ready, waiting on the queued adhoc.
     */
    public function test_missing_row_over_max_inline_days_is_never_built_inline(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $timezone = new \DateTimeZone('UTC');

        $result = snapshot::status($course->id, 0, ['matrix:last90'], time() - 5, $timezone, 'en');

        $this->assertFalse($result['ready']);
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $course->id]));
    }

    /**
     * At most ONE key is built inline per poll request, even when several keys are missing.
     */
    public function test_at_most_one_key_is_built_inline_per_poll(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $timezone = new \DateTimeZone('UTC');

        $result = snapshot::status(
            $course->id,
            0,
            ['matrix:last30', 'findings:last30'],
            time() - 5,
            $timezone,
            'en'
        );

        $this->assertFalse($result['ready'], 'the second key is still missing: not ready yet');
        $this->assertSame(1, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $course->id]));
    }

    /**
     * With every compute slot busy, a MISSING row is left alone: ready=false, retryafter=5 as today.
     *
     * Case: MDL-INT-011.
     */
    public function test_missing_row_stays_pending_when_no_slot_is_free(): void {
        global $DB, $CFG;
        $this->resetAfterTest();
        set_config('computeslots', 1, 'local_datacurso_heatmap');
        // Force the row-based lock factory: a fresh factory instance (compute_guard's own) would
        // otherwise silently re-acquire a slot THIS test already holds on the same DB connection.
        $CFG->lock_factory = '\core\lock\db_record_lock_factory';
        $course = $this->getDataGenerator()->create_course();
        $timezone = new \DateTimeZone('UTC');
        $held = \core\lock\lock_config::get_lock_factory('local_datacurso_heatmap')->get_lock('computeslot_0', 0);
        $this->assertNotFalse($held);

        try {
            $result = snapshot::status($course->id, 0, ['matrix:last30'], time() - 5, $timezone, 'en');
        } finally {
            $held->release();
        }

        $this->assertSame(['success' => true, 'ready' => false, 'retryafter' => 5], $result);
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $course->id]));
    }

    /**
     * A STALE row (exists, wrong datarev) is served as-is by fetch() and is left alone by status(): no inline rebuild
     * is attempted for it here, only for a genuinely MISSING row.
     *
     * Case: MDL-INT-011.
     */
    public function test_stale_row_is_not_rebuilt_inline_by_a_poll(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $timezone = new \DateTimeZone('UTC');
        snapshot_builder::build_course($course, $timezone);
        course_revision::bump([$course->id]);
        $before = $DB->get_record('local_datacurso_heatmap_snap', ['courseid' => $course->id, 'viewkey' => 'matrix:last30']);

        $result = snapshot::status($course->id, 0, ['matrix:last30'], time() - 60, $timezone, 'en');

        $this->assertFalse($result['ready']);
        $after = $DB->get_record('local_datacurso_heatmap_snap', ['courseid' => $course->id, 'viewkey' => 'matrix:last30']);
        $this->assertSame($before->builtat, $after->builtat, 'a stale row must not be silently rebuilt by a poll');
    }
}
