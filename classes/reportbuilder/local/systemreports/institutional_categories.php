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
use local_datacurso_heatmap\local\config;
use local_datacurso_heatmap\local\institutional\rollup;
use local_datacurso_heatmap\reportbuilder\local\entities\inst_category;

/**
 * The direct subcategories of a category in the institutional view, each with the figures of
 * its permitted subtree, 20 per page, filtered and sorted by name only (R8).
 *
 * The rollup of the subtree is read once per load; the table lists only the subcategories the
 * viewer may see (a subcategory without the capability never appears, not even by AJAX).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class institutional_categories extends system_report {
    /** @var int Rows per page. */
    public const PER_PAGE = 20;

    /**
     * Main table, base condition (the permitted children), columns, filter, paging and sort.
     *
     * @return void
     */
    protected function initialise(): void {
        global $DB, $USER;
        $entity = new inst_category();
        $entity->set_downloading(self::downloading());
        $alias = $entity->get_table_alias('course_categories');
        $this->set_main_table('course_categories', $alias);

        $kpis = [];
        $category = \core_course_category::get($this->categoryid(), IGNORE_MISSING, true);
        $subtree = $category ? rollup::subtree($category, (int) $USER->id) : null;
        foreach ($subtree['children'] ?? [] as $child) {
            $kpis[(int) $child['id']] = rollup::kpis($child['sums'], config::min_cohort_size());
        }
        $entity->set_kpis($kpis);
        $this->add_entity($entity);

        if ($kpis) {
            [$insql, $params] = $DB->get_in_or_equal(array_keys($kpis), SQL_PARAMS_NAMED, database::generate_param_name('_'));
            $this->add_base_condition_sql("{$alias}.id {$insql}", $params);
        } else {
            $this->add_base_condition_sql('1 = 0');
        }
        $this->add_base_fields("{$alias}.id");

        $this->add_columns_from_entities(['inst_category:name', 'inst_category:participation', 'inst_category:reach',
            'inst_category:noactivity', 'inst_category:cold']);
        $this->add_filters_from_entities(['inst_category:name']);
        $this->set_initial_sort_column('inst_category:name', SORT_ASC);
        $this->set_default_per_page(self::PER_PAGE);
        $this->set_downloadable(true, get_string('inst:rb:categories', 'local_datacurso_heatmap'));
    }

    /**
     * Whether this load is a download (reportbuilder/download.php). Report Builder keeps one
     * report instance per request, created before the download parameter is added to it, so
     * the request itself is read.
     *
     * @return bool
     */
    public static function downloading(): bool {
        return optional_param('download', '', PARAM_ALPHA) !== '';
    }

    /**
     * Only with the institutional view on and the capability in the category (or the site).
     *
     * @return bool
     */
    protected function can_view(): bool {
        return self::can_view_category($this->categoryid());
    }

    /**
     * The report name.
     *
     * @return string
     */
    public static function get_name(): string {
        return get_string('inst:rb:categories', 'local_datacurso_heatmap');
    }

    /**
     * Whether the current user may read the institutional view of a category: the view is on and
     * the user holds the capability in the category (the system context for 0, the site).
     *
     * @param int $categoryid Category id, 0 for the site.
     * @return bool
     */
    public static function can_view_category(int $categoryid): bool {
        if (!config::institutional_enabled()) {
            return false;
        }
        $context = $categoryid > 0
            ? \context_coursecat::instance($categoryid, IGNORE_MISSING)
            : \context_system::instance();
        return $context && has_capability(rollup::CAPABILITY, $context);
    }

    /**
     * The category of the report.
     *
     * @return int
     */
    private function categoryid(): int {
        return (int) $this->get_parameter('categoryid', 0, PARAM_INT);
    }
}
