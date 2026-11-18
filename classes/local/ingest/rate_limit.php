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

namespace local_datacurso_heatmap\local\ingest;

use local_datacurso_heatmap\local\config;

/**
 * Per-user ceiling on visit rows created or updated in the last minute.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class rate_limit {
    /**
     * Require that writing more rows keeps the user within the configured limit.
     *
     * The count covers the user's rows in every course: enrolment in many courses must not
     * multiply the limit. Must run under the per-user ingestion lock.
     *
     * @param int $userid Authenticated user.
     * @param int $count Rows about to be created or updated.
     * @param int $now Server receipt time.
     * @return void
     * @throws \moodle_exception errorratelimit when the limit would be exceeded.
     */
    public static function require_within(int $userid, int $count, int $now): void {
        global $DB;

        $recent = $DB->count_records_select(
            'local_datacurso_heatmap_logs',
            'userid = :userid AND timemodified >= :since',
            ['userid' => $userid, 'since' => $now - MINSECS]
        );
        $limit = config::rate_limit();
        if ($recent + $count > $limit) {
            throw new \moodle_exception('errorratelimit', 'local_datacurso_heatmap');
        }
    }
}
