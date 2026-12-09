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

namespace local_datacurso_heatmap\local\ai;

/**
 * The web service functions the Heatmap report chat may use, and the mark that tells Jedomi so.
 *
 * Only read functions that return aggregated figures are listed: the ones that send messages,
 * return the recipients of a follow-up, record visits or queue a refresh never are.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class report_functions {
    /** @var string[] Functions the report chat may call. */
    public const NAMES = [
        'local_datacurso_heatmap_get_report_overview',
        'local_datacurso_heatmap_get_course_map',
        'local_datacurso_heatmap_get_findings',
        'local_datacurso_heatmap_compare_periods',
        'local_datacurso_heatmap_get_activity_calendar',
        'local_datacurso_heatmap_get_activity_detail',
        'local_datacurso_heatmap_get_institutional_summary',
        'local_datacurso_heatmap_get_course_story',
    ];

    /**
     * Tell Jedomi, when it is installed with the API, that the current page is a Heatmap report and
     * which functions its chat may use.
     *
     * @return void
     */
    public static function mark_report_page(): void {
        $api = '\\local_jedomi\\public_api';
        if (!class_exists($api) || !method_exists($api, 'mark_anonymous_report')) {
            return;
        }
        $api::mark_anonymous_report('local_datacurso_heatmap', self::NAMES);
    }
}
