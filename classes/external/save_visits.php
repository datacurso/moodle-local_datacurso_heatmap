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
use local_datacurso_heatmap\local\ingestor;
use local_datacurso_heatmap\local\visit_payload;

/**
 * Stores the visit summaries the browser tracker of an activity page sends.
 *
 * Moodle has already checked the session key and that the user is logged in. The function then
 * checks the course login, that the user is a tracked student of the course (not a report viewer,
 * not "Log in as", no switched role), and releases the session lock before the ingestor checks
 * availability, consent and the rate limit and stores the summaries.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class save_visits extends external_api {
    /**
     * Parameters: the course and the JSON list of visit summaries.
     *
     * The list stays JSON text so the ingestor validates the exact types the browser sent.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course of the activity page'),
            'visits' => new external_value(PARAM_RAW, 'JSON list of visit summaries'),
        ]);
    }

    /**
     * Store the visit summaries of the current user.
     *
     * @param int $courseid Course of the activity page.
     * @param string $visits JSON list of visit summaries.
     * @return array Number of visit rows created or updated.
     */
    public static function execute(int $courseid, string $visits): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid,
            'visits' => $visits,
        ]);
        $context = \context_course::instance($params['courseid']);
        self::validate_context($context);
        require_capability('local/datacurso_heatmap:track', $context);
        ingestor::require_tracking_access($params['courseid']);
        $items = visit_payload::decode($params['visits']);

        // Release the session lock only after the login, session key and access checks; the
        // ingestor serialises the user's sends with its own lock.
        \core\session\manager::write_close();
        $accepted = ingestor::save_visits($params['courseid'], $items);
        return ['accepted' => $accepted];
    }

    /**
     * Returns: how many visit rows were created or updated.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'accepted' => new external_value(PARAM_INT, 'Visit rows created or updated'),
        ]);
    }
}
