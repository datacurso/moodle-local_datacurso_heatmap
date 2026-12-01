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
        \local_datacurso_heatmap\local\snapshot::purge_course($courseid);
        // A deleted course leaves the consent selection.
        \local_datacurso_heatmap\local\consent_scope_sync::course_deleted($courseid);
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
            self::refresh_courses_of($userid);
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
     * A user accepted the policy: who the reports count changed, so drop the prepared views.
     *
     * A report served from a snapshot never notices an acceptance (it only compares the data
     * revision and the settings), so a student who withdrew and accepted again stayed out of the
     * course report until the course data changed. Every course of the user inside the consent
     * scope is invalidated, whether the user's data had been erased or only hidden.
     *
     * @param int $userid The user who accepted.
     * @return void
     */
    private static function refresh_courses_of(int $userid): void {
        \local_datacurso_heatmap\local\population::reset_cache();
        foreach (enrol_get_all_users_courses($userid, true, 'id, category') as $course) {
            if (\local_datacurso_heatmap\local\consent::applies_to((int) $course->id, (int) $course->category)) {
                \local_datacurso_heatmap\local\snapshot::invalidate_course((int) $course->id);
            }
        }
    }
}
