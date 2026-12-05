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

namespace local_datacurso_heatmap\local;

/**
 * Matches a course against a selection of courses and categories, in PHP and in SQL.
 *
 * Shared by {@see availability} and the consent scope ({@see consent}), so both read a selection
 * the same way: a course is selected when it is listed itself, or when its category, or any
 * category above it, is selected. The PHP check and the SQL fragment follow the same rule, so
 * per-request decisions and aggregation queries always agree.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class course_selector {
    /**
     * Whether a course is in a selection.
     *
     * @param int $courseid Course id.
     * @param int $categoryid The course's own category id.
     * @param int[] $courseids Selected course ids.
     * @param int[] $categoryids Selected category ids (their subcategories are included).
     * @return bool
     */
    public static function matches(int $courseid, int $categoryid, array $courseids, array $categoryids): bool {
        if (in_array($courseid, $courseids, true)) {
            return true;
        }
        return self::in_categories($categoryid, $categoryids);
    }

    /**
     * Whether a category is one of the selected ones or sits below one of them.
     *
     * @param int $categoryid Category id.
     * @param int[] $categoryids Selected category ids.
     * @return bool
     */
    public static function in_categories(int $categoryid, array $categoryids): bool {
        if (!$categoryids) {
            return false;
        }
        return (bool) array_intersect(self::category_path_ids($categoryid), $categoryids);
    }

    /**
     * Category ids on a category's path, from the top category down to the category itself.
     *
     * @param int $categoryid Category id.
     * @return int[] Empty when the category does not exist.
     */
    public static function category_path_ids(int $categoryid): array {
        if ($categoryid <= 0) {
            return [];
        }
        try {
            $category = \core_course_category::get($categoryid, IGNORE_MISSING, true);
        } catch (\Throwable $exception) {
            return [];
        }
        if (!$category) {
            return [];
        }
        $ids = array_filter(explode('/', $category->path), fn($segment) => $segment !== '');
        return array_values(array_map('intval', $ids));
    }

    /**
     * SQL fragment matching {@see self::matches()} for a course id column.
     *
     * @param string $field Fully-qualified course id column, e.g. 'l.courseid'.
     * @param int[] $courseids Selected course ids.
     * @param int[] $categoryids Selected category ids.
     * @param string $prefix Named-parameter prefix, unique per call site sharing a query.
     * @return array{0:string,1:array} [SQL fragment, params]; '1=0' when nothing is selected.
     */
    public static function sql_match(string $field, array $courseids, array $categoryids, string $prefix): array {
        global $DB;
        $parts = [];
        $params = [];
        if ($courseids) {
            [$insql, $inparams] = $DB->get_in_or_equal(array_values($courseids), SQL_PARAMS_NAMED, $prefix . 'c');
            $parts[] = "$field $insql";
            $params += $inparams;
        }
        if ($categoryids) {
            [$catsql, $catparams] = self::category_in_sql($field, $categoryids, $prefix);
            $parts[] = $catsql;
            $params += $catparams;
        }
        if (!$parts) {
            return ['1=0', []];
        }
        return ['(' . implode(' OR ', $parts) . ')', $params];
    }

    /**
     * SQL fragment: the course sits in one of these categories or below them. One LIKE per selected
     * category against the category path, so the parameter count is bounded by the number of
     * selected categories, never by the size of the tree.
     *
     * @param string $field Fully-qualified course id column.
     * @param int[] $categoryids Selected category ids.
     * @param string $prefix Named-parameter prefix.
     * @return array{0:string,1:array} [SQL fragment, params].
     */
    public static function category_in_sql(string $field, array $categoryids, string $prefix): array {
        global $DB;
        $params = [];
        $likes = [];
        foreach (array_values($categoryids) as $index => $categoryid) {
            $pname = $prefix . 'k' . $index;
            $likes[] = $DB->sql_like($DB->sql_concat('cc.path', "'/'"), ":$pname");
            $params[$pname] = '%/' . (int) $categoryid . '/%';
        }
        $sql = "$field IN (SELECT c.id FROM {course} c JOIN {course_categories} cc ON cc.id = c.category "
            . 'WHERE (' . implode(' OR ', $likes) . '))';
        return [$sql, $params];
    }
}
