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
 * Continuation of a weekly digest collection that reached its deadline.
 *
 * Customdata: `{week, after}` (the ISO week key and the courseid cursor). A continuation left
 * over from an earlier week is dropped rather than sending that week's digest late.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class digest_collect_adhoc extends \core\task\adhoc_task {
    /**
     * Return the localized task name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task:digestcollect', 'local_datacurso_heatmap');
    }

    /**
     * Collect the next slice from the cursor.
     *
     * @return void
     */
    public function execute(): void {
        $data = (object) $this->get_custom_data();
        $week = clean_param($data->week ?? '', PARAM_ALPHANUMEXT);
        if (!config::digest_enabled() || $week !== digest::week_key()) {
            return;
        }
        digest::advance($week, (int) ($data->after ?? 0), time() + config::digest_timelimit());
    }
}
