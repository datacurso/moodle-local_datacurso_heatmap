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
 * On-demand aggregation, queued by the "actualizar ahora" control (D7/ajax/refresh.php, B4).
 *
 * Intentionally NOT registered in db/tasks.php: Moodle only registers scheduled tasks there, and
 * ad-hoc tasks like this one are queued directly via
 * {@see \core\task\manager::queue_adhoc_task()} instead. Runs the exact same global, batch-bounded
 * incremental aggregation as {@see aggregate_task} (D7: never scoped to a single course, since a
 * shared watermark makes per-course runs unsafe), just with a short fixed deadline suited to an
 * interactive "refresh" click rather than a background cron slot.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class aggregate_now_adhoc extends \core\task\adhoc_task {
    /** @var int Seconds this ad-hoc run is allowed to take before it must stop starting new batches. */
    private const DEADLINE_SECONDS = 60;

    /**
     * Merge new interaction data into daily aggregates, bounded by a short fixed deadline.
     *
     * @return void
     */
    public function execute(): void {
        \local_datacurso_heatmap\local\aggregator::run(time() + self::DEADLINE_SECONDS);
    }
}
