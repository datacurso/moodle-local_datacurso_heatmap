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

namespace local_datacurso_heatmap\output;

use local_datacurso_heatmap\local\config;
use local_datacurso_heatmap\local\institutional\builder;
use local_datacurso_heatmap\local\institutional\course_stats;
use local_datacurso_heatmap\local\institutional\rollup;
use local_datacurso_heatmap\local\names;
use local_datacurso_heatmap\local\snapshot;
use local_datacurso_heatmap\local\state;
use local_datacurso_heatmap\local\viewkey;

/**
 * Institutional view page (institutional-view R1-R11): builds the template context for
 * `institutional.mustache` from one {@see rollup::subtree()} read and one paginated own-course
 * query. This class never computes a course or category: with no catsnap row yet it queues a
 * deduped adhoc build ({@see builder::queue()}) and returns a pending context instead (R9).
 *
 * Courses are always ordered by fullname ascending (R8); the only refinement offered is a status
 * filter, matched against the stored payload with a LIKE on its JSON `"status":"..."` marker so no
 * schema change is needed. Both the page's own count query and its row query are bounded by
 * {@see self::PER_PAGE}, so the number of DB reads never depends on how many courses the category
 * (or its subtree) has.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class institutional_page implements \renderable, \templatable {
    /** @var int Own-course rows per page (R8). */
    public const PER_PAGE = 50;

    /** @var string Full snap viewkey of the aggregated 30-day window (builder::KIND . ':last30'). */
    private const COURSE_VIEWKEY = 'inst:last30';

    /** @var \core_course_category Category being viewed (id 0 for the site). */
    private \core_course_category $category;

    /** @var int Viewer id. */
    private int $userid;

    /** @var int Zero-based own-course page. */
    private int $page;

    /** @var string One of {@see course_stats::STATUSES}, or '' for no filter. */
    private string $statusfilter;

    /**
     * Constructor.
     *
     * @param \core_course_category $category Category to view (id 0 for the site).
     * @param int $userid Viewer id.
     * @param int $page Zero-based own-course page (clamped to >= 0).
     * @param string $statusfilter Requested status filter; anything unknown is ignored.
     */
    public function __construct(\core_course_category $category, int $userid, int $page = 0, string $statusfilter = '') {
        $this->category = $category;
        $this->userid = $userid;
        $this->page = max(0, $page);
        $this->statusfilter = in_array($statusfilter, course_stats::STATUSES, true) ? $statusfilter : '';
    }

    /**
     * Build the template context for `local_datacurso_heatmap/institutional`.
     *
     * @param \renderer_base $output Renderer requesting this export (unused, kept for the
     *      {@see \templatable} contract).
     * @return array Template context.
     * @SuppressWarnings("PHPMD.UnusedFormalParameter") // phpcs:ignore moodle.Commenting.ValidTags.Invalid -- firma impuesta por \templatable::export_for_template().
     */
    public function export_for_template(\renderer_base $output): array {
        $categoryid = (int) $this->category->id;
        $base = [
            'categoryid' => $categoryid,
            'categoryname' => $categoryid
                ? $this->category->get_formatted_name(['escape' => false])
                : get_string('inst:title', 'local_datacurso_heatmap'),
            'title' => get_string('inst:title', 'local_datacurso_heatmap'),
            'policy' => get_string('inst:policy', 'local_datacurso_heatmap', config::min_cohort_size()),
            'statusfilter' => $this->statusfilter,
            'page' => $this->page,
        ];
        if (!config::institutional_enabled()) {
            return $base + ['disabled' => true, 'pending' => false]
                + $this->sidebar_context($categoryid, true, false, 0);
        }

        rollup::touch_viewed($categoryid);
        $subtree = rollup::subtree($this->category, $this->userid);
        if ($subtree === null) {
            builder::queue($categoryid);
            return $base + [
                'disabled' => false,
                'pending' => true,
                'pendingtext' => get_string('inst:pending', 'local_datacurso_heatmap'),
            ] + $this->sidebar_context($categoryid, false, true, 0);
        }

        $k = config::min_cohort_size();
        $kpis = rollup::kpis($subtree['total'], $k);
        return $base + [
            'disabled' => false,
            'pending' => false,
            'fewdata' => $kpis['fewdata'],
            'fewdatatext' => get_string('inst:fewdata', 'local_datacurso_heatmap'),
            'kpis' => $this->kpis_context($kpis),
            'haschildren' => (bool) $subtree['children'],
            'children' => $this->children_context($subtree['children'], $k),
        ] + $this->sidebar_context($categoryid, false, false, $subtree['builtat'])
          + $this->courses_context($categoryid, $k);
    }

    /**
     * The right-column context (design: download card directly below the freshness card, above
     * the legend): shown in every state, its own {@see self::freshness_text()} and
     * `exportdisabled` adapting to disabled/pending so the layout itself never shifts. The
     * download buttons live outside `<form id="{{exportformid}}">` (that form only carries the
     * current categoryid/status/page as hidden inputs) and bind to it purely through the HTML
     * `form`/`formaction` attributes, since this page's status filter is a set of plain links, not
     * a form the buttons could sit inside.
     *
     * @param int $categoryid Category id.
     * @param bool $disabled Whether the kill switch is off.
     * @param bool $pending Whether this category has no catsnap row yet.
     * @param int $builtat Subtree builtat (0 when disabled/pending).
     * @return array
     */
    private function sidebar_context(int $categoryid, bool $disabled, bool $pending, int $builtat): array {
        return [
            'freshnesstext' => $this->freshness_text($disabled, $pending, $builtat),
            'legend' => $this->legend_context(),
            'exportformid' => 'institutional-exportform',
            // The buttons post to this URL, so its own query (the session key) is kept.
            'exporturl' => (new \moodle_url(
                '/local/datacurso_heatmap/institutional_export.php',
                ['sesskey' => sesskey()]
            ))->out(false),
            'exportdisabled' => $disabled || $pending,
            'exportcategoryid' => $categoryid,
        ];
    }

    /**
     * The freshness card text: blank while disabled (nothing was ever built for this view to be
     * fresh or stale about), "unknown" while pending or while no aggregation has completed, else
     * "Updated X ago" from the older of the subtree's own builtat and the last aggregation
     * ({@see state::data_current_as_of()}). There is no on-demand refresh here (R9: the page never computes).
     *
     * @param bool $disabled Whether the kill switch is off.
     * @param bool $pending Whether this category has no catsnap row yet.
     * @param int $builtat Subtree builtat (0 when disabled/pending).
     * @return string
     */
    private function freshness_text(bool $disabled, bool $pending, int $builtat): string {
        if ($disabled) {
            return '';
        }
        $asof = $builtat ? state::data_current_as_of($builtat) : 0;
        if ($pending || !$asof) {
            return get_string('freshnessunknown', 'local_datacurso_heatmap');
        }
        return get_string('freshnessago', 'local_datacurso_heatmap', format_time(time() - $asof));
    }

    /**
     * KPI numbers shaped for the template (null numbers render as "pocos datos", R7).
     *
     * @param array $kpis {@see rollup::kpis()} output.
     * @return array
     */
    private function kpis_context(array $kpis): array {
        return [
            'participation' => $kpis['participation'],
            'participationpct' => self::percent_number($kpis['participation']),
            'meanreach' => $kpis['meanreach'],
            'meanreachpct' => self::percent_number($kpis['meanreach']),
            'noactivity' => $kpis['noactivity'],
            'cold' => $kpis['cold'],
            'cms' => $kpis['cms'],
            'coldpct' => $kpis['coldpct'],
            'fewdata' => $kpis['fewdata'],
            'aggregable' => $kpis['aggregable'],
            'entering' => $kpis['entering'],
            'leaving' => $kpis['leaving'],
            'trend' => $kpis['trend'] === null ? null : $kpis['trend'] + [
                'participationtext' => self::trend_points((float) $kpis['trend']['participation']),
                'meanreachtext' => self::trend_points((float) $kpis['trend']['meanreach']),
            ],
        ];
    }

    /**
     * A percentage number with one decimal and the decimal separator of the user's language, like
     * the trend ("66,7" in Spanish, "66.7" in English); null stays null (few data).
     *
     * @param float|null $value Percentage.
     * @return string|null
     */
    private static function percent_number(?float $value): ?string {
        return $value === null ? null : format_float($value, 1);
    }

    /**
     * A 30-day change in percentage points, signed like the compare tab: "+2.0 points", "−9.5 points".
     * Public so the institutional export writes the same wording as the page.
     *
     * @param float $points Change in percentage points.
     * @return string
     */
    public static function trend_points(float $points): string {
        $value = format_float(abs($points), 1);
        $signed = $points > 0 ? '+' . $value : ($points < 0 ? '−' . $value : $value);
        return get_string('inst:trendpoints', 'local_datacurso_heatmap', $signed);
    }

    /**
     * The status legend, in evaluation order (R2), each with its localized label and explanation.
     *
     * @return array[]
     */
    private function legend_context(): array {
        $legend = [];
        foreach (course_stats::STATUSES as $status) {
            $legend[] = [
                'status' => $status,
                'label' => self::status_label($status),
                'help' => get_string('inst:statushelp:' . $status, 'local_datacurso_heatmap'),
            ];
        }
        return $legend;
    }

    /**
     * Direct subcategory rows, each with its own permitted-subtree KPIs and a link (R6).
     *
     * @param array[] $children {@see rollup::subtree()} children.
     * @param int $k k-anonymity floor.
     * @return array[]
     */
    private function children_context(array $children, int $k): array {
        $rows = [];
        foreach ($children as $child) {
            $rows[] = [
                'id' => $child['id'],
                'name' => $child['name'],
                'kpis' => $this->kpis_context(rollup::kpis($child['sums'], $k)),
                'url' => (new \moodle_url(
                    '/local/datacurso_heatmap/institutional.php',
                    ['categoryid' => $child['id']],
                ))->out(false),
            ];
        }
        return $rows;
    }

    /**
     * The category's own courses (never a subtree), paginated and optionally status-filtered.
     * Ordered by fullname ascending only (R8): there is no sort parameter to honour.
     *
     * @param int $categoryid Category id (0 = the site: never contains courses directly).
     * @param int $k k-anonymity floor.
     * @return array {courses, coursescount, pagination, filters}
     */
    private function courses_context(int $categoryid, int $k): array {
        [$rows, $total] = $this->fetch_courses($categoryid, $k);
        return [
            'courses' => $rows,
            'coursescount' => count($rows),
            'pagination' => $this->pagination_context($categoryid, $total),
            'filters' => $this->filters_context($categoryid),
        ];
    }

    /**
     * One bounded count query and one bounded row query: reads never depend on how many courses
     * the category has, only on {@see self::PER_PAGE}.
     *
     * @param int $categoryid Category id.
     * @param int $k k-anonymity floor.
     * @return array{0: array[], 1: int} Course rows and the total matching count.
     */
    private function fetch_courses(int $categoryid, int $k): array {
        global $DB;
        [$where, $params] = $this->courses_where($categoryid);
        $joinsql = 'FROM {course} c
                    LEFT JOIN {local_datacurso_heatmap_snap} s
                           ON s.courseid = c.id AND s.groupid = 0 AND s.viewkey = :viewkey AND s.variant = :variant
                   WHERE ' . $where;
        $total = (int) $DB->count_records_sql("SELECT COUNT(c.id) $joinsql", $params);
        $records = $DB->get_records_sql(
            "SELECT c.id, c.fullname, c.category, c.visible, c.startdate, c.enddate, s.payload $joinsql
             ORDER BY c.fullname ASC",
            $params,
            $this->page * self::PER_PAGE,
            self::PER_PAGE
        );
        $uncomputed = array_filter($records, fn(\stdClass $record): bool => !self::usable_payload($record));
        $withstudents = course_stats::with_students($uncomputed);
        $rows = [];
        foreach ($records as $record) {
            $rows[] = $this->course_row($record, $k, $withstudents);
        }
        return [$rows, $total];
    }

    /**
     * The WHERE clause and params shared by the count and row queries.
     *
     * @param int $categoryid Category id.
     * @return array{0: string, 1: array}
     */
    private function courses_where(int $categoryid): array {
        global $DB;
        $params = [
            'categoryid' => $categoryid,
            'siteid' => SITEID,
            'viewkey' => self::COURSE_VIEWKEY,
            'variant' => \core_date::get_server_timezone_object()->getName(),
        ];
        $where = 'c.category = :categoryid AND c.id <> :siteid';
        if ($this->statusfilter !== '') {
            [$quicksql, $quickparams] = course_stats::quick_status_sql($this->statusfilter, $this->last30_window());
            $where .= ' AND (' . $DB->sql_like('s.payload', ':statuslike') . " OR (s.id IS NULL AND $quicksql))";
            $params['statuslike'] = '%' . $DB->sql_like_escape('"status":"' . $this->statusfilter . '"') . '%';
            $params += $quickparams;
        }
        return [$where, $params];
    }

    /**
     * The site-wide last30 window of the build timezone (the cheap status of a course with no inst row).
     *
     * @return array{start:int,end:int}
     */
    private function last30_window(): array {
        return viewkey::window((object) ['startdate' => 0], 'last30', builder::timezone());
    }

    /**
     * One course-list row. A course without inst rows (never computed: no data in the windows,
     * or tracking off) gets its cheap status ({@see course_stats::quick_payload()}), which carries
     * no number (R3: no course missing its inst rows can ever leak a number).
     *
     * Defence in depth: the row's own population is re-checked against the CURRENT $k here, not
     * just trusted from the status stamped on it at the last nightly build. Without this, raising
     * `mincohortsize` would keep showing numbers for an already-built course whose population now
     * falls under the new floor, until the next nightly rebuild recomputes its status.
     *
     * @param \stdClass $record {id, fullname, category, visible, startdate, enddate, payload}.
     * @param int $k k-anonymity floor.
     * @param array $withstudents Courses of the page with students ({@see course_stats::with_students()}).
     *      Shape: array<int,true>.
     * @return array
     */
    private function course_row(\stdClass $record, int $k, array $withstudents): array {
        $data = self::usable_payload($record)
            ? (json_decode($record->payload, true)['data'] ?? null)
            : course_stats::quick_payload($record, $this->last30_window(), $withstudents);
        $status = is_array($data) && in_array($data['status'] ?? '', course_stats::STATUSES, true)
            ? $data['status'] : 'notracked';
        $aggregable = in_array($status, course_stats::AGGREGABLE, true) && (int) ($data['population'] ?? 0) >= $k;
        return [
            'id' => (int) $record->id,
            'fullname' => names::course($record),
            'status' => $status,
            'statuslabel' => self::status_label($status),
            'aggregable' => $aggregable,
            'population' => $aggregable ? (int) $data['population'] : null,
            'activeusers' => $aggregable ? (int) $data['activeusers'] : null,
            'reachpct' => $aggregable ? $data['reachpct'] : null,
            'reachpcttext' => $aggregable ? self::percent_number((float) $data['reachpct']) : null,
            'coldcount' => $aggregable ? (int) $data['coldcount'] : null,
        ];
    }

    /**
     * Whether a course-list record carries an inst row the page may read. A row built under other
     * consent settings is read as no row (cheap status only): its numbers may include students
     * the gate now leaves out.
     *
     * @param \stdClass $record {payload, ...}.
     * @return bool
     */
    private static function usable_payload(\stdClass $record): bool {
        return $record->payload && snapshot::same_consent($record->payload);
    }

    /**
     * Pagination links, preserving the status filter and dropping to page 1 on any resize.
     *
     * @param int $categoryid Category id.
     * @param int $total Total matching courses.
     * @return array
     */
    private function pagination_context(int $categoryid, int $total): array {
        $totalpages = max(1, (int) ceil($total / self::PER_PAGE));
        $currentpage = min($this->page, $totalpages - 1);
        return [
            'page' => $currentpage + 1,
            'totalpages' => $totalpages,
            'total' => $total,
            'hasprev' => $currentpage > 0,
            'hasnext' => $currentpage + 1 < $totalpages,
            'prevurl' => $this->page_url($categoryid, max(0, $currentpage - 1)),
            'nexturl' => $this->page_url($categoryid, $currentpage + 1),
        ];
    }

    /**
     * The status-filter options, each linking back to page 1 (a filter change is not a page turn).
     *
     * @param int $categoryid Category id.
     * @return array{label: string, options: array[]}
     */
    private function filters_context(int $categoryid): array {
        $options = [[
            'value' => '',
            'label' => get_string('inst:filter:all', 'local_datacurso_heatmap'),
            'active' => $this->statusfilter === '',
            'url' => $this->filter_url($categoryid, ''),
        ]];
        foreach (course_stats::STATUSES as $status) {
            $options[] = [
                'value' => $status,
                'label' => self::status_label($status),
                'active' => $this->statusfilter === $status,
                'url' => $this->filter_url($categoryid, $status),
            ];
        }
        return ['label' => get_string('inst:filter:label', 'local_datacurso_heatmap'), 'options' => $options];
    }

    /**
     * The URL of another own-course page, keeping the current status filter.
     *
     * @param int $categoryid Category id.
     * @param int $page Zero-based target page.
     * @return string
     */
    private function page_url(int $categoryid, int $page): string {
        return (new \moodle_url('/local/datacurso_heatmap/institutional.php', array_filter([
            'categoryid' => $categoryid,
            'page' => $page,
            'status' => $this->statusfilter,
        ])))->out(false);
    }

    /**
     * The URL that applies a status filter, always back on page 1.
     *
     * @param int $categoryid Category id.
     * @param string $status Status id, or '' to clear the filter.
     * @return string
     */
    private function filter_url(int $categoryid, string $status): string {
        return (new \moodle_url('/local/datacurso_heatmap/institutional.php', array_filter([
            'categoryid' => $categoryid,
            'status' => $status,
        ])))->out(false);
    }

    /**
     * The localized label of one status id.
     *
     * @param string $status One of {@see course_stats::STATUSES}.
     * @return string
     */
    private static function status_label(string $status): string {
        return get_string('inst:status:' . $status, 'local_datacurso_heatmap');
    }
}
