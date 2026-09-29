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
 * Maintain interaction-data lifecycle when core removes its owning course.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class observer {
    /**
     * Erase course logs and aggregates immediately instead of leaving data undiscoverable by the
     * Privacy API.
     *
     * The course and its context no longer exist when this event is dispatched.
     * Use the event object ID, not a context lookup or the current user's course.
     *
     * The daily/hourly/frustkind/interventions cascade is guarded by `table_exists()`: this
     * observer is registered and fires on the live, shared site before the P0/P3 aggregation
     * schema exists there (HARD RULES — course deletion must not fatal on a pre-upgrade site).
     * Raw logs deletion is unconditional and unchanged from before this batch.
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
        $DB->delete_records('local_datacurso_heatmap_logs', ['courseid' => $courseid]);
        $dbman = $DB->get_manager();
        if ($dbman->table_exists('local_datacurso_heatmap_daily')) {
            $DB->delete_records('local_datacurso_heatmap_daily', ['courseid' => $courseid]);
        }
        if ($dbman->table_exists('local_datacurso_heatmap_hourly')) {
            $DB->delete_records('local_datacurso_heatmap_hourly', ['courseid' => $courseid]);
        }
        if ($dbman->table_exists('local_datacurso_heatmap_frustkind')) {
            $DB->delete_records('local_datacurso_heatmap_frustkind', ['courseid' => $courseid]);
        }
        if ($dbman->table_exists('local_datacurso_heatmap_interventions')) {
            if ($dbman->table_exists('local_datacurso_heatmap_intrecip')) {
                $interventionids = $DB->get_fieldset_select(
                    'local_datacurso_heatmap_interventions', 'id', 'courseid = :courseid', ['courseid' => $courseid]
                );
                if ($interventionids) {
                    $DB->delete_records_list('local_datacurso_heatmap_intrecip', 'interventionid', $interventionids);
                }
            }
            $DB->delete_records('local_datacurso_heatmap_interventions', ['courseid' => $courseid]);
        }
        // Report-snapshots (spec/Privacy: "Course deletion cascades"): snapshot + revision rows,
        // each guarded by its own table_exists() inside, so this stays a no-op pre-upgrade.
        \local_datacurso_heatmap\local\snapshot::purge_course($courseid);
    }
}
