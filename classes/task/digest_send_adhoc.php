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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace local_datacurso_heatmap\task;

use local_datacurso_heatmap\local\config;
use local_datacurso_heatmap\local\digest;

/**
 * Send one teacher's weekly digest, queued (deduped) by the collection step.
 *
 * Customdata: `{userid, week}`. The course list is re-derived here, so the same teacher found on
 * several collection pages always maps to this one task, and the week marker preference makes a
 * re-run a no-op.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class digest_send_adhoc extends \core\task\adhoc_task {
    /**
     * Return the localized task name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task:digestsend', 'local_datacurso_heatmap');
    }

    /**
     * Send the digest, unless the feature was switched off after queuing.
     *
     * @return void
     */
    public function execute(): void {
        if (!config::digest_enabled()) {
            return;
        }
        $data = (object) $this->get_custom_data();
        $week = clean_param($data->week ?? '', PARAM_ALPHANUMEXT);
        $userid = (int) ($data->userid ?? 0);
        if ($userid <= 0 || $week === '') {
            return;
        }
        digest::send_for($userid, $week);
    }
}
