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

namespace local_datacurso_heatmap;

/**
 * Maintain interaction-data lifecycle when core removes its owning course, keep prepared
 * group views in step with group membership, and keep the consent scope in step with courses and
 * categories that move or disappear.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class observer {
    /**
     * Erase a deleted course's data instead of leaving it undiscoverable by the Privacy API.
     *
     * The course and its context no longer exist when this event is dispatched.
     * Use the event object ID, not a context lookup or the current user's course.
     *
     * The visits, daily and hourly rows can be millions for a course with a lot of activity, so
     * they are deleted in bounded batches by a background task
     * ({@see \local_datacurso_heatmap\task\course_data_purge_adhoc}) instead of one statement
     * inside the course deletion. The small tables are cleared here.
     *
     * `local_datacurso_heatmap_intrecip` has no courseid of its own (design), so its rows are
     * deleted via the interventions they belong to, in the same pass as the interventions
     * themselves, before those parent rows are removed.
     *
     * @param \core\event\course_deleted $event The deleted course event.
     * @return void
     */
    public static function course_deleted(\core\event\course_deleted $event): void {
        global $DB;
        $courseid = (int) $event->objectid;
        \local_datacurso_heatmap\task\course_data_purge_adhoc::queue($courseid);
        $interventionids = $DB->get_fieldset_select(
            'local_datacurso_heatmap_interventions',
            'id',
            'courseid = :courseid',
            ['courseid' => $courseid]
        );
        if ($interventionids) {
            $DB->delete_records_list('local_datacurso_heatmap_intrecip', 'interventionid', $interventionids);
        }
        $DB->delete_records('local_datacurso_heatmap_interventions', ['courseid' => $courseid]);
        // Report-snapshots (spec/Privacy: "Course deletion cascades"): snapshot + revision rows.
        // The course row is already gone: its category comes from the record the event carries.
        // Core caches a failed lookup as false and then fails on a second read of the same event.
        try {
            $course = $event->get_record_snapshot('course', $courseid);
        } catch (\Error $error) {
            $course = false;
        }
        $categoryid = $course ? (int) $course->category : null;
        \local_datacurso_heatmap\local\snapshot::purge_course($courseid, $categoryid);
        // A deleted course leaves the consent selection.
        \local_datacurso_heatmap\local\consent_scope_sync::course_deleted($courseid);
        // Its failed-calculation entries would otherwise stay in the health list forever.
        \local_datacurso_heatmap\local\course_failures::clear_course($courseid);
    }

    /**
     * A course moved to another category may enter or leave the consent selection.
     *
     * Core lists the changed fields, with the new category only, in other['updatedfields'] (both
     * update_course() and move_courses()); any other edit is ignored.
     *
     * @param \core\event\course_updated $event The updated course event.
     * @return void
     */
    public static function course_updated(\core\event\course_updated $event): void {
        $updated = (array) ($event->other['updatedfields'] ?? []);
        if (!array_key_exists('category', $updated)) {
            return;
        }
        \local_datacurso_heatmap\local\consent_scope_sync::course_moved((int) $event->objectid);
    }

    /**
     * A deleted category leaves the consent selection.
     *
     * @param \core\event\course_category_deleted $event The deleted category event.
     * @return void
     */
    public static function course_category_deleted(\core\event\course_category_deleted $event): void {
        \local_datacurso_heatmap\local\consent_scope_sync::category_deleted((int) $event->objectid);
    }

    /**
     * A category moved to another parent may bring its courses into the consent selection or take
     * them out. The event carries no changed fields (a rename fires it too), so the scope sync
     * compares against its record of covered categories.
     *
     * @param \core\event\course_category_updated $event The updated category event.
     * @return void
     */
    public static function course_category_updated(\core\event\course_category_updated $event): void {
        \local_datacurso_heatmap\local\consent_scope_sync::category_updated((int) $event->objectid);
    }

    /**
     * A category created inside the consent selection is added to the record of covered ones.
     *
     * @param \core\event\course_category_created $event The created category event.
     * @return void
     */
    public static function course_category_created(\core\event\course_category_created $event): void {
        \local_datacurso_heatmap\local\consent_scope_sync::sync_coverage();
    }

    /**
     * A student joined or left a group: that group's prepared views count the wrong members now,
     * so they are marked for rebuild. The whole-course and other groups' views are unaffected.
     *
     * Typed as the base event: one callback serves group_member_added and group_member_removed.
     *
     * @param \core\event\base $event group_member_added or group_member_removed.
     * @return void
     */
    public static function group_membership_changed(\core\event\base $event): void {
        \local_datacurso_heatmap\local\population::reset_cache();
        \local_datacurso_heatmap\local\snapshot::invalidate_group((int) $event->courseid, (int) $event->objectid);
    }

    /**
     * Someone was enrolled, unenrolled or changed enrolment, or a course role was given or taken
     * away: when that can change who the figures count, every prepared view of the course counts
     * the wrong students. They are dropped (and the data revision bumped) so the next view is
     * computed with today's students; a stale row would still be served with the old population,
     * which is the figure that was wrong.
     *
     * Only changes that can alter the tracked population act: a role event of a role the plugin
     * tracks (the `track` capability), or an enrolment event of a user who holds such a role in
     * the course. Core fires user_enrolment_created BEFORE it assigns the role, so a brand new
     * enrolment is caught by its role_assigned event instead. Teachers, digest recipients and
     * roles outside a course context leave the views alone.
     *
     * Typed as the base event: one callback serves the three enrolment and two role events.
     *
     * @param \core\event\base $event user_enrolment_* or role_assigned / role_unassigned.
     * @return void
     */
    public static function enrolment_changed(\core\event\base $event): void {
        if ($event->contextlevel != CONTEXT_COURSE || empty($event->courseid)) {
            return;
        }
        if ($event instanceof \core\event\role_assigned || $event instanceof \core\event\role_unassigned) {
            $changes = \local_datacurso_heatmap\local\population::is_tracked_role((int) $event->objectid);
        } else {
            $changes = \local_datacurso_heatmap\local\population::holds_tracked_role(
                (int) $event->relateduserid,
                (int) $event->courseid
            );
        }
        if (!$changes) {
            return;
        }
        \local_datacurso_heatmap\local\population::reset_cache();
        \local_datacurso_heatmap\local\snapshot::invalidate_course((int) $event->courseid);
    }

    /**
     * A deleted group's prepared views can never be opened again: drop them.
     *
     * @param \core\event\group_deleted $event The deleted group event.
     * @return void
     */
    public static function group_deleted(\core\event\group_deleted $event): void {
        \local_datacurso_heatmap\local\population::reset_cache();
        \local_datacurso_heatmap\local\snapshot::purge_group((int) $event->courseid, (int) $event->objectid);
    }

    /**
     * React to a tool_policy acceptance being created or updated.
     *
     * tool_policy has no separate decline or revoke event: a first-time decline fires
     * acceptance_created with status 0, a revoke fires acceptance_updated with status 0. Only a
     * status on the configured policy's CURRENT version matters: 0 queues the withdrawal task, 1
     * (an acceptance, possibly after a withdrawal) refreshes the user's courses. Registered with
     * internal => false, so this runs after the caller's transaction commits; a withdrawal only
     * queues a deduplicated ad-hoc task carrying the user id, the task decides what to erase.
     *
     * Typed as the base event: the tool_policy classes may be absent on a site without it.
     *
     * @param \core\event\base $event acceptance_created or acceptance_updated.
     * @return void
     */
    public static function consent_acceptance_changed(\core\event\base $event): void {
        \local_datacurso_heatmap\local\consent::reset_cache();
        if (!\local_datacurso_heatmap\local\consent::is_active()) {
            return;
        }
        $other = (array) $event->other;
        if (!isset($other['status'])) {
            return;
        }
        $versionid = (int) ($other['policyversionid'] ?? 0);
        $userid = (int) $event->relateduserid;
        if ($versionid <= 0 || $userid <= 0 || $versionid !== \local_datacurso_heatmap\local\consent::current_versionid()) {
            return;
        }
        if ((int) $other['status'] === 1) {
            self::queue_acceptance_refresh($event, $userid);
            return;
        }
        if ((int) $other['status'] !== 0) {
            return;
        }
        $task = new \local_datacurso_heatmap\task\consent_withdrawn_adhoc();
        $task->set_custom_data(['userid' => $userid]);
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * Queue the refresh of a user's courses when an acceptance changes who the reports count.
     *
     * A first acceptance (acceptance_created) only changes the counts in required mode; in
     * objection mode the user was already counted, so nothing is queued. An acceptance_updated
     * to status 1 is a re-acceptance after a withdrawal, which always changes the counts. The
     * rebuild itself runs in a deduplicated ad-hoc task, never inside the user's request, so a
     * mass acceptance or accept/withdraw toggling cannot force repeated work in requests.
     *
     * @param \core\event\base $event The acceptance event, status 1.
     * @param int $userid The user who accepted.
     * @return void
     */
    private static function queue_acceptance_refresh(\core\event\base $event, int $userid): void {
        $reaccepted = $event->eventname === '\\tool_policy\\event\\acceptance_updated';
        if (!$reaccepted && \local_datacurso_heatmap\local\consent::mode() !== 'required') {
            return;
        }
        $task = new \local_datacurso_heatmap\task\consent_accepted_adhoc();
        $task->set_custom_data(['userid' => $userid]);
        \core\task\manager::queue_adhoc_task($task, true);
    }
}
