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

use core_reportbuilder\system_report_factory;
use local_datacurso_heatmap\local\config;
use local_datacurso_heatmap\local\empty_state as empty_cause;
use local_datacurso_heatmap\local\heat_scale;
use local_datacurso_heatmap\local\institutional\builder;
use local_datacurso_heatmap\local\institutional\course_list;
use local_datacurso_heatmap\local\institutional\course_stats;
use local_datacurso_heatmap\local\institutional\rollup;
use local_datacurso_heatmap\local\state;
use local_datacurso_heatmap\reportbuilder\local\systemreports\institutional_categories;
use local_datacurso_heatmap\reportbuilder\local\systemreports\institutional_courses;

/**
 * Institutional view page (institutional-view R1-R11): a context line, four summary cards, and
 * the subcategories and courses as Report Builder system reports. This class never computes a
 * course or category: with no catsnap row yet it queues a deduped adhoc build
 * ({@see builder::queue()}) and returns a pending context instead (R9).
 *
 * The summary figures come from one {@see rollup::subtree()} read. The change of each card is
 * written with its base: the comparison only uses the courses with figures in both periods, so
 * when those are fewer than the courses with figures now the card names them and gives both
 * values instead of a bare difference.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class institutional_page implements \renderable, \templatable {
    /** @var string[] Font Awesome icon of each status, shown next to its text. */
    public const STATUS_ICONS = [
        'notracked' => 'fa-ban', 'outofperiod' => 'fa-calendar-xmark', 'nostudents' => 'fa-user-slash',
        'privacy' => 'fa-user-shield', 'fewstudents' => 'fa-user', 'noactivity' => 'fa-circle-pause',
        'active' => 'fa-circle-check',
    ];

    /** @var int[] Choices of the "Rows per page" select of each table (task 3215). */
    public const PER_PAGE_OPTIONS = [10, 20, 50, 100];

    /** @var \core_course_category Category being viewed (id 0 for the site). */
    private \core_course_category $category;

    /** @var int Viewer id. */
    private int $userid;

    /**
     * Constructor.
     *
     * @param \core_course_category $category Category to view (id 0 for the site).
     * @param int $userid Viewer id.
     */
    public function __construct(\core_course_category $category, int $userid) {
        $this->category = $category;
        $this->userid = $userid;
    }

    /**
     * Build the template context for `local_datacurso_heatmap/institutional`, without the two
     * Report Builder tables ({@see self::export_page()} adds them).
     *
     * @param \renderer_base $output Renderer requesting this export (unused, kept for the
     *      {@see \templatable} contract).
     * @return array Template context.
     * @SuppressWarnings("PHPMD.UnusedFormalParameter") // phpcs:ignore moodle.Commenting.ValidTags.Invalid -- signature imposed by \templatable::export_for_template().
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
            'statuses' => self::statuses_context(),
        ];
        if (!config::institutional_enabled()) {
            return $base + ['disabled' => true, 'pending' => false, 'freshnesstext' => '']
                + $this->download_context($categoryid, true);
        }

        rollup::touch_viewed($categoryid);
        $subtree = rollup::subtree($this->category, $this->userid);
        if ($subtree === null) {
            builder::queue($categoryid);
            return $base + [
                'disabled' => false,
                'pending' => true,
                'pendingtext' => get_string('inst:pending', 'local_datacurso_heatmap'),
                'freshnesstext' => get_string('freshnessunknown', 'local_datacurso_heatmap'),
            ] + $this->download_context($categoryid, true);
        }

        $kpis = rollup::kpis($subtree['total'], config::min_cohort_size());
        $freshness = self::freshness_text($subtree['builtat']);
        $haschildren = (bool) $subtree['children'];
        $hascourses = course_list::has_courses($categoryid);
        return $base + [
            'disabled' => false,
            'pending' => false,
            'freshnesstext' => $freshness,
            'periodtext' => self::period_text(),
            'contextline' => self::period_text() . ' · ' . $freshness,
            'fewdata' => $kpis['fewdata'],
            'fewdatatext' => get_string('inst:fewdata', 'local_datacurso_heatmap'),
            'emptystate' => empty_state::context('institutional', empty_cause::for_category($kpis)),
            'kpis' => self::kpis_context($kpis),
            'cards' => institutional_cards::build($kpis, $subtree['total']['last']),
            'changesline' => self::changes_line($kpis),
            'haschildren' => $haschildren,
            'hascourses' => $hascourses,
            'hastables' => $haschildren || $hascourses,
            'perpagesubcategories' => self::per_page_options(institutional_categories::PER_PAGE),
            'perpagecourses' => self::per_page_options(institutional_courses::PER_PAGE),
            'legend' => [
                'legendunit' => get_string('unitlabel:alcance', 'local_datacurso_heatmap'),
                'legendswatches' => heat_scale::legend_swatches('percent'),
            ],
        ] + $this->download_context($categoryid, false);
    }

    /**
     * The whole page context: {@see self::export_for_template()} plus the HTML of the two Report
     * Builder tables, built only when the view has data and the category has subcategories or
     * courses of its own.
     *
     * @param \renderer_base $output Renderer.
     * @return array Template context.
     */
    public function export_page(\renderer_base $output): array {
        $data = $this->export_for_template($output);
        if ($data['disabled'] || $data['pending']) {
            return $data;
        }
        $context = $data['categoryid'] ? \context_coursecat::instance($data['categoryid']) : \context_system::instance();
        $parameters = ['categoryid' => $data['categoryid']];
        $url = new \moodle_url('/local/datacurso_heatmap/institutional.php', array_filter($parameters));
        if ($data['haschildren']) {
            $data['subcategoriesreport'] = self::rebase_links(system_report_factory::create(
                institutional_categories::class,
                $context,
                'local_datacurso_heatmap',
                'institutional',
                0,
                $parameters
            )->output(), $url);
        }
        if ($data['hascourses']) {
            $data['coursesreport'] = self::rebase_links(system_report_factory::create(
                institutional_courses::class,
                $context,
                'local_datacurso_heatmap',
                'institutional',
                0,
                $parameters
            )->output(), $url);
        }
        return $data;
    }

    /**
     * Point the sort and paging links of a Report Builder table to the institutional view. Core
     * gives every system report table the site root as base URL ("/?tsort=..."), so opening such a
     * link in a new tab, or without JavaScript, left the view; the table reads tsort, tdir and page
     * from the request, so the same parameters work on this page. amd/src/institutional_links.js
     * does the same after each table refresh.
     *
     * @param string $html Table HTML.
     * @param \moodle_url $url The institutional view URL of this category.
     * @return string
     */
    public static function rebase_links(string $html, \moodle_url $url): string {
        global $CFG;
        $separator = $url->params() ? '&amp;' : '?';
        $base = $url->out(true) . $separator;
        return str_replace('href="' . $CFG->wwwroot . '/?', 'href="' . $base, $html);
    }

    /**
     * The options of a "Rows per page" select, with the table's default size selected.
     * amd/src/institutional_perpage.js applies the choice through core's dynamic table.
     *
     * @param int $default The table's default rows per page.
     * @return array[] List of ['value' => int, 'selected' => bool].
     */
    private static function per_page_options(int $default): array {
        return array_map(
            fn(int $value): array => ['value' => $value, 'selected' => $value === $default],
            self::PER_PAGE_OPTIONS
        );
    }

    /**
     * The download button: the plugin's Excel and PDF, posted with the session key. Disabled
     * while the view is off or still calculating.
     *
     * @param int $categoryid Category id.
     * @param bool $disabled Whether the button is disabled.
     * @return array{download: array}
     */
    private function download_context(int $categoryid, bool $disabled): array {
        return ['download' => [
            'url' => (new \moodle_url('/local/datacurso_heatmap/institutional_export.php'))->out(false),
            'sesskey' => sesskey(),
            'categoryid' => $categoryid,
            'disabled' => $disabled,
        ]];
    }

    /**
     * "Updated X ago" from the older of the subtree's builtat and the last aggregation
     * ({@see state::data_current_as_of()}), or "unknown" while no aggregation has completed. There
     * is no on-demand refresh here (R9: the page never computes).
     *
     * @param int $builtat Subtree builtat.
     * @return string
     */
    private static function freshness_text(int $builtat): string {
        $asof = $builtat ? state::data_current_as_of($builtat) : 0;
        if (!$asof) {
            return get_string('freshnessunknown', 'local_datacurso_heatmap');
        }
        return get_string('freshnessago', 'local_datacurso_heatmap', format_time(time() - $asof));
    }

    /**
     * "Last 30 days (25 October – 24 November), compared with the previous 30".
     *
     * @return string
     */
    private static function period_text(): string {
        $window = course_list::window();
        $format = get_string('strftimedateshort', 'langconfig');
        return get_string('inst:contextline', 'local_datacurso_heatmap', (object) [
            'from' => userdate($window['start'], $format),
            'to' => userdate($window['end'] - 1, $format),
        ]);
    }

    /**
     * The raw KPI numbers, kept for the AI tool and the tests.
     *
     * @param array $kpis {@see rollup::kpis()} output.
     * @return array
     */
    private static function kpis_context(array $kpis): array {
        return array_intersect_key($kpis, array_flip([
            'fewdata', 'aggregable', 'participation', 'meanreach', 'noactivity', 'cold', 'cms', 'coldpct',
            'entering', 'leaving', 'trend',
        ]));
    }

    /**
     * "2 courses started having data · 0 stopped having data", or '' when neither happened.
     *
     * @param array $kpis {@see rollup::kpis()} output.
     * @return string
     */
    private static function changes_line(array $kpis): string {
        if (!$kpis['entering'] && !$kpis['leaving']) {
            return '';
        }
        return get_string('inst:changes', 'local_datacurso_heatmap', (object) [
            'entering' => $kpis['entering'],
            'leaving' => $kpis['leaving'],
        ]);
    }

    /**
     * Every status, in evaluation order (R2), with its icon, label and explanation.
     *
     * @return array[]
     */
    private static function statuses_context(): array {
        $statuses = [];
        foreach (course_stats::STATUSES as $status) {
            $statuses[] = [
                'status' => $status,
                'icon' => self::STATUS_ICONS[$status],
                'label' => get_string('inst:status:' . $status, 'local_datacurso_heatmap'),
                'help' => get_string('inst:statushelp:' . $status, 'local_datacurso_heatmap'),
            ];
        }
        return $statuses;
    }

    /**
     * A 30-day change in percentage points, signed: "+2.0 percentage points". Public so the
     * cards and the institutional export write the same wording.
     *
     * @param float $points Change in percentage points.
     * @return string
     */
    public static function trend_points(float $points): string {
        return get_string('inst:trendpoints', 'local_datacurso_heatmap', self::signed(format_float(abs($points), 1), $points));
    }

    /**
     * A value with its sign: "+2", "−1" (a real minus sign) or "0".
     *
     * @param string $absolute Formatted absolute value.
     * @param float $value Signed value.
     * @return string
     */
    public static function signed(string $absolute, float $value): string {
        if ($value > 0) {
            return '+' . $absolute;
        }
        return $value < 0 ? '−' . $absolute : $absolute;
    }
}
