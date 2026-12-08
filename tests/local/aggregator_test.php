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

    /** @var int Monotonic visit id suffix shared by every generated row. */
    private static int $visitsequence = 0;

    /**
     * Insert stored visit rows with controlled timestamps, one visit per timestamp.
     *
     * @param \stdClass $course Course record.
     * @param \stdClass $user User record.
     * @param int[] $timestamps One visit per timestamp (its creation and last update time).
     * @param string $measure What each visit measured: 'time', 'scroll', 'rageclick' or 'deadclick'.
     * @param int|null $cmid Course module id, or null for the course page.
     * @param float $value Seconds or scroll percentage; frustration visits count one click.
     */
    private function create_raw_logs(
        \stdClass $course,
        \stdClass $user,
        array $timestamps,
        string $measure = 'time',
        ?int $cmid = null,
        float $value = 1.0
    ): void {
        global $DB;
        $records = [];
        foreach ($timestamps as $timestamp) {
            self::$visitsequence++;
            $records[] = (object) [
                'courseid' => $course->id,
                'userid' => $user->id,
                'cmid' => $cmid,
                'visitid' => sprintf('00000000-0000-4000-8000-%012d', self::$visitsequence),
                'lastseq' => 1,
                'seconds' => $measure === 'time' ? $value : 0,
                'maxscroll' => $measure === 'scroll' ? (int) $value : 0,
                'rageclicks' => $measure === 'rageclick' ? 1 : 0,
                'deadclicks' => $measure === 'deadclick' ? 1 : 0,
                'timecreated' => $timestamp,
                'timemodified' => $timestamp,
            ];
        }
        $DB->insert_records('local_datacurso_heatmap_logs', $records);
    }

    /**
     * Insert a standard-logstore row with sane defaults, overridable per scenario.
     *
     * @param array $overrides Column values overriding the defaults.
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
     *
     * Case: MDL-INT-011.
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
        // A stored row is only served for a course at or over the minimum group size today.
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        $this->getDataGenerator()->create_and_enrol($coursea, 'student');
        population::reset_cache();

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
        // Enrolling A's student gave it a revision row, dirty and never viewed (the cleanup stage
        // drops the views of unviewed courses): it is a viewed course whose stored row is current.
        course_revision::touch_viewed((int) $coursea->id);
        course_revision::clear_dirty_if((int) $coursea->id, $datareva);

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
     *
     * Case: MDL-INT-011.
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
     *
     * Case: MDL-INT-011.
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
     *
     * Case: MDL-INT-009.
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
        $this->assertSame(5, (int) $daily->seconds);

        // Re-run with no new data: nothing left to merge, no double counting.
        $this->assertFalse(aggregator::run(time() + 5));
        $daily = $DB->get_record(
            'local_datacurso_heatmap_daily',
            ['courseid' => $course->id, 'cmid' => 0, 'userid' => $user->id]
        );
        $this->assertSame(5, (int) $daily->seconds);
    }

    /**
     * A row newer than the safety margin is left unmerged and does not advance the watermark.
     *
     * Case: MDL-INT-009.
     * Case: MDL-E2E-001.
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
     *
     * Case: MDL-INT-009.
     * Case: MDL-E2E-001.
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
            'timemodified',
            time() - self::SAFETY_MARGIN - 1,
            ['courseid' => $course->id]
        );

        $this->assertTrue(aggregator::run(time() + 5));
        $daily = $DB->get_record(
            'local_datacurso_heatmap_daily',
            ['courseid' => $course->id, 'cmid' => 0, 'userid' => $user->id]
        );
        $this->assertSame(1, (int) $daily->seconds);
        $this->assertGreaterThan(0, state::get('wm_rawid'));

        // Re-running again must not merge it a second time.
        $this->assertFalse(aggregator::run(time() + 5));
        $daily = $DB->get_record(
            'local_datacurso_heatmap_daily',
            ['courseid' => $course->id, 'cmid' => 0, 'userid' => $user->id]
        );
        $this->assertSame(1, (int) $daily->seconds);
    }

    /**
     * Only genuine, non-anonymous, non-logged-in-as course_module views from a real course count.
     *
     * Case: MDL-INT-009.
     * Case: MDL-INT-007.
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
     *
     * Case: MDL-INT-009.
     */
    public function test_report_never_queries_logstore(): void {
        $source = file_get_contents(__DIR__ . '/../../classes/local/report.php');
        $this->assertStringNotContainsString('logstore_standard_log', $source);
    }

    /**
     * With the standard logstore disabled, its stage cleanly no-ops instead of erroring.
     *
     * Case: MDL-INT-018.
     * Case: MDL-INT-053.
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
     *
     * Case: MDL-INT-009.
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
     *
     * Case: MDL-INT-009.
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
        $this->assertSame(2500, (int) $daily->seconds);
    }

    /**
     * Only closed hours are merged; distinct active users are correct.
     *
     * Case: MDL-INT-009.
     * Case: MDL-INT-024.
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
     *
     * Case: MDL-INT-024.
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
    }

    /**
     * A per-group row is written for the group a trackable active user belongs to.
     *
     * Case: MDL-INT-009.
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

        // Reproduce the buggy seeding: wm_hour pinned at the CURRENT hour on a site with
        // pre-existing raw history.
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
     * Recreate a plugin table from db/install.xml after a test intentionally dropped it to
     * exercise a schema-absent fallback path. See the docblock on the call site for why this is
     * necessary: DDL (DROP/CREATE TABLE) implicitly commits on MySQL/MariaDB, so it survives the
     * transaction rollback PHPUnit otherwise relies on for test isolation.
     *
     * @param string $tablename Table name, without prefix.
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
     *
     * Case: MDL-INT-009.
     */
    public function test_frustration_events_merge_into_daily_counters(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $cm = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $user = $this->getDataGenerator()->create_user();
        $old = time() - self::SAFETY_MARGIN - 100;
        $this->create_raw_logs($course, $user, [$old, $old, $old], 'rageclick', $cm->cmid);
        $this->create_raw_logs($course, $user, [$old, $old], 'deadclick', $cm->cmid);

        $this->assertTrue(aggregator::run(time() + 5));

        $daily = $DB->get_record(
            'local_datacurso_heatmap_daily',
            ['courseid' => $course->id, 'cmid' => $cm->cmid, 'userid' => $user->id]
        );
        $this->assertSame(3, (int) $daily->rageclicks);
        $this->assertSame(2, (int) $daily->deadclicks);

        // Re-running must not double-count, exactly like seconds/maxscroll.
        $this->assertFalse(aggregator::run(time() + 5));
        $daily = $DB->get_record(
            'local_datacurso_heatmap_daily',
            ['courseid' => $course->id, 'cmid' => $cm->cmid, 'userid' => $user->id]
        );
        $this->assertSame(3, (int) $daily->rageclicks);
        $this->assertSame(2, (int) $daily->deadclicks);
    }

    /**
     * A visit updated after it was merged adds only what it gained since, and a rerun adds nothing.
     *
     * Case: MDL-INT-009.
     * Case: MDL-INT-058.
     */
    public function test_updated_visit_merges_only_its_gain(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $cm = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $user = $this->getDataGenerator()->create_user();
        $old = time() - self::SAFETY_MARGIN - 100;
        $this->create_raw_logs($course, $user, [$old], 'time', (int) $cm->cmid, 30.0);
        $this->assertTrue(aggregator::run(time() + 5));

        // The visit goes on: the ingestor adds time, a deeper scroll and a rage click in place.
        $DB->execute(
            'UPDATE {local_datacurso_heatmap_logs}
                SET seconds = 50, maxscroll = 80, rageclicks = 1, lastseq = 2, timemodified = :modified
              WHERE courseid = :courseid',
            ['modified' => $old + 60, 'courseid' => $course->id]
        );
        $this->assertTrue(aggregator::run(time() + 5));
        $this->assertFalse(aggregator::run(time() + 5));

        $daily = $DB->get_records('local_datacurso_heatmap_daily', ['courseid' => $course->id]);
        $this->assertCount(1, $daily);
        $row = reset($daily);
        $this->assertSame(50, (int) $row->seconds);
        $this->assertSame(80, (int) $row->maxscroll);
        $this->assertSame(1, (int) $row->rageclicks);
        $log = $DB->get_record('local_datacurso_heatmap_logs', ['courseid' => $course->id], '*', MUST_EXIST);
        $this->assertEquals(50, $log->mergedseconds);
        $this->assertEquals(1, $log->mergedrage);
    }

    /**
     * Visits updated in the same second are all merged, even across batch boundaries.
     */
    public function test_rows_updated_in_the_same_second_cross_batches(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('aggregatebatch', '1000', 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $old = time() - self::SAFETY_MARGIN - 100;
        $this->create_raw_logs($course, $user, array_fill(0, 1500, $old));

        $this->assertTrue(aggregator::run(time() - 1));
        $this->assertTrue(aggregator::run(time() - 1));
        $this->assertSame($old, state::get('wm_rawts'));

        $daily = $DB->get_record('local_datacurso_heatmap_daily', ['courseid' => $course->id, 'userid' => $user->id]);
        $this->assertSame(1500, (int) $daily->seconds);
    }

    /**
     * A still-open recipient with genuine post-intervention activity gets
     * `returnedat` marked, but the intervention itself only closes once BOTH 7 days have elapsed
     * AND that activity has actually been ingested (never the wall clock alone) -- a single raw
     * event, safely inside the safety margin, both IS the return and pushes `wm_rawts` far enough
     * forward for this 8-day-old intervention's window to be considered fully ingested.
     *
     * Case: MDL-INT-030.
     * Case: MDL-E2E-007.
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
        // The return 2 days after the message counts; the recent event moves the watermark.
        $this->create_raw_logs($course, $student, [$sent + 2 * DAYSECS, time() - self::SAFETY_MARGIN - 1]);

        $this->assertTrue(aggregator::run(time() + 5));

        $intervention = $DB->get_record('local_datacurso_heatmap_interventions', ['id' => $interventionid]);
        $this->assertNotNull($intervention->closedat);
        $this->assertSame(1, (int) $intervention->returnedcount);
        $this->assertFalse($DB->record_exists('local_datacurso_heatmap_intrecip', ['interventionid' => $interventionid]));
    }

    /**
     * A recipient's return is marked while the window is still open, but nothing closes yet.
     *
     * Case: MDL-INT-030.
     * Case: MDL-E2E-007.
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
     *
     * Case: MDL-INT-030.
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
     *
     * Case: MDL-INT-012.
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
     *
     * Case: MDL-INT-012.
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
     *
     * Case: MDL-INT-012.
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
     *
     * Case: MDL-INT-012.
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
     *
     * @param string $tablename Table name, without prefix.
     * @param string $fieldname Field to recreate.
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
     *
     * Case: MDL-INT-030.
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
        $this->create_raw_logs($course, $student, [time() - self::SAFETY_MARGIN - 1], 'time', (int) $other->cmid);

        $this->assertTrue(aggregator::run(time() + 5));
        $this->assertNull($this->returnedat($interventionid, $student));

        $this->create_raw_logs($course, $student, [time() - self::SAFETY_MARGIN - 1], 'time', (int) $target->cmid);
        $this->assertTrue(aggregator::run(time() + 5));
        $this->assertNotNull($this->returnedat($interventionid, $student));
    }

    /**
     * A logged view of another activity is not a return; a view of the message's activity is.
     *
     * Case: MDL-INT-030.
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
    /**
     * Count the database queries one aggregation run makes over freshly inserted visits.
     *
     * @param int $users Students with visits.
     * @param int $visitsperuser Visits per student, spread over activities and two days.
     * @return int Queries made by aggregator::run().
     */
    private function queries_for_run(int $users, int $visitsperuser): int {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $cms = [];
        for ($i = 0; $i < 4; $i++) {
            $cms[] = (int) $this->getDataGenerator()->create_module('page', ['course' => $course->id])->cmid;
        }
        $old = time() - self::SAFETY_MARGIN - DAYSECS - 100;
        for ($u = 0; $u < $users; $u++) {
            $user = $this->getDataGenerator()->create_user();
            for ($v = 0; $v < $visitsperuser; $v++) {
                $this->create_raw_logs($course, $user, [$old + ($v % 2) * DAYSECS], 'time', $cms[$v % 4], 10.0);
            }
        }
        // Views in the standard log go through the same merge.
        set_config('enabled_stores', 'logstore_standard', 'tool_log');
        $this->aggregate_existing_logstore();
        // Only the merge is measured: the calendar's hourly stage is already up to date and the
        // snapshot prebuild is off.
        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');
        $safe = time() - self::SAFETY_MARGIN;
        state::set('hourly_backfill_seeded', 1);
        state::set('wm_hour', $safe - ($safe % HOURSECS));
        $before = $DB->perf_get_queries();
        aggregator::run(time() + 60);
        return $DB->perf_get_queries() - $before;
    }

    /**
     * Move the logstore watermark past every existing row, so only this test's rows are merged.
     */
    private function aggregate_existing_logstore(): void {
        global $DB;
        state::set('wm_logid', (int) $DB->get_field_sql('SELECT MAX(id) FROM {logstore_standard_log}'));
    }

    /**
     * The merge reads and writes by batch: the number of queries does not grow with the number
     * of visits or of (user, activity, day) keys merged.
     *
     * Case: MDL-INT-009.
     */
    public function test_merge_queries_do_not_grow_with_volume(): void {
        $this->resetAfterTest();
        $small = $this->queries_for_run(5, 4);
        $large = $this->queries_for_run(20, 8);
        $counts = "small run: $small queries, large run: $large queries";
        $this->assertLessThan(60, $small, $counts);
        $this->assertLessThanOrEqual($small + 10, $large, $counts);
    }

    /**
     * A return later than 7 days after the message is never counted, even when the cron that
     * closes the follow-up runs late.
     *
     * Case: MDL-INT-030.
     */
    public function test_return_after_seven_days_is_not_counted_when_the_cron_runs_late(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('enabled_stores', '', 'tool_log');
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_user();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $interventionid = $DB->insert_record('local_datacurso_heatmap_interventions', (object) [
            'courseid' => $course->id, 'cmid' => 0, 'criterion' => 'notviewed', 'criteriondata' => '{}',
            'senderid' => $teacher->id, 'recipientcount' => 1, 'returnedcount' => null,
            'timecreated' => time() - (10 * DAYSECS), 'closedat' => null,
        ]);
        $DB->insert_record('local_datacurso_heatmap_intrecip', (object) [
            'interventionid' => $interventionid, 'userid' => $student->id, 'returnedat' => null,
        ]);
        // The student comes back 9 days after the message; the cron only runs now.
        $this->create_raw_logs($course, $student, [time() - self::SAFETY_MARGIN - 1]);

        aggregator::run(time() + 5);

        $intervention = $DB->get_record('local_datacurso_heatmap_interventions', ['id' => $interventionid]);
        $this->assertSame(0, (int) $intervention->returnedcount);
    }

    /**
     * Daily totals are grouped by UTC day: two visits on the same local evening that fall on both
     * sides of UTC midnight land on two different daily rows, the documented known limit.
     *
     * Case: MDL-INT-052.
     */
    public function test_daily_totals_are_grouped_by_utc_day(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('enabled_stores', '', 'tool_log');
        $this->setTimezone('America/Bogota');
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $midnight = (int) (floor((time() - 2 * DAYSECS) / DAYSECS) * DAYSECS);
        $this->create_raw_logs($course, $student, [$midnight - 1800, $midnight + 1800]);
        $local = \core_date::get_server_timezone_object();
        $this->assertSame(
            (new \DateTimeImmutable('@' . ($midnight - 1800)))->setTimezone($local)->format('Y-m-d'),
            (new \DateTimeImmutable('@' . ($midnight + 1800)))->setTimezone($local)->format('Y-m-d'),
            'both visits are on the same local day'
        );

        aggregator::run(time() + 5);

        $days = $DB->get_fieldset_select(
            'local_datacurso_heatmap_daily',
            'day',
            'courseid = :courseid AND userid = :userid',
            ['courseid' => $course->id, 'userid' => $student->id]
        );
        $this->assertEqualsCanonicalizing([$midnight - DAYSECS, $midnight], array_map('intval', $days));
    }

    /**
     * Without the scheduled tasks the site keeps saving visits, but the totals the report reads only
     * receive them once the merge runs.
     *
     * Case: MDL-INT-037.
     * Case: MDL-INT-009.
     */
    public function test_visits_are_kept_without_cron_and_merged_on_the_next_run(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('enabled_stores', '', 'tool_log');
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $this->create_raw_logs($course, $student, [time() - self::SAFETY_MARGIN - 60]);

        $this->assertSame(1, $DB->count_records('local_datacurso_heatmap_logs', ['courseid' => $course->id]));
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_daily', ['courseid' => $course->id]));

        aggregator::run(time() + 5);

        $this->assertSame(1, $DB->count_records('local_datacurso_heatmap_daily', ['courseid' => $course->id]));
        $this->assertSame(1, $DB->count_records('local_datacurso_heatmap_logs', ['courseid' => $course->id]));
    }

    /**
     * Quizzes, lessons and H5P take their active time from Moodle's own durations (a finished
     * quiz attempt, a completed lesson timer, an H5P attempt) instead of the browser estimate;
     * every other activity keeps the browser estimate.
     *
     * Case: MDL-INT-041.
     */
    public function test_quiz_lesson_and_h5p_time_comes_from_moodle_durations(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('enabled_stores', '', 'tool_log');
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $student = $generator->create_user();
        $generator->enrol_user($student->id, $course->id, 'student');
        $quiz = $generator->create_module('quiz', ['course' => $course->id]);
        $lesson = $generator->create_module('lesson', ['course' => $course->id]);
        $h5p = $generator->create_module('h5pactivity', ['course' => $course->id]);
        $page = $generator->create_module('page', ['course' => $course->id]);
        $when = time() - self::SAFETY_MARGIN - HOURSECS;
        state::set('wm_durts', $when - HOURSECS);

        // Moodle's own durations: a 10-minute quiz attempt, a 7-minute lesson, a 4-minute H5P attempt.
        $DB->insert_record('quiz_attempts', (object) [
            'quiz' => $quiz->id, 'userid' => $student->id, 'attempt' => 1, 'uniqueid' => random_int(100000, 999999),
            'layout' => '', 'currentpage' => 0, 'preview' => 0, 'state' => 'finished',
            'timestart' => $when - 600, 'timefinish' => $when, 'timemodified' => $when, 'timemodifiedoffline' => 0,
        ]);
        $DB->insert_record('lesson_timer', (object) [
            'lessonid' => $lesson->id, 'userid' => $student->id, 'starttime' => $when - 420, 'lessontime' => $when,
            'completed' => 1, 'timemodifiedoffline' => 0,
        ]);
        $DB->insert_record('h5pactivity_attempts', (object) [
            'h5pactivityid' => $h5p->id, 'userid' => $student->id, 'timecreated' => $when - 240, 'timemodified' => $when,
            'attempt' => 1, 'rawscore' => 1, 'maxscore' => 1, 'scaled' => 1, 'duration' => 240, 'completion' => 1,
        ]);
        // The browser estimate of those activities is replaced; the page keeps its own.
        foreach ([$quiz, $lesson, $h5p, $page] as $module) {
            $this->create_raw_logs($course, $student, [$when], 'time', (int) $module->cmid, 30.0);
        }

        aggregator::run(time() + 5);

        $seconds = $DB->get_records_menu(
            'local_datacurso_heatmap_daily',
            ['courseid' => $course->id, 'userid' => $student->id],
            '',
            'cmid, seconds'
        );
        $this->assertEquals(600, $seconds[$quiz->cmid]);
        $this->assertEquals(420, $seconds[$lesson->cmid]);
        $this->assertEquals(240, $seconds[$h5p->cmid]);
        $this->assertEquals(30, $seconds[$page->cmid]);

        // A second run never counts the same durations again.
        aggregator::run(time() + 5);
        $this->assertEquals(600, $DB->get_field('local_datacurso_heatmap_daily', 'seconds', ['cmid' => $quiz->cmid]));
    }
    /**
     * A book keeps its active time and deepest scroll per chapter: each chapter gets its own daily
     * row, and the book's chapterid 0 row only keeps what belongs to no chapter, so adding the
     * rows up still gives the book's totals.
     *
     * Case: MDL-INT-041.
     */
    public function test_book_time_and_scroll_are_kept_per_chapter(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('enabled_stores', '', 'tool_log');
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $student = $generator->create_user();
        $generator->enrol_user($student->id, $course->id, 'student');
        $book = $generator->create_module('book', ['course' => $course->id]);
        $when = time() - self::SAFETY_MARGIN - HOURSECS;
        $visits = [[11, 40.0, 60], [11, 20.0, 90], [12, 15.0, 30], [0, 5.0, 10]];
        foreach ($visits as $index => [$chapterid, $seconds, $scroll]) {
            $DB->insert_record('local_datacurso_heatmap_logs', (object) [
                'courseid' => $course->id, 'userid' => $student->id, 'cmid' => $book->cmid, 'chapterid' => $chapterid,
                'visitid' => sprintf('00000000-0000-4000-8000-%012d', 900 + $index), 'lastseq' => 1,
                'seconds' => $seconds, 'maxscroll' => $scroll, 'timecreated' => $when, 'timemodified' => $when,
            ]);
        }

        aggregator::run(time() + 5);

        $rows = $DB->get_records(
            'local_datacurso_heatmap_daily',
            ['courseid' => $course->id, 'cmid' => $book->cmid],
            'chapterid ASC',
            'chapterid, seconds, maxscroll'
        );
        $this->assertSame([0, 11, 12], array_map('intval', array_keys($rows)));
        $this->assertEquals([5, 10], [$rows[0]->seconds, $rows[0]->maxscroll]);
        $this->assertEquals([60, 90], [$rows[11]->seconds, $rows[11]->maxscroll]);
        $this->assertEquals([15, 30], [$rows[12]->seconds, $rows[12]->maxscroll]);

        $total = $DB->get_record_sql(
            'SELECT SUM(seconds) AS seconds, MAX(maxscroll) AS maxscroll FROM {local_datacurso_heatmap_daily} WHERE cmid = ?',
            [$book->cmid]
        );
        $this->assertEquals([80, 90], [$total->seconds, $total->maxscroll]);

        // A second run never counts the same visits again.
        aggregator::run(time() + 5);
        $this->assertEquals(60, $DB->get_field('local_datacurso_heatmap_daily', 'seconds', ['chapterid' => 11]));
    }
}
