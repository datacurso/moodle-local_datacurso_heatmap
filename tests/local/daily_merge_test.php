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
 * Merge of per-(course, cm, chapter, user, day) deltas into the daily aggregates.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\daily_merge
 * @covers \local_datacurso_heatmap\local\batch_update
 * @covers \local_datacurso_heatmap\local\aggregator
 */
final class daily_merge_test extends \advanced_testcase {
    /** @var int Safety margin the aggregator uses (must match aggregator::SAFETY_MARGIN_SECONDS). */
    private const SAFETY_MARGIN = 300;

    /** @var string[] Daily columns compared by the tests, in a fixed order. */
    private const COLUMNS = ['clicks', 'seconds', 'views', 'maxscroll', 'rageclicks', 'deadclicks'];

    /** @var int Monotonic visit id suffix. */
    private static int $visitsequence = 0;

    /**
     * Midnight UTC a number of days ago.
     *
     * @param int $daysago Days before today.
     * @return int
     */
    private function day(int $daysago): int {
        $today = time() - (time() % DAYSECS);
        return $today - ($daysago * DAYSECS);
    }

    /**
     * Insert one stored visit.
     *
     * @param int $courseid Course id.
     * @param int $userid User id.
     * @param int $timestamp Creation and last update time.
     * @param array $values Column values of the visit (seconds, maxscroll, rageclicks, deadclicks).
     * @return void
     */
    private function visit(int $courseid, int $userid, int $timestamp, array $values): void {
        global $DB;
        self::$visitsequence++;
        $DB->insert_record('local_datacurso_heatmap_logs', (object) ($values + [
            'courseid' => $courseid,
            'userid' => $userid,
            'cmid' => null,
            'visitid' => sprintf('00000000-0000-4000-8000-%012d', self::$visitsequence),
            'lastseq' => 1,
            'seconds' => 0,
            'maxscroll' => 0,
            'rageclicks' => 0,
            'deadclicks' => 0,
            'timecreated' => $timestamp,
            'timemodified' => $timestamp,
        ]));
    }

    /**
     * Insert one existing daily row on the course page (cmid 0, chapterid 0).
     *
     * @param int $courseid Course id.
     * @param int $userid User id.
     * @param int $day Midnight UTC.
     * @param array $values Column values; missing ones are 0.
     * @return void
     */
    private function daily_row(int $courseid, int $userid, int $day, array $values): void {
        global $DB;
        $zeros = array_fill_keys(self::COLUMNS, 0);
        $DB->insert_record('local_datacurso_heatmap_daily', (object) ([
            'courseid' => $courseid,
            'cmid' => 0,
            'chapterid' => 0,
            'userid' => $userid,
            'day' => $day,
        ] + $values + $zeros));
    }

    /**
     * Every daily row as "courseid|userid|day" => column values in COLUMNS order.
     *
     * @return array<string,int[]>
     */
    private function daily_table(): array {
        global $DB;
        $table = [];
        $rows = $DB->get_records('local_datacurso_heatmap_daily');
        foreach ($rows as $row) {
            $values = [];
            foreach (self::COLUMNS as $column) {
                $values[] = (int) $row->$column;
            }
            $table[$row->courseid . '|' . $row->userid . '|' . $row->day] = $values;
        }
        ksort($table);
        return $table;
    }

    /**
     * The merged daily totals are the same as before the change: sums add up (fractional seconds
     * rounded per merged key), the deepest scroll is kept, a new key gets a new row, and rows of
     * other users, days or courses stay untouched. The batch spans 12 days, so it is read in more
     * than one day window.
     *
     * Case: MDL-INT-009.
     */
    public function test_merged_daily_totals_match_the_previous_implementation(): void {
        $this->resetAfterTest();
        set_config('enabled_stores', '', 'tool_log');
        $generator = $this->getDataGenerator();
        $coursea = (int) $generator->create_course()->id;
        $courseb = (int) $generator->create_course()->id;
        $users = [];
        for ($i = 0; $i < 3; $i++) {
            $users[$i] = (int) $generator->create_user()->id;
            $generator->enrol_user($users[$i], $coursea, 'student');
        }
        [$u1, $u2, $u3] = $users;
        $d0 = $this->day(20);
        $d1 = $this->day(19);
        $d12 = $this->day(8);

        $this->daily_row($coursea, $u1, $d0, ['clicks' => 2, 'seconds' => 100, 'views' => 3, 'maxscroll' => 40,
            'rageclicks' => 1]);
        $this->daily_row($coursea, $u2, $d12, ['seconds' => 50, 'views' => 1, 'maxscroll' => 90]);
        $this->daily_row($coursea, $u3, $d1, ['seconds' => 7]);
        $this->daily_row($courseb, $u1, $d0, ['seconds' => 999]);

        $this->visit($coursea, $u1, $d0 + 3600, ['seconds' => 10.4]);
        $this->visit($coursea, $u1, $d0 + 3700, ['seconds' => 10.4]);
        $this->visit($coursea, $u1, $d0 + 7200, ['maxscroll' => 75]);
        $this->visit($coursea, $u1, $d0 + 7300, ['rageclicks' => 1]);
        $this->visit($coursea, $u2, $d12 + 60, ['seconds' => 5.0, 'maxscroll' => 30]);
        $this->visit($coursea, $u2, $d1 + 60, ['seconds' => 3.0]);
        $this->visit($coursea, $u3, $d12 + 60, ['deadclicks' => 1]);

        aggregator::run(time() + 5);

        $expected = [
            "$coursea|$u1|$d0" => [2, 121, 3, 75, 2, 0],
            "$coursea|$u2|$d1" => [0, 3, 0, 0, 0, 0],
            "$coursea|$u2|$d12" => [0, 55, 1, 90, 0, 0],
            "$coursea|$u3|$d1" => [0, 7, 0, 0, 0, 0],
            "$coursea|$u3|$d12" => [0, 0, 0, 0, 0, 1],
            "$courseb|$u1|$d0" => [0, 999, 0, 0, 0, 0],
        ];
        ksort($expected);
        $this->assertSame($expected, $this->daily_table());

        // A second run merges nothing again.
        aggregator::run(time() + 5);
        $this->assertSame($expected, $this->daily_table());
    }

    /**
     * The existing rows are read by course and day window, never by user: each course gets one
     * window per run of days no longer than the window size, and a gap starts a new window.
     */
    public function test_read_windows_cover_only_the_batch_days_of_each_course(): void {
        $deltas = [];
        $base = $this->day(40);
        $coursedays = [
            7 => [0, 1, 2, 20],
            9 => [1],
            8 => [0, 1, 2, 3, 4, 5, 6, 7, 8, 9],
        ];
        foreach ($coursedays as $courseid => $days) {
            foreach ($days as $offset) {
                daily_merge::add($deltas, $courseid, 0, 100 + $offset, $base + $offset * DAYSECS, ['views' => 1]);
            }
        }

        $windows = array_map(
            fn(\stdClass $window): array => [$window->courseid, ($window->from - $base) / DAYSECS, ($window->to - $base) / DAYSECS],
            daily_merge::read_windows($deltas)
        );

        $this->assertSame([[7, 0, 2], [7, 20, 20], [8, 0, 6], [8, 7, 9], [9, 1, 1]], $windows);
        $this->assertSame(7, daily_merge::WINDOW_DAYS);
        $this->assertSame([], daily_merge::read_windows([]));
    }

    /**
     * Many users on the same course and day are read with one query, whatever their number (no
     * user list in the query), and only the rows of the batch keys are kept.
     */
    public function test_existing_rows_are_read_once_per_window_whatever_the_number_of_users(): void {
        global $DB;
        $this->resetAfterTest();
        $courseid = 5000;
        $day = $this->day(3);
        $deltas = [];
        for ($userid = 1; $userid <= 600; $userid++) {
            daily_merge::add($deltas, $courseid, 0, $userid, $day, ['views' => 1]);
        }
        // Rows of the batch keys, plus rows the batch does not touch: another user, another day,
        // another activity and another course.
        $this->daily_row($courseid, 1, $day, ['views' => 4]);
        $this->daily_row($courseid, 600, $day, ['views' => 6]);
        $this->daily_row($courseid, 601, $day, ['views' => 8]);
        $this->daily_row($courseid, 1, $day - DAYSECS, ['views' => 9]);
        $this->daily_row($courseid + 1, 1, $day, ['views' => 10]);
        $DB->insert_record('local_datacurso_heatmap_daily', (object) ['courseid' => $courseid, 'cmid' => 77,
            'chapterid' => 0, 'userid' => 2, 'day' => $day, 'views' => 11]);

        // The number of reads does not depend on the number of users. It is not always 1: the
        // PostgreSQL driver reads a recordset through a cursor, which counts as several reads.
        $single = [];
        daily_merge::add($single, $courseid, 0, 1, $day, ['views' => 1]);
        $before = $DB->perf_get_reads();
        daily_merge::existing_rows($single);
        $onereads = $DB->perf_get_reads() - $before;

        $before = $DB->perf_get_reads();
        $existing = daily_merge::existing_rows($deltas);
        $reads = $DB->perf_get_reads() - $before;

        $this->assertSame($onereads, $reads);
        $this->assertLessThanOrEqual(3, $reads);
        // A map: the database decides the order of its keys.
        $this->assertEqualsCanonicalizing(["$courseid|0|0|1|$day", "$courseid|0|0|600|$day"], array_keys($existing));
        $this->assertSame([], daily_merge::existing_rows([]));
    }

    /**
     * A batch of more than one chunk of users and keys is merged in full: existing rows add up,
     * new keys are inserted.
     */
    public function test_apply_merges_more_keys_than_one_chunk(): void {
        global $DB;
        $this->resetAfterTest();
        $courseid = 5000;
        $day = $this->day(3);
        $deltas = [];
        for ($userid = 1; $userid <= 1200; $userid++) {
            daily_merge::add($deltas, $courseid, 0, $userid, $day, ['views' => 2, 'seconds' => 1.6]);
        }
        $this->daily_row($courseid, 1, $day, ['views' => 4, 'seconds' => 10, 'maxscroll' => 50]);
        $this->daily_row($courseid, 1200, $day, ['views' => 6]);

        daily_merge::apply($deltas);
        daily_merge::apply([]);

        $this->assertSame(1200, $DB->count_records('local_datacurso_heatmap_daily'));
        $this->assertSame(2400 + 10, (int) $DB->get_field('local_datacurso_heatmap_daily', 'SUM(views)', []));
        $first = $DB->get_record('local_datacurso_heatmap_daily', ['userid' => 1]);
        $this->assertSame([6, 12, 50], [(int) $first->views, (int) $first->seconds, (int) $first->maxscroll]);
        $this->assertSame(8, (int) $DB->get_field('local_datacurso_heatmap_daily', 'views', ['userid' => 1200]));
        $this->assertSame(2, (int) $DB->get_field('local_datacurso_heatmap_daily', 'views', ['userid' => 700]));
    }

    /**
     * Adding contributions to the same key sums the counters and keeps the deepest scroll; a
     * chapter is its own key.
     */
    public function test_add_sums_counters_and_keeps_the_deepest_scroll(): void {
        $deltas = [];
        daily_merge::add($deltas, 3, 4, 5, 86400, ['seconds' => 1.5, 'maxscroll' => 60, 'rageclicks' => 1]);
        daily_merge::add($deltas, 3, 4, 5, 86400, ['seconds' => 2.0, 'maxscroll' => 20, 'views' => 3]);
        daily_merge::add($deltas, 3, 4, 5, 86400, ['seconds' => 4.0], 11);

        $this->assertSame(['3|4|0|5|86400', '3|4|11|5|86400'], array_keys($deltas));
        $delta = $deltas['3|4|0|5|86400'];
        $this->assertSame([3.5, 60, 3, 1, 0, 0], [$delta->seconds, $delta->maxscroll, $delta->views,
            $delta->rageclicks, $delta->deadclicks, $delta->clicks]);
        $this->assertSame(11, $deltas['3|4|11|5|86400']->chapterid);
    }
}
