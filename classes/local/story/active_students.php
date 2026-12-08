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

namespace local_datacurso_heatmap\local\story;

use local_datacurso_heatmap\local\config;
use local_datacurso_heatmap\local\population;

/**
 * How many tracked students came into the course in a period: distinct students of the trackable
 * population (consent and group applied) with at least one view, active second or click.
 *
 * Only a count leaves this class; the user ids read from the daily table are intersected with
 * the population in memory and dropped.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class active_students {
    /**
     * Distinct tracked students with activity in [start, end).
     *
     * The day window is the one {@see \local_datacurso_heatmap\local\report::matrix()} reads, so
     * the count matches the figures of the same period.
     *
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Group id; 0 = whole course.
     * @return int|null Null when the population is under the minimum group size.
     */
    public static function count(\stdClass $course, int $start, int $end, int $groupid): ?int {
        if (population::below_floor((int) $course->id, $groupid)) {
            return null;
        }
        $trackable = population::trackable_userids((int) $course->id, $groupid);
        $active = self::active_userids((int) $course->id, $start, $end);
        $tracked = array_intersect_key($active, array_flip($trackable));
        return count($tracked);
    }

    /**
     * Ids of every user with a non-empty daily row of the course in the period.
     *
     * @param int $courseid Course id.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @return array<int, int> User id => user id.
     */
    private static function active_userids(int $courseid, int $start, int $end): array {
        global $DB;
        $params = ['courseid' => $courseid, 'end' => $end, 'periodstart' => $start - DAYSECS];
        $sql = "SELECT DISTINCT userid
                  FROM {local_datacurso_heatmap_daily}
                 WHERE courseid = :courseid AND day < :end AND day > :periodstart
                       AND (views > 0 OR seconds > 0 OR clicks > 0)";
        $userids = $DB->get_fieldset_sql($sql, $params);
        $ids = array_map('intval', $userids);
        return array_combine($ids, $ids);
    }
}
