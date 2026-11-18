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

namespace local_datacurso_heatmap\local\ingest;

/**
 * Merges folded visits with their stored rows and writes one row per visit.
 *
 * A visit's first segment creates its row and later segments update it in place. A segment at
 * or below the row's last applied segment (a retry, or a beacon followed by the next visit's
 * resend) changes nothing.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class visit_store {
    /** @var string Table of the visit rows. */
    private const TABLE = 'local_datacurso_heatmap_logs';

    /**
     * Compare folded visits with their stored rows and keep only what is new.
     *
     * Must run under the per-user ingestion lock.
     *
     * @param array $visits Output of {@see chapter_resolver::resolve()}.
     *      Shape: array<string,array>.
     * @param int $userid Authenticated user.
     * @return array<string,\stdClass> Visit id => change (stored row or null, cmid, chapterid,
     *      increments and the new lastseq).
     * @throws \invalid_parameter_exception When a stored visit names another activity.
     */
    public static function pending_changes(array $visits, int $userid): array {
        $visitids = array_keys($visits);
        $stored = self::stored_rows($visitids, $userid);
        $changes = [];
        foreach ($visits as $visitid => $visit) {
            $row = $stored[$visitid] ?? null;
            $change = self::change_for_visit($visit, $row);
            if ($change !== null) {
                $changes[$visitid] = $change;
            }
        }
        return $changes;
    }

    /**
     * Insert the new visit rows and update the existing ones in place.
     *
     * Only the measured fields are written on an update, never the merged counters the
     * aggregation owns, so a concurrent aggregation run cannot lose either side's write.
     *
     * @param array $changes Output of {@see self::pending_changes()}, time already capped.
     *      Shape: array<string,\stdClass>.
     * @param int $courseid Course being tracked.
     * @param int $userid Authenticated user.
     * @param int $now Server receipt time.
     * @return void
     */
    public static function write(array $changes, int $courseid, int $userid, int $now): void {
        global $DB;

        $inserts = [];
        foreach ($changes as $visitid => $change) {
            if ($change->row) {
                self::update_row($change, $now);
                continue;
            }
            $seconds = round($change->seconds, 2);
            $inserts[] = (object) [
                'courseid' => $courseid,
                'userid' => $userid,
                'cmid' => $change->cmid,
                'chapterid' => $change->chapterid,
                'visitid' => $visitid,
                'lastseq' => $change->lastseq,
                'seconds' => $seconds,
                'maxscroll' => $change->scroll,
                'rageclicks' => $change->rageclicks,
                'deadclicks' => $change->deadclicks,
                'timecreated' => $now,
                'timemodified' => $now,
            ];
        }
        if ($inserts) {
            $DB->insert_records(self::TABLE, $inserts);
        }
    }

    /**
     * Stored rows of the given visits of one user, keyed by visit id.
     *
     * @param string[] $visitids Visit ids.
     * @param int $userid Authenticated user.
     * @return array<string,\stdClass>
     */
    private static function stored_rows(array $visitids, int $userid): array {
        global $DB;

        [$insql, $params] = $DB->get_in_or_equal($visitids, SQL_PARAMS_NAMED, 'visit');
        $params['userid'] = $userid;
        $rows = $DB->get_records_select(
            self::TABLE,
            "userid = :userid AND visitid $insql",
            $params,
            '',
            'id, visitid, cmid, lastseq, seconds, maxscroll, rageclicks, deadclicks'
        );
        $stored = [];
        foreach ($rows as $row) {
            $stored[$row->visitid] = $row;
        }
        return $stored;
    }

    /**
     * Add up the segments of one visit that its stored row has not applied yet.
     *
     * @param array $visit One folded visit.
     * @param \stdClass|null $row Its stored row, if any.
     * @return \stdClass|null The change, or null when no segment is new.
     * @throws \invalid_parameter_exception When the stored visit names another activity.
     */
    private static function change_for_visit(array $visit, ?\stdClass $row): ?\stdClass {
        $lastseq = 0;
        if ($row) {
            self::require_same_activity($row, $visit['cmid']);
            $lastseq = (int) $row->lastseq;
        }
        $change = (object) [
            'row' => $row,
            'cmid' => $visit['cmid'],
            'chapterid' => $visit['chapterid'],
            'seconds' => 0.0,
            'scroll' => 0,
            'rageclicks' => 0,
            'deadclicks' => 0,
            'lastseq' => $lastseq,
        ];
        $segments = $visit['segments'];
        ksort($segments);
        foreach ($segments as $seq => $segment) {
            if ($seq <= $lastseq) {
                continue;
            }
            $change->seconds += $segment['seconds'];
            $change->scroll = max($change->scroll, $segment['scroll']);
            $change->rageclicks += $segment['rageclicks'];
            $change->deadclicks += $segment['deadclicks'];
            $change->lastseq = $seq;
        }
        if ($change->lastseq > $lastseq) {
            return $change;
        }
        return null;
    }

    /**
     * Require a stored visit to be about the same activity as the new segments.
     *
     * @param \stdClass $row Stored row.
     * @param int|null $cmid Activity of the new segments.
     * @return void
     * @throws \invalid_parameter_exception
     */
    private static function require_same_activity(\stdClass $row, ?int $cmid): void {
        $storedcmid = null;
        if ($row->cmid !== null) {
            $storedcmid = (int) $row->cmid;
        }
        if ($storedcmid !== $cmid) {
            throw new \invalid_parameter_exception('Invalid heatmap visit.');
        }
    }

    /**
     * Update an existing visit row with the new segments.
     *
     * @param \stdClass $change Change with its stored row.
     * @param int $now Server receipt time.
     * @return void
     */
    private static function update_row(\stdClass $change, int $now): void {
        global $DB;

        $row = $change->row;
        $seconds = round((float) $row->seconds + $change->seconds, 2);
        $maxscroll = max((int) $row->maxscroll, $change->scroll);
        $DB->update_record(self::TABLE, (object) [
            'id' => $row->id,
            'lastseq' => $change->lastseq,
            'seconds' => $seconds,
            'maxscroll' => $maxscroll,
            'rageclicks' => (int) $row->rageclicks + $change->rageclicks,
            'deadclicks' => (int) $row->deadclicks + $change->deadclicks,
            'timemodified' => $now,
        ]);
    }
}
