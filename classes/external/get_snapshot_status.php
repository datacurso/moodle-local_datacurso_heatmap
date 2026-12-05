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
use local_datacurso_heatmap\local\availability;
use local_datacurso_heatmap\local\report;
use local_datacurso_heatmap\local\snapshot;
use local_datacurso_heatmap\local\snapshot_status_endpoint;

/**
 * Poll of a "Calculating…" tab: whether the views it waits for are ready yet. A poll builds at
 * most one missing view inline ({@see snapshot::status()}).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_snapshot_status extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => structures::courseid(),
            'groupid' => structures::groupid(),
            'since' => new external_value(PARAM_INT, 'Time the page was rendered'),
            'keys' => new external_multiple_structure(
                new external_value(PARAM_RAW, 'View key, kind:period; checked against a strict pattern before use'),
                'View keys the tab waits for, 1 to 10'
            ),
        ]);
    }

    /**
     * Read the readiness of the views.
     *
     * @param int $courseid Course id.
     * @param int $groupid Group id of the tab, 0 for the default.
     * @param int $since Time the page was rendered.
     * @param string[] $keys View keys.
     * @return array{ready: bool, retryafter: int}
     * @throws \moodle_exception With a client error code of {@see snapshot_status_endpoint::error_response()}.
     */
    public static function execute(int $courseid, int $groupid, int $since, array $keys): array {
        try {
            return self::status($courseid, $groupid, $since, $keys);
        } catch (\Throwable $exception) {
            [, $body] = snapshot_status_endpoint::error_response($exception);
            throw error_mapper::exception($body['errorcode']);
        }
    }

    /**
     * Check the request and read the status.
     *
     * @param int $courseid Course id.
     * @param int $groupid Group id of the tab.
     * @param int $since Time the page was rendered.
     * @param string[] $keys View keys.
     * @return array{ready: bool, retryafter: int}
     */
    private static function status(int $courseid, int $groupid, int $since, array $keys): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid, 'groupid' => $groupid, 'since' => $since, 'keys' => $keys,
        ]);
        $course = get_course($params['courseid']);
        $context = \context_course::instance($course->id);
        self::validate_context($context);
        require_capability('local/datacurso_heatmap:viewreport', $context);
        // Release the session lock before the checks and the (possibly multi-second) inline build:
        // the poll never writes to the session, and holding the lock would make every other request
        // of the same user (another tab's poll, a page load) wait behind this one.
        \core\session\manager::write_close();
        availability::require_enabled((int) $course->id, (int) $course->category);
        $keys = array_values($params['keys']);
        snapshot_status_endpoint::validate($keys, $params['since'], $params['groupid']);

        $filter = report::group_filter($course, $params['groupid']);
        if ($filter['empty']) {
            // A separate-groups teacher without any group sees no data on any tab, so there is
            // nothing to wait for: never let the poll compute the whole course on their behalf.
            return ['ready' => true, 'retryafter' => 0];
        }
        $result = snapshot::status(
            (int) $course->id,
            $filter['groupid'],
            $keys,
            $params['since'],
            \core_date::get_user_timezone_object(),
            current_language()
        );
        return ['ready' => (bool) $result['ready'], 'retryafter' => (int) $result['retryafter']];
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'ready' => new external_value(PARAM_BOOL, 'Whether every view the tab waits for is ready'),
            'retryafter' => new external_value(PARAM_INT, 'Seconds to wait before the next poll'),
        ]);
    }
}
