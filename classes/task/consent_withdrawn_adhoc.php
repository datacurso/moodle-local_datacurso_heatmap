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

namespace local_datacurso_heatmap\task;

use local_datacurso_heatmap\local\config;
use local_datacurso_heatmap\local\consent;
use local_datacurso_heatmap\local\population;
use local_datacurso_heatmap\local\snapshot;
use local_datacurso_heatmap\local\userdata;

/**
 * Act on one user's consent withdrawal, queued (deduplicated) by
 * {@see \local_datacurso_heatmap\observer::consent_acceptance_changed()}.
 *
 * Custom data: `{userid}`. Every condition is re-checked here, when cron runs, not when the event
 * fired: the gate may have been switched off meanwhile, or the user may have accepted again. With
 * deleteonwithdrawal on, the user's own tracking data is erased in every course where it was
 * recorded (the interventions the user sent as a teacher are kept); with it off, the data is
 * kept and only the courses' snapshots are invalidated, so the reports stop counting the user
 * right away. Only courses inside the consent scope are touched: elsewhere the user is tracked
 * without consent, so a withdrawal does not concern them.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class consent_withdrawn_adhoc extends \core\task\adhoc_task {
    /**
     * Task name shown in the admin task log.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task:consentwithdrawn', 'local_datacurso_heatmap');
    }

    /**
     * Erase or invalidate the withdrawn user's data.
     *
     * @return void
     */
    public function execute(): void {
        consent::reset_cache();
        population::reset_cache();
        if (!consent::is_active()) {
            return;
        }
        $data = (object) $this->get_custom_data();
        $userid = (int) ($data->userid ?? 0);
        if ($userid <= 0) {
            return;
        }
        $delete = config::consent_deleteonwithdrawal();
        // Only the tracking data recorded about the user as a student: the follow-up messages a
        // teacher sent keep naming them (the consent policy is about being tracked).
        foreach (userdata::tracked_courses_for_user($userid) as $courseid) {
            if (consent::is_consented($userid, $courseid)) {
                // Re-accepted before cron ran, or a course outside the consent scope.
                continue;
            }
            if ($delete) {
                userdata::delete_tracking_in_course([$userid], $courseid);
            } else {
                snapshot::invalidate_course($courseid);
            }
        }
    }
}
