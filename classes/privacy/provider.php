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

/**
 * Describes, exports, and erases course interaction data.
 *
 * `local_datacurso_heatmap_daily` holds one personal (per-user) row per course/activity/day and is
 * covered here on the same footing as `_logs`, guarded by {@see self::daily_table_exists()} since
 * this provider can run (via a user-deletion privacy request) on a site that has not yet been
 * through the B6 lock window that creates the P0 aggregation schema (HARD RULES: never fatal on a
 * pre-upgrade site). `local_datacurso_heatmap_hourly`, `local_datacurso_heatmap_state` and (new in
 * B13) `local_datacurso_heatmap_frustkind` are deliberately NOT registered here: none of the three
 * store a userid or any other value that identifies an individual (D8/DD2/DD9) — hourly holds
 * only distinct-active-user *counts* and summed seconds per course/group/hour, state holds only
 * watermark/run bookkeeping, and frustkind holds only a course/cm/day/element-kind rage+dead
 * *count*, deliberately without userid — so there is nothing in any of the three for the privacy
 * API to export or erase.
 *
 * `local_datacurso_heatmap_interventions` and `local_datacurso_heatmap_intrecip` (spec P4, inert until
 * B15's code lands, but present from this batch's schema bump onward) ARE registered: an
 * intervention's `senderid` is personal data (anonymized to 0 on that user's own deletion, per
 * design DD19 — the row's aggregate N/M counts are never personal and are never deleted), and
 * `intrecip` rows are personal data for as long as they exist at all (the 7-day follow-up window;
 * P4's own aggregator purges them once it closes).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\plugin\provider,
    \core_privacy\local\request\core_userlist_provider {
    /** @var int Maximum events in an exported document. */
    private const EXPORT_BATCH_SIZE = 500;

    /** @var string The daily aggregate table name. */
    private const DAILY_TABLE = 'local_datacurso_heatmap_daily';

    /** @var string The interventions table name (spec P4, inert until B15). */
    private const INTERVENTIONS_TABLE = 'local_datacurso_heatmap_interventions';

    /** @var string The transitory per-recipient follow-up table name (spec P4, inert until B15). */
    private const INTRECIP_TABLE = 'local_datacurso_heatmap_intrecip';

    /**
     * Whether the P0 daily aggregate table exists on this site yet.
     *
     * @return bool True once the B6 lock window has created the aggregation schema.
     */
    private static function daily_table_exists(): bool {
        global $DB;
        return $DB->get_manager()->table_exists(self::DAILY_TABLE);
    }

    /**
     * Whether the B13/B14 intervention schema exists on this site yet.
     *
     * @return bool True once the B14 lock window has created the interventions/intrecip tables.
     */
    private static function interventions_tables_exist(): bool {
        global $DB;
        $dbman = $DB->get_manager();
        return $dbman->table_exists(self::INTERVENTIONS_TABLE) && $dbman->table_exists(self::INTRECIP_TABLE);
    }

    /**
     * Describe all personal interaction fields. No data is sent to an external service.
     *
     * Always declares the daily table's fields, even on a pre-upgrade site: metadata describes
     * what the plugin *can* collect, independent of whether the schema happens to exist on this
     * particular installation right now.
     *
     * @param collection $collection Metadata collection.
     * @return collection Updated metadata.
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('local_datacurso_heatmap_logs', [
            'courseid' => 'privacy:metadata:logs:courseid',
            'userid' => 'privacy:metadata:logs:userid',
            'cmid' => 'privacy:metadata:logs:cmid',
            'eventid' => 'privacy:metadata:logs:eventid',
            'event_type' => 'privacy:metadata:logs:event_type',
            'element_selector' => 'privacy:metadata:logs:element_selector',
            'value' => 'privacy:metadata:logs:value',
            'timecreated' => 'privacy:metadata:logs:timecreated',
            'element_kind' => 'privacy:metadata:logs:element_kind',
        ], 'privacy:metadata:logs');

        $collection->add_database_table(self::DAILY_TABLE, [
            'courseid' => 'privacy:metadata:daily:courseid',
            'cmid' => 'privacy:metadata:daily:cmid',
            'userid' => 'privacy:metadata:daily:userid',
            'day' => 'privacy:metadata:daily:day',
            'clicks' => 'privacy:metadata:daily:clicks',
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
            'senderid' => 'privacy:metadata:interventions:senderid',
            'recipientcount' => 'privacy:metadata:interventions:recipientcount',
            'returnedcount' => 'privacy:metadata:interventions:returnedcount',
            'timecreated' => 'privacy:metadata:interventions:timecreated',
            'closedat' => 'privacy:metadata:interventions:closedat',
        ], 'privacy:metadata:interventions');

        return $collection->add_database_table(self::INTRECIP_TABLE, [
            'interventionid' => 'privacy:metadata:intrecip:interventionid',
            'userid' => 'privacy:metadata:intrecip:userid',
            'returnedat' => 'privacy:metadata:intrecip:returnedat',
        ], 'privacy:metadata:intrecip');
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
        if (self::daily_table_exists()) {
            $contextlist->add_from_sql(
                'SELECT DISTINCT ctx.id
                   FROM {context} ctx
                   JOIN {' . self::DAILY_TABLE . '} daily ON daily.courseid = ctx.instanceid
                  WHERE ctx.contextlevel = :contextlevel AND daily.userid = :userid',
                ['contextlevel' => CONTEXT_COURSE, 'userid' => $userid]
            );
        }
        if (self::interventions_tables_exist()) {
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
        }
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
        $dailyexists = self::daily_table_exists();
        $interventionsexist = self::interventions_tables_exist();
        foreach ($contextlist->get_contexts() as $context) {
            if ($context->contextlevel !== CONTEXT_COURSE) {
                continue;
            }
            self::export_logs($context, $userid);
            if ($dailyexists) {
                self::export_daily($context, $userid);
            }
            if ($interventionsexist) {
                self::export_interventions($context, $userid);
                self::export_intrecip($context, $userid);
            }
        }
    }

    /**
     * Export one course context's raw-log rows for one user, paginated.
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
            $records = $DB->get_records_select('local_datacurso_heatmap_logs',
                'courseid = :courseid AND userid = :userid AND id > :lastid',
                ['courseid' => $context->instanceid, 'userid' => $userid, 'lastid' => $lastid],
                'id ASC', '*', 0, self::EXPORT_BATCH_SIZE);
            if (!$records) {
                break;
            }
            $events = [];
            foreach ($records as $record) {
                $lastid = (int) $record->id;
                unset($record->id);
                $record->timecreated = transform::datetime($record->timecreated);
                $events[] = $record;
            }
            writer::with_context($context)->export_data([
                get_string('privacy:export:logs', 'local_datacurso_heatmap'), (string) $page,
            ], (object) ['events' => $events]);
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
            $records = $DB->get_records_select(self::DAILY_TABLE,
                'courseid = :courseid AND userid = :userid AND id > :lastid',
                ['courseid' => $context->instanceid, 'userid' => $userid, 'lastid' => $lastid],
                'id ASC', '*', 0, self::EXPORT_BATCH_SIZE);
            if (!$records) {
                break;
            }
            $rows = [];
            foreach ($records as $record) {
                $lastid = (int) $record->id;
                unset($record->id, $record->userid);
                $record->day = transform::date($record->day);
                $record->timemodified = transform::datetime($record->timemodified);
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
     * whole point of this being export-safe (design DD12), not a per-student list.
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
                // B14 fix: get_records() returns raw DB values -- MySQL/MariaDB hand these back as
                // PHP strings for integer columns -- so exported data carried '3' instead of 3.
                // Cast explicitly, same convention as every other numeric field this plugin reads
                // out of the database (e.g. report::fold_matrix_rows()).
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
     * Only ever finds a row while the 7-day follow-up window is still open: P4's own aggregator
     * deletes {@see self::INTRECIP_TABLE} rows once it closes (design DD20).
     *
     * @param \context $context Course context.
     * @param int $userid User whose recipient rows are exported.
     * @return void
     */
    private static function export_intrecip(\context $context, int $userid): void {
        global $DB;
        $sql = 'SELECT ir.returnedat, iv.cmid, iv.criterion, iv.timecreated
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
     * Interventions are never deleted here (their aggregate N/M counts are not personal data, per
     * design DD19), only the transitory, genuinely-personal `intrecip` rows for this course's
     * interventions.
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
        if (self::daily_table_exists()) {
            $DB->delete_records(self::DAILY_TABLE, ['courseid' => $context->instanceid]);
        }
        if (self::interventions_tables_exist()) {
            $interventionids = $DB->get_fieldset_select(
                self::INTERVENTIONS_TABLE, 'id', 'courseid = :courseid', ['courseid' => $context->instanceid]
            );
            if ($interventionids) {
                $DB->delete_records_list(self::INTRECIP_TABLE, 'interventionid', $interventionids);
            }
        }
        // Report-snapshots: every persisted aggregate of this course was built from the rows just
        // erased (k-anonymous, no userids, so no metadata entry -- but never servable again).
        \local_datacurso_heatmap\local\snapshot::purge_course((int) $context->instanceid);
    }

    /**
     * Erase only the approved user in the approved course contexts.
     *
     * @param approved_contextlist $contextlist Approved contexts and user.
     * @return void
     */
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        global $DB;
        $userid = (int) $contextlist->get_user()->id;
        $dailyexists = self::daily_table_exists();
        $interventionsexist = self::interventions_tables_exist();
        foreach ($contextlist->get_contexts() as $context) {
            if ($context->contextlevel !== CONTEXT_COURSE) {
                continue;
            }
            $DB->delete_records('local_datacurso_heatmap_logs', [
                'courseid' => $context->instanceid,
                'userid' => $userid,
            ]);
            if ($dailyexists) {
                $DB->delete_records(self::DAILY_TABLE, [
                    'courseid' => $context->instanceid,
                    'userid' => $userid,
                ]);
            }
            if ($interventionsexist) {
                // Sender identity is personal data (design DD19): anonymize, never delete the row
                // itself, since its aggregate recipientcount/returnedcount are not personal.
                $DB->set_field(self::INTERVENTIONS_TABLE, 'senderid', 0, [
                    'courseid' => $context->instanceid,
                    'senderid' => $userid,
                ]);
                // Recipient rows ARE fully personal for as long as they exist at all.
                $interventionids = $DB->get_fieldset_select(
                    self::INTERVENTIONS_TABLE, 'id', 'courseid = :courseid', ['courseid' => $context->instanceid]
                );
                if ($interventionids) {
                    [$insql, $params] = $DB->get_in_or_equal($interventionids, SQL_PARAMS_NAMED, 'iv');
                    $params['userid'] = $userid;
                    $DB->delete_records_select(self::INTRECIP_TABLE,
                        "interventionid $insql AND userid = :userid", $params);
                }
            }
            // Report-snapshots: this user's rows fed the course's persisted aggregates; drop them
            // and bump datarev so nothing built from the erased data is ever served again.
            \local_datacurso_heatmap\local\snapshot::invalidate_course((int) $context->instanceid);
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
        $userlist->add_from_sql('userid',
            'SELECT DISTINCT userid FROM {local_datacurso_heatmap_logs} WHERE courseid = :courseid',
            ['courseid' => $context->instanceid]);
        if (self::daily_table_exists()) {
            $userlist->add_from_sql('userid',
                'SELECT DISTINCT userid FROM {' . self::DAILY_TABLE . '} WHERE courseid = :courseid',
                ['courseid' => $context->instanceid]);
        }
        if (self::interventions_tables_exist()) {
            $userlist->add_from_sql('userid',
                'SELECT DISTINCT senderid AS userid FROM {' . self::INTERVENTIONS_TABLE . '}
                  WHERE courseid = :courseid AND senderid <> 0',
                ['courseid' => $context->instanceid]);
            $userlist->add_from_sql('userid',
                'SELECT DISTINCT ir.userid
                   FROM {' . self::INTRECIP_TABLE . '} ir
                   JOIN {' . self::INTERVENTIONS_TABLE . '} iv ON iv.id = ir.interventionid
                  WHERE iv.courseid = :courseid',
                ['courseid' => $context->instanceid]);
        }
    }

    /**
     * Erase approved users only, in one approved course.
     *
     * @param approved_userlist $userlist Approved course and users.
     * @return void
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        global $DB;
        $context = $userlist->get_context();
        if ($context->contextlevel !== CONTEXT_COURSE) {
            return;
        }
        $dailyexists = self::daily_table_exists();
        $interventionsexist = self::interventions_tables_exist();
        $interventionids = $interventionsexist
            ? $DB->get_fieldset_select(self::INTERVENTIONS_TABLE, 'id', 'courseid = :courseid',
                ['courseid' => $context->instanceid])
            : [];
        // Bound the IN clause for databases with limits on bound parameters.
        foreach (array_chunk($userlist->get_userids(), 500) as $userids) {
            [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'user');
            $params['courseid'] = $context->instanceid;
            $DB->delete_records_select('local_datacurso_heatmap_logs',
                "courseid = :courseid AND userid {$insql}", $params);
            if ($dailyexists) {
                $DB->delete_records_select(self::DAILY_TABLE,
                    "courseid = :courseid AND userid {$insql}", $params);
            }
            if ($interventionsexist) {
                $DB->execute("UPDATE {" . self::INTERVENTIONS_TABLE . "}
                                 SET senderid = 0
                               WHERE courseid = :courseid AND senderid {$insql}", $params);
                if ($interventionids) {
                    [$ivinsql, $ivparams] = $DB->get_in_or_equal($interventionids, SQL_PARAMS_NAMED, 'iv');
                    [$userinsql, $userparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'recipient');
                    $DB->delete_records_select(self::INTRECIP_TABLE,
                        "interventionid {$ivinsql} AND userid {$userinsql}", array_merge($ivparams, $userparams));
                }
            }
        }
        // Report-snapshots: same invalidation as delete_data_for_user(), once for the course.
        \local_datacurso_heatmap\local\snapshot::invalidate_course((int) $context->instanceid);
    }
}
