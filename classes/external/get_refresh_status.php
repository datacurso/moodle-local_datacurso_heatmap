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
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_datacurso_heatmap\local\refresh;

/**
 * The data token of a course report ({@see refresh::data_token()}): the report checks it after
 * "Refresh now", or while its data is updated in the background, and reloads itself once the
 * new data is there.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_refresh_status extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => structures::courseid(),
            'groupids' => new external_multiple_structure(
                new external_value(PARAM_INT, 'Group id'),
                'Groups the page shows: their views are rebuilt on their own, outside the course build',
                VALUE_DEFAULT,
                []
            ),
        ]);
    }

    /**
     * Read the data token.
     *
     * @param int $courseid Course id.
     * @param int[] $groupids Groups the page shows.
     * @return array{token: string}
     * @throws \moodle_exception With a client error code of {@see error_mapper}.
     */
    public static function execute(int $courseid, array $groupids = []): array {
        try {
            return self::token($courseid, $groupids);
        } catch (\Throwable $exception) {
            throw error_mapper::client_exception($exception, [], 'refreshstatusfailed');
        }
    }

    /**
     * Check the request and read the token.
     *
     * @param int $courseid Course id.
     * @param int[] $groupids Groups the page shows.
     * @return array{token: string}
     */
    private static function token(int $courseid, array $groupids): array {
        $params = self::validate_parameters(self::execute_parameters(), ['courseid' => $courseid, 'groupids' => $groupids]);
        $context = \context_course::instance($params['courseid']);
        self::validate_context($context);
        require_capability('local/datacurso_heatmap:viewreport', $context);
        return ['token' => refresh::data_token($params['courseid'], $params['groupids'])];
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'token' => new external_value(PARAM_ALPHANUMEXT, 'Opaque token of the data the report shows'),
        ]);
    }
}
