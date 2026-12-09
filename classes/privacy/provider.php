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

namespace local_datacurso_heatmap\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use local_datacurso_heatmap\local\userdata;

/**
 * Describes, exports, and erases course interaction data.
 *
 * `local_datacurso_heatmap_daily` holds one personal (per-user) row per course/activity/day and is
 * covered here on the same footing as `_logs`. `local_datacurso_heatmap_hourly` and
 * `local_datacurso_heatmap_state` are deliberately NOT registered here: neither stores a userid or
 * any other value that identifies an individual — hourly holds only distinct-active-user
 * *counts* per course/group/hour, and state holds only watermark/run bookkeeping — so there is
 * nothing in either for the privacy API to export or erase.
 *
 * The institutional view adds no personal data either, so nothing is registered for it:
 * `local_datacurso_heatmap_catsnap` holds per-category sums and the `inst:*` rows of
 * `local_datacurso_heatmap_snap` hold per-course counts, never a userid. A user's erasure drops the
 * course's inst rows at once, through the same snapshot invalidation as every other snapshot row;
 * the category sums keep that user's contribution until the next nightly fold (at most one day),
 * without identifying anyone.
 *
 * `local_datacurso_heatmap_interventions` and `local_datacurso_heatmap_intrecip` ARE registered: an
 * intervention's `senderid` is personal data (anonymized to 0 on that user's own deletion and on
 * a course-wide erasure — the row's aggregate N/M counts are never personal and are never
 * deleted), and `intrecip` rows are
 * personal data for as long as they exist at all (the 7-day follow-up window; the intervention
 * aggregator purges them once it closes).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider,
    \core_privacy\local\request\user_preference_provider {
    /** @var int Maximum events in an exported document. */
    private const EXPORT_BATCH_SIZE = 500;

    /** @var string The daily aggregate table name. */
    private const DAILY_TABLE = 'local_datacurso_heatmap_daily';

    /** @var string The interventions table name. */
    private const INTERVENTIONS_TABLE = 'local_datacurso_heatmap_interventions';

    /** @var string The transitory per-recipient follow-up table name. */
    private const INTRECIP_TABLE = 'local_datacurso_heatmap_intrecip';

    /** @var string Weekly digest week marker user preference. */
    private const DIGEST_PREF = 'local_datacurso_heatmap_digestweek';

    /** @var string Course map "Change vs previous period" view user preference. */
    private const MAPCHANGE_PREF = 'local_datacurso_heatmap_mapchange';

    /** @var string Activity-per-hour view (typical week or by date) user preference. */
    private const CALENDARVIEW_PREF = 'local_datacurso_heatmap_calendarview';

    /**
     * Describe all personal interaction fields. No data is sent to an external service.
     *
     * @param collection $collection Metadata collection.
     * @return collection Updated metadata.
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('local_datacurso_heatmap_logs', [
            'courseid' => 'privacy:metadata:logs:courseid',
            'userid' => 'privacy:metadata:logs:userid',
            'cmid' => 'privacy:metadata:logs:cmid',
            'chapterid' => 'privacy:metadata:logs:chapterid',
            'visitid' => 'privacy:metadata:logs:visitid',
            'seconds' => 'privacy:metadata:logs:seconds',
            'maxscroll' => 'privacy:metadata:logs:maxscroll',
            'rageclicks' => 'privacy:metadata:logs:rageclicks',
            'deadclicks' => 'privacy:metadata:logs:deadclicks',
            'timecreated' => 'privacy:metadata:logs:timecreated',
            'timemodified' => 'privacy:metadata:logs:timemodified',
        ], 'privacy:metadata:logs');

        $collection->add_database_table(self::DAILY_TABLE, [
            'courseid' => 'privacy:metadata:daily:courseid',
            'cmid' => 'privacy:metadata:daily:cmid',
            'chapterid' => 'privacy:metadata:daily:chapterid',
            'userid' => 'privacy:metadata:daily:userid',
            'day' => 'privacy:metadata:daily:day',
            'seconds' => 'privacy:metadata:daily:seconds',
            'maxscroll' => 'privacy:metadata:daily:maxscroll',
            'views' => 'privacy:metadata:daily:views',
            'rageclicks' => 'privacy:metadata:daily:rageclicks',
            'deadclicks' => 'privacy:metadata:daily:deadclicks',
        ], 'privacy:metadata:daily');

        $collection->add_database_table(self::INTERVENTIONS_TABLE, [
            'courseid' => 'privacy:metadata:interventions:courseid',
            'cmid' => 'privacy:metadata:interventions:cmid',
            'criterion' => 'privacy:metadata:interventions:criterion',
            'criteriondata' => 'privacy:metadata:interventions:criteriondata',
            'senderid' => 'privacy:metadata:interventions:senderid',
            'recipientcount' => 'privacy:metadata:interventions:recipientcount',
            'returnedcount' => 'privacy:metadata:interventions:returnedcount',
            'timecreated' => 'privacy:metadata:interventions:timecreated',
            'closedat' => 'privacy:metadata:interventions:closedat',
        ], 'privacy:metadata:interventions');

        $collection->add_database_table(self::INTRECIP_TABLE, [
            'interventionid' => 'privacy:metadata:intrecip:interventionid',
            'userid' => 'privacy:metadata:intrecip:userid',
            'returnedat' => 'privacy:metadata:intrecip:returnedat',
        ], 'privacy:metadata:intrecip');

        $collection->add_user_preference(self::DIGEST_PREF, 'privacy:metadata:preference:digestweek');
        $collection->add_user_preference(self::MAPCHANGE_PREF, 'privacy:metadata:preference:mapchange');
        $collection->add_user_preference(self::CALENDARVIEW_PREF, 'privacy:metadata:preference:calendarview');

        // Interventions (db/messages.php's 'intervention' provider) and the weekly digest
        // (db/messages.php's 'weeklydigest' provider) are both sent through core_message's own
        // message_send(), which already declares what it stores.
        return $collection->add_subsystem_link('core_message', [], 'privacy:metadata:subsystem:coremessage');
    }

    /**
     * Export the weekly digest week marker (the last ISO week a digest was sent to this user).
     *
     * @param int $userid User whose preferences are exported.
     * @return void
     */
    public static function export_user_preferences(int $userid): void {
        $preferences = [
            self::DIGEST_PREF => 'privacy:metadata:preference:digestweek',
            self::MAPCHANGE_PREF => 'privacy:metadata:preference:mapchange',
            self::CALENDARVIEW_PREF => 'privacy:metadata:preference:calendarview',
        ];
        foreach ($preferences as $name => $descriptionkey) {
            $value = get_user_preferences($name, null, $userid);
            if ($value === null) {
                continue;
            }
            $description = get_string($descriptionkey, 'local_datacurso_heatmap');
            writer::export_user_preference('local_datacurso_heatmap', $name, $value, $description);
        }
    }

    /**
     * Find courses holding data for a user, including courses no longer enrolled in.
     *
     * @param int $userid User whose contexts are requested.
     * @return contextlist Course contexts.
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();
        $contextlist->add_from_sql(
            'SELECT DISTINCT ctx.id
               FROM {context} ctx
               JOIN {local_datacurso_heatmap_logs} logs ON logs.courseid = ctx.instanceid
              WHERE ctx.contextlevel = :contextlevel AND logs.userid = :userid',
            ['contextlevel' => CONTEXT_COURSE, 'userid' => $userid]
        );
        $contextlist->add_from_sql(
            'SELECT DISTINCT ctx.id
               FROM {context} ctx
               JOIN {' . self::DAILY_TABLE . '} daily ON daily.courseid = ctx.instanceid
              WHERE ctx.contextlevel = :contextlevel AND daily.userid = :userid',
            ['contextlevel' => CONTEXT_COURSE, 'userid' => $userid]
        );
        // As the sender: senderid is personal data on the interventions row itself.
        $contextlist->add_from_sql(
            'SELECT DISTINCT ctx.id
               FROM {context} ctx
               JOIN {' . self::INTERVENTIONS_TABLE . '} iv ON iv.courseid = ctx.instanceid
              WHERE ctx.contextlevel = :contextlevel AND iv.senderid = :senderid',
            ['contextlevel' => CONTEXT_COURSE, 'senderid' => $userid]
        );
        // As a recipient: only reachable while intrecip still holds a row for this user
        // (P4's own aggregator purges it once the 7-day follow-up window closes).
        $contextlist->add_from_sql(
            'SELECT DISTINCT ctx.id
               FROM {context} ctx
               JOIN {' . self::INTERVENTIONS_TABLE . '} iv ON ctx.instanceid = iv.courseid
               JOIN {' . self::INTRECIP_TABLE . '} ir ON ir.interventionid = iv.id
              WHERE ctx.contextlevel = :contextlevel AND ir.userid = :recipientid',
            ['contextlevel' => CONTEXT_COURSE, 'recipientid' => $userid]
        );
        return $contextlist;
    }

    /**
     * Export only the requested user's events in approved course contexts.
     *
     * Keyset pagination bounds memory and does not hold an open DB cursor while the writer runs.
     * Each page has its own path because export_data replaces, rather than appends to, a document.
     *
     * @param approved_contextlist $contextlist Approved contexts and requesting user.
     * @return void
     */
    public static function export_user_data(approved_contextlist $contextlist): void {
        $userid = (int) $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if ($context->contextlevel !== CONTEXT_COURSE) {
                continue;
            }
            self::export_logs($context, $userid);
            self::export_daily($context, $userid);
            self::export_interventions($context, $userid);
            self::export_intrecip($context, $userid);
        }
    }

    /**
     * Export one course context's visit rows for one user, paginated.
     *
     * The aggregation bookkeeping (merged counters, last applied segment) is left out: it only
     * repeats the measured values.
     *
     * @param \context $context Course context.
     * @param int $userid User whose rows are exported.
     * @return void
     */
    private static function export_logs(\context $context, int $userid): void {
        global $DB;
        $lastid = 0;
        $page = 1;
        do {
            $records = $DB->get_records_select(
                'local_datacurso_heatmap_logs',
                'courseid = :courseid AND userid = :userid AND id > :lastid',
                ['courseid' => $context->instanceid, 'userid' => $userid, 'lastid' => $lastid],
                'id ASC',
                '*',
                0,
                self::EXPORT_BATCH_SIZE
            );
            if (!$records) {
                break;
            }
            $visits = [];
            foreach ($records as $record) {
                $lastid = (int) $record->id;
                unset($record->id, $record->lastseq, $record->mergedseconds, $record->mergedrage, $record->mergeddead);
                $record->timecreated = transform::datetime($record->timecreated);
                $record->timemodified = transform::datetime($record->timemodified);
                $visits[] = $record;
            }
            writer::with_context($context)->export_data([
                get_string('privacy:export:logs', 'local_datacurso_heatmap'), (string) $page,
            ], (object) ['visits' => $visits]);
            $page++;
        } while (count($records) === self::EXPORT_BATCH_SIZE);
    }

    /**
     * Export one course context's daily aggregate rows for one user, paginated.
     *
     * A distinct subcontext path (never the logs one) is used because export_data() replaces,
     * rather than appends to, a document at a given path.
     *
     * @param \context $context Course context.
     * @param int $userid User whose rows are exported.
     * @return void
     */
    private static function export_daily(\context $context, int $userid): void {
        global $DB;
        $lastid = 0;
        $page = 1;
        do {
            $records = $DB->get_records_select(
                self::DAILY_TABLE,
                'courseid = :courseid AND userid = :userid AND id > :lastid',
                ['courseid' => $context->instanceid, 'userid' => $userid, 'lastid' => $lastid],
                'id ASC',
                '*',
                0,
                self::EXPORT_BATCH_SIZE
            );
            if (!$records) {
                break;
            }
            $rows = [];
            foreach ($records as $record) {
                $lastid = (int) $record->id;
                // The clicks column is no longer filled (always 0) nor declared in get_metadata().
                unset($record->id, $record->userid, $record->clicks);
                $record->day = transform::date($record->day);
                $rows[] = $record;
            }
            writer::with_context($context)->export_data([
                get_string('privacy:export:daily', 'local_datacurso_heatmap'), (string) $page,
            ], (object) ['days' => $rows]);
            $page++;
        } while (count($records) === self::EXPORT_BATCH_SIZE);
    }

    /**
     * Export one course context's interventions this user sent, as sender.
     *
     * Never includes recipient identities: the aggregate recipientcount/returnedcount is the
     * whole point of this being export-safe, not a per-student list.
     *
     * @param \context $context Course context.
     * @param int $userid User whose sent interventions are exported.
     * @return void
     */
    private static function export_interventions(\context $context, int $userid): void {
        global $DB;
        $records = $DB->get_records(self::INTERVENTIONS_TABLE, [
            'courseid' => $context->instanceid,
            'senderid' => $userid,
        ]);
        if (!$records) {
            return;
        }
        $sent = [];
        foreach ($records as $record) {
            $sent[] = (object) [
                'cmid' => (int) $record->cmid,
                'criterion' => $record->criterion,
                'criteriondata' => $record->criteriondata,
                // Note: get_records() returns raw DB values: MySQL/MariaDB hand these back as PHP strings
                // for integer columns, so exported data would carry '3' instead of 3. Cast
                // explicitly, same convention as every other numeric field this plugin reads out of
                // the database (e.g. report::fold_matrix_rows_multi()).
                'recipientcount' => (int) $record->recipientcount,
                'returnedcount' => $record->returnedcount === null ? null : (int) $record->returnedcount,
                'timecreated' => transform::datetime($record->timecreated),
                'closedat' => $record->closedat ? transform::datetime($record->closedat) : null,
            ];
        }
        writer::with_context($context)->export_data(
            [get_string('privacy:export:interventions', 'local_datacurso_heatmap')],
            (object) ['interventions' => $sent]
        );
    }

    /**
     * Export one course context's follow-up state for this user, as a recipient.
     *
     * Only ever finds a row while the 7-day follow-up window is still open: the intervention
     * aggregator deletes {@see self::INTRECIP_TABLE} rows once it closes.
     *
     * @param \context $context Course context.
     * @param int $userid User whose recipient rows are exported.
     * @return void
     */
    private static function export_intrecip(\context $context, int $userid): void {
        global $DB;
        // Note: ir.id must be the leading (and unique) column: get_records_sql() keys its result array
        // on the first selected column, and ir.returnedat is null for every still-open row, so
        // keying on it would silently collapse two or more open recipients into one row.
        $sql = 'SELECT ir.id, ir.returnedat, iv.cmid, iv.criterion, iv.timecreated
                  FROM {' . self::INTRECIP_TABLE . '} ir
                  JOIN {' . self::INTERVENTIONS_TABLE . '} iv ON iv.id = ir.interventionid
                 WHERE iv.courseid = :courseid AND ir.userid = :userid';
        $records = $DB->get_records_sql($sql, ['courseid' => $context->instanceid, 'userid' => $userid]);
        if (!$records) {
            return;
        }
        $received = [];
        foreach ($records as $record) {
            $received[] = (object) [
                'cmid' => $record->cmid,
                'criterion' => $record->criterion,
                'timecreated' => transform::datetime($record->timecreated),
                'returnedat' => $record->returnedat ? transform::datetime($record->returnedat) : null,
            ];
        }
        writer::with_context($context)->export_data(
            [get_string('privacy:export:intrecip', 'local_datacurso_heatmap')],
            (object) ['received' => $received]
        );
    }

    /**
     * Erase all users' events in a course, never in a parent/system context.
     *
     * Interventions rows are kept, because their aggregate counts are not personal data, but their
     * sender is anonymised to 0, exactly as when a single sender is erased. The transitory
     * `intrecip` rows of this course's interventions are deleted. The intervention rows hold no
     * message text, only the criterion and the window.
     *
     * @param \context $context Approved context.
     * @return void
     */
    public static function delete_data_for_all_users_in_context(\context $context): void {
        global $DB;
        if ($context->contextlevel !== CONTEXT_COURSE) {
            return;
        }
        $DB->delete_records('local_datacurso_heatmap_logs', ['courseid' => $context->instanceid]);
        $DB->delete_records(self::DAILY_TABLE, ['courseid' => $context->instanceid]);
        $interventionids = $DB->get_fieldset_select(
            self::INTERVENTIONS_TABLE,
            'id',
            'courseid = :courseid',
            ['courseid' => $context->instanceid]
        );
        if ($interventionids) {
            $DB->delete_records_list(self::INTRECIP_TABLE, 'interventionid', $interventionids);
        }
        userdata::anonymise_senders_in_course((int) $context->instanceid);
        // Report-snapshots: every persisted aggregate of this course was built from the rows just
        // erased (k-anonymous, no userids, so no metadata entry -- but never servable again).
        \local_datacurso_heatmap\local\snapshot::purge_course((int) $context->instanceid);
    }

    /**
     * Erase only the approved user in the approved course contexts.
     *
     * Same delete path as the consent-withdrawal task: sender anonymised, recipient rows deleted,
     * the course's snapshots invalidated.
     *
     * @param approved_contextlist $contextlist Approved contexts and user.
     * @return void
     */
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        $userid = (int) $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if ($context->contextlevel !== CONTEXT_COURSE) {
                continue;
            }
            userdata::delete_users_in_course([$userid], (int) $context->instanceid);
        }
    }

    /**
     * Identify users with events in this course.
     *
     * @param userlist $userlist Requested context and resulting users.
     * @return void
     */
    public static function get_users_in_context(userlist $userlist): void {
        $context = $userlist->get_context();
        if ($context->contextlevel !== CONTEXT_COURSE) {
            return;
        }
        $userlist->add_from_sql(
            'userid',
            'SELECT DISTINCT userid FROM {local_datacurso_heatmap_logs} WHERE courseid = :courseid',
            ['courseid' => $context->instanceid]
        );
        $userlist->add_from_sql(
            'userid',
            'SELECT DISTINCT userid FROM {' . self::DAILY_TABLE . '} WHERE courseid = :courseid',
            ['courseid' => $context->instanceid]
        );
        $userlist->add_from_sql(
            'userid',
            'SELECT DISTINCT senderid AS userid FROM {' . self::INTERVENTIONS_TABLE . '}
              WHERE courseid = :courseid AND senderid <> 0',
            ['courseid' => $context->instanceid]
        );
        $userlist->add_from_sql(
            'userid',
            'SELECT DISTINCT ir.userid
               FROM {' . self::INTRECIP_TABLE . '} ir
               JOIN {' . self::INTERVENTIONS_TABLE . '} iv ON iv.id = ir.interventionid
              WHERE iv.courseid = :courseid',
            ['courseid' => $context->instanceid]
        );
    }

    /**
     * Erase approved users only, in one approved course.
     *
     * Same delete path as the consent-withdrawal task, chunked and invalidating the course's
     * snapshots once.
     *
     * @param approved_userlist $userlist Approved course and users.
     * @return void
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        $context = $userlist->get_context();
        if ($context->contextlevel !== CONTEXT_COURSE) {
            return;
        }
        userdata::delete_users_in_course($userlist->get_userids(), (int) $context->instanceid);
    }
}
