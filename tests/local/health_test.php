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
 * Data-health summary: lag, backfill progress, logstore status, retention recommendation.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\health
 */
final class health_test extends \advanced_testcase {
    /**
     * Mark core's own task_scheduled record for the aggregation task as
     * having last run at a given time (and, optionally, disabled), so {@see health::summary()}'s
     * task-based `stalelag` check has something other than "never ran" to read. A fresh PHPUnit
     * install ships this row with `lastruntime = 0`, which {@see health::summary()} now correctly
     * reads as "never ran while enabled" -- exactly why every test that wants a HEALTHY task must
     * set this explicitly, rather than relying on the previous data-lag-only heuristic.
     *
     * @param int $lastruntime Last run time to record.
     * @param bool $disabled Whether the task is disabled.
     */
    private function mark_aggregate_task(int $lastruntime, bool $disabled = false): void {
        global $DB;
        $DB->set_field(
            'task_scheduled',
            'lastruntime',
            $lastruntime,
            ['classname' => '\\local_datacurso_heatmap\\task\\aggregate_task']
        );
        $DB->set_field(
            'task_scheduled',
            'disabled',
            $disabled ? 1 : 0,
            ['classname' => '\\local_datacurso_heatmap\\task\\aggregate_task']
        );
    }

    /**
     * A recently-run task with logstore enabled produces no warnings.
     *
     * Case: MDL-INT-053.
     * Case: MDL-INT-036.
     */
    public function test_healthy_state_has_no_warnings(): void {
        $this->resetAfterTest();
        set_config('enabled_stores', 'logstore_standard', 'tool_log');
        $this->mark_aggregate_task(time() - 180);
        state::set('lastrun', time() - 180);
        state::set('wm_rawts', time() - 180);
        state::set('backfilldone', 1);

        $summary = health::summary();

        $this->assertSame([], $summary['warnings']);
        $this->assertTrue($summary['logstoreenabled']);
        $this->assertLessThan(300, $summary['rawlag']);
    }

    /**
     * A stale task and a disabled logstore are both flagged with actionable identifiers.
     *
     * Case: MDL-INT-053.
     * Case: MDL-INT-036.
     * Case: MDL-E2E-011.
     */
    public function test_degraded_state_flags_stale_lag_and_missing_logstore(): void {
        $this->resetAfterTest();
        set_config('enabled_stores', '', 'tool_log');
        $this->mark_aggregate_task(time() - 2 * HOURSECS);
        state::set('lastrun', time() - 2 * HOURSECS);
        state::set('wm_rawts', time() - 2 * HOURSECS);

        $summary = health::summary();

        $this->assertContains('stalelag', $summary['warnings']);
        $this->assertContains('nologstore', $summary['warnings']);
        $this->assertFalse($summary['logstoreenabled']);
    }

    /**
     * The task ran on schedule 5 minutes ago, but no new raw events have arrived
     * in a long while (a quiet course, not a broken cron). This must NOT produce the severe
     * `stalelag` warning -- only the milder `rawtsnonewevents` signal health_panel.php turns into
     * an informational notice.
     *
     * Case: MDL-INT-053.
     */
    public function test_task_running_but_no_new_events_is_not_a_warning(): void {
        $this->resetAfterTest();
        set_config('enabled_stores', 'logstore_standard', 'tool_log');
        $this->mark_aggregate_task(time() - 300);
        state::set('wm_rawts', time() - 5 * HOURSECS);

        $summary = health::summary();

        $this->assertNotContains('stalelag', $summary['warnings']);
        $this->assertNotNull($summary['rawtsnonewevents']);
    }

    /**
     * The task never having run at all (while enabled) IS the severe, actionable `stalelag`.
     *
     * Case: MDL-INT-053.
     */
    public function test_task_never_run_while_enabled_is_stalelag(): void {
        $this->resetAfterTest();
        $this->mark_aggregate_task(0, false);

        $summary = health::summary();

        $this->assertContains('stalelag', $summary['warnings']);
    }

    /**
     * A combination task disabled in the scheduled tasks is reported as not running, since the
     * warning itself asks to check that the task is not disabled.
     *
     * Case: MDL-INT-053.
     */
    public function test_disabled_task_is_flagged_as_not_running(): void {
        $this->resetAfterTest();
        $this->mark_aggregate_task(0, true);

        $summary = health::summary();

        $this->assertContains('stalelag', $summary['warnings']);

        // Disabled right after a run: it will not run again, so the warning shows already.
        $this->mark_aggregate_task(time(), true);
        $this->assertContains('stalelag', health::summary()['warnings']);
    }

    /**
     * Backfill in progress is reported as a percentage strictly between 0 and 100.
     *
     * Case: MDL-INT-053.
     * Case: MDL-INT-036.
     */
    public function test_backfill_in_progress_reports_percentage(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $oldest = time() - 1000;
        for ($i = 0; $i < 10; $i++) {
            $DB->insert_record('local_datacurso_heatmap_logs', (object) [
                'courseid' => $course->id, 'userid' => $user->id, 'cmid' => null,
                'visitid' => sprintf('00000000-0000-4000-8000-%012d', $i + 1),
                'seconds' => 1,
                'timecreated' => $oldest + $i * 10, 'timemodified' => $oldest + $i * 10,
            ]);
        }
        state::set('wm_rawts', $oldest + 40);
        state::set('backfilldone', 0);

        $summary = health::summary();

        $this->assertTrue($summary['backfillinprogress']);
        $this->assertGreaterThan(0, $summary['backfillpercent']);
        $this->assertLessThan(100, $summary['backfillpercent']);
    }

    /**
     * Row counts come from the id range (one indexed MIN/MAX read), never a full COUNT(*) of the
     * events table (R21): a gap left by a deleted row still counts.
     *
     * Case: MDL-INT-036.
     */
    public function test_row_counts_are_estimated_from_the_id_range(): void {
        global $DB;
        $this->resetAfterTest();
        $ids = $this->insert_logs(3);
        $DB->delete_records('local_datacurso_heatmap_logs', ['id' => $ids[1]]);

        $summary = health::summary();

        $this->assertSame(3, $summary['rawrows']);
        $this->assertSame(0, $summary['dailyrows']);
    }

    /**
     * The merge lag is only a lag while visits wait to be merged: an old watermark with nothing
     * pending reads as zero, one pending visit brings the real lag back.
     *
     * Case: MDL-INT-053.
     */
    public function test_raw_lag_only_counts_while_events_are_pending(): void {
        $this->resetAfterTest();
        global $DB;
        $ids = $this->insert_logs(2);
        state::set('wm_rawid', max($ids));
        state::set('wm_rawts', (int) $DB->get_field_sql('SELECT MAX(timemodified) FROM {local_datacurso_heatmap_logs}'));

        $this->assertSame(0, health::summary()['rawlag']);

        state::set('wm_rawid', min($ids));
        $this->assertGreaterThanOrEqual(1000, health::summary()['rawlag']);
    }

    /**
     * Insert visit rows, all last updated 1000 seconds ago.
     *
     * @param int $count Number of rows.
     * @return int[] Inserted ids, ascending.
     */
    private function insert_logs(int $count): array {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $timestamp = time() - 1000;
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            $ids[] = (int) $DB->insert_record('local_datacurso_heatmap_logs', (object) [
                'courseid' => $course->id, 'userid' => 2, 'cmid' => null,
                'visitid' => sprintf('00000000-0000-4000-8000-%012d', $i + 1),
                'seconds' => 1,
                'timecreated' => $timestamp, 'timemodified' => $timestamp,
            ]);
        }
        sort($ids);
        return $ids;
    }

    /**
     * A site still on the old 90-day default is told to lower it to the new default.
     *
     * Case: MDL-INT-053.
     */
    public function test_retention_recommendation_shown_when_above_new_default(): void {
        $this->resetAfterTest();
        set_config('retentiondays', 90, 'local_datacurso_heatmap');

        $summary = health::summary();

        $this->assertNotNull($summary['retentionrecommendation']);
        $this->assertSame((string) config::DEFAULT_RETENTION_DAYS, $summary['retentionrecommendation']);
    }

    /**
     * A site already at (or below) the new default gets no recommendation.
     *
     * Case: MDL-INT-053.
     */
    public function test_no_retention_recommendation_at_new_default(): void {
        $this->resetAfterTest();
        set_config('retentiondays', config::DEFAULT_RETENTION_DAYS, 'local_datacurso_heatmap');

        $summary = health::summary();

        $this->assertNull($summary['retentionrecommendation']);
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

    /**
     * The summary carries the failed courses, empty when none failed.
     */
    public function test_summary_carries_the_failed_courses(): void {
        $this->resetAfterTest();
        $this->assertSame([], health::summary()['failedcourses']);

        course_failures::record_failure('inst', 12);
        $failed = health::summary()['failedcourses'];
        $this->assertCount(1, $failed);
        $this->assertSame(12, $failed[0]['courseid']);
    }
}
