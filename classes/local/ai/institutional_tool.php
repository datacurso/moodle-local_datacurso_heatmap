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

use local_datacurso_heatmap\local\config;
use local_datacurso_heatmap\local\institutional\course_list;
use local_datacurso_heatmap\local\institutional\course_stats;
use local_datacurso_heatmap\local\institutional\rollup;
use local_datacurso_heatmap\output\institutional_page;

/**
 * The institutional view for the AI: the same figures the page shows for a category the user may
 * see (or the whole site), its direct subcategories, the courses by status and its own courses
 * listed by name. Every number is null under the minimum group size, and nothing is ordered by a
 * number: the view is not meant to rank courses or teachers.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class institutional_tool {
    /** @var int Courses listed at most (the rest are counted and flagged as truncated). */
    private const COURSES = 50;

    /**
     * Build the institutional answer.
     *
     * @param int $categoryid Category id, 0 for the whole site.
     * @param string $status Course status filter, '' for every course.
     * @return array
     * @throws \moodle_exception When the user may not see the category or use the AI analysis.
     */
    public static function run(int $categoryid, string $status): array {
        global $PAGE, $USER;
        $context = \context_system::instance();
        if ($categoryid > 0) {
            $context = \context_coursecat::instance($categoryid);
        }
        require_capability(rollup::CAPABILITY, $context);
        ai_access::require_institutional();
        $category = \core_course_category::get($categoryid, MUST_EXIST, true);

        $page = new institutional_page($category, (int) $USER->id);
        $renderer = $PAGE->get_renderer('local_datacurso_heatmap');
        $data = $page->export_for_template($renderer);
        $result = self::base($data);
        if ($result['enabled'] && !$result['pending']) {
            $result = self::figures($category, $data, $result, $status);
        }
        return $result;
    }

    /**
     * The answer without figures: category, state and notices. `meta.pending` carries the same
     * flag as the root `pending`, where the course answers keep it, so the assistant asks again
     * while the figures are being prepared.
     *
     * @param array $data {@see institutional_page::export_for_template()} result.
     * @return array
     */
    private static function base(array $data): array {
        $enabled = empty($data['disabled']);
        $pending = !empty($data['pending']);
        $notices = [];
        $message = '';
        if (!$enabled) {
            $notices[] = 'disabled';
            $message = get_string('inst:disabled', 'local_datacurso_heatmap');
        } else if ($pending) {
            $notices[] = 'pending';
            $message = get_string('ai:pending', 'local_datacurso_heatmap');
        }
        return [
            'meta' => ['pending' => $pending],
            'categoryid' => (int) $data['categoryid'],
            'categoryname' => (string) $data['categoryname'],
            'enabled' => $enabled,
            'pending' => $pending,
            'fewdata' => !empty($data['fewdata']),
            'minsize' => config::min_cohort_size(),
            'freshness' => (string) ($data['freshnesstext'] ?? ''),
            'statusfilter' => '',
            'message' => $message,
            'notices' => $notices,
            'kpis' => self::kpis(null),
            'statuscounts' => [],
            'coldbymodule' => [],
            'subcategories' => [],
            'courses' => [],
            'coursestotal' => 0,
            'truncated' => false,
        ];
    }

    /**
     * Add the figures of a built category.
     *
     * @param \core_course_category $category Category.
     * @param array $data {@see institutional_page::export_for_template()} result.
     * @param array $result Answer without figures.
     * @param string $status Course status filter, '' for every course.
     * @return array
     */
    private static function figures(\core_course_category $category, array $data, array $result, string $status): array {
        global $USER;
        $k = config::min_cohort_size();
        $subtree = rollup::subtree($category, (int) $USER->id);
        if ($subtree !== null) {
            $kpis = rollup::kpis($subtree['total'], $k);
            $result['kpis'] = self::kpis($kpis);
            $result['statuscounts'] = self::status_counts($kpis['counts']);
            $result['coldbymodule'] = self::cold_by_module($kpis['bymod']);
            $result['subcategories'] = array_map(
                fn(array $child): array => self::subcategory($child, rollup::kpis($child['sums'], $k)),
                $subtree['children']
            );
        }
        $status = in_array($status, course_stats::STATUSES, true) ? $status : '';
        $result['statusfilter'] = $status;
        $courses = course_list::page((int) $category->id, $k, 0, self::COURSES, $status);
        $result['courses'] = array_map([self::class, 'course'], $courses['rows']);
        $total = $courses['total'];
        $result['coursestotal'] = $total;
        $result['truncated'] = $total > count($result['courses']);
        if ($result['fewdata']) {
            $result['notices'][] = 'fewdata';
            $result['message'] = (string) $data['fewdatatext'];
        }
        if ($result['truncated']) {
            $result['notices'][] = 'truncated';
        }
        return $result;
    }

    /**
     * The category KPIs; every number null under the minimum group size.
     *
     * @param array|null $kpis {@see rollup::kpis()} result, or null for none.
     * @return array
     */
    private static function kpis(?array $kpis): array {
        $values = $kpis;
        if ($values === null) {
            $values = [];
        }
        $trend = $values['trend'] ?? null;
        return [
            'participationpct' => $values['participation'] ?? null,
            'meanreachpct' => $values['meanreach'] ?? null,
            'noactivitycourses' => (int) ($values['noactivity'] ?? 0),
            'coldactivities' => (int) ($values['cold'] ?? 0),
            'activities' => (int) ($values['cms'] ?? 0),
            'coldpct' => $values['coldpct'] ?? null,
            'trendparticipationpp' => $trend['participation'] ?? null,
            'trendmeanreachpp' => $trend['meanreach'] ?? null,
        ];
    }

    /**
     * Number of courses of each status, in the legend's order.
     *
     * @param array $counts status => courses.
     * @return array[]
     */
    private static function status_counts(array $counts): array {
        $rows = [];
        foreach (course_stats::STATUSES as $status) {
            $label = get_string('inst:status:' . $status, 'local_datacurso_heatmap');
            $courses = (int) ($counts[$status] ?? 0);
            $rows[] = ['status' => $status, 'label' => $label, 'courses' => $courses];
        }
        return $rows;
    }

    /**
     * Activities without reach per activity type.
     *
     * @param array[] $bymod {modname, cms, cold, coldpct} rows.
     * @return array[]
     */
    private static function cold_by_module(array $bymod): array {
        return array_map(fn(array $row): array => [
            'type' => (string) $row['modname'],
            'activities' => (int) $row['cms'],
            'cold' => (int) $row['cold'],
        ], $bymod);
    }

    /**
     * One direct subcategory.
     *
     * @param array $child Subcategory of {@see rollup::subtree()} (id, name).
     * @param array $kpis Its {@see rollup::kpis()}.
     * @return array
     */
    private static function subcategory(array $child, array $kpis): array {
        return [
            'id' => (int) $child['id'],
            'name' => (string) $child['name'],
            'fewdata' => (bool) $kpis['fewdata'],
            'participationpct' => $kpis['participation'],
            'meanreachpct' => $kpis['meanreach'],
            'coldactivities' => (int) $kpis['cold'],
        ];
    }

    /**
     * One course of the category, numbers only when it reaches the minimum group size.
     *
     * @param array $row Course row of {@see course_list::row()}.
     * @return array
     */
    private static function course(array $row): array {
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['fullname'],
            'status' => (string) $row['status'],
            'statuslabel' => (string) $row['statuslabel'],
            'population' => $row['population'],
            'activestudents' => $row['activeusers'],
            'reachpct' => $row['reachpct'],
            'coldactivities' => $row['coldcount'],
        ];
    }
}
