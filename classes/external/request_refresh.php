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

namespace local_datacurso_heatmap\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_datacurso_heatmap\local\refresh;

/**
 * "Refresh now" of the course report: queues an on-demand aggregation run, at most once every
 * five minutes per course.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class request_refresh extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => structures::courseid(),
        ]);
    }

    /**
     * Queue the refresh, or say how long to wait.
     *
     * @param int $courseid Course id.
     * @return array{queued: bool, retryafter: int}
     * @throws \moodle_exception With a client error code of {@see error_mapper}.
     */
    public static function execute(int $courseid): array {
        try {
            return self::queue($courseid);
        } catch (\Throwable $exception) {
            throw error_mapper::client_exception($exception, [], 'refreshfailed');
        }
    }

    /**
     * Check the request and queue the refresh.
     *
     * @param int $courseid Course id.
     * @return array{queued: bool, retryafter: int}
     */
    private static function queue(int $courseid): array {
        $params = self::validate_parameters(self::execute_parameters(), ['courseid' => $courseid]);
        $context = \context_course::instance($params['courseid']);
        self::validate_context($context);
        require_capability('local/datacurso_heatmap:viewreport', $context);
        return refresh::request($params['courseid']);
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'queued' => new external_value(PARAM_BOOL, 'Whether an aggregation run was queued'),
            'retryafter' => new external_value(PARAM_INT, 'Seconds to wait before the next refresh; 0 when queued'),
        ]);
    }
}
