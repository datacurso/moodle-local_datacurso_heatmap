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

namespace local_datacurso_heatmap\local\charts;

use local_datacurso_heatmap\local\population;
use local_datacurso_heatmap\local\report;

/**
 * Distinct active students per day, per block of seven days and per month, and the activities
 * they opened each day, read from the daily rows of the trackable students of a course or group.
 *
 * The user ids read from the daily table are intersected with the trackable population (which
 * already applies the groups and the consent of the students) in memory and dropped: only counts
 * leave this class.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class series {
    /** @var int Days of a block ("week") of the weekly view. */
    public const BLOCK_DAYS = 7;

    /**
     * Read and fold the daily rows of a period.
     *
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp of the period.
     * @param int $end Exclusive Unix timestamp of the period.
     * @param int $groupid Group id; 0 = whole course.
     * @return array{days: array[], blocks: array[], months: array[]} See {@see self::from_rows()}.
     * @throws \moodle_exception When the user may not see the group.
     */
    public static function load(\stdClass $course, int $start, int $end, int $groupid): array {
        global $DB;
        report::require_group_scope($course, $groupid);
        $numdays = max(1, (int) round(($end - $start) / DAYSECS));
        $aligned = $start - ($start % DAYSECS);
        $trackable = array_flip(population::trackable_userids((int) $course->id, $groupid));
        $recordset = $DB->get_recordset_sql(
            'SELECT day, userid, cmid, views, seconds, clicks
               FROM {local_datacurso_heatmap_daily}
              WHERE courseid = :courseid AND day >= :start AND day < :end',
            ['courseid' => $course->id, 'start' => $aligned, 'end' => $aligned + $numdays * DAYSECS]
        );
        $result = self::from_rows($recordset, $trackable, $aligned, $numdays);
        $recordset->close();
        return $result;
    }

    /**
     * Fold daily rows into counts.
     *
     * A row counts when it has views, seconds or clicks. Rows of the course page (cmid 0) make a
     * student active but are not an activity opened.
     *
     * @param iterable $rows Daily rows: day (midnight UTC), userid, cmid, views, seconds, clicks.
     * @param array $trackable Trackable user ids as keys.
     * @param int $aligned Midnight UTC of the first day.
     * @param int $numdays Days of the period.
     * @return array{days: array[], blocks: array[], months: array[]} `days`: {date, active, visited, pairs, views}
     *      (pairs = students x activities opened); `blocks` (seven days each): {label, count, visited, pairs};
     *      `months`: {label, active, views}. Gaps are filled with zeros.
     */
    public static function from_rows(iterable $rows, array $trackable, int $aligned, int $numdays): array {
        $days = [];
        $blocks = [];
        $months = [];
        for ($index = 0; $index < $numdays; $index++) {
            $moment = $aligned + $index * DAYSECS;
            $days[$index] = ['users' => [], 'cms' => [], 'pairs' => [], 'views' => 0];
            $blocks[intdiv($index, self::BLOCK_DAYS)] ??= [
                'label' => gmdate('Y-m-d', $moment), 'users' => [], 'cms' => [], 'pairs' => [],
            ];
            $months[gmdate('Y-m', $moment)] ??= ['users' => [], 'views' => 0];
        }
        foreach ($rows as $row) {
            $userid = (int) $row->userid;
            $index = intdiv((int) $row->day - $aligned, DAYSECS);
            $active = $row->views > 0 || $row->seconds > 0 || $row->clicks > 0;
            if (!$active || !isset($trackable[$userid]) || $index < 0 || $index >= $numdays) {
                continue;
            }
            $month = gmdate('Y-m', (int) $row->day);
            $days[$index]['users'][$userid] = true;
            $blocks[intdiv($index, self::BLOCK_DAYS)]['users'][$userid] = true;
            $months[$month]['users'][$userid] = true;
            if ((int) $row->cmid > 0) {
                $days[$index]['cms'][(int) $row->cmid] = true;
                $days[$index]['pairs'][(int) $row->cmid . ':' . $userid] = true;
                $blocks[intdiv($index, self::BLOCK_DAYS)]['cms'][(int) $row->cmid] = true;
                $blocks[intdiv($index, self::BLOCK_DAYS)]['pairs'][(int) $row->cmid . ':' . $userid] = true;
                $days[$index]['views'] += (int) $row->views;
                $months[$month]['views'] += (int) $row->views;
            }
        }
        return [
            'days' => array_map(fn(int $index): array => [
                'date' => gmdate('Y-m-d', $aligned + $index * DAYSECS),
                'active' => count($days[$index]['users']),
                'visited' => count($days[$index]['cms']),
                'pairs' => count($days[$index]['pairs']),
                'views' => $days[$index]['views'],
            ], array_keys($days)),
            'blocks' => array_map(
                fn(array $block): array => [
                    'label' => $block['label'],
                    'count' => count($block['users']),
                    'visited' => count($block['cms']),
                    'pairs' => count($block['pairs']),
                ],
                array_values($blocks)
            ),
            'months' => array_values(array_map(
                fn(string $label): array => [
                    'label' => $label,
                    'active' => count($months[$label]['users']),
                    'views' => $months[$label]['views'],
                ],
                array_keys($months)
            )),
        ];
    }
}
