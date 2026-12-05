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
use local_datacurso_heatmap\local\ai\report_tools;

/**
 * The Heatmap institutional view of a category or of the whole site, for the last 30 days.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_institutional_summary extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'categoryid' => new external_value(PARAM_INT, 'Course category id; 0 for the whole site', VALUE_DEFAULT, 0),
            'status' => new external_value(PARAM_ALPHA, 'Only the courses of one status: notracked, outofperiod, '
                . 'nostudents, privacy, fewstudents, noactivity or active; empty for every course', VALUE_DEFAULT, ''),
        ]);
    }

    /**
     * Read the institutional view.
     *
     * @param int $categoryid Category id, 0 for the site.
     * @param string $status Course status filter, or ''.
     * @return array
     */
    public static function execute(int $categoryid = 0, string $status = ''): array {
        $params = self::validate_parameters(self::execute_parameters(), ['categoryid' => $categoryid, 'status' => $status]);
        $context = \context_system::instance();
        $rollupcapability = \local_datacurso_heatmap\local\institutional\rollup::CAPABILITY;
        if ($params['categoryid'] > 0) {
            // A missing category is refused like a real one without permission, never with a
            // database error that would reveal which ids exist.
            $categorycontext = \context_coursecat::instance($params['categoryid'], IGNORE_MISSING);
            if ($categorycontext === false) {
                self::validate_context($context);
                require_capability($rollupcapability, $context);
            } else {
                $context = $categorycontext;
            }
        }
        self::validate_context($context);
        require_capability($rollupcapability, $context);
        return report_tools::institutional_summary($params['categoryid'], $params['status']);
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        $percent = fn(string $what): external_value => structures::nullable_float($what
            . ', percent; null when there are too few students');
        return new external_single_structure([
            'meta' => new external_single_structure([
                'pending' => new external_value(PARAM_BOOL, 'True while the figures are being prepared: ask again in a '
                    . 'minute'),
            ], 'State of the answer, as in the meta part of the course answers'),
            'categoryid' => new external_value(PARAM_INT, 'Category id; 0 is the whole site'),
            'categoryname' => new external_value(PARAM_TEXT, 'Category name'),
            'enabled' => new external_value(PARAM_BOOL, 'Whether the institutional view is on'),
            'pending' => new external_value(PARAM_BOOL, 'True while the figures are being prepared'),
            'fewdata' => new external_value(PARAM_BOOL, 'True when the category has too few students for figures'),
            'minsize' => new external_value(PARAM_INT, 'Minimum group size of the site'),
            'freshness' => new external_value(PARAM_TEXT, 'How old the figures are'),
            'statusfilter' => new external_value(PARAM_ALPHA, 'Status filter applied to the course list'),
            'message' => new external_value(PARAM_TEXT, 'Why figures are missing; empty when nothing is missing'),
            'notices' => new external_multiple_structure(new external_value(PARAM_ALPHA, 'Notice code: disabled, '
                . 'pending, fewdata, truncated')),
            'kpis' => new external_single_structure([
                'participationpct' => $percent('Students active in the last 30 days'),
                'meanreachpct' => $percent('Average reach of the activities of the courses'),
                'noactivitycourses' => new external_value(PARAM_INT, 'Courses without student activity'),
                'coldactivities' => new external_value(PARAM_INT, 'Activities that reached few students'),
                'activities' => new external_value(PARAM_INT, 'Activities counted'),
                'coldpct' => $percent('Activities that reached few students'),
                'trendparticipationpp' => structures::nullable_float('Change of participation against the 30 days '
                    . 'before, points'),
                'trendmeanreachpp' => structures::nullable_float('Change of average reach against the 30 days before, '
                    . 'points'),
            ], 'Figures of the category and the subcategories the user may see'),
            'statuscounts' => new external_multiple_structure(new external_single_structure([
                'status' => new external_value(PARAM_ALPHA, 'Course status'),
                'label' => new external_value(PARAM_TEXT, 'Status name'),
                'courses' => new external_value(PARAM_INT, 'Number of courses'),
            ]), 'Courses by status'),
            'coldbymodule' => new external_multiple_structure(new external_single_structure([
                'type' => new external_value(PARAM_ALPHANUMEXT, 'Activity type'),
                'activities' => new external_value(PARAM_INT, 'Activities of that type'),
                'cold' => new external_value(PARAM_INT, 'Of them, activities that reached few students'),
            ]), 'Activities that reached few students, per activity type'),
            'subcategories' => new external_multiple_structure(new external_single_structure([
                'id' => new external_value(PARAM_INT, 'Category id'),
                'name' => new external_value(PARAM_TEXT, 'Category name'),
                'fewdata' => new external_value(PARAM_BOOL, 'True when it has too few students for figures'),
                'participationpct' => $percent('Students active'),
                'meanreachpct' => $percent('Average reach'),
                'coldactivities' => new external_value(PARAM_INT, 'Activities that reached few students'),
            ]), 'Direct subcategories, by name'),
            'courses' => new external_multiple_structure(new external_single_structure([
                'id' => new external_value(PARAM_INT, 'Course id'),
                'name' => new external_value(PARAM_TEXT, 'Course name'),
                'status' => new external_value(PARAM_ALPHA, 'Course status'),
                'statuslabel' => new external_value(PARAM_TEXT, 'Status name'),
                'population' => structures::nullable_int('Students; null when too few'),
                'activestudents' => structures::nullable_int('Students active in the last 30 days; null when too few'),
                'reachpct' => structures::nullable_float('Average reach, percent; null when too few'),
                'coldactivities' => structures::nullable_int('Activities that reached few students; null when too few'),
            ]), 'Courses of the category itself, ordered by name only, never by a number'),
            'coursestotal' => new external_value(PARAM_INT, 'Courses of the category matching the filter'),
            'truncated' => new external_value(PARAM_BOOL, 'True when only the first 50 courses are listed'),
        ]);
    }
}
