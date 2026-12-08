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
 * Report snapshot read/write path (design: snapshot.php).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\snapshot
 */
final class snapshot_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        snapshot::reset_request_state();
        course_revision::reset_cache();
    }

    /**
     * Resolve the last 30 days window for a course.
     *
     * @param \stdClass $course Course record.
     * @return array
     */
    private function last30_window(\stdClass $course): array {
        return viewkey::window($course, 'last30', \core_date::get_user_timezone_object());
    }

    /**
     * A course with enrolled students and a minimum group size of one: the snapshot layer never
     * serves a stored row of a course that is under the minimum group size today, so a course
     * without students would never exercise the stored-row paths these tests are about.
     *
     * @param array $record Extra course fields.
     * @param int $students Number of students to enrol.
     * @return \stdClass Course record.
     */
    private function course_with_students(array $record = [], int $students = 1): \stdClass {
        $this->resetAfterTest();
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course($record);
        for ($i = 0; $i < $students; $i++) {
            $this->getDataGenerator()->create_and_enrol($course, 'student');
        }
        population::reset_cache();
        return $course;
    }

    /**
     * A fresh persisted row is served without ever invoking $compute again.
     *
     * Case: MDL-INT-011.
     */
    public function test_fresh_hit_never_recomputes(): void {
        $this->resetAfterTest();
        $course = $this->course_with_students();
        $window = $this->last30_window($course);

        $calls = 0;
        $compute = function () use (&$calls) {
            $calls++;
            return ['population' => 5, 'suppressed' => false, 'metrics' => [1 => ['views' => 3]]];
        };

        $first = snapshot::fetch('matrix', $course, $window['start'], $window['end'], 0, $compute);
        $this->assertSame(1, $calls);
        $this->assertSame(1, snapshot::computecount());

        snapshot::reset_request_state();
        $second = snapshot::fetch('matrix', $course, $window['start'], $window['end'], 0, $compute);

        $this->assertSame(1, $calls, '$compute must not run again on a fresh hit');
        $this->assertSame(0, snapshot::computecount());
        $this->assertSame($first, $second, 'codec round-trip must preserve the exact structure');
    }

    /**
     * The JSON codec round-trips floats and integer-keyed arrays exactly.
     */
    public function test_codec_round_trip_preserves_floats_and_int_keys(): void {
        $this->resetAfterTest();
        $course = $this->course_with_students();
        $window = $this->last30_window($course);
        $data = ['population' => 5, 'suppressed' => false, 'metrics' => [42 => ['seconds' => 12.5, 'views' => 0]]];

        $result = snapshot::fetch('matrix', $course, $window['start'], $window['end'], 0, fn() => $data);

        $this->assertSame($data, $result);
        $this->assertSame(12.5, $result['metrics'][42]['seconds']);
        $this->assertIsInt(array_key_first($result['metrics']));
    }

    /**
     * A datarev mismatch is treated as stale: served immediately, plus exactly one adhoc queued.
     *
     * Case: MDL-INT-011.
     */
    public function test_datarev_mismatch_is_stale_and_queues_one_adhoc(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->course_with_students();
        $window = $this->last30_window($course);
        snapshot::fetch(
            'matrix',
            $course,
            $window['start'],
            $window['end'],
            0,
            fn() => ['population' => 1, 'suppressed' => false, 'metrics' => []],
        );

        course_revision::bump([$course->id]);
        snapshot::reset_request_state();

        $calls = 0;
        $result = snapshot::fetch('matrix', $course, $window['start'], $window['end'], 0, function () use (&$calls) {
            $calls++;
            return ['population' => 2, 'suppressed' => false, 'metrics' => []];
        });

        $this->assertSame(0, $calls, 'stale must serve the OLD payload, not recompute inline');
        $this->assertSame(1, $result['population']);
        $this->assertCount(
            1,
            $DB->get_records('task_adhoc', ['classname' => '\\local_datacurso_heatmap\\task\\snapshot_build_adhoc']),
        );

        // A second stale hit for the SAME key must not queue a second adhoc task (dedupe).
        snapshot::reset_request_state();
        snapshot::fetch(
            'matrix',
            $course,
            $window['start'],
            $window['end'],
            0,
            fn() => ['population' => 3, 'suppressed' => false, 'metrics' => []],
        );
        $this->assertCount(
            1,
            $DB->get_records('task_adhoc', ['classname' => '\\local_datacurso_heatmap\\task\\snapshot_build_adhoc']),
        );
    }

    /**
     * A cacherev mismatch is treated as stale, same as a datarev mismatch.
     */
    public function test_cacherev_mismatch_is_stale(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->course_with_students();
        $window = $this->last30_window($course);
        snapshot::fetch(
            'matrix',
            $course,
            $window['start'],
            $window['end'],
            0,
            fn() => ['population' => 1, 'suppressed' => false, 'metrics' => []],
        );

        $DB->set_field('course', 'cacherev', ((int) $course->cacherev) + 1, ['id' => $course->id]);
        $course = get_course($course->id);
        snapshot::reset_request_state();

        $calls = 0;
        snapshot::fetch('matrix', $course, $window['start'], $window['end'], 0, function () use (&$calls) {
            $calls++;
            return ['population' => 9, 'suppressed' => false, 'metrics' => []];
        });
        $this->assertSame(0, $calls);
    }

    /**
     * A window shift (e.g. midnight rollover) makes an otherwise-fresh row stale.
     */
    public function test_window_mismatch_is_stale(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->course_with_students();
        $window = $this->last30_window($course);
        snapshot::fetch(
            'matrix',
            $course,
            $window['start'],
            $window['end'],
            0,
            fn() => ['population' => 1, 'suppressed' => false, 'metrics' => []],
        );

        // Directly corrupt the stored window to simulate "yesterday's last30" (same viewkey id,
        // different concrete window).
        $DB->set_field(
            'local_datacurso_heatmap_snap',
            'windowstart',
            $window['start'] - DAYSECS,
            ['courseid' => $course->id, 'viewkey' => 'matrix:last30']
        );
        snapshot::reset_request_state();

        $calls = 0;
        snapshot::fetch('matrix', $course, $window['start'], $window['end'], 0, function () use (&$calls) {
            $calls++;
            return ['population' => 9, 'suppressed' => false, 'metrics' => []];
        });
        $this->assertSame(0, $calls, 'window mismatch is STALE (served), never silently treated as fresh');
    }

    /**
     * RULE_VERSION 2 (materialskipped rule): a findings row persisted under the v1 rule catalogue
     * is served stale, with exactly one rebuild queued, never recomputed inline or purged.
     *
     * Case: MDL-INT-011.
     */
    public function test_rule_version_1_findings_row_is_stale(): void {
        global $DB;
        $this->resetAfterTest();
        $this->assertGreaterThanOrEqual(2, findings::RULE_VERSION);
        $course = $this->course_with_students();
        $window = $this->last30_window($course);
        snapshot::fetch('findings', $course, $window['start'], $window['end'], 0, fn() => [['type' => 'v1']]);

        // A row written under the v1 rule catalogue carries a settings hash other than today's.
        $v1hash = sha1('findings-rule-catalogue-v1');
        $this->assertNotSame($v1hash, snapshot::settings_hash());
        $DB->set_field('local_datacurso_heatmap_snap', 'settingshash', $v1hash, ['courseid' => $course->id]);
        snapshot::reset_request_state();

        $calls = 0;
        $result = snapshot::fetch('findings', $course, $window['start'], $window['end'], 0, function () use (&$calls) {
            $calls++;
            return [];
        });

        $this->assertSame(0, $calls, 'a v1 row is served, not recomputed inline');
        $this->assertSame([['type' => 'v1']], $result);
        $this->assertTrue(snapshot::served()['findings:last30']['stale']);
        $this->assertCount(
            1,
            $DB->get_records('task_adhoc', ['classname' => '\\local_datacurso_heatmap\\task\\snapshot_build_adhoc']),
        );
    }

    /**
     * A settingshash mismatch (e.g. a threshold changed) is treated as stale.
     *
     * Case: MDL-INT-011.
     */
    public function test_settingshash_mismatch_is_stale(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->course_with_students();
        $window = $this->last30_window($course);
        snapshot::fetch(
            'matrix',
            $course,
            $window['start'],
            $window['end'],
            0,
            fn() => ['population' => 1, 'suppressed' => false, 'metrics' => []],
        );

        $DB->set_field('local_datacurso_heatmap_snap', 'settingshash', 'deadbeef', ['courseid' => $course->id]);
        snapshot::reset_request_state();

        $calls = 0;
        snapshot::fetch('matrix', $course, $window['start'], $window['end'], 0, function () use (&$calls) {
            $calls++;
            return ['population' => 9, 'suppressed' => false, 'metrics' => []];
        });
        $this->assertSame(0, $calls);
    }

    /**
     * A row built under another minimum group size is never served stale: its suppression no
     * longer matches the current privacy floor, so it is computed again like a missing row.
     *
     * Case: MDL-INT-011.
     * Case: MDL-INT-017.
     */
    public function test_row_built_under_another_minimum_group_size_is_not_served(): void {
        $this->resetAfterTest();
        $course = $this->course_with_students([], 5);
        $window = $this->last30_window($course);
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        snapshot::fetch('matrix', $course, $window['start'], $window['end'], 0, fn() => ['population' => 4]);

        set_config('mincohortsize', 5, 'local_datacurso_heatmap');
        snapshot::reset_request_state();
        $calls = 0;
        $result = snapshot::fetch('matrix', $course, $window['start'], $window['end'], 0, function () use (&$calls) {
            $calls++;
            return ['population' => 0];
        });

        $this->assertSame(1, $calls);
        $this->assertSame(['population' => 0], $result);
        $this->assertFalse(snapshot::served()['matrix:last30']['stale']);
    }

    /**
     * A missing row with a free slot computes inline and persists a row.
     *
     * Case: MDL-INT-011.
     */
    public function test_missing_with_free_slot_computes_and_persists(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->course_with_students();
        $window = $this->last30_window($course);

        $result = snapshot::fetch(
            'matrix',
            $course,
            $window['start'],
            $window['end'],
            0,
            fn() => ['population' => 4, 'suppressed' => false, 'metrics' => []]
        );

        $this->assertSame(4, $result['population']);
        $this->assertSame(1, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $course->id]));
    }

    /**
     * With every compute slot busy, a missing row queues an adhoc build and throws pending.
     *
     * Case: MDL-INT-011.
     */
    public function test_missing_with_slots_busy_queues_adhoc_and_throws_pending(): void {
        global $DB, $CFG;
        $this->resetAfterTest();
        set_config('computeslots', 1, 'local_datacurso_heatmap');
        // The mysql/mariadb lock factory's GET_LOCK() is reentrant for the SAME connection: a fresh
        // factory instance (compute_guard's own) would silently re-acquire a slot THIS test already
        // holds. Force the row-based factory so the simulated busy slot is a real mutex.
        $CFG->lock_factory = '\core\lock\db_record_lock_factory';
        $course = $this->course_with_students();
        $window = $this->last30_window($course);

        $factory = \core\lock\lock_config::get_lock_factory('local_datacurso_heatmap');
        $held = $factory->get_lock('computeslot_0', 0);
        $this->assertNotFalse($held);

        try {
            $threw = false;
            try {
                snapshot::fetch('matrix', $course, $window['start'], $window['end'], 0, fn() => ['population' => 1]);
            } catch (snapshot_pending $pending) {
                $threw = true;
                $this->assertSame(['matrix:last30'], $pending->keys);
            }
            $this->assertTrue($threw);
            $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $course->id]));
            $this->assertCount(
                1,
                $DB->get_records('task_adhoc', ['classname' => '\\local_datacurso_heatmap\\task\\snapshot_build_adhoc']),
            );
        } finally {
            $held->release();
        }
    }

    /**
     * A custom range over 31 days always goes adhoc, never inline, even with a free slot.
     */
    public function test_custom_range_over_31_days_always_goes_adhoc(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->course_with_students();
        $timezone = \core_date::get_user_timezone_object();
        $start = (new \DateTimeImmutable('2026-01-01', $timezone))->getTimestamp();
        $end = (new \DateTimeImmutable('2026-03-01', $timezone))->getTimestamp(); // 59 days.

        $calls = 0;
        $threw = false;
        try {
            snapshot::fetch('matrix', $course, $start, $end, 0, function () use (&$calls) {
                $calls++;
                return ['population' => 1];
            });
        } catch (snapshot_pending $pending) {
            $threw = true;
        }

        $this->assertTrue($threw);
        $this->assertSame(0, $calls);
        $this->assertCount(
            1,
            $DB->get_records('task_adhoc', ['classname' => '\\local_datacurso_heatmap\\task\\snapshot_build_adhoc']),
        );
    }

    /**
     * With the kill switch off, snapshot::fetch() is a pure passthrough: zero rows ever written.
     *
     * Case: MDL-INT-011.
     */
    public function test_kill_switch_disabled_is_pure_passthrough(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');
        snapshot::reset_request_state();
        $course = $this->course_with_students();
        $window = $this->last30_window($course);

        $calls = 0;
        $result = snapshot::fetch('matrix', $course, $window['start'], $window['end'], 0, function () use (&$calls) {
            $calls++;
            return ['population' => 7, 'suppressed' => false, 'metrics' => []];
        });

        $this->assertSame(1, $calls, 'the kill switch must still call $compute directly');
        $this->assertSame(7, $result['population']);
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_snap'));
    }

    /**
     * The window-less cohortmeta kind is stored and found again as `cohortmeta:-` (0/0 window).
     */
    public function test_cohortmeta_uses_the_windowless_key(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->course_with_students();

        snapshot::fetch('cohortmeta', $course, 0, 0, 0, fn() => ['available' => false]);
        snapshot::reset_request_state();
        $calls = 0;
        snapshot::fetch('cohortmeta', $course, 0, 0, 0, function () use (&$calls) {
            $calls++;
            return [];
        });

        $this->assertTrue($DB->record_exists(
            'local_datacurso_heatmap_snap',
            ['courseid' => $course->id, 'viewkey' => 'cohortmeta:-'],
        ));
        $this->assertSame(0, $calls);
    }

    /**
     * cohorts::meta() is routed through the snapshot layer and never persists userids.
     */
    public function test_cohorts_meta_is_snapshot_backed_without_userids(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->course_with_students();

        $meta = cohorts::meta($course->id);

        $row = $DB->get_record('local_datacurso_heatmap_snap', ['courseid' => $course->id, 'viewkey' => 'cohortmeta:-']);
        $this->assertNotFalse($row);
        $this->assertStringNotContainsString('userids', $row->payload);
        $this->assertSame($meta, json_decode($row->payload, true)['data']);
    }

    /**
     * Within one request, the same key is served from the request memo: one read, one compute.
     */
    public function test_request_memo_serves_repeat_fetches(): void {
        $this->resetAfterTest();
        $course = $this->course_with_students();
        $window = $this->last30_window($course);
        $calls = 0;
        $compute = function () use (&$calls) {
            $calls++;
            return ['all' => ['population' => 1]];
        };

        $first = snapshot::fetch('matrix', $course, $window['start'], $window['end'], 0, $compute);
        $second = snapshot::fetch('matrix', $course, $window['start'], $window['end'], 0, $compute);

        $this->assertSame(1, $calls);
        $this->assertSame($first, $second);
    }

    /**
     * A nested fetch inside an inline compute never needs a second slot, nor throws pending.
     */
    public function test_nested_fetch_inside_inline_compute_needs_no_second_slot(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('computeslots', 1, 'local_datacurso_heatmap');
        $course = $this->course_with_students();
        $window = $this->last30_window($course);

        $result = snapshot::fetch(
            'findings',
            $course,
            $window['start'],
            $window['end'],
            0,
            function () use ($course, $window) {
                $inner = snapshot::fetch(
                    'matrix',
                    $course,
                    $window['start'],
                    $window['end'],
                    0,
                    fn() => ['all' => ['population' => 7]]
                );
                return ['fromnested' => $inner['all']['population']];
            }
        );

        $this->assertSame(['fromnested' => 7], $result);
        // Only the outer key is persisted; the nested one was computed directly.
        $this->assertSame(1, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $course->id]));
    }

    /**
     * Kill switch: report::matrix() takes the legacy path and writes no snapshot row.
     *
     * Case: MDL-INT-011.
     */
    public function test_kill_switch_report_matrix_writes_no_rows(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');
        snapshot::reset_request_state();
        $course = $this->course_with_students();
        $window = $this->last30_window($course);

        report::matrix($course, $window['start'], $window['end'], 0, 'all');
        calendar::build($course, $window['start'], $window['end'], 0);
        calendar::daily_trend($course, $window['start'], $window['end'], 0);
        cohorts::meta($course->id);

        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_snap'));
    }

    /**
     * In build mode, fetch() is a direct passthrough with no lock/adhoc/persist side effects.
     */
    public function test_building_mode_bypasses_locks_and_persistence(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->course_with_students();
        $window = $this->last30_window($course);

        snapshot::set_building(true);
        try {
            $result = snapshot::fetch(
                'matrix',
                $course,
                $window['start'],
                $window['end'],
                0,
                fn() => ['population' => 3, 'suppressed' => false, 'metrics' => []]
            );
        } finally {
            snapshot::set_building(false);
        }

        $this->assertSame(3, $result['population']);
        $this->assertSame(1, snapshot::computecount());
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_snap'), 'the builder itself decides what to persist');
    }

    /**
     * persist() must work inside a caller's open transaction (an observer, a transaction-wrapped
     * task, or PHPUnit itself on Postgres): there it writes check-then-insert/update and never
     * relies on catching a failed insert, which would abort the enclosing transaction on Postgres.
     * Writing the same key twice inside one transaction must update in place, not fail.
     */
    public function test_persist_works_inside_a_transaction(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->course_with_students();
        $window = $this->last30_window($course);

        $transaction = $DB->start_delegated_transaction();
        $this->assertTrue($DB->is_transaction_started());
        snapshot::persist(
            $course->id,
            0,
            'matrix:last30',
            'UTC',
            $window['start'],
            $window['end'],
            0,
            0,
            'x',
            ['population' => 1, 'suppressed' => false, 'metrics' => []]
        );
        snapshot::persist(
            $course->id,
            0,
            'matrix:last30',
            'UTC',
            $window['start'],
            $window['end'],
            1,
            0,
            'x',
            ['population' => 2, 'suppressed' => false, 'metrics' => []]
        );
        $transaction->allow_commit();

        $rows = $DB->get_records('local_datacurso_heatmap_snap', ['courseid' => $course->id]);
        $this->assertCount(1, $rows);
        $this->assertSame(1, (int) reset($rows)->datarev, 'the second write updated the row in place');
    }

    /**
     * persist() still works normally outside any transaction (every real call site's shape).
     */
    public function test_persist_works_outside_a_transaction(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->course_with_students();
        $window = $this->last30_window($course);

        snapshot::persist(
            $course->id,
            0,
            'matrix:last30',
            'UTC',
            $window['start'],
            $window['end'],
            0,
            0,
            'x',
            ['population' => 1, 'suppressed' => false, 'metrics' => []]
        );

        $this->assertSame(1, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $course->id]));
    }

    /**
     * Whole-course views the standard bundle does not build.
     *
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public static function unbundled_view_provider(): array {
        return [
            'matrix, last 90 days' => ['matrix', 'last90', false],
            'matrix, previous 90 days' => ['matrix', 'prev90', false],
            'findings, last 90 days' => ['findings', 'last90', false],
            'course default of a course that started exactly 90 days ago' => ['matrix', 'start180', true],
        ];
    }

    /**
     * A whole-course view the standard bundle never builds is queued on its own, so the background
     * build that follows actually prepares it instead of leaving it pending forever.
     *
     * @dataProvider unbundled_view_provider
     * @param string $kind View kind.
     * @param string $id Relative viewkey id whose window is requested.
     * @param bool $startedninetydaysago Whether the course started exactly 90 days ago.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unbundled_view_provider')]
    public function test_whole_course_view_outside_the_bundle_is_built_in_the_background(
        string $kind,
        string $id,
        bool $startedninetydaysago
    ): void {
        $this->resetAfterTest();
        $timezone = \core_date::get_user_timezone_object();
        $record = [];
        if ($startedninetydaysago) {
            $record['startdate'] = (new \DateTimeImmutable('today', $timezone))->modify('-89 days')->getTimestamp();
        }
        $course = $this->course_with_students($record);
        $window = viewkey::window($course, $id, $timezone);
        $calls = 0;
        $compute = function () use (&$calls) {
            $calls++;
            return [];
        };

        try {
            snapshot::fetch($kind, $course, $window['start'], $window['end'], 0, $compute);
            $this->fail('A view over 31 days is never computed inline.');
        } catch (snapshot_pending $pending) {
            $this->assertNotEmpty($pending->keys);
        }
        $this->runAdhocTasks(\local_datacurso_heatmap\task\snapshot_build_adhoc::class);
        snapshot::reset_request_state();
        course_revision::reset_cache();

        try {
            snapshot::fetch($kind, $course, $window['start'], $window['end'], 0, $compute);
        } catch (snapshot_pending $pending) {
            $this->fail('Still pending after the background build: ' . implode(', ', $pending->keys));
        }
        $this->assertSame(0, $calls, 'The view is served from the row the background build persisted.');
    }
}
