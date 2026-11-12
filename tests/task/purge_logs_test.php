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

namespace local_datacurso_heatmap\task;

use local_datacurso_heatmap\local\config;
use local_datacurso_heatmap\local\state;

/**
 * Two-tier retention: the visit purge is gated by the aggregator's watermarks, and daily/hourly
 * aggregates are purged separately by aggretentiondays.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\task\purge_logs
 */
final class purge_logs_test extends \advanced_testcase {
    /** @var int A cutoff far enough in the future that "everything aggregated" never blocks a test. */
    private const FAR_FUTURE = PHP_INT_MAX - 1000;

    /**
     * Create visit records with controlled last update times.
     *
     * @param int[] $timestamps Creation and last update times.
     * @return int[] Inserted ids, in the same order as $timestamps.
     */
    private function create_logs(array $timestamps): array {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $ids = [];
        foreach ($timestamps as $index => $timestamp) {
            $ids[] = $DB->insert_record('local_datacurso_heatmap_logs', (object) [
                'courseid' => $course->id,
                'userid' => $student->id,
                'cmid' => null,
                'visitid' => sprintf('00000000-0000-4000-8000-%012d', $index + 1),
                'maxscroll' => 50,
                'timecreated' => $timestamp,
                'timemodified' => $timestamp,
            ]);
        }
        return $ids;
    }

    /**
     * Mark every currently-inserted raw row as already merged, by both watermarks.
     */
    private function mark_everything_aggregated(): void {
        global $DB;
        $last = $DB->get_record_sql('SELECT MAX(timemodified) AS ts, MAX(id) AS id FROM {local_datacurso_heatmap_logs}');
        state::set('wm_rawts', (int) $last->ts);
        state::set('wm_rawid', (int) $last->id);
        state::set('wm_hour', self::FAR_FUTURE);
    }

    /**
     * Records exactly at the cutoff are retained, once already aggregated.
     *
     * Case: MDL-INT-010.
     */
    public function test_purge_before_preserves_cutoff_and_recent_data(): void {
        global $DB;
        $this->resetAfterTest();
        $cutoff = 1700000000;
        $this->create_logs([$cutoff - 1, $cutoff, $cutoff + 1]);
        $this->mark_everything_aggregated();
        $task = new purge_logs();

        $this->assertSame(1, $task->purge_before($cutoff));
        $this->assertEquals(2, $DB->count_records('local_datacurso_heatmap_logs'));
        $this->assertTrue($DB->record_exists('local_datacurso_heatmap_logs', ['timemodified' => $cutoff]));
        $this->assertSame(0, $task->purge_before($cutoff));
    }

    /**
     * More than one deletion batch is fully removed without skipping rows.
     *
     * Case: MDL-INT-010.
     */
    public function test_purge_before_deletes_multiple_batches(): void {
        global $DB;
        $this->resetAfterTest();
        $cutoff = 1700000000;
        $this->create_logs(array_merge(array_fill(0, 1005, $cutoff - 1), [$cutoff]));
        $this->mark_everything_aggregated();

        $this->assertSame(1005, (new purge_logs())->purge_before($cutoff));
        $this->assertEquals(1, $DB->count_records('local_datacurso_heatmap_logs'));
        $this->assertTrue($DB->record_exists('local_datacurso_heatmap_logs', ['timemodified' => $cutoff]));
    }

    /**
     * A row old enough by the clock, but past the visit watermark, survives: not yet aggregated.
     *
     * Case: MDL-INT-010.
     */
    public function test_purge_before_respects_raw_watermark(): void {
        global $DB;
        $this->resetAfterTest();
        $cutoff = time();
        $ids = $this->create_logs([$cutoff - 100, $cutoff - 50]);
        state::set('wm_rawts', $cutoff - 100);
        state::set('wm_rawid', $ids[0]);
        state::set('wm_hour', self::FAR_FUTURE);

        $deleted = (new purge_logs())->purge_before($cutoff);

        $this->assertSame(1, $deleted);
        $this->assertTrue(
            $DB->record_exists('local_datacurso_heatmap_logs', ['id' => $ids[1]]),
            'The not-yet-aggregated row above the raw watermark must survive purge.'
        );
    }

    /**
     * A row old enough and merged, but not yet inside a closed hour, also survives.
     *
     * Case: MDL-INT-010.
     */
    public function test_purge_before_respects_hourly_watermark(): void {
        global $DB;
        $this->resetAfterTest();
        $cutoff = time();
        $ids = $this->create_logs([$cutoff - 100]);
        state::set('wm_rawts', $cutoff - 100);
        state::set('wm_rawid', $ids[0]);
        // Note: stage_hourly has not reached this row's hour yet.
        state::set('wm_hour', $cutoff - 200);

        $deleted = (new purge_logs())->purge_before($cutoff);

        $this->assertSame(0, $deleted);
        $this->assertTrue($DB->record_exists('local_datacurso_heatmap_logs', ['id' => $ids[0]]));
    }

    /**
     * With neither watermark ever set (fresh state rows), nothing is purged yet.
     *
     * Case: MDL-INT-010.
     */
    public function test_purge_before_purges_nothing_before_first_aggregator_run(): void {
        global $DB;
        $this->resetAfterTest();
        $this->create_logs([time() - 1000]);

        $this->assertSame(0, (new purge_logs())->purge_before(time()));
        $this->assertEquals(1, $DB->count_records('local_datacurso_heatmap_logs'));
    }

    /**
     * The scheduled task uses a safe default without admin configuration.
     *
     * Case: MDL-INT-010.
     */
    public function test_execute_defaults_to_fourteen_days(): void {
        global $DB;
        $this->resetAfterTest();
        $now = time();
        $this->create_logs([$now - 15 * DAYSECS, $now - 13 * DAYSECS]);
        $this->mark_everything_aggregated();

        (new purge_logs())->execute();
        $this->assertSame(14, config::DEFAULT_RETENTION_DAYS);
        $this->assertEquals(1, $DB->count_records('local_datacurso_heatmap_logs'));
        $this->assertTrue($DB->record_exists('local_datacurso_heatmap_logs', ['timemodified' => $now - 13 * DAYSECS]));
    }

    /**
     * An administrator-configured retention window is honoured by the scheduled task.
     *
     * Case: MDL-INT-010.
     */
    public function test_execute_honours_configured_retention(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('retentiondays', 30, 'local_datacurso_heatmap');
        $now = time();
        $this->create_logs([$now - 31 * DAYSECS, $now - 29 * DAYSECS]);
        $this->mark_everything_aggregated();

        (new purge_logs())->execute();
        $this->assertEquals(1, $DB->count_records('local_datacurso_heatmap_logs'));
        $this->assertTrue($DB->record_exists('local_datacurso_heatmap_logs', ['timemodified' => $now - 29 * DAYSECS]));
    }

    /**
     * An out-of-range configured retention window is clamped before it is used.
     *
     * Case: MDL-INT-010.
     * Case: MDL-UNIT-003.
     */
    public function test_execute_clamps_out_of_range_retention(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('retentiondays', 0, 'local_datacurso_heatmap');
        // Note: execute() reads its own clock, later than this one: model cron running a few seconds after setup.
        $now = time() - 5;
        // The kept row sits an hour inside the clamped 1-day window, not on its edge, so the clock
        // advancing before execute() cannot purge it; an unclamped 0-day window still would.
        $kept = $now - DAYSECS + HOURSECS;
        $this->create_logs([$now - 2 * DAYSECS, $kept]);
        $this->mark_everything_aggregated();

        (new purge_logs())->execute();
        $this->assertEquals(1, $DB->count_records('local_datacurso_heatmap_logs'));
        $this->assertTrue($DB->record_exists('local_datacurso_heatmap_logs', ['timemodified' => $kept]));
    }

    /**
     * Daily aggregates older than aggretentiondays are purged; recent ones survive.
     *
     * Case: MDL-INT-010.
     */
    public function test_execute_purges_stale_daily_aggregates(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('aggretentiondays', 30, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $now = time();
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $course->id, 'cmid' => 0, 'userid' => $user->id,
            'day' => $now - 40 * DAYSECS, 'clicks' => 1, 'seconds' => 0, 'maxscroll' => 0,
            'views' => 0, 'rageclicks' => 0, 'deadclicks' => 0, 'timemodified' => $now,
        ]);
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $course->id, 'cmid' => 0, 'userid' => $user->id,
            'day' => $now - 10 * DAYSECS, 'clicks' => 1, 'seconds' => 0, 'maxscroll' => 0,
            'views' => 0, 'rageclicks' => 0, 'deadclicks' => 0, 'timemodified' => $now,
        ]);

        (new purge_logs())->execute();

        $this->assertEquals(1, $DB->count_records('local_datacurso_heatmap_daily'));
        $this->assertTrue($DB->record_exists('local_datacurso_heatmap_daily', ['day' => $now - 10 * DAYSECS]));
    }

    /**
     * Report-snapshots: purging daily rows under a retention shorter than findings' 360-day prior
     * window invalidates every course's snapshots (bump_all), and only then.
     */
    public function test_execute_bumps_every_course_revision_when_daily_rows_are_purged(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('aggretentiondays', 30, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course();
        $other = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        \local_datacurso_heatmap\local\course_revision::bump([$course->id, $other->id]);
        // Viewed courses: their revision rows are not inactive.
        $DB->set_field('local_datacurso_heatmap_crev', 'lastviewed', time());
        $now = time();
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $course->id, 'cmid' => 0, 'userid' => $user->id,
            'day' => $now - 40 * DAYSECS, 'clicks' => 1, 'seconds' => 0, 'maxscroll' => 0,
            'views' => 0, 'rageclicks' => 0, 'deadclicks' => 0, 'timemodified' => $now,
        ]);

        (new purge_logs())->execute();

        foreach ([$course->id, $other->id] as $courseid) {
            $this->assertSame(2, (int) $DB->get_field('local_datacurso_heatmap_crev', 'datarev', ['courseid' => $courseid]));
        }
    }

    /**
     * No daily row deleted, or a retention that covers the 360-day window: no bump at all.
     */
    public function test_execute_does_not_bump_revisions_without_a_relevant_purge(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        \local_datacurso_heatmap\local\course_revision::bump([$course->id]);
        $DB->set_field('local_datacurso_heatmap_crev', 'lastviewed', time());

        // Nothing old enough to purge under a short retention.
        set_config('aggretentiondays', 30, 'local_datacurso_heatmap');
        (new purge_logs())->execute();
        $this->assertSame(1, (int) $DB->get_field('local_datacurso_heatmap_crev', 'datarev', ['courseid' => $course->id]));

        // Something purged, but under a retention long enough to never affect a snapshot.
        set_config('aggretentiondays', 400, 'local_datacurso_heatmap');
        $now = time();
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $course->id, 'cmid' => 0, 'userid' => $user->id,
            'day' => $now - 500 * DAYSECS, 'clicks' => 1, 'seconds' => 0, 'maxscroll' => 0,
            'views' => 0, 'rageclicks' => 0, 'deadclicks' => 0, 'timemodified' => $now,
        ]);
        (new purge_logs())->execute();
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_daily'));
        $this->assertSame(1, (int) $DB->get_field('local_datacurso_heatmap_crev', 'datarev', ['courseid' => $course->id]));
    }

    /**
     * Hourly aggregates older than aggretentiondays are purged the same way.
     *
     * Case: MDL-INT-010.
     */
    public function test_execute_purges_stale_hourly_aggregates(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('aggretentiondays', 30, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course();
        $now = time();
        $DB->insert_record('local_datacurso_heatmap_hourly', (object) [
            'courseid' => $course->id, 'groupid' => 0,
            'hourstart' => $now - 40 * DAYSECS, 'activeusers' => 1,
        ]);
        $DB->insert_record('local_datacurso_heatmap_hourly', (object) [
            'courseid' => $course->id, 'groupid' => 0,
            'hourstart' => $now - 10 * DAYSECS, 'activeusers' => 1,
        ]);

        (new purge_logs())->execute();

        $this->assertEquals(1, $DB->count_records('local_datacurso_heatmap_hourly'));
        $this->assertTrue($DB->record_exists('local_datacurso_heatmap_hourly', ['hourstart' => $now - 10 * DAYSECS]));
    }

    /**
     * Follow-up messages older than the aggregate retention are deleted with their recipients;
     * recent ones are kept.
     *
     * Case: MDL-INT-010.
     */
    public function test_execute_purges_followups_past_aggregate_retention(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('aggretentiondays', 30, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $ids = [];
        foreach ([40, 10] as $age) {
            $ids[$age] = $DB->insert_record('local_datacurso_heatmap_interventions', (object) [
                'courseid' => $course->id, 'cmid' => 0, 'criterion' => 'test', 'criteriondata' => '{}',
                'senderid' => 2, 'recipientcount' => 1, 'returnedcount' => 0,
                'timecreated' => time() - $age * DAYSECS, 'closedat' => time() - ($age - 7) * DAYSECS,
            ]);
            $DB->insert_record('local_datacurso_heatmap_intrecip', (object) [
                'interventionid' => $ids[$age], 'userid' => $student->id,
            ]);
        }

        (new purge_logs())->execute();

        $this->assertFalse($DB->record_exists('local_datacurso_heatmap_interventions', ['id' => $ids[40]]));
        $this->assertFalse($DB->record_exists('local_datacurso_heatmap_intrecip', ['interventionid' => $ids[40]]));
        $this->assertTrue($DB->record_exists('local_datacurso_heatmap_interventions', ['id' => $ids[10]]));
        $this->assertTrue($DB->record_exists('local_datacurso_heatmap_intrecip', ['interventionid' => $ids[10]]));
    }

    /**
     * Snapshots, course revisions and category rollups of courses or categories that no longer
     * exist are deleted.
     */
    public function test_execute_purges_rows_of_deleted_courses_and_categories(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $gone = (int) $DB->get_field_sql('SELECT MAX(id) FROM {course}') + 1000;
        $gonecategory = (int) $DB->get_field_sql('SELECT MAX(id) FROM {course_categories}') + 1000;
        foreach ([(int) $course->id, $gone] as $courseid) {
            $this->insert_snapshot($courseid);
            $this->insert_revision($courseid, time());
        }
        foreach ([(int) $course->category, $gonecategory] as $categoryid) {
            $DB->insert_record('local_datacurso_heatmap_catsnap', (object) [
                'categoryid' => $categoryid, 'viewkey' => 'last30', 'variant' => 'UTC', 'windowstart' => 0,
                'windowend' => 1, 'settingshash' => 'x', 'payload' => '{}', 'builtat' => time(), 'lastviewed' => time(),
            ]);
        }

        (new purge_logs())->execute();

        $this->assertSame([(int) $course->id], array_map('intval', $DB->get_fieldset_select(
            'local_datacurso_heatmap_snap',
            'courseid',
            '1 = 1'
        )));
        $this->assertSame([(int) $course->id], array_map('intval', $DB->get_fieldset_select(
            'local_datacurso_heatmap_crev',
            'courseid',
            '1 = 1'
        )));
        $this->assertSame([(int) $course->category], array_map('intval', $DB->get_fieldset_select(
            'local_datacurso_heatmap_catsnap',
            'categoryid',
            '1 = 1'
        )));
    }

    /**
     * The revision row of a course nobody viewed for twice the snapshot lifetime is deleted once
     * the course has no snapshot left; a course that still has snapshots, or was viewed recently,
     * keeps it.
     *
     * Case: MDL-INT-011.
     */
    public function test_execute_purges_revisions_of_inactive_courses(): void {
        global $DB;
        $this->resetAfterTest();
        $old = time() - (2 * config::snapshot_keepdays() + 1) * DAYSECS;
        $inactive = $this->getDataGenerator()->create_course();
        $withsnapshot = $this->getDataGenerator()->create_course();
        $recent = $this->getDataGenerator()->create_course();
        $this->insert_revision((int) $inactive->id, $old);
        $this->insert_revision((int) $withsnapshot->id, $old);
        $this->insert_snapshot((int) $withsnapshot->id, 'inst:last30');
        $this->insert_revision((int) $recent->id, time());

        (new purge_logs())->execute();

        $this->assertFalse($DB->record_exists('local_datacurso_heatmap_crev', ['courseid' => $inactive->id]));
        $this->assertTrue($DB->record_exists('local_datacurso_heatmap_crev', ['courseid' => $withsnapshot->id]));
        $this->assertTrue($DB->record_exists('local_datacurso_heatmap_crev', ['courseid' => $recent->id]));
    }

    /**
     * Insert one snapshot row.
     *
     * @param int $courseid Course id.
     * @param string $viewkey View key.
     * @return void
     */
    private function insert_snapshot(int $courseid, string $viewkey = 'matrix:last30'): void {
        global $DB;
        $DB->insert_record('local_datacurso_heatmap_snap', (object) [
            'courseid' => $courseid, 'groupid' => 0, 'viewkey' => $viewkey, 'variant' => 'UTC',
            'windowstart' => 0, 'windowend' => 1, 'datarev' => 1, 'cacherev' => 0, 'settingshash' => 'x',
            'payload' => '{"v":1,"data":[]}', 'builtat' => time(),
        ]);
    }

    /**
     * Insert one course revision row.
     *
     * @param int $courseid Course id.
     * @param int $lastviewed Last report view.
     * @return void
     */
    private function insert_revision(int $courseid, int $lastviewed): void {
        global $DB;
        $DB->insert_record('local_datacurso_heatmap_crev', (object) [
            'courseid' => $courseid, 'datarev' => 1, 'dirty' => 0, 'gradefp' => '',
            'lastviewed' => $lastviewed, 'lastbuilt' => 0,
        ]);
    }

    /**
     * execute() records purge bookkeeping in state, for the health panel.
     *
     * Case: MDL-INT-010.
     * Case: MDL-INT-036.
     */
    public function test_execute_updates_purge_state(): void {
        $this->resetAfterTest();
        $before = time();

        (new purge_logs())->execute();

        $this->assertGreaterThanOrEqual($before, state::get('lastpurge'));
    }

    /**
     * A run stops between batches once its time budget is spent, says how many rows are left, and
     * the next run carries on where it stopped.
     */
    public function test_execute_stops_at_the_time_budget_and_the_next_run_finishes(): void {
        global $DB;
        $this->resetAfterTest();
        $old = time() - 100 * DAYSECS;
        $this->create_logs(array_fill(0, 2500, $old));
        $this->mark_everything_aggregated();

        $first = new purge_logs();
        $first->set_time_budget(0);
        $first->execute();

        $this->assertEquals(1500, $DB->count_records('local_datacurso_heatmap_logs'));
        $this->expectOutputRegex('/1500 .*local_datacurso_heatmap_logs.*next run/');

        (new purge_logs())->execute();

        $this->assertEquals(0, $DB->count_records('local_datacurso_heatmap_logs'));
    }

    /**
     * The aggregate and follow-up purges share the same budget: a spent budget stops each table
     * after one batch, and nothing is ever left half deleted.
     */
    public function test_time_budget_also_bounds_the_aggregate_purge(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $day = time() - 1000 * DAYSECS;
        $rows = [];
        for ($i = 0; $i < 1200; $i++) {
            $rows[] = (object) ['courseid' => $course->id, 'cmid' => $i, 'chapterid' => 0, 'userid' => 2, 'day' => $day];
        }
        $DB->insert_records('local_datacurso_heatmap_daily', $rows);

        $task = new purge_logs();
        $task->set_time_budget(0);
        $task->execute();

        $this->assertEquals(200, $DB->count_records('local_datacurso_heatmap_daily'));
        $this->expectOutputRegex('/200 .*local_datacurso_heatmap_daily.*next run/');
    }

    /**
     * Each run gets the time budget configured in the settings (purgetimelimit), and tells it
     * when it stops early.
     */
    public function test_execute_uses_the_configured_time_budget(): void {
        $this->resetAfterTest();
        set_config('purgetimelimit', 600, 'local_datacurso_heatmap');

        $this->assertSame(600, (new purge_logs())->get_time_budget());

        unset_config('purgetimelimit', 'local_datacurso_heatmap');
        $this->assertSame(purge_logs::TIME_BUDGET_SECONDS, (new purge_logs())->get_time_budget());
    }

    /**
     * Recreate a plugin table from db/install.xml after a test intentionally dropped it.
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
}
