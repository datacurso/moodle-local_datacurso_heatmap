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

namespace local_datacurso_heatmap\reportbuilder;

use core_reportbuilder\local\helpers\user_filter_manager;
use core_reportbuilder\system_report;
use core_reportbuilder\system_report_factory;
use core_reportbuilder\table\system_report_table;

/**
 * Reads the rows of a course system report (before / after, activities) the way its table shows them.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait course_rows {
    /**
     * Create one course system report.
     *
     * @param string $class System report class.
     * @param \stdClass $course Course.
     * @param array $parameters Report parameters.
     * @return system_report
     */
    protected function create_course_report(string $class, \stdClass $course, array $parameters): system_report {
        global $PAGE;
        $PAGE->set_url(new \moodle_url('/local/datacurso_heatmap/view.php', ['courseid' => $course->id]));
        return system_report_factory::create(
            $class,
            \context_course::instance($course->id),
            'local_datacurso_heatmap',
            'course',
            (int) $course->id,
            $parameters
        );
    }

    /**
     * The rows of a report: every row keyed by column name, as the table formats them.
     *
     * @param system_report $report Report.
     * @param array $parameters Report parameters.
     * @param array $filters Filter values for user_filter_manager.
     * @param string $download Download format, or '' for the page.
     * @param int $pagesize Rows per page.
     * @param int $page Page number, from 0.
     * @param array $sort Column name => SORT_ASC or SORT_DESC, or [] for the default sort.
     * @return array{rows: array[], total: int, sortedby: string}
     */
    protected function course_report_rows(
        system_report $report,
        array $parameters,
        array $filters = [],
        string $download = '',
        int $pagesize = 25,
        int $page = 0,
        array $sort = []
    ): array {
        global $PAGE;
        $reportid = (int) $report->get_report_persistent()->get('id');
        user_filter_manager::set($reportid, $filters);
        // A fresh page and report instance, as each AJAX load or download request gets.
        $PAGE = new \moodle_page();
        $PAGE->set_url(new \moodle_url('/local/datacurso_heatmap/view.php'));
        \core_reportbuilder\manager::reset_caches();
        if ($download !== '') {
            $_GET['download'] = $download;
            // The export format writes its byte order mark as soon as the download starts.
            ob_start();
        }
        $table = system_report_table::create($reportid, $parameters + ($download !== '' ? ['download' => $download] : []));
        $table->define_baseurl(new \moodle_url('/local/datacurso_heatmap/view.php'));
        $columns = [];
        $tablereport = (fn() => $this->report)->call($table);
        foreach ($tablereport->get_active_columns() as $column) {
            $columns[$column->get_column_alias()] = $column->get_name();
        }
        if ($sort) {
            $table->set_sortdata(array_map(
                fn(string $name, int $direction): array => [
                    'sortby' => array_search($name, $columns, true), 'sortorder' => $direction,
                ],
                array_keys($sort),
                array_values($sort)
            ));
        }
        $table->setup();
        $table->currpage = $page;
        $table->query_db($pagesize, false);
        $rows = [];
        foreach ($table->rawdata as $record) {
            $formatted = $table->format_row($record);
            $row = [];
            foreach ($columns as $alias => $name) {
                $row[$name] = $formatted[$alias];
            }
            $rows[] = $row;
        }
        $table->rawdata->close();
        if ($download !== '') {
            unset($_GET['download']);
            ob_end_clean();
        }
        return [
            'rows' => $rows,
            'total' => (int) $table->totalrows,
            'sortedby' => implode(',', array_keys($table->get_sort_columns())),
        ];
    }
}
