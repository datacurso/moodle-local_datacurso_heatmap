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

/**
 * Scheduled incremental aggregation: merges raw-log and logstore deltas into daily aggregates.
 *
 * Runs every 15 minutes by default (see db/tasks.php); its actual work is bounded per run by
 * {@see \local_datacurso_heatmap\local\config::aggregate_timelimit()} and delegated entirely to
 * {@see \local_datacurso_heatmap\local\aggregator::run()}, which this class shares with the
 * "actualizar ahora" ad-hoc task via the same lock resource.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class aggregate_task extends \core\task\scheduled_task {
    /**
     * Return the localized name shown in Moodle's scheduled task list.
     *
     * @return string Task name.
     */
    public function get_name(): string {
        return get_string('task:aggregate_task', 'local_datacurso_heatmap');
    }

    /**
     * Merge new interaction data into daily aggregates, bounded by the configured time budget.
     *
     * @return void
     */
    public function execute(): void {
        $deadline = time() + \local_datacurso_heatmap\local\config::aggregate_timelimit();
        \local_datacurso_heatmap\local\aggregator::run($deadline);
    }
}
