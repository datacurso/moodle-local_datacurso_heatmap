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

namespace local_datacurso_heatmap\local;

defined('MOODLE_INTERNAL') || die();

/**
 * Thrown by {@see snapshot::fetch()} when a view is missing AND cannot be computed right now
 * (every compute slot busy, the per-key single-flight lost, or the range is too long to compute
 * inline) -- an adhoc build has already been queued by the time this is thrown. Callers (view.php /
 * {@see \local_datacurso_heatmap\output\report_page}) catch this per tab and render a "Calculando…"
 * state instead of letting the page fail.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class snapshot_pending extends \moodle_exception {
    /** @var string[] The full viewkeys (e.g. "matrix:last30") the caller should poll for. */
    public array $keys;

    /**
     * Constructor.
     *
     * @param string[] $keys Full viewkeys the caller should poll via {@see snapshot::status()}.
     */
    public function __construct(array $keys) {
        $this->keys = $keys;
        parent::__construct('snapshotpending', 'local_datacurso_heatmap');
    }
}
