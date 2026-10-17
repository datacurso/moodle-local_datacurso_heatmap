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
     */
    public function test_task_never_run_while_enabled_is_stalelag(): void {
        $this->resetAfterTest();
        $this->mark_aggregate_task(0, false);

        $summary = health::summary();

        $this->assertContains('stalelag', $summary['warnings']);
    }

    /**
     * An admin-disabled task is an explicit choice, not a broken cron: no `stalelag` warning.
     */
    public function test_disabled_task_is_not_flagged_as_stale(): void {
        $this->resetAfterTest();
        $this->mark_aggregate_task(0, true);

        $summary = health::summary();

        $this->assertNotContains('stalelag', $summary['warnings']);
    }

    /**
     * Backfill in progress is reported as a percentage strictly between 0 and 100.
     */
    public function test_backfill_in_progress_reports_percentage(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $ids = [];
        for ($i = 0; $i < 10; $i++) {
            $ids[] = $DB->insert_record('local_datacurso_heatmap_logs', (object) [
                'courseid' => $course->id, 'userid' => $user->id, 'cmid' => null,
                'eventid' => sprintf('00000000-0000-4000-8000-%012d', $i + 1),
                'event_type' => 'click', 'element_selector' => '#x', 'value' => 1,
                'timecreated' => time() - 1000,
            ]);
        }
        sort($ids);
        state::set('wm_rawid', (int) $ids[4]);
        state::set('backfilldone', 0);

        $summary = health::summary();

        $this->assertTrue($summary['backfillinprogress']);
        $this->assertGreaterThan(0, $summary['backfillpercent']);
        $this->assertLessThan(100, $summary['backfillpercent']);
    }

    /**
     * Row counts come from the id range (one indexed MIN/MAX read), never a full COUNT(*) of the
     * events table (R21): a gap left by a deleted row still counts.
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
     * The merge lag is only a lag while raw events wait to be merged: an old watermark with
     * nothing pending reads as zero, one pending event brings the real lag back.
     */
    public function test_raw_lag_only_counts_while_events_are_pending(): void {
        $this->resetAfterTest();
        $ids = $this->insert_logs(2);
        state::set('wm_rawid', max($ids));
        state::set('wm_rawts', time() - 2 * HOURSECS);

        $this->assertSame(0, health::summary()['rawlag']);

        state::set('wm_rawid', min($ids));
        $this->assertGreaterThanOrEqual(2 * HOURSECS, health::summary()['rawlag']);
    }

    /**
     * Insert raw event rows.
     *
     * @param int $count Number of rows.
     * @return int[] Inserted ids, ascending.
     */
    private function insert_logs(int $count): array {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            $ids[] = (int) $DB->insert_record('local_datacurso_heatmap_logs', (object) [
                'courseid' => $course->id, 'userid' => 2, 'cmid' => null,
                'eventid' => sprintf('00000000-0000-4000-8000-%012d', $i + 1),
                'event_type' => 'click', 'element_selector' => '#x', 'value' => 1,
                'timecreated' => time() - 1000,
            ]);
        }
        sort($ids);
        return $ids;
    }

    /**
     * A site still on the old 90-day default is told to lower it to the new default.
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
     */
    public function test_no_retention_recommendation_at_new_default(): void {
        $this->resetAfterTest();
        set_config('retentiondays', config::DEFAULT_RETENTION_DAYS, 'local_datacurso_heatmap');

        $summary = health::summary();

        $this->assertNull($summary['retentionrecommendation']);
    }

    /**
     * With the schema absent, summary() degrades gracefully.
     */
    public function test_summary_degrades_gracefully_without_schema(): void {
        global $DB;
        $this->resetAfterTest();
        $dbman = $DB->get_manager();
        $table = new \xmldb_table('local_datacurso_heatmap_state');
        $dbman->drop_table($table);

        try {
            $summary = health::summary();

            $this->assertFalse($summary['available']);
            $this->assertContains('schemapending', $summary['warnings']);
        } finally {
            // MySQL/MariaDB DDL implicitly commits, so PHPUnit's per-test transaction rollback
            // cannot undo drop_table(): restore it so later tests in this process are unaffected.
            $this->restore_table_from_install_xml('local_datacurso_heatmap_state');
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
