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
 * Idempotent, watermark-driven merge of raw-log and logstore deltas into daily aggregates.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\aggregator
 * @covers \local_datacurso_heatmap\local\logstore
 * @covers \local_datacurso_heatmap\local\population
 */
final class aggregator_test extends \advanced_testcase {
    /** @var int Safety margin the aggregator uses (must match aggregator::SAFETY_MARGIN_SECONDS). */
    private const SAFETY_MARGIN = 300;

    /**
     * @var int Monotonic eventid suffix shared by every generated record.
     *
     * `eventid` used to be `$index + 1` local to THIS call's own `$timestamps` array, so
     * two calls for the same user (e.g. one rageclick batch then one deadclick batch, or the same
     * user appearing in a later call) produced the exact same eventid values and collided on the
     * table's (userid, eventid) unique index -- a real, previously-undetected bug, since the
     * frustration tests had never actually been run. A
     * class-static counter, incrementing across every record from every call in the whole test
     * run, guarantees uniqueness; nothing in this file depends on the literal eventid value.
     */
    private static int $eventidsequence = 0;

    /**
     * Insert raw interaction log rows with controlled timestamps and event type.
     *
     * @param \stdClass $course Course record.
     * @param \stdClass $user User record.
     * @param int[] $timestamps One row per timestamp.
     * @param string $eventtype Event type.
     * @param int|null $cmid Course module id, or null for the course page.
     * @param float $value Event value.
     * @param string|null $elementkind Element kind for frustration events.
     */
    private function create_raw_logs(
        \stdClass $course,
        \stdClass $user,
        array $timestamps,
        string $eventtype = 'click',
        ?int $cmid = null,
        float $value = 1.0,
        ?string $elementkind = null
    ): void {
        global $DB;
        $records = [];
        foreach ($timestamps as $timestamp) {
            self::$eventidsequence++;
            $records[] = (object) [
                'courseid' => $course->id,
                'userid' => $user->id,
                'cmid' => $cmid,
                'eventid' => sprintf('00000000-0000-4000-8000-%012d', self::$eventidsequence),
                'event_type' => $eventtype,
                'element_selector' => $cmid === null ? '#region-main' : '#module-' . $cmid,
                'value' => $value,
                'timecreated' => $timestamp,
                'element_kind' => $elementkind,
            ];
        }
        $DB->insert_records('local_datacurso_heatmap_logs', $records);
    }

    /**
     * Insert a standard-logstore row with sane defaults, overridable per scenario.
     */
    private function insert_logstore_row(array $overrides): int {
        global $DB;
        $record = array_merge([
            'eventname' => '\\mod_page\\event\\course_module_viewed',
            'component' => 'mod_page',
            'action' => 'viewed',
            'target' => 'course_module',
            'objecttable' => null,
            'objectid' => null,
            'crud' => 'r',
            'edulevel' => 2,
            'contextid' => 1,
            'contextlevel' => CONTEXT_MODULE,
            'contextinstanceid' => 0,
            'userid' => 0,
            'courseid' => 0,
            'relateduserid' => null,
            'anonymous' => 0,
            'other' => null,
            'timecreated' => time() - self::SAFETY_MARGIN - 1,
            'origin' => 'web',
            'ip' => '127.0.0.1',
            'realuserid' => null,
        ], $overrides);
        return $DB->insert_record('logstore_standard_log', $record);
    }

    /**
     * Report-snapshots: a raw-log merge bumps datarev for exactly the courses it touched.
     */
    public function test_raw_merge_bumps_only_touched_courses(): void {
        global $DB;
        $this->resetAfterTest();
        course_revision::reset_cache();
        $touched = $this->getDataGenerator()->create_course();
        $untouched = $this->getDataGenerator()->create_course();
        course_revision::bump([$untouched->id]);
        $user = $this->getDataGenerator()->create_user();
        $old = time() - self::SAFETY_MARGIN - 100;
        $this->create_raw_logs($touched, $user, [$old, $old]);

        $this->assertTrue(aggregator::run(time() + 5));

        $this->assertGreaterThanOrEqual(
            1,
            (int) $DB->get_field('local_datacurso_heatmap_crev', 'datarev', ['courseid' => $touched->id])
        );
        $this->assertSame(
            1,
            (int) $DB->get_field('local_datacurso_heatmap_crev', 'datarev', ['courseid' => $untouched->id]),
            'A course with no new data must keep its datarev (its snapshots stay fresh).'
        );
    }

    /**
     * Report-snapshots: a logstore-views merge bumps the viewed course only.
     */
    public function test_logstore_merge_bumps_only_touched_course(): void {
        global $DB;
        $this->resetAfterTest();
        course_revision::reset_cache();
        set_config('enabled_stores', 'logstore_standard', 'tool_log');
        $course = $this->getDataGenerator()->create_course();
        $other = $this->getDataGenerator()->create_course();
        course_revision::bump([$other->id]);
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $user = $this->getDataGenerator()->create_user();
        $this->insert_logstore_row([
            'courseid' => $course->id, 'userid' => $user->id, 'contextinstanceid' => $page->cmid,
            'contextid' => \context_module::instance($page->cmid)->id,
        ]);

        aggregator::run(time() + 5);

        $this->assertTrue($DB->record_exists('local_datacurso_heatmap_crev', ['courseid' => $course->id]));
        $this->assertSame(1, (int) $DB->get_field('local_datacurso_heatmap_crev', 'datarev', ['courseid' => $other->id]));
    }

    /**
     * Report-snapshots: an hourly merge bumps its course, and a snapshot of course A stays fresh.
     */
    public function test_merge_on_course_b_keeps_course_a_snapshot_fresh(): void {
        global $DB;
        $this->resetAfterTest();
        course_revision::reset_cache();
        snapshot::reset_request_state();
        $coursea = $this->getDataGenerator()->create_course();
        $courseb = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $courseb->id, 'student');

        // Persist a fresh course-A snapshot row.
        $timezone = \core_date::get_user_timezone_object();
        $window = viewkey::window($coursea, 'last30', $timezone);
        snapshot::fetch(
            'matrix',
            $coursea,
            $window['start'],
            $window['end'],
            0,
            fn() => ['all' => ['population' => 0, 'suppressed' => false, 'metrics' => []]]
        );
        $datareva = (int) course_revision::get($coursea->id)->datarev;

        $safe = time() - self::SAFETY_MARGIN;
        $hourstart = intdiv($safe, HOURSECS) * HOURSECS - HOURSECS;
        state::set('wm_hour', $hourstart);
        $this->create_raw_logs($courseb, $student, [$hourstart + 10], 'time', null, 20.0);
        $this->assertTrue(aggregator::run(time() + 5));

        course_revision::reset_cache();
        $this->assertSame($datareva, (int) course_revision::get($coursea->id)->datarev);
        $this->assertGreaterThanOrEqual(
            2,
            (int) course_revision::get($courseb->id)->datarev,
            'raw + hourly merges each bump course B'
        );

        snapshot::reset_request_state();
        $calls = 0;
        snapshot::fetch('matrix', $coursea, $window['start'], $window['end'], 0, function () use (&$calls) {
            $calls++;
            return [];
        });
        $this->assertSame(0, $calls);
        $this->assertFalse(snapshot::served()['matrix:last30']['stale']);
    }

    /**
     * Report-snapshots: a run with the snapshot layer on prebuilds a recently viewed, dirty course.
     */
    public function test_run_prebuilds_recently_viewed_dirty_course(): void {
        global $DB;
        $this->resetAfterTest();
        course_revision::reset_cache();
        snapshot::reset_request_state();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        course_revision::touch_viewed($course->id);
        $old = time() - self::SAFETY_MARGIN - 100;
        $this->create_raw_logs($course, $user, [$old]);

        aggregator::run(time() + 60);

        $this->assertSame(10, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $course->id]));
        $this->assertSame(0, (int) $DB->get_field('local_datacurso_heatmap_crev', 'dirty', ['courseid' => $course->id]));
    }

    /**
     * Report-snapshots kill switch: no prebuild at all, and the aggregation itself is unchanged.
     */
    public function test_run_with_kill_switch_never_prebuilds(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');
        course_revision::reset_cache();
        snapshot::reset_request_state();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        course_revision::touch_viewed($course->id);
        $old = time() - self::SAFETY_MARGIN - 100;
        $this->create_raw_logs($course, $user, [$old]);

        $this->assertTrue(aggregator::run(time() + 60));

        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_snap'));
    }

    /**
     * Re-running the aggregator over an already-merged range never double-counts.
     */
    public function test_rerun_same_batch_no_double_count(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $old = time() - self::SAFETY_MARGIN - 100;
        $this->create_raw_logs($course, $user, [$old, $old, $old, $old, $old]);

        $this->assertTrue(aggregator::run(time() + 5));
        $daily = $DB->get_record(
            'local_datacurso_heatmap_daily',
            ['courseid' => $course->id, 'cmid' => 0, 'userid' => $user->id]
        );
        $this->assertSame(5, (int) $daily->clicks);

        // Re-run with no new data: nothing left to merge, no double counting.
        $this->assertFalse(aggregator::run(time() + 5));
        $daily = $DB->get_record(
            'local_datacurso_heatmap_daily',
            ['courseid' => $course->id, 'cmid' => 0, 'userid' => $user->id]
        );
        $this->assertSame(5, (int) $daily->clicks);
    }

    /**
     * A row newer than the safety margin is left unmerged and does not advance the watermark.
     */
    public function test_out_of_order_within_margin_skipped(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $this->create_raw_logs($course, $user, [time()]);

        $this->assertFalse(aggregator::run(time() + 5));
        $this->assertSame(0, state::get('wm_rawid'));
        $this->assertFalse($DB->record_exists('local_datacurso_heatmap_daily', ['courseid' => $course->id]));
    }

    /**
     * Once a skipped row ages past the safety margin, the next run merges it exactly once.
     */
    public function test_out_of_order_picked_up_next_run(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $this->create_raw_logs($course, $user, [time()]);
        $this->assertFalse(aggregator::run(time() + 5));

        // Simulate the row aging past the safety margin (rather than sleeping in a test).
        $DB->set_field(
            'local_datacurso_heatmap_logs',
            'timecreated',
            time() - self::SAFETY_MARGIN - 1,
            ['courseid' => $course->id]
        );

        $this->assertTrue(aggregator::run(time() + 5));
        $daily = $DB->get_record(
            'local_datacurso_heatmap_daily',
            ['courseid' => $course->id, 'cmid' => 0, 'userid' => $user->id]
        );
        $this->assertSame(1, (int) $daily->clicks);
        $this->assertGreaterThan(0, state::get('wm_rawid'));

        // Re-running again must not merge it a second time.
        $this->assertFalse(aggregator::run(time() + 5));
        $daily = $DB->get_record(
            'local_datacurso_heatmap_daily',
            ['courseid' => $course->id, 'cmid' => 0, 'userid' => $user->id]
        );
        $this->assertSame(1, (int) $daily->clicks);
    }

    /**
     * Only genuine, non-anonymous, non-logged-in-as course_module views from a real course count.
     */
    public function test_logstore_filters(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('enabled_stores', 'logstore_standard', 'tool_log');
        $course = $this->getDataGenerator()->create_course();
        $cm = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $context = \context_module::instance($cm->cmid);
        $viewer = $this->getDataGenerator()->create_user();

        // 1. The one row that must count.
        $this->insert_logstore_row([
            'contextid' => $context->id, 'contextinstanceid' => $cm->cmid,
            'userid' => $viewer->id, 'courseid' => $course->id,
        ]);
        // 2. Anonymous event.
        $this->insert_logstore_row([
            'contextid' => $context->id, 'contextinstanceid' => $cm->cmid,
            'userid' => $viewer->id, 'courseid' => $course->id, 'anonymous' => 1,
        ]);
        // 3. Logged-in-as (loginas): realuserid set.
        $this->insert_logstore_row([
            'contextid' => $context->id, 'contextinstanceid' => $cm->cmid,
            'userid' => $viewer->id, 'courseid' => $course->id, 'realuserid' => 2,
        ]);
        // 4. Wrong action/target (not a course_module view).
        $this->insert_logstore_row([
            'contextid' => $context->id, 'contextinstanceid' => $cm->cmid,
            'userid' => $viewer->id, 'courseid' => $course->id, 'action' => 'updated',
        ]);
        // 5. Site course (courseid = 1).
        $lastid = $this->insert_logstore_row([
            'contextid' => $context->id, 'contextinstanceid' => $cm->cmid,
            'userid' => $viewer->id, 'courseid' => 1,
        ]);

        $this->assertTrue(aggregator::run(time() + 5));

        $daily = $DB->get_record(
            'local_datacurso_heatmap_daily',
            ['courseid' => $course->id, 'cmid' => $cm->cmid, 'userid' => $viewer->id]
        );
        $this->assertSame(1, (int) $daily->views, 'Only the genuine view should be counted.');
        // The watermark still advances past every row in the batch, matching or not. `id` is an
        // opaque auto-increment value (PHPUnit deliberately jumps it between tests), so compare
        // against the actually-inserted last row's id rather than a hardcoded row count.
        $this->assertSame($lastid, state::get('wm_logid'));
    }

    /**
     * The report never queries the logstore directly: only aggregates and cache.
     */
    public function test_report_never_queries_logstore(): void {
        $source = file_get_contents(__DIR__ . '/../../classes/local/report.php');
        $this->assertStringNotContainsString('logstore_standard_log', $source);
    }

    /**
     * With the standard logstore disabled, its stage cleanly no-ops instead of erroring.
     */
    public function test_logstore_disabled_partial_notice(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('enabled_stores', '', 'tool_log');
        $this->assertFalse(logstore::is_enabled());

        $course = $this->getDataGenerator()->create_course();
        $cm = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $viewer = $this->getDataGenerator()->create_user();
        $this->insert_logstore_row([
            'contextinstanceid' => $cm->cmid, 'userid' => $viewer->id, 'courseid' => $course->id,
        ]);

        $this->assertFalse(aggregator::run(time() + 5));
        $this->assertSame(0, state::get('wm_logid'));
        $this->assertFalse($DB->record_exists('local_datacurso_heatmap_daily', ['courseid' => $course->id]));
    }

    /**
     * A shorter logstore retention than the requested range is detected for the partial notice.
     */
    public function test_logstore_lifetime_shorter_than_range(): void {
        $this->resetAfterTest();
        set_config('enabled_stores', 'logstore_standard', 'tool_log');

        set_config('loglifetime', 5, 'logstore_standard');
        $this->assertTrue(logstore::covers_days(3));
        $this->assertFalse(logstore::covers_days(10));

        set_config('loglifetime', 0, 'logstore_standard');
        $this->assertTrue(logstore::covers_days(3650), '0 means never deleted: any range is covered.');
    }

    /**
     * Backfill from a zero watermark makes bounded progress per run and completes over several.
     */
    public function test_backfill_spans_multiple_runs(): void {
        global $DB;
        $this->resetAfterTest();
        // 1000 is aggregate_batch()'s own configured minimum (config::MIN_AGGREGATE_BATCH), so this
        // exercises the real clamped floor rather than an arbitrary small number that config would
        // silently clamp back up.
        set_config('aggregatebatch', '1000', 'local_datacurso_heatmap');
        $this->assertSame(1000, config::aggregate_batch());
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $old = time() - self::SAFETY_MARGIN - 100;
        $this->create_raw_logs($course, $user, array_fill(0, 2500, $old));
        // Note: `id` is an opaque auto-increment value (PHPUnit deliberately jumps it between tests,
        // and a production table need not start at 1 either), so every boundary below is asserted
        // relative to the actually-allocated starting id rather than a hardcoded row count.
        $firstid = (int) $DB->get_field_sql(
            'SELECT MIN(id) FROM {local_datacurso_heatmap_logs} WHERE courseid = ?',
            [$course->id]
        );

        // A deadline already in the past forces exactly one bounded batch per call, mirroring one
        // cron tick each: this is what makes the progression observable across runs.
        $this->assertTrue(aggregator::run(time() - 1));
        $this->assertSame($firstid + 999, state::get('wm_rawid'));
        $this->assertSame(0, state::get('backfilldone'));

        $this->assertTrue(aggregator::run(time() - 1));
        $this->assertSame($firstid + 1999, state::get('wm_rawid'));

        $this->assertTrue(aggregator::run(time() - 1));
        $this->assertSame($firstid + 2499, state::get('wm_rawid'));

        // Nothing left to merge: this run completes the backfill.
        $this->assertFalse(aggregator::run(time() - 1));
        $this->assertSame($firstid + 2499, state::get('wm_rawid'));
        $this->assertSame(1, state::get('backfilldone'));

        $daily = $DB->get_record(
            'local_datacurso_heatmap_daily',
            ['courseid' => $course->id, 'cmid' => 0, 'userid' => $user->id]
        );
        $this->assertSame(2500, (int) $daily->clicks);
    }

    /**
     * Only closed hours are merged; distinct active users and summed seconds are correct.
     */
    public function test_hourly_distinct_and_open_hours_not_processed(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user1 = $this->getDataGenerator()->create_user();
        $user2 = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user1->id, $course->id, 'student');
        $this->getDataGenerator()->enrol_user($user2->id, $course->id, 'student');

        $safe = time() - self::SAFETY_MARGIN;
        $flooredsafe = intdiv($safe, HOURSECS) * HOURSECS;
        $hourstart = $flooredsafe - HOURSECS;
        state::set('wm_hour', $hourstart);

        // User1: two 'time' events in the closed hour (30s each = 60s).
        $this->create_raw_logs($course, $user1, [$hourstart + 10, $hourstart + 20], 'time', null, 30.0);
        // User2: one 'time' event in the same closed hour (15s).
        $this->create_raw_logs($course, $user2, [$hourstart + 30], 'time', null, 15.0);

        $this->assertTrue(aggregator::run(time() + 5));

        $row = $DB->get_record(
            'local_datacurso_heatmap_hourly',
            ['courseid' => $course->id, 'groupid' => 0, 'hourstart' => $hourstart]
        );
        $this->assertNotFalse($row, 'Expected a merged row for the closed hour.');
        $this->assertSame(2, (int) $row->activeusers, 'Two distinct trackable users were active.');
        $this->assertSame(75, (int) $row->seconds, '30 + 30 + 15 across the two users.');
        $this->assertSame($flooredsafe, state::get('wm_hour'), 'Watermark advances exactly one closed hour.');
        $this->assertFalse(
            $DB->record_exists(
                'local_datacurso_heatmap_hourly',
                ['courseid' => $course->id, 'hourstart' => $flooredsafe]
            ),
            'The still-open next hour must not have been processed yet.'
        );
    }

    /**
     * A teacher's activity is excluded from the hourly active-user count.
     */
    public function test_hourly_excludes_viewreport_holders(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');

        $safe = time() - self::SAFETY_MARGIN;
        $hourstart = intdiv($safe, HOURSECS) * HOURSECS - HOURSECS;
        state::set('wm_hour', $hourstart);

        $this->create_raw_logs($course, $student, [$hourstart + 10], 'time', null, 20.0);
        $this->create_raw_logs($course, $teacher, [$hourstart + 15], 'time', null, 500.0);

        $this->assertTrue(aggregator::run(time() + 5));

        $row = $DB->get_record(
            'local_datacurso_heatmap_hourly',
            ['courseid' => $course->id, 'groupid' => 0, 'hourstart' => $hourstart]
        );
        $this->assertSame(1, (int) $row->activeusers, 'The teacher (viewreport holder) must be excluded.');
        $this->assertSame(20, (int) $row->seconds, "Only the student's seconds count.");
    }

    /**
     * A per-group row is written for the group a trackable active user belongs to.
     */
    public function test_hourly_writes_per_group_row(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $groupa = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $this->getDataGenerator()->create_group_member(['groupid' => $groupa->id, 'userid' => $student->id]);

        $safe = time() - self::SAFETY_MARGIN;
        $hourstart = intdiv($safe, HOURSECS) * HOURSECS - HOURSECS;
        state::set('wm_hour', $hourstart);
        $this->create_raw_logs($course, $student, [$hourstart + 10], 'time', null, 40.0);

        $this->assertTrue(aggregator::run(time() + 5));

        $grouprow = $DB->get_record(
            'local_datacurso_heatmap_hourly',
            ['courseid' => $course->id, 'groupid' => $groupa->id, 'hourstart' => $hourstart]
        );
        $this->assertNotFalse($grouprow, 'A per-group row must exist for the active user\'s group.');
        $this->assertSame(1, (int) $grouprow->activeusers);
        $this->assertSame(40, (int) $grouprow->seconds);
    }

    /**
     * a raw log row can reference a courseid whose course has since been deleted (raw
     * telemetry, and especially logstore rows this plugin does not own, are never retroactively
     * cleaned up when a course is deleted — see {@see population::compute()}'s own docblock). Before
     * the fix, merging that hour threw `dml_missing_record_exception` from either
     * {@see \context_course::instance()} (population) or `groups_get_all_groups()` (which makes its
     * own such call internally, in {@see aggregator::merge_hour_course()}), and the caller's
     * transaction rollback re-threw it, permanently stalling `wm_hour` on that one hour forever
     * (every future run would hit the exact same phantom course again). This must instead be treated
     * as "no trackable population for that hour": no throw, and the watermark still advances so
     * later, valid hours are not starved by one dead course.
     */
    public function test_hourly_survives_raw_row_referencing_deleted_course(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $deletedcourseid = $course->id;
        $this->assertTrue(delete_course($course, false));

        $safe = time() - self::SAFETY_MARGIN;
        $hourstart = intdiv($safe, HOURSECS) * HOURSECS - HOURSECS;
        state::set('wm_hour', $hourstart);
        // Insert directly (bypassing the ingestor and the course_deleted observer, which already
        // ran and would otherwise have removed this row): simulates a logstore-derived row for a
        // courseid the plugin's own tables no longer know about, exactly the shape of the live bug.
        $this->create_raw_logs((object) ['id' => $deletedcourseid], $student, [$hourstart + 10], 'time', null, 25.0);

        $this->assertTrue(aggregator::run(time() + 5), 'The run must progress, not stall, on the dead course.');

        $this->assertFalse(
            $DB->record_exists('local_datacurso_heatmap_hourly', ['courseid' => $deletedcourseid]),
            'A deleted course has no trackable population: no hourly row should be written for it.'
        );
        $flooredsafe = intdiv($safe, HOURSECS) * HOURSECS;
        $this->assertSame(
            $flooredsafe,
            state::get('wm_hour'),
            'The watermark must advance past the dead-course hour, not stall on it.'
        );
    }

    /**
     * The original upgrade seeding set `wm_hour` to the CURRENT closed hour
     * even on a site that already had raw history sitting in the logs table, which silently
     * orphaned all of that history from `local_datacurso_heatmap_hourly` forever (confirmed live:
     * daily had 2610 rows, hourly had 0). The one-time correction in
     * {@see aggregator::seed_hourly_backfill_once()} must rewind `wm_hour` back to the floored
     * hour of the oldest still-in-retention raw row the FIRST time the hourly stage ever runs,
     * so that history gets aggregated instead of being skipped.
     */
    public function test_hourly_backfill_seeds_watermark_from_oldest_retained_raw_row(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');

        $safe = time() - self::SAFETY_MARGIN;
        $currenthour = intdiv($safe, HOURSECS) * HOURSECS;
        // Two days of history: recent enough to fit within one run's HOURLY_MAX_PER_RUN (168h/7d)
        // cap, old enough to be well before "now" — exactly the shape of the live bug.
        $oldhour = $currenthour - (2 * DAYSECS);
        $this->create_raw_logs($course, $student, [$oldhour + 10], 'time', null, 25.0);

        // Reproduce the buggy upgrade seeding: wm_hour pinned at the CURRENT hour, as if
        // db/upgrade.php had just run on a site with pre-existing raw history.
        state::set('wm_hour', $currenthour);

        $this->assertTrue(aggregator::run(time() + 30));

        $row = $DB->get_record(
            'local_datacurso_heatmap_hourly',
            ['courseid' => $course->id, 'groupid' => 0, 'hourstart' => $oldhour]
        );
        $this->assertNotFalse(
            $row,
            'The 2-day-old closed hour must have been backfilled, not skipped past by the buggy watermark.'
        );
        $this->assertSame(1, (int) $row->activeusers);
        $this->assertSame(25, (int) $row->seconds);
        $this->assertSame(
            1,
            state::get('hourly_backfill_seeded'),
            'The one-time correction flag must be set so this never rewinds the watermark again.'
        );
    }

    /**
     * The one-time hourly backfill correction never fires twice, even across separate runs.
     */
    public function test_hourly_backfill_seeding_is_one_time_only(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');

        $safe = time() - self::SAFETY_MARGIN;
        $currenthour = intdiv($safe, HOURSECS) * HOURSECS;
        $oldhour = $currenthour - (2 * DAYSECS);
        $this->create_raw_logs($course, $student, [$oldhour + 10], 'time', null, 25.0);
        state::set('wm_hour', $currenthour);

        aggregator::run(time() + 30);
        // Simulate an admin manually moving the watermark forward again after the one-time
        // correction already ran once (e.g. a future purge/maintenance action): a second call
        // must NOT rewind it back down, since the flag is already set.
        state::set('wm_hour', $currenthour);

        aggregator::run(time() + 30);

        $this->assertSame(
            $currenthour,
            state::get('wm_hour'),
            'A second run must not re-seed the watermark once the one-time flag is set.'
        );
    }

    /**
     * With the state schema absent, run() no-ops instead of fataling.
     */
    public function test_run_noops_gracefully_without_schema(): void {
        global $DB;
        $this->resetAfterTest();
        $dbman = $DB->get_manager();
        $table = new \xmldb_table('local_datacurso_heatmap_state');
        $this->assertTrue($dbman->table_exists($table));
        $dbman->drop_table($table);

        try {
            $this->assertFalse(aggregator::run(time() + 5));
        } finally {
            // MySQL/MariaDB DDL implicitly commits, so PHPUnit's per-test transaction rollback
            // cannot undo drop_table(): without restoring it here, every later test in this same
            // process would find the table permanently gone, regardless of file/method order.
            $this->restore_table_from_install_xml('local_datacurso_heatmap_state');
        }
    }

    /**
     * Recreate a plugin table from db/install.xml after a test intentionally dropped it to
     * exercise a schema-absent fallback path. See the docblock on the call site for why this is
     * necessary: DDL (DROP/CREATE TABLE) implicitly commits on MySQL/MariaDB, so it survives the
     * transaction rollback PHPUnit otherwise relies on for test isolation.
     */
    private function restore_table_from_install_xml(string $tablename): void {
        global $DB;
        $dbman = $DB->get_manager();
        $table = new \xmldb_table($tablename);
        if ($dbman->table_exists($table)) {
            return;
        }
        $xmldbfile = new \xmldb_file(\core_component::get_component_directory('local_datacurso_heatmap') . '/db/install.xml');
        $xmldbfile->loadXMLStructure();
        $dbman->create_table($xmldbfile->getStructure()->getTable($tablename));
    }

    /**
     * Rageclick/deadclick raw events merge into `local_datacurso_heatmap_daily`'s
     * rageclicks/deadclicks columns, same idempotency
     * guarantees as every other counter merged by {@see aggregator::stage_raw()}.
     */
    public function test_frustration_events_merge_into_daily_counters(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $cm = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $user = $this->getDataGenerator()->create_user();
        $old = time() - self::SAFETY_MARGIN - 100;
        $this->create_raw_logs($course, $user, [$old, $old, $old], 'rageclick', $cm->cmid, 5.0, 'text');
        $this->create_raw_logs($course, $user, [$old, $old], 'deadclick', $cm->cmid, 1.0, 'button');

        $this->assertTrue(aggregator::run(time() + 5));

        $daily = $DB->get_record(
            'local_datacurso_heatmap_daily',
            ['courseid' => $course->id, 'cmid' => $cm->cmid, 'userid' => $user->id]
        );
        $this->assertSame(3, (int) $daily->rageclicks);
        $this->assertSame(2, (int) $daily->deadclicks);

        // Re-running must not double-count, exactly like clicks/seconds/maxscroll.
        $this->assertFalse(aggregator::run(time() + 5));
        $daily = $DB->get_record(
            'local_datacurso_heatmap_daily',
            ['courseid' => $course->id, 'cmid' => $cm->cmid, 'userid' => $user->id]
        );
        $this->assertSame(3, (int) $daily->rageclicks);
        $this->assertSame(2, (int) $daily->deadclicks);
    }

    /**
     * The same batch also breaks rage/dead events down by closed-vocabulary element kind
     * into `local_datacurso_heatmap_frustkind`, deliberately without userid, summed across every
     * contributing student for that (course, cm, day, element kind).
     */
    public function test_frustration_events_merge_into_frustkind_by_element_kind(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $cm = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $userone = $this->getDataGenerator()->create_user();
        $usertwo = $this->getDataGenerator()->create_user();
        $old = time() - self::SAFETY_MARGIN - 100;
        // Two students both rage-clicking a 'text' element: the frustkind row sums across both,
        // with no per-student breakdown.
        $this->create_raw_logs($course, $userone, [$old, $old, $old], 'rageclick', $cm->cmid, 5.0, 'text');
        $this->create_raw_logs($course, $usertwo, [$old, $old, $old], 'rageclick', $cm->cmid, 4.0, 'text');
        // A different element kind on the same cm stays in its own row.
        $this->create_raw_logs($course, $userone, [$old], 'deadclick', $cm->cmid, 1.0, 'button');

        $this->assertTrue(aggregator::run(time() + 5));

        $textrow = $DB->get_record(
            'local_datacurso_heatmap_frustkind',
            ['courseid' => $course->id, 'cmid' => $cm->cmid, 'elementkind' => 'text']
        );
        $this->assertNotFalse($textrow);
        $this->assertSame(6, (int) $textrow->rage, 'Both students\' rage-clicks on "text" are summed, no per-user breakdown.');
        $this->assertSame(0, (int) $textrow->dead);

        $buttonrow = $DB->get_record(
            'local_datacurso_heatmap_frustkind',
            ['courseid' => $course->id, 'cmid' => $cm->cmid, 'elementkind' => 'button']
        );
        $this->assertNotFalse($buttonrow);
        $this->assertSame(0, (int) $buttonrow->rage);
        $this->assertSame(1, (int) $buttonrow->dead);

        // Idempotent, same as daily.
        $this->assertFalse(aggregator::run(time() + 5));
        $textrow = $DB->get_record(
            'local_datacurso_heatmap_frustkind',
            ['courseid' => $course->id, 'cmid' => $cm->cmid, 'elementkind' => 'text']
        );
        $this->assertSame(6, (int) $textrow->rage);
    }

    /**
     * Pre-upgrade site: `element_kind` does not exist yet ({@see config::frustration_schema_ready()}
     * is false). The frustkind merge must stay a clean no-op (no query against a missing column),
     * while the rest of stage_raw (clicks/seconds/maxscroll, and the daily table itself, which
     * already carries rageclicks/deadclicks already) keeps working exactly as before.
     */
    public function test_frustkind_merge_noops_without_element_kind_column(): void {
        global $DB;
        $this->resetAfterTest();
        $dbman = $DB->get_manager();
        $logstable = new \xmldb_table('local_datacurso_heatmap_logs');
        $elementkindfield = new \xmldb_field('element_kind');
        $frustkindtable = new \xmldb_table('local_datacurso_heatmap_frustkind');
        $this->assertTrue($dbman->field_exists($logstable, $elementkindfield));
        $dbman->drop_field($logstable, $elementkindfield);
        $this->assertTrue($dbman->table_exists($frustkindtable));
        $dbman->drop_table($frustkindtable);

        try {
            $this->assertFalse(config::frustration_schema_ready());
            $course = $this->getDataGenerator()->create_course();
            $user = $this->getDataGenerator()->create_user();
            $old = time() - self::SAFETY_MARGIN - 100;
            $this->create_raw_logs($course, $user, [$old, $old], 'click');

            $this->assertTrue(aggregator::run(time() + 5));

            $daily = $DB->get_record(
                'local_datacurso_heatmap_daily',
                ['courseid' => $course->id, 'cmid' => 0, 'userid' => $user->id]
            );
            $this->assertSame(2, (int) $daily->clicks, 'Ordinary aggregation must be unaffected.');
        } finally {
            // Same DDL-implicit-commit concern as test_run_noops_gracefully_without_schema():
            // restore both before any later test in this process runs. restore_table_from_install_xml()
            // only recreates a fully-dropped table, so the field this test dropped (the table
            // itself was never dropped) is restored separately, from the same install.xml source.
            $this->restore_field_from_install_xml('local_datacurso_heatmap_logs', 'element_kind');
            $this->restore_table_from_install_xml('local_datacurso_heatmap_frustkind');
        }
    }

    /**
     * A still-open recipient with genuine post-intervention activity gets
     * `returnedat` marked, but the intervention itself only closes once BOTH 7 days have elapsed
     * AND that activity has actually been ingested (never the wall clock alone) -- a single raw
     * event, safely inside the safety margin, both IS the return and pushes `wm_rawts` far enough
     * forward for this 8-day-old intervention's window to be considered fully ingested.
     */
    public function test_close_interventions_marks_return_and_closes_expired_window(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('enabled_stores', '', 'tool_log');

        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_user();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');

        $sent = time() - (8 * DAYSECS);
        $interventionid = $DB->insert_record('local_datacurso_heatmap_interventions', (object) [
            'courseid' => $course->id, 'cmid' => 0, 'criterion' => 'notviewed', 'criteriondata' => '{}',
            'senderid' => $teacher->id, 'recipientcount' => 1, 'returnedcount' => null,
            'timecreated' => $sent, 'closedat' => null,
        ]);
        $DB->insert_record('local_datacurso_heatmap_intrecip', (object) [
            'interventionid' => $interventionid, 'userid' => $student->id, 'returnedat' => null,
        ]);
        $this->create_raw_logs($course, $student, [time() - self::SAFETY_MARGIN - 1]);

        $this->assertTrue(aggregator::run(time() + 5));

        $intervention = $DB->get_record('local_datacurso_heatmap_interventions', ['id' => $interventionid]);
        $this->assertNotNull($intervention->closedat);
        $this->assertSame(1, (int) $intervention->returnedcount);
        $this->assertFalse($DB->record_exists('local_datacurso_heatmap_intrecip', ['interventionid' => $interventionid]));
    }

    /**
     * A recipient's return is marked while the window is still open, but nothing closes yet.
     */
    public function test_intrecip_marked_returned_without_closing_when_window_still_open(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('enabled_stores', '', 'tool_log');

        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_user();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');

        $sent = time() - (2 * DAYSECS);
        $interventionid = $DB->insert_record('local_datacurso_heatmap_interventions', (object) [
            'courseid' => $course->id, 'cmid' => 0, 'criterion' => 'notviewed', 'criteriondata' => '{}',
            'senderid' => $teacher->id, 'recipientcount' => 1, 'returnedcount' => null,
            'timecreated' => $sent, 'closedat' => null,
        ]);
        $DB->insert_record('local_datacurso_heatmap_intrecip', (object) [
            'interventionid' => $interventionid, 'userid' => $student->id, 'returnedat' => null,
        ]);
        $this->create_raw_logs($course, $student, [time() - self::SAFETY_MARGIN - 1]);

        $this->assertTrue(aggregator::run(time() + 5));

        $recipient = $DB->get_record(
            'local_datacurso_heatmap_intrecip',
            ['interventionid' => $interventionid, 'userid' => $student->id]
        );
        $this->assertNotFalse($recipient, 'The window is still open: intrecip must not be purged yet.');
        $this->assertNotNull($recipient->returnedat);
        $intervention = $DB->get_record('local_datacurso_heatmap_interventions', ['id' => $interventionid]);
        $this->assertNull($intervention->closedat);
    }

    /**
     * No post-intervention activity at all: the window still closes (returnedcount 0), never stalls forever.
     */
    public function test_close_interventions_with_no_return_activity_closes_with_zero_returned(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('enabled_stores', '', 'tool_log');

        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_user();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');

        $sent = time() - (8 * DAYSECS);
        $interventionid = $DB->insert_record('local_datacurso_heatmap_interventions', (object) [
            'courseid' => $course->id, 'cmid' => 0, 'criterion' => 'notviewed', 'criteriondata' => '{}',
            'senderid' => $teacher->id, 'recipientcount' => 1, 'returnedcount' => null,
            'timecreated' => $sent, 'closedat' => null,
        ]);
        $DB->insert_record('local_datacurso_heatmap_intrecip', (object) [
            'interventionid' => $interventionid, 'userid' => $student->id, 'returnedat' => null,
        ]);
        // No raw logs at all: wm_rawts stays at its seeded 0, which this class's own
        // close_expired_interventions() treats as "nothing pending to ingest" (never as "not
        // caught up yet") precisely because there is no raw source at all to be behind on. With
        // nothing at all to merge and no closed hour yet eligible either, run() itself may return
        // false (spec-consistent with every other "nothing happened" scenario in this file) --
        // close_interventions() still runs unconditionally every call, so only ITS effect is
        // asserted here, not the return value.
        aggregator::run(time() + 5);

        $intervention = $DB->get_record('local_datacurso_heatmap_interventions', ['id' => $interventionid]);
        $this->assertNotNull($intervention->closedat);
        $this->assertSame(0, (int) $intervention->returnedcount);
    }

    /**
     * Availability: a disabled course's logstore views are skipped by stage_log, others still merge.
     */
    public function test_disabled_course_skipped_by_stage_log(): void {
        global $DB;
        $this->resetAfterTest();
        course_revision::reset_cache();
        set_config('enabled_stores', 'logstore_standard', 'tool_log');
        $disabled = $this->getDataGenerator()->create_course();
        $enabled = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $disabledpage = $this->getDataGenerator()->create_module('page', ['course' => $disabled->id]);
        $enabledpage = $this->getDataGenerator()->create_module('page', ['course' => $enabled->id]);
        $this->insert_logstore_row([
            'courseid' => $disabled->id, 'userid' => $user->id, 'contextinstanceid' => $disabledpage->cmid,
            'contextid' => \context_module::instance($disabledpage->cmid)->id,
        ]);
        $this->insert_logstore_row([
            'courseid' => $enabled->id, 'userid' => $user->id, 'contextinstanceid' => $enabledpage->cmid,
            'contextid' => \context_module::instance($enabledpage->cmid)->id,
        ]);
        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', (string) $disabled->id, 'local_datacurso_heatmap');
        availability::reset_cache();

        $this->assertTrue(aggregator::run(time() + 5));

        $this->assertFalse($DB->record_exists('local_datacurso_heatmap_daily', ['courseid' => $disabled->id]));
        $this->assertTrue($DB->record_exists('local_datacurso_heatmap_daily', ['courseid' => $enabled->id]));
        // The watermark still advances past the excluded row: it is permanently skipped, not queued.
        $this->assertGreaterThan(0, state::get('wm_logid', 0));
    }

    /**
     * Availability: a disabled course's raw 'time' activity is excluded from the hourly merge.
     */
    public function test_disabled_course_skipped_by_merge_hour_logstore_half(): void {
        global $DB;
        $this->resetAfterTest();
        course_revision::reset_cache();
        set_config('enabled_stores', 'logstore_standard', 'tool_log');
        $disabled = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $disabled->id, 'student');
        $page = $this->getDataGenerator()->create_module('page', ['course' => $disabled->id]);

        $safe = time() - self::SAFETY_MARGIN;
        $hourstart = intdiv($safe, HOURSECS) * HOURSECS - HOURSECS;
        state::set('wm_hour', $hourstart);
        $this->insert_logstore_row([
            'courseid' => $disabled->id, 'userid' => $user->id, 'contextinstanceid' => $page->cmid,
            'contextid' => \context_module::instance($page->cmid)->id,
            'timecreated' => $hourstart + 10,
        ]);
        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', (string) $disabled->id, 'local_datacurso_heatmap');
        availability::reset_cache();

        aggregator::run(time() + 5);

        $this->assertFalse($DB->record_exists('local_datacurso_heatmap_hourly', ['courseid' => $disabled->id]));
        // The hourly watermark still advances: the closed hour was processed,
        // its disabled-course activity just contributed nothing.
        $this->assertGreaterThan($hourstart, state::get('wm_hour', 0));
    }

    /**
     * Availability: raw rows for a disabled course are still merged by stage_raw.
     */
    public function test_disabled_course_raw_rows_still_merged(): void {
        global $DB;
        $this->resetAfterTest();
        course_revision::reset_cache();
        $disabled = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $old = time() - self::SAFETY_MARGIN - 100;
        $this->create_raw_logs($disabled, $user, [$old]);
        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', (string) $disabled->id, 'local_datacurso_heatmap');
        availability::reset_cache();

        $this->assertTrue(aggregator::run(time() + 5));

        $this->assertTrue($DB->record_exists('local_datacurso_heatmap_daily', ['courseid' => $disabled->id]));
    }

    /**
     * Availability: re-enabling a course after it was disabled resumes tracking without a backfill gap.
     */
    public function test_reenabled_course_resumes_without_backfill(): void {
        global $DB;
        $this->resetAfterTest();
        course_revision::reset_cache();
        set_config('enabled_stores', 'logstore_standard', 'tool_log');
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);

        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', (string) $course->id, 'local_datacurso_heatmap');
        availability::reset_cache();
        $this->insert_logstore_row([
            'courseid' => $course->id, 'userid' => $user->id, 'contextinstanceid' => $page->cmid,
            'contextid' => \context_module::instance($page->cmid)->id,
        ]);
        aggregator::run(time() + 5);
        $this->assertFalse($DB->record_exists('local_datacurso_heatmap_daily', ['courseid' => $course->id]));

        // Re-enable, then a genuinely new event: this must be tracked, with no attempt to backfill
        // the window that was skipped while disabled (the watermark already moved past it).
        set_config('coursemode', 'all', 'local_datacurso_heatmap');
        availability::reset_cache();
        $this->insert_logstore_row([
            'courseid' => $course->id, 'userid' => $user->id, 'contextinstanceid' => $page->cmid,
            'contextid' => \context_module::instance($page->cmid)->id,
        ]);
        aggregator::run(time() + 5);

        $daily = $DB->get_record('local_datacurso_heatmap_daily', ['courseid' => $course->id]);
        $this->assertNotFalse($daily);
        $this->assertSame(1, (int) $daily->views);
    }

    /**
     * Recreate a single dropped field on an existing table from db/install.xml, mirroring
     * {@see self::restore_table_from_install_xml()} for the "dropped a field, not the whole
     * table" case.
     */
    private function restore_field_from_install_xml(string $tablename, string $fieldname): void {
        global $DB;
        $dbman = $DB->get_manager();
        $table = new \xmldb_table($tablename);
        $field = new \xmldb_field($fieldname);
        if ($dbman->field_exists($table, $field)) {
            return;
        }
        $xmldbfile = new \xmldb_file(\core_component::get_component_directory('local_datacurso_heatmap') . '/db/install.xml');
        $xmldbfile->loadXMLStructure();
        $sourcefield = $xmldbfile->getStructure()->getTable($tablename)->getField($fieldname);
        $dbman->add_field($table, $sourcefield);
    }

    /**
     * Create an open intervention about one activity, sent two days ago, with one recipient.
     *
     * @param \stdClass $course Course record.
     * @param int $cmid Activity the message is about (0 = not tied to one activity).
     * @param \stdClass $student Recipient.
     * @return int Intervention id.
     */
    private function open_intervention(\stdClass $course, int $cmid, \stdClass $student): int {
        global $DB;
        $teacher = $this->getDataGenerator()->create_user();
        $interventionid = $DB->insert_record('local_datacurso_heatmap_interventions', (object) [
            'courseid' => $course->id, 'cmid' => $cmid, 'criterion' => 'notviewed', 'criteriondata' => '{}',
            'senderid' => $teacher->id, 'recipientcount' => 1, 'returnedcount' => null,
            'timecreated' => time() - (2 * DAYSECS), 'closedat' => null,
        ]);
        $DB->insert_record('local_datacurso_heatmap_intrecip', (object) [
            'interventionid' => $interventionid, 'userid' => $student->id, 'returnedat' => null,
        ]);
        return $interventionid;
    }

    /**
     * Read a recipient's returnedat.
     *
     * @param int $interventionid Intervention id.
     * @param \stdClass $student Recipient.
     * @return int|null
     */
    private function returnedat(int $interventionid, \stdClass $student): ?int {
        global $DB;
        $value = $DB->get_field(
            'local_datacurso_heatmap_intrecip',
            'returnedat',
            ['interventionid' => $interventionid, 'userid' => $student->id]
        );
        return $value === null ? null : (int) $value;
    }

    /**
     * Activity on another activity of the course is not a return to the activity of the message.
     */
    public function test_return_requires_activity_on_the_intervention_activity(): void {
        $this->resetAfterTest();
        set_config('enabled_stores', '', 'tool_log');
        $course = $this->getDataGenerator()->create_course();
        $target = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $other = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $interventionid = $this->open_intervention($course, (int) $target->cmid, $student);
        $this->create_raw_logs($course, $student, [time() - self::SAFETY_MARGIN - 1], 'click', (int) $other->cmid);

        $this->assertTrue(aggregator::run(time() + 5));
        $this->assertNull($this->returnedat($interventionid, $student));

        $this->create_raw_logs($course, $student, [time() - self::SAFETY_MARGIN - 1], 'click', (int) $target->cmid);
        $this->assertTrue(aggregator::run(time() + 5));
        $this->assertNotNull($this->returnedat($interventionid, $student));
    }

    /**
     * A logged view of another activity is not a return; a view of the message's activity is.
     */
    public function test_logstore_return_requires_a_view_of_the_intervention_activity(): void {
        $this->resetAfterTest();
        set_config('enabled_stores', 'logstore_standard', 'tool_log');
        $course = $this->getDataGenerator()->create_course();
        $target = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $other = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $interventionid = $this->open_intervention($course, (int) $target->cmid, $student);
        $this->insert_logstore_row([
            'courseid' => $course->id, 'userid' => $student->id, 'contextinstanceid' => $other->cmid,
            'contextid' => \context_module::instance($other->cmid)->id,
        ]);

        $this->assertTrue(aggregator::run(time() + 5));
        $this->assertNull($this->returnedat($interventionid, $student));

        $this->insert_logstore_row([
            'courseid' => $course->id, 'userid' => $student->id, 'contextinstanceid' => $target->cmid,
            'contextid' => \context_module::instance($target->cmid)->id,
        ]);
        $this->assertTrue(aggregator::run(time() + 5));
        $this->assertNotNull($this->returnedat($interventionid, $student));
    }
}
