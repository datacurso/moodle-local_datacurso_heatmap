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
 * Reads the rows of an institutional system report the way its table shows them.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait report_rows {
    /**
     * Create one institutional system report of a category.
     *
     * @param string $class System report class.
     * @param int $categoryid Category id, 0 for the site.
     * @return system_report
     */
    protected function create_report(string $class, int $categoryid): system_report {
        global $PAGE;
        $PAGE->set_url(new \moodle_url('/local/datacurso_heatmap/institutional.php'));
        $context = $categoryid ? \context_coursecat::instance($categoryid) : \context_system::instance();
        return system_report_factory::create(
            $class,
            $context,
            'local_datacurso_heatmap',
            'institutional',
            0,
            ['categoryid' => $categoryid]
        );
    }

    /**
     * The course or category name of a cell, without its "View report" link.
     *
     * @param string $cell Formatted name cell.
     * @return string
     */
    protected function plain_name(string $cell): string {
        return trim(explode('·', strip_tags($cell))[0]);
    }

    /**
     * The rows of a report: every row keyed by column name ("name", "status"...), as the table
     * formats them.
     *
     * @param system_report $report Report.
     * @param int $categoryid Category id (the report parameter).
     * @param array $filters Filter values for user_filter_manager, keyed like "inst_course:status_value".
     * @param string $download Download format, or '' for the page.
     * @param int $pagesize Rows per page.
     * @return array{rows: array[], total: int}
     */
    protected function report_rows(
        system_report $report,
        int $categoryid,
        array $filters = [],
        string $download = '',
        int $pagesize = 50
    ): array {
        global $PAGE;
        $reportid = (int) $report->get_report_persistent()->get('id');
        user_filter_manager::set($reportid, $filters);
        // A fresh page and report instance, as each AJAX load or download request gets.
        $PAGE = new \moodle_page();
        $PAGE->set_url(new \moodle_url('/local/datacurso_heatmap/institutional.php'));
        \core_reportbuilder\manager::reset_caches();
        if ($download !== '') {
            $_GET['download'] = $download;
            // The export format writes its byte order mark as soon as the download starts.
            ob_start();
        }
        $parameters = ['categoryid' => $categoryid] + ($download !== '' ? ['download' => $download] : []);
        $table = system_report_table::create($reportid, $parameters);
        $table->define_baseurl(new \moodle_url('/local/datacurso_heatmap/institutional.php'));
        $table->setup();
        $table->query_db($pagesize, false);
        $columns = [];
        $tablereport = (fn() => $this->report)->call($table);
        foreach ($tablereport->get_active_columns() as $column) {
            $columns[$column->get_column_alias()] = $column->get_name();
        }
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
        return ['rows' => $rows, 'total' => (int) $table->totalrows];
    }
}
