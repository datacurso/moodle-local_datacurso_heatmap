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
use local_datacurso_heatmap\local\institutional\builder;

/**
 * Nightly build of the institutional view (institutional-view B1, B2), db/tasks.php.
 *
 * Builds only the categories a manager opened recently, under
 * {@see config::institutional_timelimit()} and the shared compute slots; any remainder continues
 * through a deduped {@see institutional_build_adhoc}. Inert while the view is disabled.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class institutional_build_task extends \core\task\scheduled_task {
    /**
     * Return the localized name shown in Moodle's scheduled task list.
     *
     * @return string Task name.
     */
    public function get_name(): string {
        return get_string('task:institutionalbuild', 'local_datacurso_heatmap');
    }

    /**
     * Build one bounded slice of the nightly scope.
     *
     * @return void
     */
    public function execute(): void {
        builder::reset();
        if (!builder::available()) {
            return;
        }
        builder::advance(null, 0, time() + config::institutional_timelimit());
    }
}
