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

namespace local_datcursoheatmap\privacy;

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
 * @package local_datcursoheatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\plugin\provider,
    \core_privacy\local\request\core_userlist_provider {
    /** @var int Maximum events in an exported document. */
    private const EXPORT_BATCH_SIZE = 500;

    /**
     * Describe all personal interaction fields. No data is sent to an external service.
     *
     * @param collection $collection Metadata collection.
     * @return collection Updated metadata.
     */
    public static function get_metadata(collection $collection): collection {
        return $collection->add_database_table('local_datcursoheatmap_logs', [
            'courseid' => 'privacy:metadata:logs:courseid',
            'userid' => 'privacy:metadata:logs:userid',
            'cmid' => 'privacy:metadata:logs:cmid',
            'eventid' => 'privacy:metadata:logs:eventid',
            'event_type' => 'privacy:metadata:logs:event_type',
            'element_selector' => 'privacy:metadata:logs:element_selector',
            'value' => 'privacy:metadata:logs:value',
            'timecreated' => 'privacy:metadata:logs:timecreated',
        ], 'privacy:metadata:logs');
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
               JOIN {local_datcursoheatmap_logs} logs ON logs.courseid = ctx.instanceid
              WHERE ctx.contextlevel = :contextlevel AND logs.userid = :userid',
            ['contextlevel' => CONTEXT_COURSE, 'userid' => $userid]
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
        global $DB;
        $userid = (int) $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if ($context->contextlevel !== CONTEXT_COURSE) {
                continue;
            }
            $lastid = 0;
            $page = 1;
            do {
                $records = $DB->get_records_select('local_datcursoheatmap_logs',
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
                    get_string('privacy:export:logs', 'local_datcursoheatmap'), (string) $page,
                ], (object) ['events' => $events]);
                $page++;
            } while (count($records) === self::EXPORT_BATCH_SIZE);
        }
    }

    /**
     * Erase all users' events in a course, never in a parent/system context.
     *
     * @param \context $context Approved context.
     * @return void
     */
    public static function delete_data_for_all_users_in_context(\context $context): void {
        global $DB;
        if ($context->contextlevel !== CONTEXT_COURSE) {
            return;
        }
        $DB->delete_records('local_datcursoheatmap_logs', ['courseid' => $context->instanceid]);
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
        foreach ($contextlist->get_contexts() as $context) {
            if ($context->contextlevel !== CONTEXT_COURSE) {
                continue;
            }
            $DB->delete_records('local_datcursoheatmap_logs', [
                'courseid' => $context->instanceid,
                'userid' => $userid,
            ]);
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
            'SELECT DISTINCT userid FROM {local_datcursoheatmap_logs} WHERE courseid = :courseid',
            ['courseid' => $context->instanceid]);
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
        // Bound the IN clause for databases with limits on bound parameters.
        foreach (array_chunk($userlist->get_userids(), 500) as $userids) {
            [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'user');
            $params['courseid'] = $context->instanceid;
            $DB->delete_records_select('local_datcursoheatmap_logs',
                "courseid = :courseid AND userid {$insql}", $params);
        }
    }
}
