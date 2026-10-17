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

namespace local_datacurso_heatmap;

use local_datacurso_heatmap\local\config;
use local_datacurso_heatmap\local\state;
use local_datacurso_heatmap\task\purge_logs;

/**
 * Two-tier retention: raw purge is gated by the aggregator's watermarks, daily/hourly aggregates
 * are purged separately by aggretentiondays, and both fall back safely when the new schema is
 * absent.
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
     * Create interaction records with controlled creation timestamps.
     *
     * @param int[] $timestamps Creation times.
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
                'eventid' => sprintf('00000000-0000-4000-8000-%012d', $index + 1),
                'event_type' => 'scroll',
                'element_selector' => 'course-content',
                'value' => 50,
                'timecreated' => $timestamp,
            ]);
        }
        return $ids;
    }

    /**
     * Mark every currently-inserted raw row as already merged, by both watermarks.
     */
    private function mark_everything_aggregated(): void {
        global $DB;
        $maxid = (int) ($DB->get_field_sql('SELECT MAX(id) FROM {local_datacurso_heatmap_logs}') ?: 0);
        state::set('wm_rawid', $maxid);
        state::set('wm_hour', self::FAR_FUTURE);
    }

    /**
     * Records exactly at the cutoff are retained, once already aggregated.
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
        $this->assertTrue($DB->record_exists('local_datacurso_heatmap_logs', ['timecreated' => $cutoff]));
        $this->assertSame(0, $task->purge_before($cutoff));
    }

    /**
     * More than one deletion batch is fully removed without skipping rows.
     */
    public function test_purge_before_deletes_multiple_batches(): void {
        global $DB;
        $this->resetAfterTest();
        $cutoff = 1700000000;
        $this->create_logs(array_merge(array_fill(0, 1005, $cutoff - 1), [$cutoff]));
        $this->mark_everything_aggregated();

        $this->assertSame(1005, (new purge_logs())->purge_before($cutoff));
        $this->assertEquals(1, $DB->count_records('local_datacurso_heatmap_logs'));
        $this->assertTrue($DB->record_exists('local_datacurso_heatmap_logs', ['timecreated' => $cutoff]));
    }

    /**
     * A row old enough by the clock, but above the raw watermark, survives: not yet aggregated.
     */
    public function test_purge_before_respects_raw_watermark(): void {
        global $DB;
        $this->resetAfterTest();
        $cutoff = time();
        $ids = $this->create_logs([$cutoff - 100, $cutoff - 50]);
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
     * A row old enough by the clock and id, but not yet inside a closed hour, also survives.
     */
    public function test_purge_before_respects_hourly_watermark(): void {
        global $DB;
        $this->resetAfterTest();
        $cutoff = time();
        $ids = $this->create_logs([$cutoff - 100]);
        state::set('wm_rawid', $ids[0]);
        // Note: stage_hourly has not reached this row's hour yet.
        state::set('wm_hour', $cutoff - 200);

        $deleted = (new purge_logs())->purge_before($cutoff);

        $this->assertSame(0, $deleted);
        $this->assertTrue($DB->record_exists('local_datacurso_heatmap_logs', ['id' => $ids[0]]));
    }

    /**
     * With neither watermark ever set (fresh state rows), nothing is purged yet.
     */
    public function test_purge_before_purges_nothing_before_first_aggregator_run(): void {
        global $DB;
        $this->resetAfterTest();
        $this->create_logs([time() - 1000]);

        $this->assertSame(0, (new purge_logs())->purge_before(time()));
        $this->assertEquals(1, $DB->count_records('local_datacurso_heatmap_logs'));
    }

    /**
     * With the state/daily/hourly schema absent, purge_before() falls back to a plain, unconditional time-based purge
     * so tonight's cron does not fatal pre-upgrade.
     */
    public function test_purge_before_falls_back_without_schema(): void {
        global $DB;
        $this->resetAfterTest();
        $dbman = $DB->get_manager();
        foreach (['local_datacurso_heatmap_state', 'local_datacurso_heatmap_daily', 'local_datacurso_heatmap_hourly'] as $name) {
            $table = new \xmldb_table($name);
            if ($dbman->table_exists($table)) {
                $dbman->drop_table($table);
            }
        }
        try {
            $cutoff = time();
            $this->create_logs([$cutoff - 100, $cutoff + 100]);

            $deleted = (new purge_logs())->purge_before($cutoff);

            $this->assertSame(1, $deleted);
            $this->assertEquals(1, $DB->count_records('local_datacurso_heatmap_logs'));
        } finally {
            // MySQL/MariaDB DDL implicitly commits, so PHPUnit's per-test transaction rollback
            // cannot undo drop_table(): restore all three so later tests are unaffected.
            $this->restore_table_from_install_xml('local_datacurso_heatmap_state');
            $this->restore_table_from_install_xml('local_datacurso_heatmap_daily');
            $this->restore_table_from_install_xml('local_datacurso_heatmap_hourly');
        }
    }

    /**
     * The scheduled task uses a safe default without admin configuration.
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
        $this->assertTrue($DB->record_exists('local_datacurso_heatmap_logs', ['timecreated' => $now - 13 * DAYSECS]));
    }

    /**
     * An administrator-configured retention window is honoured by the scheduled task.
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
        $this->assertTrue($DB->record_exists('local_datacurso_heatmap_logs', ['timecreated' => $now - 29 * DAYSECS]));
    }

    /**
     * An out-of-range configured retention window is clamped before it is used.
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
        $this->assertTrue($DB->record_exists('local_datacurso_heatmap_logs', ['timecreated' => $kept]));
    }

    /**
     * Daily aggregates older than aggretentiondays are purged; recent ones survive.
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
     */
    public function test_execute_purges_stale_hourly_aggregates(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('aggretentiondays', 30, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course();
        $now = time();
        $DB->insert_record('local_datacurso_heatmap_hourly', (object) [
            'courseid' => $course->id, 'groupid' => 0,
            'hourstart' => $now - 40 * DAYSECS, 'activeusers' => 1, 'seconds' => 10,
        ]);
        $DB->insert_record('local_datacurso_heatmap_hourly', (object) [
            'courseid' => $course->id, 'groupid' => 0,
            'hourstart' => $now - 10 * DAYSECS, 'activeusers' => 1, 'seconds' => 10,
        ]);

        (new purge_logs())->execute();

        $this->assertEquals(1, $DB->count_records('local_datacurso_heatmap_hourly'));
        $this->assertTrue($DB->record_exists('local_datacurso_heatmap_hourly', ['hourstart' => $now - 10 * DAYSECS]));
    }

    /**
     * execute() records purge bookkeeping in state, for the health panel.
     */
    public function test_execute_updates_purge_state(): void {
        $this->resetAfterTest();
        $before = time();

        (new purge_logs())->execute();

        $this->assertGreaterThanOrEqual($before, state::get('lastpurge'));
    }

    /**
     * With the state/daily/hourly schema absent, execute() still purges raw logs by clock time  alone and never touches state.
     */
    public function test_execute_falls_back_without_schema(): void {
        global $DB;
        $this->resetAfterTest();
        $dbman = $DB->get_manager();
        foreach (['local_datacurso_heatmap_state', 'local_datacurso_heatmap_daily', 'local_datacurso_heatmap_hourly'] as $name) {
            $table = new \xmldb_table($name);
            if ($dbman->table_exists($table)) {
                $dbman->drop_table($table);
            }
        }
        try {
            $now = time();
            $this->create_logs([$now - 15 * DAYSECS, $now - 13 * DAYSECS]);

            (new purge_logs())->execute();

            $this->assertEquals(1, $DB->count_records('local_datacurso_heatmap_logs'));
        } finally {
            // MySQL/MariaDB DDL implicitly commits, so PHPUnit's per-test transaction rollback
            // cannot undo drop_table(): restore all three so later tests are unaffected.
            $this->restore_table_from_install_xml('local_datacurso_heatmap_state');
            $this->restore_table_from_install_xml('local_datacurso_heatmap_daily');
            $this->restore_table_from_install_xml('local_datacurso_heatmap_hourly');
        }
    }

    /**
     * Recreate a plugin table from db/install.xml after a test intentionally dropped it.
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
