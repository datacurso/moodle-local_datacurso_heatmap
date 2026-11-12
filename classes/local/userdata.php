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
 * The one place that erases personal heatmap data, shared by the Privacy API provider, the
 * consent-withdrawal task and the legacy purge, so the three can never drift apart. A consent
 * withdrawal only erases the tracking data recorded about the user as a student; the Privacy API
 * also anonymises the interventions the user sent.
 *
 * Personal data lives in the raw logs, the daily aggregates, the intervention sender id
 * (anonymised to 0, the row's aggregate counts are not personal) and the transitory intervention
 * recipient rows. Hourly and snapshot rows hold no userid.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class userdata {
    /** @var string Raw logs table. */
    private const LOGS_TABLE = 'local_datacurso_heatmap_logs';

    /** @var string Daily aggregates table. */
    private const DAILY_TABLE = 'local_datacurso_heatmap_daily';

    /** @var string Interventions table. */
    private const INTERVENTIONS_TABLE = 'local_datacurso_heatmap_interventions';

    /** @var string Intervention recipients table. */
    private const INTRECIP_TABLE = 'local_datacurso_heatmap_intrecip';

    /** @var int Maximum user ids bound in one IN clause. */
    private const CHUNK = 500;

    /**
     * Erase some users' data in one course, then invalidate that course's snapshots.
     *
     * @param int[] $userids User ids.
     * @param int $courseid Course id.
     * @return void
     */
    public static function delete_users_in_course(array $userids, int $courseid): void {
        global $DB;
        $userids = array_values(array_unique(array_map('intval', $userids)));
        if (!$userids) {
            return;
        }
        foreach (array_chunk($userids, self::CHUNK) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'user');
            $params['courseid'] = $courseid;
            // Sender identity is personal data: anonymise, never delete the row itself.
            $DB->execute("UPDATE {" . self::INTERVENTIONS_TABLE . "}
                             SET senderid = 0
                           WHERE courseid = :courseid AND senderid {$insql}", $params);
        }
        self::delete_tracking_in_course($userids, $courseid);
    }

    /**
     * Erase some users' own tracking data in one course (raw logs, daily aggregates and the rows
     * that name them as recipients of a follow-up message), then invalidate that course's
     * snapshots. The interventions they sent keep naming them: a consent withdrawal only concerns
     * the data recorded about a user as a student.
     *
     * @param int[] $userids User ids.
     * @param int $courseid Course id.
     * @return void
     */
    public static function delete_tracking_in_course(array $userids, int $courseid): void {
        global $DB;
        $userids = array_values(array_unique(array_map('intval', $userids)));
        if (!$userids) {
            return;
        }
        $interventionids = $DB->get_fieldset_select(
            self::INTERVENTIONS_TABLE,
            'id',
            'courseid = :courseid',
            ['courseid' => $courseid]
        );
        // Bound the IN clause for databases with limits on bound parameters.
        foreach (array_chunk($userids, self::CHUNK) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'user');
            $params['courseid'] = $courseid;
            $DB->delete_records_select(self::LOGS_TABLE, "courseid = :courseid AND userid {$insql}", $params);
            $DB->delete_records_select(self::DAILY_TABLE, "courseid = :courseid AND userid {$insql}", $params);
            if ($interventionids) {
                [$ivinsql, $ivparams] = $DB->get_in_or_equal($interventionids, SQL_PARAMS_NAMED, 'iv');
                [$userinsql, $userparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'recipient');
                $DB->delete_records_select(
                    self::INTRECIP_TABLE,
                    "interventionid {$ivinsql} AND userid {$userinsql}",
                    array_merge($ivparams, $userparams)
                );
            }
        }
        // Nothing built from the erased rows may be served again.
        snapshot::invalidate_course($courseid);
    }

    /**
     * Anonymise the sender of every intervention in one course.
     *
     * Same treatment a single sender gets in {@see self::delete_users_in_course()}: the row stays
     * (its recipient and return counts are not personal data) but no longer names anyone.
     *
     * @param int $courseid Course id.
     * @return void
     */
    public static function anonymise_senders_in_course(int $courseid): void {
        global $DB;
        $DB->execute(
            'UPDATE {' . self::INTERVENTIONS_TABLE . '} SET senderid = 0 WHERE courseid = :courseid AND senderid <> 0',
            ['courseid' => $courseid]
        );
    }

    /**
     * Every course holding personal data of one user.
     *
     * @param int $userid User id.
     * @return int[] Course ids, ascending.
     */
    public static function courses_for_user(int $userid): array {
        global $DB;
        // As the sender: senderid is personal data on the intervention row itself.
        $sentcourseids = $DB->get_fieldset_sql(
            'SELECT DISTINCT courseid FROM {' . self::INTERVENTIONS_TABLE . '} WHERE senderid = :userid',
            ['userid' => $userid]
        );
        $ids = array_merge(self::tracked_courses_for_user($userid), $sentcourseids);
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    /**
     * Every course holding tracking data recorded about one user as a student: raw logs, daily
     * aggregates or follow-up messages received. Courses where the user only sent messages are
     * not included.
     *
     * @param int $userid User id.
     * @return int[] Course ids, ascending.
     */
    public static function tracked_courses_for_user(int $userid): array {
        global $DB;
        $ids = $DB->get_fieldset_sql(
            'SELECT DISTINCT courseid FROM {' . self::LOGS_TABLE . '} WHERE userid = :userid',
            ['userid' => $userid]
        );
        $dailyids = $DB->get_fieldset_sql(
            'SELECT DISTINCT courseid FROM {' . self::DAILY_TABLE . '} WHERE userid = :userid',
            ['userid' => $userid]
        );
        $ivcourseids = $DB->get_fieldset_sql(
            'SELECT DISTINCT iv.courseid
               FROM {' . self::INTERVENTIONS_TABLE . '} iv
               JOIN {' . self::INTRECIP_TABLE . '} ir ON ir.interventionid = iv.id
              WHERE ir.userid = :userid',
            ['userid' => $userid]
        );
        $ids = array_values(array_unique(array_map('intval', array_merge($ids, $dailyids, $ivcourseids))));
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    /**
     * Legacy purge of one course: erase, set-based, every row whose user the consent filter
     * rejects. A no-op while the gate is off (the filter is then 1=1) and in a course outside the
     * consent scope.
     *
     * @param int $courseid Course id.
     * @return void
     */
    public static function delete_not_consented_in_course(int $courseid): void {
        global $DB;
        // The course is fixed (and in scope past the check below), so its id stands for the course
        // column: the recipients table has none.
        [$csql, $cparams] = consent::sql_filter('userid', (string) $courseid, 'dchmcsd');
        if ($csql === '1=1' || !consent::applies_to($courseid)) {
            return;
        }
        $params = ['courseid' => $courseid] + $cparams;
        $DB->delete_records_select(self::LOGS_TABLE, "courseid = :courseid AND NOT ($csql)", $params);
        $DB->delete_records_select(self::DAILY_TABLE, "courseid = :courseid AND NOT ($csql)", $params);
        $DB->delete_records_select(
            self::INTRECIP_TABLE,
            'interventionid IN (SELECT id FROM {' . self::INTERVENTIONS_TABLE . "} WHERE courseid = :courseid)
             AND NOT ($csql)",
            $params
        );
        snapshot::invalidate_course($courseid);
    }

    /**
     * How many distinct users hold daily data the consent filter rejects (the legacy card's
     * "affected students" count), using the configured mode, policy and scope even while the gate
     * is still off, so the admin sees the real number before saving (H22). Only data in courses
     * inside the consent scope counts.
     *
     * @return int
     */
    public static function count_not_consented_users(): int {
        global $DB;
        [$csql, $cparams] = consent::sql_filter('userid', 'courseid', 'dchmcsn', true);
        if ($csql === '1=1') {
            return 0;
        }
        return (int) $DB->count_records_sql(
            'SELECT COUNT(DISTINCT userid) FROM {' . self::DAILY_TABLE . "} WHERE NOT ($csql)",
            $cparams
        );
    }

    /**
     * Distinct course ids above a cursor that hold any personal data, for the legacy purge loop.
     *
     * @param int $after Only course ids strictly greater than this.
     * @return int[] Ascending.
     */
    public static function courses_with_data(int $after = 0): array {
        global $DB;
        $ids = $DB->get_fieldset_sql(
            'SELECT DISTINCT courseid FROM {' . self::LOGS_TABLE . '} WHERE courseid > :after',
            ['after' => $after]
        );
        $dailyids = $DB->get_fieldset_sql(
            'SELECT DISTINCT courseid FROM {' . self::DAILY_TABLE . '} WHERE courseid > :after',
            ['after' => $after]
        );
        $ids = array_merge($ids, $dailyids);
        $ivcourseids = $DB->get_fieldset_sql(
            'SELECT DISTINCT iv.courseid
               FROM {' . self::INTERVENTIONS_TABLE . '} iv
               JOIN {' . self::INTRECIP_TABLE . '} ir ON ir.interventionid = iv.id
              WHERE iv.courseid > :after',
            ['after' => $after]
        );
        $ids = array_merge($ids, $ivcourseids);
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids, SORT_NUMERIC);
        return $ids;
    }
}
