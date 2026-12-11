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

namespace local_datacurso_heatmap\reportbuilder\local\systemreports;

use core_reportbuilder\system_report;
use lang_string;
use local_datacurso_heatmap\local\availability;
use local_datacurso_heatmap\local\compare_rows;
use local_datacurso_heatmap\local\rows_table;
use local_datacurso_heatmap\local\view_state;
use local_datacurso_heatmap\reportbuilder\local\entities\compare_row;

/**
 * The Before / after table of a course: one row per activity with the two periods in their own
 * columns, sorted by the biggest drop first, with Report Builder's paging, sorting, filters and
 * download.
 *
 * The figures are computed in PHP from the report's snapshots, so every load of the table (the page,
 * and each AJAX page, sort and filter) rebuilds a temporary table from the parameters of the report
 * and reads that. {@see self::can_view()} is checked first each time, and the rows come from the
 * same code the tab uses, so consent, groups and the minimum group size apply exactly as there.
 * The Excel and PDF downloads of the tab keep this default order, not the order chosen here.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class compare_activities extends system_report {
    /** @var int Rows per page. */
    public const PER_PAGE = 25;

    /** @var array<string, string> View state values the report reads and their types. */
    private const STATE = [
        'cmpfrom' => PARAM_RAW_TRIMMED, 'cmpto' => PARAM_RAW_TRIMMED, 'cmpgroupid' => PARAM_INT,
        'cmpcohort' => PARAM_ALPHA, 'comparefrom' => PARAM_RAW_TRIMMED, 'compareto' => PARAM_RAW_TRIMMED,
        'cmpcomparepreset' => PARAM_ALPHA,
    ];

    /**
     * The parameters of the report for a request's state.
     *
     * @param view_state $state Resolved request state.
     * @return array
     */
    public static function parameters(view_state $state): array {
        return ['courseid' => (int) $state->course()->id] + array_intersect_key($state->to_params(), self::STATE);
    }

    /**
     * Fill the rows, then main table, columns, filters, paging, sort and download.
     *
     * @return void
     */
    protected function initialise(): void {
        $entity = new compare_row();
        $entity->set_downloading(!empty($this->get_parameter('download', '', PARAM_ALPHA)));
        $table = $entity->get_table_alias(compare_rows::TABLE);

        rows_table::fill(compare_rows::TABLE, compare_rows::FIELDS, $this->can_view() ? $this->records() : []);
        $this->set_main_table(compare_rows::TABLE, $table);
        $this->add_entity($entity);
        $this->add_columns_from_entities(['compare_row:activity', 'compare_row:section', 'compare_row:reachbefore',
            'compare_row:reachafter', 'compare_row:change', 'compare_row:viewsbefore', 'compare_row:viewsafter',
            'compare_row:timebefore', 'compare_row:timeafter', 'compare_row:meaning']);
        $this->add_filters_from_entities(['compare_row:activity', 'compare_row:section']);

        $this->set_initial_sort_column('compare_row:change', SORT_ASC);
        $this->set_default_per_page(self::PER_PAGE);
        $this->set_default_no_results_notice(new lang_string('compare:nodata', 'local_datacurso_heatmap'));
        $this->set_downloadable(true, get_string('compare:heading', 'local_datacurso_heatmap'));
    }

    /**
     * Only with the report on for the course, access to the course (like the report page) and the
     * capability to read it.
     *
     * @return bool
     */
    protected function can_view(): bool {
        $course = $this->course();
        return $course !== null
            && availability::is_enabled((int) $course->id, (int) $course->category)
            && can_access_course($course)
            && has_capability('local/datacurso_heatmap:viewreport', \context_course::instance((int) $course->id));
    }

    /**
     * The report name.
     *
     * @return string
     */
    public static function get_name(): string {
        return get_string('compare:heading', 'local_datacurso_heatmap');
    }

    /**
     * The course of the report, or null when it no longer exists.
     *
     * @return ?\stdClass
     */
    private function course(): ?\stdClass {
        global $DB;
        $course = $DB->get_record('course', ['id' => (int) $this->get_parameter('courseid', 0, PARAM_INT)]);
        return $course && $course->id != SITEID ? $course : null;
    }

    /**
     * The records of the table for the report's parameters.
     *
     * @return array
     */
    private function records(): array {
        $raw = [];
        foreach (self::STATE as $name => $type) {
            $value = $this->get_parameter($name, '', $type);
            if ($value !== '') {
                $raw[$name] = $value;
            }
        }
        return compare_rows::records($this->course(), $raw);
    }
}
