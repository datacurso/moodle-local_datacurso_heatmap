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
use local_datacurso_heatmap\local\institutional\builder;

/**
 * Institutional build continuation, or the first build of a category a manager just opened.
 *
 * Customdata: `{categoryid, after[, attempt][, retry]}`. A null categoryid continues the nightly scope, 0 builds
 * every category (the site page), any other id builds that category's subtree. `after` is the courseid
 * cursor; `attempt` counts consecutive continuations that did not advance it. `retry` lists courses that were
 * skipped because another calculation held their lock: that run rebuilds only them and refolds (`attempt` is then
 * the retry number). Queued by
 * {@see builder::queue()}; inert while the view is disabled.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class institutional_build_adhoc extends \core\task\adhoc_task {
    /**
     * Return the localized task name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task:institutionaladhoc', 'local_datacurso_heatmap');
    }

    /**
     * Build the next slice from the cursor.
     *
     * @return void
     */
    public function execute(): void {
        builder::reset();
        if (!builder::available()) {
            return;
        }
        $data = (object) $this->get_custom_data();
        $categoryid = isset($data->categoryid) ? max(0, (int) $data->categoryid) : null;
        builder::advance(
            $categoryid,
            max(0, (int) ($data->after ?? 0)),
            time() + config::institutional_timelimit(),
            max(0, (int) ($data->attempt ?? 0)),
            array_map('intval', (array) ($data->retry ?? []))
        );
    }
}
