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

namespace local_datacurso_heatmap\ai;

/**
 * Extension point for the proprietary DataCurso IA service.
 *
 * No external requests or credentials are required by the default implementation.
 *
 * @package local_datacurso_heatmap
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
     * The deterministic finding structs from {@see \local_datacurso_heatmap\local\findings::compute()}
     * are passed in as `$findings` so an implementation can narrate/prioritize them, but every
     * finding already exists and is fully rendered without this method ever being called -- this
     * parameter is additive context only, never a dependency for a finding to appear.
     *
     * @param int $courseid Authorized course ID.
     * @param array $heatmapdata Authorized group/date-scoped aggregate metrics.
     * @param array $findings Deterministic finding structs for this same course/range/group, see
     *                        {@see \local_datacurso_heatmap\local\findings::compute()}. Empty when
     *                        none were computed by the caller.
     * @return string|null Plain-text analysis; null means intentionally unimplemented.
     * @SuppressWarnings("PHPMD.UnusedFormalParameter") Intentional stub: the signature is the
     *      extension point and is fixed, so the parameters are unused until an implementation exists.
     */
    public function get_course_analysis(int $courseid, array $heatmapdata, array $findings = []): ?string {
        // Intentionally empty: inject the proprietary DataCurso IA integration here. $findings is
        // available to narrate/prioritize but must never be required: any implementation must
        // still make sense of an empty $findings array (e.g. a pre-P2 caller, or a period with no
        // findings at all) without erroring.
        return null;
    }
}
