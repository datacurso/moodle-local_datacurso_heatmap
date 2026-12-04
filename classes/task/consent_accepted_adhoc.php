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

use local_datacurso_heatmap\local\consent;
use local_datacurso_heatmap\local\population;
use local_datacurso_heatmap\local\snapshot;

/**
 * Refresh one user's courses after a policy acceptance, queued (deduplicated) by
 * {@see \local_datacurso_heatmap\observer::consent_acceptance_changed()}.
 *
 * Custom data: `{userid}`. A report served from a snapshot never notices an acceptance (it only
 * compares the data revision and the settings), so a student who withdrew and accepted again
 * stayed out of the course report until the course data changed. Every course of the user inside
 * the consent scope is invalidated, whether the user's data had been erased or only hidden. The
 * gate is re-checked here, when cron runs.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class consent_accepted_adhoc extends \core\task\adhoc_task {
    /**
     * Task name shown in the admin task log.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task:consentaccepted', 'local_datacurso_heatmap');
    }

    /**
     * Invalidate the prepared views of the user's courses inside the consent scope.
     *
     * @return void
     */
    public function execute(): void {
        global $CFG;
        require_once($CFG->libdir . '/enrollib.php');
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
        foreach (enrol_get_all_users_courses($userid, true, 'id, category') as $course) {
            if (consent::applies_to((int) $course->id, (int) $course->category)) {
                snapshot::invalidate_course((int) $course->id);
            }
        }
    }
}
