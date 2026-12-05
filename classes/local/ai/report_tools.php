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
 * The report data an AI assistant may read: one method per question it can ask.
 *
 * Every method checks access on its own (capability, availability of the heatmap, the AI
 * settings and the group), reads the same views the report screens read and applies the same
 * rules: the minimum group size, the consent filter and separate groups. Answers carry only
 * aggregated counts, percentages and names of courses, sections and activities, never anything
 * about one student, and lists are cut to a size limit. The web service functions and any other
 * AI channel call these methods; none of them reads the data another way.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class report_tools {
    /** @var int Default number of rows of a list. */
    public const DEFAULT_LIMIT = 50;

    /** @var int Largest number of rows of a list. */
    public const MAX_LIMIT = 200;

    /**
     * Period, groups, population and grade levels of a course report.
     *
     * @param int $courseid Course id.
     * @param array $filters from, to (YYYY-MM-DD) and groupid; absent means the report default.
     * @return array
     */
    public static function overview(int $courseid, array $filters): array {
        return overview_tool::run($courseid, $filters);
    }

    /**
     * Figures of every activity of the course map, worst first by the chosen metric.
     *
     * @param int $courseid Course id.
     * @param array $filters from, to, groupid, cohort (all, high, risk), metric (reach, time,
     *      scroll, frustration).
     * @param int $limit Number of activities (default 50, at most 200).
     * @return array
     */
    public static function course_map(int $courseid, array $filters, int $limit = self::DEFAULT_LIMIT): array {
        $rows = self::limit($limit);
        return map_tool::run($courseid, $filters, $rows);
    }

    /**
     * Findings of the period, most severe first.
     *
     * @param int $courseid Course id.
     * @param array $filters from, to, groupid, cohort.
     * @param int $limit Number of findings (default 50, at most 200).
     * @return array
     */
    public static function findings(int $courseid, array $filters, int $limit = self::DEFAULT_LIMIT): array {
        $rows = self::limit($limit);
        return findings_tool::run($courseid, $filters, $rows);
    }

    /**
     * Two periods compared activity by activity, biggest reach change first.
     *
     * @param int $courseid Course id.
     * @param array $filters from, to, comparefrom, compareto (default: the previous period of the
     *      same length), groupid, cohort.
     * @param int $limit Number of activities and of trend findings (default 50, at most 200).
     * @return array
     */
    public static function compare_periods(int $courseid, array $filters, int $limit = self::DEFAULT_LIMIT): array {
        $rows = self::limit($limit);
        return compare_tool::run($courseid, $filters, $rows);
    }

    /**
     * Active students per hour of the day, per weekday and per day (at most 31 days).
     *
     * @param int $courseid Course id.
     * @param array $filters from, to, groupid.
     * @return array
     */
    public static function activity_calendar(int $courseid, array $filters): array {
        return calendar_tool::run($courseid, $filters);
    }

    /**
     * One activity in detail.
     *
     * @param int $courseid Course id.
     * @param int $cmid Course module id.
     * @param array $filters from, to, groupid.
     * @return array
     */
    public static function activity_detail(int $courseid, int $cmid, array $filters): array {
        return detail_tool::run($courseid, $cmid, $filters);
    }

    /**
     * Figures of a category (0 = the whole site), its subcategories and its courses by name.
     *
     * @param int $categoryid Category id, 0 for the site.
     * @param string $status Course status filter, '' for every course.
     * @return array
     */
    public static function institutional_summary(int $categoryid, string $status = ''): array {
        return institutional_tool::run($categoryid, $status);
    }

    /**
     * A list size between 1 and {@see self::MAX_LIMIT}; 0 or less means the default.
     *
     * @param int $limit Requested size.
     * @return int
     */
    public static function limit(int $limit): int {
        if ($limit <= 0) {
            return self::DEFAULT_LIMIT;
        }
        return min($limit, self::MAX_LIMIT);
    }
}
