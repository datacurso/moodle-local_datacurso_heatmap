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
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle. If not, see <http://www.gnu.org/licenses/>.

namespace local_datcursoheatmap\ai;

/**
 * Extension point for the proprietary DataCurso IA service.
 *
 * No external requests or credentials are required by the default implementation.
 *
 * @package local_datcursoheatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class datacurso_provider {
    /**
     * Analyze aggregated course data, or return null when no provider is configured.
     *
     * Implement the DataCurso API call here using Moodle's curl wrapper, bounded
     * timeouts and server-side credentials. Never send raw logs or user identifiers.
     * Return plain text: the report escapes it and does not interpret provider HTML.
     *
     * @param int $courseid Authorized course ID.
     * @param array $heatmap_data Authorized group/date-scoped aggregate metrics.
     * @return string|null Plain-text analysis; null means intentionally unimplemented.
     */
    public function get_course_analysis(int $courseid, array $heatmap_data): ?string {
        // Intentionally empty: inject the proprietary DataCurso IA integration here.
        return null;
    }
}
