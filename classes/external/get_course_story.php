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
use local_datacurso_heatmap\local\ai\story_tool;

/**
 * The course story for an AI assistant: a short summary and a download link to the story
 * report (PDF or Excel) of a period.
 *
 * It follows the external function contract like the other report functions, but it is not
 * declared in `db/services.php`: {@see \local_datacurso_heatmap\local\ai\tool_catalog} offers it
 * as a local tool and runs it in process. It cannot be called over AJAX or by the mobile app; the
 * report's own button downloads the story through story.php.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_course_story extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => structures::courseid(),
            'from' => structures::date('First day of the period'),
            'to' => structures::date('Last day of the period'),
            'groupid' => structures::groupid(),
            'format' => new external_value(PARAM_ALPHA, 'File format: pdf (the story told from the general to the '
                . 'detail) or xlsx (a plain table of every activity)', VALUE_DEFAULT, 'pdf'),
        ]);
    }

    /**
     * Build the story and its download link.
     *
     * @param int $courseid Course id.
     * @param string $from First day, YYYY-MM-DD, or ''.
     * @param string $to Last day, YYYY-MM-DD, or ''.
     * @param int $groupid Group id, 0 for the default.
     * @param string $format pdf or xlsx.
     * @return array
     */
    public static function execute(
        int $courseid,
        string $from = '',
        string $to = '',
        int $groupid = 0,
        string $format = 'pdf'
    ): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid, 'from' => $from, 'to' => $to, 'groupid' => $groupid, 'format' => $format,
        ]);
        if (!in_array($params['format'], ['pdf', 'xlsx'], true)) {
            throw new \invalid_parameter_exception('format must be pdf or xlsx');
        }
        $context = \context_course::instance($params['courseid']);
        self::validate_context($context);
        require_capability('local/datacurso_heatmap:viewreport', $context);
        $filters = ['from' => $params['from'], 'to' => $params['to'], 'groupid' => $params['groupid']];
        return story_tool::run($params['courseid'], $filters, $params['format']);
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'meta' => structures::meta(),
            'summary' => new external_single_structure([
                'activestudents' => structures::nullable_int('Students who came into the course at least once; null '
                    . 'when the students are fewer than the minimum group size'),
                'population' => new external_value(PARAM_INT, 'Students the figures count'),
                'views' => new external_value(PARAM_INT, 'Visits to activities'),
                'activeseconds' => new external_value(PARAM_INT, 'Total active time in the activities, seconds'),
                'activetime' => new external_value(PARAM_TEXT, 'Total active time, written for people'),
                'previousviews' => new external_value(PARAM_INT, 'Visits in the previous period of the same length'),
                'changepct' => structures::nullable_int('Change of the visits against the previous period, percent; '
                    . 'null without visits to compare with'),
                'stars' => new external_multiple_structure(
                    new external_value(PARAM_TEXT, 'Activity name'),
                    'Activities most students opened and stayed in longest'
                ),
                'nudges' => new external_multiple_structure(
                    new external_value(PARAM_TEXT, 'Activity name'),
                    'Activities the fewest students opened'
                ),
            ], 'The key figures of the story, the same as in the file'),
            'downloadurl' => new external_value(PARAM_URL, 'Link that downloads the story file of the period, group and '
                . 'format asked for, for the user who opens it if they may see the report; empty while pending or '
                . 'without figures'),
            'downloadlabel' => new external_value(PARAM_TEXT, 'Text of the link, already in the language of the user: give '
                . 'the link as [downloadlabel](downloadurl) with this text unchanged; empty without a link'),
            'filename' => new external_value(PARAM_FILE, 'Name of the file; empty without a link'),
        ]);
    }
}
