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

namespace local_datcursoheatmap;

/**
 * Maintain interaction-data lifecycle when core removes its owning course.
 *
 * @package local_datcursoheatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class observer {
    /**
     * Erase course logs immediately instead of leaving data undiscoverable by Privacy API.
     *
     * The course and its context no longer exist when this event is dispatched.
     * Use the event object ID, not a context lookup or the current user's course.
     *
     * @param \core\event\course_deleted $event The deleted course event.
     * @return void
     */
    public static function course_deleted(\core\event\course_deleted $event): void {
        global $DB;
        $DB->delete_records('local_datcursoheatmap_logs', ['courseid' => (int) $event->objectid]);
    }
}
