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

use core_reportbuilder\local\helpers\database;
use core_reportbuilder\system_report;
use lang_string;
use local_datacurso_heatmap\local\institutional\rollup;
use local_datacurso_heatmap\reportbuilder\local\entities\inst_course;

/**
 * The own courses of a category in the institutional view: name, status, students, reach and
 * cold activities, with Report Builder's filters (name, status), paging and download.
 *
 * Sorted by name only (R8): the figures live in JSON and are never sortable. Report Builder loads
 * the table again by AJAX for every page, filter and download, so {@see self::can_view()} checks
 * the capability in the category again each time.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class institutional_courses extends system_report {
    /** @var int Rows per page. */
    public const PER_PAGE = 50;

    /**
     * Main table, joins, base condition, columns, filters, paging, sort and download.
     *
     * @return void
     */
    protected function initialise(): void {
        $entity = new inst_course();
        $entity->set_downloading(institutional_categories::downloading());
        $course = $entity->get_table_alias('course');
        $this->set_main_table('course', $course);
        $this->add_entity($entity);
        [$joinsql, $joinparams] = $entity->get_snap_join();
        $this->add_join($joinsql, $joinparams);

        [$categoryparam, $siteparam] = database::generate_param_names(2);
        $this->add_base_condition_sql(
            "{$course}.category = :{$categoryparam} AND {$course}.id <> :{$siteparam}",
            [$categoryparam => $this->categoryid(), $siteparam => SITEID]
        );
        $this->add_base_fields("{$course}.id");

        $this->add_columns_from_entities(['inst_course:name', 'inst_course:status', 'inst_course:population',
            'inst_course:reach', 'inst_course:cold']);
        $categoryid = $this->categoryid();
        $entity->get_filter('status')->set_options_callback(static fn(): array => inst_course::status_options(
            self::status_counts($categoryid)
        ));
        $this->add_filters_from_entities(['inst_course:name', 'inst_course:status']);

        $this->set_initial_sort_column('inst_course:name', SORT_ASC);
        $this->set_default_per_page(self::PER_PAGE);
        $this->set_default_no_results_notice(new lang_string('inst:nocourses', 'local_datacurso_heatmap'));
        $this->set_downloadable(true, get_string('inst:rb:courses', 'local_datacurso_heatmap'));
    }

    /**
     * Only with the institutional view on and the capability in the category (or the site).
     *
     * @return bool
     */
    protected function can_view(): bool {
        return institutional_categories::can_view_category($this->categoryid());
    }

    /**
     * The report name.
     *
     * @return string
     */
    public static function get_name(): string {
        return get_string('inst:rb:courses', 'local_datacurso_heatmap');
    }

    /**
     * The category of the report.
     *
     * @return int
     */
    private function categoryid(): int {
        return (int) $this->get_parameter('categoryid', 0, PARAM_INT);
    }

    /**
     * Number of own courses per status, from the category's rollup (empty while it is pending).
     *
     * @param int $categoryid Category id.
     * @return array<string, int>
     */
    private static function status_counts(int $categoryid): array {
        global $USER;
        $category = \core_course_category::get($categoryid, IGNORE_MISSING, true);
        $subtree = $category ? rollup::subtree($category, (int) $USER->id) : null;
        return $subtree['own']['last']['counts'] ?? [];
    }
}
