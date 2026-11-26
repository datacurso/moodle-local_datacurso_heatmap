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

namespace local_datacurso_heatmap\local\institutional;

use local_datacurso_heatmap\local\names;
use local_datacurso_heatmap\local\snapshot;
use local_datacurso_heatmap\local\viewkey;

/**
 * The own courses of a category with their institutional row, shared by the Report Builder
 * course table, the AI tool and the downloads, so they all read a course the same way.
 *
 * Courses are always ordered by fullname ascending (R8): there is no other order. A course
 * without a usable inst row gets its cheap status ({@see course_stats::quick_payload()}) and no
 * number (R3). The row's own population is checked again against the CURRENT minimum group size:
 * raising `mincohortsize` hides the numbers of an already built course at once, not only after
 * the next nightly build.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class course_list {
    /** @var string Full snap viewkey of the aggregated 30-day window (builder::KIND . ':last30'). */
    public const VIEWKEY = 'inst:last30';

    /**
     * The site-wide last30 window of the build timezone (the cheap status of a course without row).
     *
     * @return array{start:int,end:int}
     */
    public static function window(): array {
        return viewkey::window((object) ['startdate' => 0], 'last30', builder::timezone());
    }

    /**
     * One page of the category's own courses, optionally filtered by status: one bounded count
     * query and one bounded row query, so reads never depend on the size of the category.
     *
     * @param int $categoryid Category id (0 = the site: it never holds courses directly).
     * @param int $k Minimum group size.
     * @param int $page Zero-based page.
     * @param int $perpage Rows per page (0 = every course).
     * @param string $status One of {@see course_stats::STATUSES}, or '' for every course.
     * @return array{rows: array[], total: int}
     */
    public static function page(int $categoryid, int $k, int $page = 0, int $perpage = 0, string $status = ''): array {
        global $DB;
        [$where, $params] = self::where($categoryid, $status);
        $joinsql = 'FROM {course} c
                    LEFT JOIN {local_datacurso_heatmap_snap} s
                           ON s.courseid = c.id AND s.groupid = 0 AND s.viewkey = :viewkey AND s.variant = :variant
                   WHERE ' . $where;
        $total = (int) $DB->count_records_sql("SELECT COUNT(c.id) $joinsql", $params);
        $records = $DB->get_records_sql(
            "SELECT c.id, c.fullname, c.category, c.visible, c.startdate, c.enddate, s.payload $joinsql
             ORDER BY c.fullname ASC, c.id ASC",
            $params,
            $perpage ? max(0, $page) * $perpage : 0,
            $perpage
        );
        $uncomputed = array_filter($records, fn(\stdClass $record): bool => !self::usable_payload($record->payload));
        $withstudents = course_stats::with_students($uncomputed);
        $window = self::window();
        $rows = [];
        foreach ($records as $record) {
            $quick = self::usable_payload($record->payload) ? null
                : course_stats::quick_payload($record, $window, $withstudents)['status'];
            $rows[] = self::row($record, $k, $quick);
        }
        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * The courses of a set of categories (a whole permitted subtree) that have a usable inst row,
     * read like {@see self::row()}: the institutional story picks its highlighted courses and the
     * courses that need attention from them. A course without a row has no figures to tell and is
     * left out; a hidden course is left out unless the viewer may see hidden courses.
     *
     * @param int[] $categoryids Permitted categories ({@see rollup::subtree()} `categoryids`).
     * @param int $k Minimum group size.
     * @param int $userid Viewer.
     * @return array[] {@see self::row()} rows, sorted by fullname.
     */
    public static function subtree_rows(array $categoryids, int $k, int $userid): array {
        global $DB;
        $categoryids = array_values(array_filter(array_unique(array_map('intval', $categoryids))));
        if (!$categoryids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($categoryids, SQL_PARAMS_NAMED, 'cat');
        $params += [
            'siteid' => SITEID,
            'viewkey' => self::VIEWKEY,
            'variant' => builder::timezone()->getName(),
            'ctxlevel' => CONTEXT_COURSE,
        ];
        $ctxfields = \context_helper::get_preload_record_columns_sql('ctx');
        $records = $DB->get_recordset_sql(
            "SELECT c.id, c.fullname, c.visible, s.payload, $ctxfields
               FROM {course} c
               JOIN {local_datacurso_heatmap_snap} s
                    ON s.courseid = c.id AND s.groupid = 0 AND s.viewkey = :viewkey AND s.variant = :variant
               JOIN {context} ctx ON ctx.instanceid = c.id AND ctx.contextlevel = :ctxlevel
              WHERE c.category $insql AND c.id <> :siteid
           ORDER BY c.fullname ASC, c.id ASC",
            $params
        );
        $rows = [];
        foreach ($records as $record) {
            \context_helper::preload_from_record($record);
            if (!self::usable_payload($record->payload) || !self::visible_to($record, $userid)) {
                continue;
            }
            $rows[] = self::row($record, $k, null);
        }
        $records->close();
        return $rows;
    }

    /**
     * Whether the viewer may see a course: a visible one, or a hidden one with the capability to
     * see hidden courses.
     *
     * @param \stdClass $record Course record {id, visible}.
     * @param int $userid Viewer.
     * @return bool
     */
    private static function visible_to(\stdClass $record, int $userid): bool {
        return (bool) $record->visible
            || has_capability('moodle/course:viewhiddencourses', \context_course::instance((int) $record->id), $userid);
    }

    /**
     * Whether the category holds at least one course of its own.
     *
     * @param int $categoryid Category id.
     * @return bool
     */
    public static function has_courses(int $categoryid): bool {
        global $DB;
        return $DB->record_exists_select(
            'course',
            'category = :categoryid AND id <> :siteid',
            ['categoryid' => $categoryid, 'siteid' => SITEID]
        );
    }

    /**
     * One course row: its status and, only when it is aggregable at the current minimum group
     * size, its numbers.
     *
     * @param \stdClass $record {id, payload, fullname?}; payload may be null, fullname is left out
     *      when only the figures are needed.
     * @param int $k Minimum group size.
     * @param ?string $quickstatus Cheap status, used when the record has no usable inst row.
     * @return array{id: int, fullname: string, status: string, statuslabel: string, aggregable: bool,
     *      population: ?int, activeusers: ?int, reachpct: ?float, coldcount: ?int, trackablecms: ?int}
     */
    public static function row(\stdClass $record, int $k, ?string $quickstatus): array {
        $data = self::usable_payload($record->payload ?? null)
            ? (json_decode($record->payload, true)['data'] ?? null)
            : ['status' => (string) $quickstatus];
        $status = is_array($data) && in_array($data['status'] ?? '', course_stats::STATUSES, true)
            ? $data['status'] : 'notracked';
        $aggregable = in_array($status, course_stats::AGGREGABLE, true) && (int) ($data['population'] ?? 0) >= $k;
        return [
            'id' => (int) $record->id,
            'fullname' => isset($record->fullname) ? names::course($record) : '',
            'status' => $status,
            'statuslabel' => get_string('inst:status:' . $status, 'local_datacurso_heatmap'),
            'aggregable' => $aggregable,
            'population' => $aggregable ? (int) $data['population'] : null,
            'activeusers' => $aggregable ? (int) $data['activeusers'] : null,
            'reachpct' => $aggregable ? (float) $data['reachpct'] : null,
            'coldcount' => $aggregable ? (int) $data['coldcount'] : null,
            'trackablecms' => $aggregable ? (int) ($data['trackablecms'] ?? 0) : null,
        ];
    }

    /**
     * Whether an inst row may be read. A row built under other consent settings is read as no
     * row (cheap status only): its numbers may include students the gate now leaves out.
     *
     * @param ?string $payload Stored payload, or null when the course has no row.
     * @return bool
     */
    public static function usable_payload(?string $payload): bool {
        return $payload !== null && $payload !== '' && snapshot::same_consent($payload);
    }

    /**
     * The WHERE clause and params shared by the count and row queries.
     *
     * @param int $categoryid Category id.
     * @param string $status Status filter, or ''.
     * @return array{0: string, 1: array}
     */
    private static function where(int $categoryid, string $status): array {
        global $DB;
        $params = [
            'categoryid' => $categoryid,
            'siteid' => SITEID,
            'viewkey' => self::VIEWKEY,
            'variant' => builder::timezone()->getName(),
        ];
        $where = 'c.category = :categoryid AND c.id <> :siteid';
        if (in_array($status, course_stats::STATUSES, true)) {
            [$quicksql, $quickparams] = course_stats::quick_status_sql($status, self::window());
            $where .= ' AND (' . $DB->sql_like('s.payload', ':statuslike') . " OR (s.id IS NULL AND $quicksql))";
            $params['statuslike'] = '%' . $DB->sql_like_escape('"status":"' . $status . '"') . '%';
            $params += $quickparams;
        }
        return [$where, $params];
    }
}
