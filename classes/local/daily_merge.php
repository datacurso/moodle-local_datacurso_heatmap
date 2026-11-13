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
 * Merges per-(course, cm, chapter, user, day) deltas into `local_datacurso_heatmap_daily`.
 *
 * Sum columns add up, scroll depth keeps the maximum, and a key seen for the first time gets a
 * new row. A book chapter's time and scroll live only in that chapter's row, never also in the
 * book's chapterid 0 row, so adding up an activity's rows still gives its totals.
 *
 * The existing rows are read by course and day window only, never by user: a query filtered by a
 * long user list let the database choose between the (courseid, day, ...) index and the userid
 * index from sampled statistics, and the userid plan read every daily row of the course on each
 * batch. With only an equality on courseid and a day range, every index the database can choose
 * (the unique (courseid, day, ...) index or the day index) bounds the read by the day window, so a
 * batch never reads a course's whole history. The rows read are matched to the batch keys in PHP
 * while they stream, so memory holds only the rows the batch changes.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class daily_merge {
    /** @var string Daily aggregates table. */
    private const TABLE = 'local_datacurso_heatmap_daily';

    /** @var string[] Daily columns a merge adds to. */
    public const SUMS = ['clicks', 'seconds', 'views', 'rageclicks', 'deadclicks'];

    /**
     * @var int Longest run of days one read covers. A batch whose days spread further (sparse
     *      history, a late log row) is read in several windows, and a window only starts on a day
     *      the batch has data for, so a read never covers the whole history of a course.
     */
    public const WINDOW_DAYS = 7;

    /** @var int Rows written per statement. */
    private const CHUNK = 500;

    /**
     * The key of a delta or a daily row.
     *
     * @param int $courseid Course id.
     * @param int $cmid Course module id, 0 for the course page.
     * @param int $chapterid Book chapter, 0 for none.
     * @param int $userid User id.
     * @param int $day Midnight UTC of the day.
     * @return string
     */
    public static function key(int $courseid, int $cmid, int $chapterid, int $userid, int $day): string {
        return $courseid . '|' . $cmid . '|' . $chapterid . '|' . $userid . '|' . $day;
    }

    /**
     * Add one contribution to the per-(course, cm, chapter, user, day) delta it belongs to.
     *
     * @param array $deltas Deltas keyed by {@see self::key()}; updated in place.
     *      Shape: array<string,\stdClass>.
     * @param int $courseid Course id.
     * @param int $cmid Course module id, 0 for the course page.
     * @param int $userid User id.
     * @param int $day Midnight UTC of the day.
     * @param array $values Sum columns to add, and maxscroll to keep the maximum of.
     *      Shape: array<string,int|float>.
     * @param int $chapterid Book chapter the contribution was measured on, 0 for none.
     * @return void
     */
    public static function add(
        array &$deltas,
        int $courseid,
        int $cmid,
        int $userid,
        int $day,
        array $values,
        int $chapterid = 0
    ): void {
        $key = self::key($courseid, $cmid, $chapterid, $userid, $day);
        if (!isset($deltas[$key])) {
            $deltas[$key] = (object) ['courseid' => $courseid, 'cmid' => $cmid, 'chapterid' => $chapterid,
                'userid' => $userid, 'day' => $day, 'clicks' => 0, 'seconds' => 0.0, 'maxscroll' => 0, 'views' => 0,
                'rageclicks' => 0, 'deadclicks' => 0];
        }
        $delta = $deltas[$key];
        foreach (self::SUMS as $column) {
            $amount = $values[$column] ?? 0;
            $delta->$column += $amount;
        }
        $scroll = $values['maxscroll'] ?? 0;
        $delta->maxscroll = max($delta->maxscroll, (int) $scroll);
    }

    /**
     * Apply deltas to the daily aggregates. Runs inside the caller's transaction; only the
     * aggregation writes this table, under its own lock, so the new values can be computed from
     * the rows just read.
     *
     * @param array $deltas Deltas built by {@see self::add()}.
     *      Shape: array<string,\stdClass>.
     * @return void
     */
    public static function apply(array $deltas): void {
        if (!$deltas) {
            return;
        }
        $existing = self::existing_rows($deltas);
        [$inserts, $updates] = self::plan_writes($deltas, $existing);
        self::insert_rows($inserts);
        self::update_rows($updates);
    }

    /**
     * The day windows the existing rows are read in: per course, consecutive windows of at most
     * {@see self::WINDOW_DAYS} days, each starting and ending on a day the batch has data for.
     *
     * @param array $deltas Deltas built by {@see self::add()}.
     *      Shape: array<string,\stdClass>.
     * @return \stdClass[] Windows with courseid, from and to (inclusive days), by course then day.
     */
    public static function read_windows(array $deltas): array {
        $daysbycourse = self::days_by_course($deltas);
        $windows = [];
        foreach ($daysbycourse as $courseid => $days) {
            $coursewindows = self::course_windows($courseid, $days);
            array_push($windows, ...$coursewindows);
        }
        return $windows;
    }

    /**
     * The existing daily rows of the batch keys, read one query per day window.
     *
     * @param array $deltas Deltas built by {@see self::add()}.
     *      Shape: array<string,\stdClass>.
     * @return array Existing rows keyed by {@see self::key()}. Shape: array<string,\stdClass>.
     */
    public static function existing_rows(array $deltas): array {
        $windows = self::read_windows($deltas);
        $existing = [];
        foreach ($windows as $window) {
            $found = self::window_rows($window, $deltas);
            $existing += $found;
        }
        return $existing;
    }

    /**
     * Distinct days of the deltas, per course in ascending course order.
     *
     * @param array $deltas Deltas. Shape: array<string,\stdClass>.
     * @return array Course id => day => day. Shape: array<int,array<int,int>>.
     */
    private static function days_by_course(array $deltas): array {
        $days = [];
        foreach ($deltas as $delta) {
            $days[(int) $delta->courseid][(int) $delta->day] = (int) $delta->day;
        }
        ksort($days);
        return $days;
    }

    /**
     * Split one course's days into windows of at most {@see self::WINDOW_DAYS} days.
     *
     * @param int $courseid Course id.
     * @param int[] $days Distinct days, in any order.
     * @return \stdClass[] Windows in ascending day order.
     */
    private static function course_windows(int $courseid, array $days): array {
        sort($days);
        $span = (self::WINDOW_DAYS - 1) * DAYSECS;
        $windows = [];
        $current = null;
        foreach ($days as $day) {
            if ($current && $day <= $current->from + $span) {
                $current->to = $day;
                continue;
            }
            $current = (object) ['courseid' => $courseid, 'from' => $day, 'to' => $day];
            $windows[] = $current;
        }
        return $windows;
    }

    /**
     * Stream the daily rows of one course and day window, keeping only the batch keys.
     *
     * @param \stdClass $window Window from {@see self::read_windows()}.
     * @param array $deltas Batch deltas. Shape: array<string,\stdClass>.
     * @return array Existing rows keyed by {@see self::key()}. Shape: array<string,\stdClass>.
     */
    private static function window_rows(\stdClass $window, array $deltas): array {
        global $DB;
        $sums = implode(', ', self::SUMS);
        $recordset = $DB->get_recordset_select(
            self::TABLE,
            'courseid = :courseid AND day >= :fromday AND day <= :today',
            ['courseid' => $window->courseid, 'fromday' => $window->from, 'today' => $window->to],
            '',
            "id, courseid, cmid, chapterid, userid, day, $sums, maxscroll"
        );
        $found = [];
        foreach ($recordset as $row) {
            $key = self::key((int) $row->courseid, (int) $row->cmid, (int) $row->chapterid, (int) $row->userid, (int) $row->day);
            if (isset($deltas[$key])) {
                $found[$key] = $row;
            }
        }
        $recordset->close();
        return $found;
    }

    /**
     * Split the deltas into rows to insert and existing rows to update, with their new values.
     *
     * @param array $deltas Batch deltas. Shape: array<string,\stdClass>.
     * @param array $existing Existing rows by key. Shape: array<string,\stdClass>.
     * @return array [inserts (\stdClass[]), updates (row id => column => value)].
     */
    private static function plan_writes(array $deltas, array $existing): array {
        $inserts = [];
        $updates = [];
        foreach ($deltas as $key => $delta) {
            $row = $existing[$key] ?? null;
            $values = self::merged_values($delta, $row);
            if ($row) {
                $updates[(int) $row->id] = $values;
                continue;
            }
            $inserts[] = (object) (['courseid' => $delta->courseid, 'cmid' => $delta->cmid,
                'chapterid' => $delta->chapterid, 'userid' => $delta->userid, 'day' => $delta->day] + $values);
        }
        return [$inserts, $updates];
    }

    /**
     * The values a key holds after the merge: existing sums plus the rounded delta, and the
     * deepest scroll of both.
     *
     * @param \stdClass $delta Delta.
     * @param \stdClass|null $row Existing row, null for a new key.
     * @return array Column => value. Shape: array<string,int>.
     */
    private static function merged_values(\stdClass $delta, ?\stdClass $row): array {
        $base = (object) ['clicks' => 0, 'seconds' => 0, 'views' => 0, 'rageclicks' => 0, 'deadclicks' => 0,
            'maxscroll' => 0];
        if ($row) {
            $base = $row;
        }
        $scroll = max((int) $base->maxscroll, $delta->maxscroll);
        $values = ['maxscroll' => $scroll];
        foreach (self::SUMS as $column) {
            $rounded = round((float) $delta->$column);
            $values[$column] = (int) $base->$column + (int) $rounded;
        }
        return $values;
    }

    /**
     * Insert the new keys in bulk.
     *
     * @param \stdClass[] $inserts Rows to insert.
     * @return void
     */
    private static function insert_rows(array $inserts): void {
        global $DB;
        $chunks = array_chunk($inserts, self::CHUNK);
        foreach ($chunks as $chunk) {
            $DB->insert_records(self::TABLE, $chunk);
        }
    }

    /**
     * Update the existing keys, one statement per chunk.
     *
     * @param array $updates Row id => column => value. Shape: array<int,array<string,int>>.
     * @return void
     */
    private static function update_rows(array $updates): void {
        $chunks = array_chunk($updates, self::CHUNK, true);
        foreach ($chunks as $chunk) {
            batch_update::by_id(self::TABLE, $chunk);
        }
    }
}
