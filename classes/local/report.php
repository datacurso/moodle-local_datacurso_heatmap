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
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle. If not, see <http://www.gnu.org/licenses/>.

namespace local_datcursoheatmap\local;

/**
 * Authorized, aggregate-only heatmap reporting.
 *
 * @package local_datcursoheatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class report {
    /**
     * Validate date-only inputs in the current user's timezone.
     *
     * @param string $from Inclusive ISO date; empty defaults to 30 days ago.
     * @param string $to Inclusive ISO date; empty defaults to today.
     * @return array Normalized dates and half-open Unix timestamp interval.
     */
    public static function date_filters(string $from = '', string $to = ''): array {
        $timezone = \core_date::get_user_timezone_object();
        $today = new \DateTimeImmutable('today', $timezone);
        $from = $from === '' ? $today->modify('-29 days')->format('Y-m-d') : $from;
        $to = $to === '' ? $today->format('Y-m-d') : $to;
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $from, $timezone);
        $last = \DateTimeImmutable::createFromFormat('!Y-m-d', $to, $timezone);
        if (!$start || !$last || $start->format('Y-m-d') !== $from || $last->format('Y-m-d') !== $to) {
            throw new \moodle_exception('invaliddates', 'local_datcursoheatmap');
        }
        if ($last < $start || $start->diff($last)->days > 365) {
            throw new \moodle_exception('invaliddates', 'local_datcursoheatmap');
        }
        return [
            'from' => $from,
            'to' => $to,
            'start' => $start->getTimestamp(),
            'end' => $last->modify('+1 day')->getTimestamp(),
        ];
    }

    /**
     * Resolve a group filter without allowing separate-groups access escalation.
     *
     * @param \stdClass $course Course record.
     * @param int $groupid Requested group ID; zero means the permitted default.
     * @return array Group choices, resolved group ID and restricted/empty flags.
     */
    public static function group_filter(\stdClass $course, int $groupid = 0): array {
        global $USER;
        $context = \context_course::instance($course->id);
        require_capability('local/datcursoheatmap:viewreport', $context);
        $restricted = groups_get_course_groupmode($course) == SEPARATEGROUPS
            && !has_capability('moodle/site:accessallgroups', $context);
        $groups = groups_get_all_groups($course->id, $restricted ? $USER->id : 0);
        if ($groupid < 0 || ($groupid && !isset($groups[$groupid]))) {
            throw new \moodle_exception('invalidgroup', 'local_datcursoheatmap');
        }
        if ($restricted && !$groupid && $groups) {
            $groupid = (int) array_key_first($groups);
        }
        return [
            'groups' => $groups,
            'groupid' => $groupid,
            'restricted' => $restricted,
            'empty' => $restricted && !$groups,
        ];
    }

    /**
     * Fetch aggregate values only, never identities or arbitrary stored selectors.
     *
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Requested group ID.
     * @return array Module metrics and separate course-page metrics.
     */
    public static function get_data(\stdClass $course, int $start, int $end, int $groupid = 0): array {
        global $DB;
        $filter = self::group_filter($course, $groupid);
        if ($start < 0 || $end <= $start || ($end - $start) > 367 * DAYSECS) {
            throw new \moodle_exception('invaliddates', 'local_datcursoheatmap');
        }
        $data = [
            'modules' => [],
            'page' => ['clicks' => 0, 'seconds' => 0.0, 'scroll' => 0.0],
            'totalclicks' => 0,
            'totalseconds' => 0.0,
        ];
        if ($filter['empty']) {
            return $data;
        }
        $params = ['courseid' => $course->id, 'starttime' => $start, 'endtime' => $end];
        $groupwhere = '';
        if ($filter['groupid']) {
            // EXISTS avoids multiplication when a learner belongs to several groups.
            $groupwhere = ' AND EXISTS (SELECT 1 FROM {groups_members} gm
                                        WHERE gm.userid = l.userid AND gm.groupid = :groupid)';
            $params['groupid'] = $filter['groupid'];
        }
        $sql = "SELECT COALESCE(l.cmid, 0) AS cmid,
                       SUM(CASE WHEN l.event_type = 'click' THEN 1 ELSE 0 END) AS clicks,
                       SUM(CASE WHEN l.event_type = 'time' THEN l.value ELSE 0 END) AS seconds,
                       MAX(CASE WHEN l.event_type = 'scroll' THEN l.value ELSE 0 END) AS scroll
                  FROM {local_datcursoheatmap_logs} l
             LEFT JOIN {course_modules} cm ON cm.id = l.cmid AND cm.course = l.courseid
                 WHERE l.courseid = :courseid AND l.timecreated >= :starttime AND l.timecreated < :endtime
                       AND (l.cmid IS NULL OR cm.id IS NOT NULL) $groupwhere
              GROUP BY COALESCE(l.cmid, 0)";
        $records = $DB->get_records_sql($sql, $params);
        $modinfo = get_fast_modinfo($course);
        foreach ($records as $record) {
            $cmid = (int) $record->cmid;
            $metric = [
                'clicks' => (int) $record->clicks,
                'seconds' => (float) $record->seconds,
                'scroll' => (float) $record->scroll,
            ];
            if ($cmid) {
                if (!isset($modinfo->cms[$cmid]) || !$modinfo->cms[$cmid]->uservisible) {
                    continue;
                }
                $data['modules'][] = ['cmid' => $cmid] + $metric;
            } else {
                $data['page'] = $metric;
            }
            $data['totalclicks'] += $metric['clicks'];
            $data['totalseconds'] += $metric['seconds'];
        }
        return $data;
    }
}
