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

use local_datacurso_heatmap\local\consent;
use local_datacurso_heatmap\local\institutional\builder;
use local_datacurso_heatmap\local\institutional\course_list;
use local_datacurso_heatmap\local\institutional\course_stats;
use local_datacurso_heatmap\local\institutional\rollup;
use local_datacurso_heatmap\local\snapshot;
use local_datacurso_heatmap\local\state;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/consent_fixtures.php');

/**
 * The institutional view page (institutional-view R1, R6, R8, R9): capability/kill-switch gating,
 * the first-view pending state, own-course pagination and filtering, and the O(1) read guarantee
 * (a page's cost never depends on how many courses the category has).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\output\institutional_page
 * @covers \local_datacurso_heatmap\local\institutional\course_list
 */
final class institutional_page_test extends \advanced_testcase {
    use \local_datacurso_heatmap\consent_fixtures;

    /** @var string Capability under test. */
    private const CAP = 'local/datacurso_heatmap:viewinstitutional';

    /**
     * institutional.php source.
     */
    private function controller_source(): string {
        return file_get_contents(__DIR__ . '/../../institutional.php');
    }

    /**
     * R8: there is no `sort` param anywhere in the controller; paging and the status filter belong
     * to the Report Builder tables, which only sort by name.
     */
    public function test_controller_reads_no_sort_param(): void {
        $source = $this->controller_source();
        preg_match_all('/\b(?:optional|required)_param(?:_array)?\(\s*\'([a-z0-9_]+)\'/', $source, $matches);
        $this->assertEqualsCanonicalizing(['categoryid'], array_values(array_unique($matches[1])));
    }

    /**
     * The controller stays a thin gate: everything else lives in institutional_page.
     */
    public function test_controller_is_thin(): void {
        $this->assertLessThan(120, substr_count($this->controller_source(), "\n"));
    }

    /**
     * hm45 bench regression (29-sep-2026): institutional.php used to call
     * export_for_template($OUTPUT) BEFORE $OUTPUT->header(), when $OUTPUT is still core's
     * bootstrap_renderer proxy -- not a renderer_base -- so the type-hinted parameter threw a
     * TypeError on every real HTTP request (PHPUnit never caught it: $OUTPUT is already a real
     * renderer by the time any test runs). This simulates the controller's own fix: fetch the
     * plugin's own renderer via $PAGE->get_renderer(), the same way institutional.php and
     * view.php both do, and confirm export_for_template() actually accepts it.
     */
    public function test_export_for_template_accepts_the_controllers_own_renderer(): void {
        global $PAGE;
        $this->resetAfterTest();
        $category = $this->getDataGenerator()->create_category();

        $renderer = $PAGE->get_renderer('local_datacurso_heatmap');
        $this->assertInstanceOf(\renderer_base::class, $renderer);

        $data = (new institutional_page(\core_course_category::get((int) $category->id), 2))
            ->export_for_template($renderer);
        $this->assertIsArray($data);

        $this->assertStringContainsString(
            "get_renderer('local_datacurso_heatmap')",
            $this->controller_source(),
            'institutional.php must fetch its own renderer, never pass $OUTPUT before header().'
        );
    }

    /**
     * A course/category's fullname query is always ORDER BY fullname ASC in the page and in the
     * course list: a static guard against a future numeric-sort regression (R8).
     */
    public function test_page_class_never_orders_by_anything_but_fullname(): void {
        foreach (['classes/output/institutional_page.php', 'classes/local/institutional/course_list.php'] as $file) {
            $source = file_get_contents(__DIR__ . '/../../' . $file);
            preg_match_all('/ORDER BY\s+([^\s]+(?:\s+[^\s]+)?)/i', $source, $matches);
            foreach ($matches[1] as $orderby) {
                $this->assertStringContainsString('fullname', strtolower($orderby), $file);
            }
        }
    }

    /**
     * Scenario "kill switch": disabled means the page shows the disabled context, before any
     * subtree read (no adhoc queued, no numbers).
     *
     * Case: MDL-INT-033.
     */
    public function test_disabled_context_when_institutional_off(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('institutionalenabled', 0, 'local_datacurso_heatmap');
        $category = $this->getDataGenerator()->create_category();
        $this->setAdminUser();

        $data = (new institutional_page(\core_course_category::get((int) $category->id), 2))
            ->export_for_template($this->renderer());

        $this->assertTrue($data['disabled']);
        $this->assertArrayNotHasKey('kpis', $data);
        $this->assertSame(0, $DB->count_records('task_adhoc'));
    }

    /**
     * Scenario "first view": ten page renders of the same never-built category leave exactly one
     * deduped adhoc, and every one of them reports pending (R9: the page never computes).
     *
     * Case: MDL-INT-034.
     * Case: MDL-E2E-010.
     */
    public function test_pending_on_first_view_dedupes_the_adhoc(): void {
        global $DB;
        $this->resetAfterTest();
        $category = $this->getDataGenerator()->create_category();
        $this->setAdminUser();

        for ($i = 0; $i < 10; $i++) {
            $data = (new institutional_page(\core_course_category::get((int) $category->id), 2))
                ->export_for_template($this->renderer());
            $this->assertTrue($data['pending']);
        }

        $this->assertSame(
            1,
            $DB->count_records('task_adhoc', ['classname' => '\\local_datacurso_heatmap\\task\\institutional_build_adhoc'])
        );
    }

    /**
     * R8: own courses are paginated at 50, ordered by fullname, regardless of a requested sort.
     *
     * Case: MDL-INT-033.
     */
    public function test_own_courses_are_paginated_at_fifty(): void {
        $this->resetAfterTest();
        $category = $this->getDataGenerator()->create_category();
        $this->seed_courses((int) $category->id, 60);
        $this->setAdminUser();

        $first = $this->courses((int) $category->id, 0);
        $this->assertCount(50, $first['rows']);
        $this->assertSame(60, $first['total']);
        $names = array_column($first['rows'], 'fullname');
        $sorted = $names;
        sort($sorted, SORT_STRING);
        $this->assertSame($sorted, $names, 'Courses must be fullname ASC.');

        $second = $this->courses((int) $category->id, 1);
        $this->assertCount(10, $second['rows']);
    }

    /**
     * A status filter narrows the own-course list without touching the total page size guarantee.
     *
     * Case: MDL-INT-033.
     * Case: MDL-E2E-010.
     */
    public function test_status_filter_narrows_the_course_list(): void {
        $this->resetAfterTest();
        $category = $this->getDataGenerator()->create_category();
        $this->seed_course((int) $category->id, 'active', 20, 10);
        $this->seed_course((int) $category->id, 'privacy');
        rollup::fold_category((int) $category->id, \core_date::get_server_timezone_object());
        $this->setAdminUser();

        $data = $this->courses((int) $category->id, 0, 'privacy');

        $this->assertCount(1, $data['rows']);
        $this->assertSame('privacy', $data['rows'][0]['status']);
    }

    /**
     * A course never computed (no data in the windows) shows a cheap status instead of the old
     * "Not tracked" default, and the status filter finds it (R03). As the legend defines it, a
     * tracked course without enrolled students is "No students", not "No activity".
     *
     * Case: MDL-UNIT-036.
     */
    public function test_course_without_inst_rows_shows_its_cheap_status(): void {
        $this->resetAfterTest();
        // One student reaches a floor of one: the enrolled course reads "No activity", not "Few students".
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        $category = $this->getDataGenerator()->create_category();
        $this->seed_course((int) $category->id, 'active', 20, 10);
        $this->getDataGenerator()->create_course(['category' => $category->id, 'fullname' => 'Zz empty']);
        $enrolled = $this->getDataGenerator()->create_course(['category' => $category->id, 'fullname' => 'Zz enrolled']);
        $this->getDataGenerator()->create_and_enrol($enrolled, 'student');
        $this->getDataGenerator()->create_course(['category' => $category->id, 'fullname' => 'Zz hidden', 'visible' => 0]);
        rollup::fold_category((int) $category->id, \core_date::get_server_timezone_object());
        $this->setAdminUser();
        $categoryid = (int) $category->id;

        $all = $this->courses($categoryid);
        $statuses = array_column($all['rows'], 'status', 'fullname');
        $this->assertSame('nostudents', $statuses['Zz empty']);
        $this->assertSame('noactivity', $statuses['Zz enrolled']);
        $this->assertSame('outofperiod', $statuses['Zz hidden']);
        $this->assertNull($all['rows'][1]['population']);

        $filtered = $this->courses($categoryid, 0, 'nostudents');
        $this->assertSame(['Zz empty'], array_column($filtered['rows'], 'fullname'));
        $filtered = $this->courses($categoryid, 0, 'noactivity');
        $this->assertSame(['Zz enrolled'], array_column($filtered['rows'], 'fullname'));
        $filtered = $this->courses($categoryid, 0, 'outofperiod');
        $this->assertSame(['Zz hidden'], array_column($filtered['rows'], 'fullname'));
    }

    /**
     * When every course with figures has figures in both periods, the change reads in signed
     * percentage points against the previous 30 days, like the rest of the plugin.
     *
     * Case: MDL-UNIT-037.
     */
    public function test_trend_with_the_same_base_reads_in_percentage_points(): void {
        $this->resetAfterTest();
        $category = $this->getDataGenerator()->create_category();
        $this->seed_trend_course((int) $category->id, ['population' => 10, 'activeusers' => 6, 'reachpct' => 48.0]);
        rollup::fold_category((int) $category->id, \core_date::get_server_timezone_object());
        $this->setAdminUser();

        $cards = $this->cards((int) $category->id);

        $points = get_string('inst:trendpoints', 'local_datacurso_heatmap', '−' . format_float(10.0, 1));
        $this->assertSame(get_string('inst:trend:same', 'local_datacurso_heatmap', $points), $cards['participation']['change']);
        $up = get_string('inst:trendpoints', 'local_datacurso_heatmap', '+' . format_float(2.0, 1));
        $this->assertSame(get_string('inst:trend:same', 'local_datacurso_heatmap', $up), $cards['meanreach']['change']);
        $this->assertSame('down', $cards['participation']['direction']);
        $this->assertSame('up', $cards['meanreach']['direction']);
    }

    /**
     * When only some courses have figures in both periods, the change says its base and its two
     * values, so "−92.9" never sits next to a figure of another base without explanation.
     *
     * Case: MDL-UNIT-037.
     */
    public function test_trend_with_another_base_names_its_courses_and_both_values(): void {
        $this->resetAfterTest();
        $category = $this->getDataGenerator()->create_category();
        $this->seed_trend_course((int) $category->id, ['population' => 10, 'activeusers' => 6, 'reachpct' => 48.0]);
        // A second course with figures only in the last 30 days: it is outside the comparison.
        $this->seed_trend_course((int) $category->id, null);
        rollup::fold_category((int) $category->id, \core_date::get_server_timezone_object());
        $this->setAdminUser();

        $cards = $this->cards((int) $category->id);

        $percent = fn(float $value): string => \local_datacurso_heatmap\local\percent::format($value, 1);
        $expected = get_string('inst:trend:base', 'local_datacurso_heatmap', (object) [
            'courses' => 1,
            'total' => 2,
            'prev' => $percent(60.0),
            'last' => $percent(50.0),
            'change' => get_string('inst:trendpoints', 'local_datacurso_heatmap', '−' . format_float(10.0, 1)),
        ]);
        $this->assertSame($expected, $cards['participation']['change']);
        $this->assertStringContainsString('1', $cards['participation']['change']);
    }

    /**
     * Without comparable courses the card says there is no comparison instead of a bare number.
     */
    public function test_trend_without_comparable_courses_says_so(): void {
        $this->resetAfterTest();
        $category = $this->getDataGenerator()->create_category();
        $this->seed_trend_course((int) $category->id, null);
        rollup::fold_category((int) $category->id, \core_date::get_server_timezone_object());
        $this->setAdminUser();

        $cards = $this->cards((int) $category->id);

        $this->assertSame(get_string('inst:trend:none', 'local_datacurso_heatmap'), $cards['participation']['change']);
        $this->assertSame('none', $cards['participation']['direction']);
    }

    /**
     * The four cards: participation with its enrolments, mean reach with its heat bucket (the
     * only coloured card), courses with no activity and cold activities with their totals.
     */
    public function test_cards_carry_their_context_and_only_reach_has_a_colour(): void {
        $this->resetAfterTest();
        $category = $this->getDataGenerator()->create_category();
        $this->seed_course((int) $category->id, 'active', 20, 10);
        rollup::fold_category((int) $category->id, \core_date::get_server_timezone_object());
        $this->setAdminUser();

        $cards = $this->cards((int) $category->id);

        $this->assertSame(['participation', 'meanreach', 'noactivity', 'cold'], array_keys($cards));
        $this->assertSame(
            get_string('inst:card:participation:sub', 'local_datacurso_heatmap', (object) ['active' => 10, 'pop' => 20]),
            $cards['participation']['sub']
        );
        $this->assertSame(\local_datacurso_heatmap\local\heat_scale::bucket('alcance', 50.0), $cards['meanreach']['bar']['bucket']);
        foreach (['participation', 'noactivity', 'cold'] as $region) {
            $this->assertNull($cards[$region]['bar'], $region);
        }
    }

    /**
     * Under the minimum group size every card says "too little data" and shows no figure.
     */
    public function test_cards_show_no_figure_with_too_little_data(): void {
        $this->resetAfterTest();
        $category = $this->getDataGenerator()->create_category();
        $this->seed_course((int) $category->id, 'active', 20, 10);
        rollup::fold_category((int) $category->id, \core_date::get_server_timezone_object());
        $this->setAdminUser();
        set_config('mincohortsize', 50, 'local_datacurso_heatmap');

        $data = (new institutional_page(\core_course_category::get((int) $category->id), 2))
            ->export_for_template($this->renderer());

        $this->assertTrue($data['fewdata']);
        foreach ($data['cards'] as $card) {
            $this->assertNull($card['value'], $card['region']);
            $this->assertTrue($card['fewdata'], $card['region']);
        }
    }

    /**
     * The page has no right column: the freshness goes into the context line under the title,
     * the downloads into one "Download" button, the statuses into the collapsible policy.
     */
    public function test_page_has_no_right_column(): void {
        $this->resetAfterTest();
        $category = $this->getDataGenerator()->create_category();
        $this->seed_course((int) $category->id, 'active', 20, 10);
        rollup::fold_category((int) $category->id, \core_date::get_server_timezone_object());
        $this->setAdminUser();
        state::set('lastrun', time() - (3 * DAYSECS));

        $data = (new institutional_page(\core_course_category::get((int) $category->id), 2))
            ->export_for_template($this->renderer());
        $html = $this->renderer()->render_from_template('local_datacurso_heatmap/institutional', $data);

        $this->assertArrayNotHasKey('courses', $data);
        $this->assertArrayNotHasKey('children', $data);
        $this->assertStringContainsString('3 days', $data['contextline']);
        $this->assertFalse($data['download']['disabled']);
        $this->assertStringNotContainsString('institutional-sidebar', $html);
        $this->assertStringContainsString('<details', $html);
        $this->assertStringContainsString('data-region="institutional-download"', $html);
    }

    /**
     * A category whose totals are under the minimum group size still lists its subcategories:
     * otherwise their courses can only be reached by typing the URL.
     *
     * Case: MDL-INT-033.
     */
    public function test_few_data_category_still_links_its_subcategories(): void {
        global $PAGE;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $parent = $generator->create_category(['name' => 'Parent few']);
        $child = $generator->create_category(['name' => 'Child few', 'parent' => $parent->id]);
        $generator->create_course(['category' => $parent->id]);
        $generator->create_course(['category' => $child->id]);
        $tz = \core_date::get_server_timezone_object();
        rollup::fold_category((int) $child->id, $tz);
        rollup::fold_category((int) $parent->id, $tz);
        $this->setAdminUser();

        $page = new institutional_page(\core_course_category::get((int) $parent->id), 2);
        $data = $page->export_for_template($this->renderer());
        $this->assertTrue($data['fewdata']);
        $this->assertTrue($data['haschildren']);

        $html = $PAGE->get_renderer('local_datacurso_heatmap')
            ->render_from_template('local_datacurso_heatmap/institutional', $page->export_page($this->renderer()));
        $this->assertStringContainsString('categoryid=' . $child->id, $html);
        $this->assertStringContainsString('Child few', $html);
    }

    /**
     * Task 3215: the colour legend sits above the first table, so the view says there is a table
     * (subcategories or courses of its own) and leaves the legend out when there is none.
     */
    public function test_has_tables_with_subcategories_or_own_courses_only(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $tz = \core_date::get_server_timezone_object();
        $withcourses = $generator->create_category(['name' => 'With courses']);
        $this->seed_course((int) $withcourses->id, 'active', 20, 10);
        $parent = $generator->create_category(['name' => 'Only children']);
        $child = $generator->create_category(['name' => 'Child', 'parent' => $parent->id]);
        $this->seed_course((int) $child->id, 'active', 20, 10);
        $empty = $generator->create_category(['name' => 'Empty']);
        foreach ([$withcourses, $child, $parent, $empty] as $category) {
            rollup::fold_category((int) $category->id, $tz);
        }
        $this->setAdminUser();
        $export = fn(\core_course_category $category): array =>
            (new institutional_page(\core_course_category::get((int) $category->id), 2))->export_for_template($this->renderer());

        $this->assertTrue($export($withcourses)['hastables']);
        $this->assertTrue($export($parent)['hastables']);
        $data = $export($empty);
        $this->assertFalse($data['pending']);
        $this->assertFalse($data['hastables']);
        $html = $this->renderer()->render_from_template('local_datacurso_heatmap/institutional', $data);
        $this->assertStringNotContainsString('data-region="institutional-legend"', $html);
    }

    /**
     * Task 3215: each table has a "Rows per page" choice of 10, 20, 50 and 100, with the report's
     * own default selected (20 for subcategories, 50 for courses), and the legend comes first.
     */
    public function test_each_table_offers_rows_per_page_and_the_legend_comes_first(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $tz = \core_date::get_server_timezone_object();
        $parent = $generator->create_category(['name' => 'Parent rows']);
        $child = $generator->create_category(['name' => 'Child rows', 'parent' => $parent->id]);
        $this->seed_course((int) $parent->id, 'active', 20, 10);
        $this->seed_course((int) $child->id, 'active', 20, 10);
        rollup::fold_category((int) $child->id, $tz);
        rollup::fold_category((int) $parent->id, $tz);
        $this->setAdminUser();

        $page = new institutional_page(\core_course_category::get((int) $parent->id), 2);
        $data = $page->export_for_template($this->renderer());

        $this->assertSame([10, 20, 50, 100], institutional_page::PER_PAGE_OPTIONS);
        $expected = fn(int $default): array => array_map(
            fn(int $value): array => ['value' => $value, 'selected' => $value === $default],
            institutional_page::PER_PAGE_OPTIONS
        );
        $this->assertSame($expected(20), $data['perpagesubcategories']);
        $this->assertSame($expected(50), $data['perpagecourses']);

        $html = $this->renderer()
            ->render_from_template('local_datacurso_heatmap/institutional', $page->export_page($this->renderer()));
        $this->assertSame(2, substr_count($html, 'data-action="local_datacurso_heatmap-perpage"'));
        $this->assertStringContainsString('id="institutional-perpage-subcategories"', $html);
        $this->assertStringContainsString('id="institutional-perpage-courses"', $html);
        $legend = strpos($html, 'data-region="institutional-legend"');
        $this->assertNotFalse($legend);
        $this->assertLessThan(strpos($html, 'data-region="institutional-subcategories"'), $legend);
    }

    /**
     * Sort and paging links of the Report Builder tables stay on the institutional view of the
     * same category: core gives every system report the site root as base URL.
     */
    public function test_table_links_point_to_the_institutional_view(): void {
        global $CFG;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $parent = $generator->create_category(['name' => 'Parent links']);
        $child = $generator->create_category(['name' => 'Child links', 'parent' => $parent->id]);
        $this->seed_course((int) $parent->id, 'active');
        $this->seed_course((int) $child->id, 'active');
        $tz = \core_date::get_server_timezone_object();
        rollup::fold_category((int) $child->id, $tz);
        rollup::fold_category((int) $parent->id, $tz);
        $this->setAdminUser();

        $data = (new institutional_page(\core_course_category::get((int) $parent->id), 2))->export_page($this->renderer());

        $base = $CFG->wwwroot . '/local/datacurso_heatmap/institutional.php?categoryid=' . $parent->id . '&amp;';
        foreach (['subcategoriesreport', 'coursesreport'] as $key) {
            $this->assertStringContainsString('href="' . $base . 'tsort=', $data[$key], $key);
            $this->assertStringNotContainsString('href="' . $CFG->wwwroot . '/?', $data[$key], $key);
        }
    }

    /**
     * The rewrite keeps every other link and parameter of the table untouched.
     */
    public function test_rebase_links_only_touches_root_links(): void {
        global $CFG;
        $url = new \moodle_url('/local/datacurso_heatmap/institutional.php', ['categoryid' => 7]);
        $html = '<a href="' . $CFG->wwwroot . '/?tsort=c1_name&amp;tdir=3">x</a>'
            . '<a href="' . $CFG->wwwroot . '/?page=1">y</a>'
            . '<a href="' . $CFG->wwwroot . '/course/view.php?id=2">z</a>';
        $out = institutional_page::rebase_links($html, $url);
        $base = $CFG->wwwroot . '/local/datacurso_heatmap/institutional.php?categoryid=7&amp;';
        $this->assertStringContainsString('href="' . $base . 'tsort=c1_name&amp;tdir=3"', $out);
        $this->assertStringContainsString('href="' . $base . 'page=1"', $out);
        $this->assertStringContainsString('href="' . $CFG->wwwroot . '/course/view.php?id=2"', $out);
        $site = institutional_page::rebase_links(
            '<a href="' . $CFG->wwwroot . '/?page=2">',
            new \moodle_url('/local/datacurso_heatmap/institutional.php')
        );
        $this->assertStringContainsString('href="' . $CFG->wwwroot . '/local/datacurso_heatmap/institutional.php?page=2"', $site);
    }

    /**
     * H23: the policy note names the current k, the cold KPI carries its activity total, and every
     * legend status comes with its explanation.
     *
     * Case: MDL-INT-057.
     */
    public function test_texts_context_is_complete(): void {
        $this->resetAfterTest();
        set_config('mincohortsize', 7, 'local_datacurso_heatmap');
        $category = $this->getDataGenerator()->create_category();
        $this->seed_course((int) $category->id, 'active', 20, 10);
        rollup::fold_category((int) $category->id, \core_date::get_server_timezone_object());
        $this->setAdminUser();

        $data = (new institutional_page(\core_course_category::get((int) $category->id), 2))
            ->export_for_template($this->renderer());

        $this->assertStringContainsString('7', $data['policy']);
        $this->assertSame(4, $data['kpis']['cms']);
        $this->assertCount(count(course_stats::STATUSES), $data['statuses']);
        foreach ($data['statuses'] as $item) {
            $this->assertNotEmpty($item['help'], $item['status']);
        }
    }

    /**
     * Defence in depth (QA finding): a course's own population is re-checked against the CURRENT
     * k at render time, not just the status stored on it at the last nightly build. A manager
     * raising min_cohort_size after the build must not keep seeing numbers for a course whose
     * population now falls under the new k -- on the page's own own-course table, same as the
     * export ({@see \local_datacurso_heatmap\local\export\institutional_exporter_test::test_courses_section_suppresses_a_course_under_the_current_k()}).
     *
     * Case: MDL-UNIT-036.
     */
    public function test_own_courses_suppress_a_course_under_the_current_k(): void {
        $this->resetAfterTest();
        $category = $this->getDataGenerator()->create_category();
        // Built while k was 5 (population 7 >= 5, so status was "active" and it entered the sums).
        $this->seed_course((int) $category->id, 'active', 7, 5);
        rollup::fold_category((int) $category->id, \core_date::get_server_timezone_object());
        $this->setAdminUser();

        // The manager raises the floor above this course's own population.
        set_config('mincohortsize', 10, 'local_datacurso_heatmap');

        $data = $this->courses((int) $category->id);

        $this->assertCount(1, $data['rows']);
        $row = $data['rows'][0];
        $this->assertFalse(
            $row['aggregable'],
            'population < current k must suppress the row even though its stored status is aggregable',
        );
        $this->assertNull($row['population']);
        $this->assertNull($row['activeusers']);
        $this->assertNull($row['reachpct']);
        $this->assertNull($row['coldcount']);
    }

    /**
     * A course row built under other consent settings never shows its numbers on the own-course
     * table, even once the category itself is rebuilt: the course is listed by its cheap status
     * until it is computed again, so no figure includes students the gate now leaves out.
     *
     * Case: MDL-INT-013.
     * Case: MDL-UNIT-036.
     */
    public function test_own_courses_hide_a_course_built_under_other_consent_settings(): void {
        $this->resetAfterTest();
        $category = $this->getDataGenerator()->create_category();
        $this->seed_course((int) $category->id, 'active', 20, 10);
        $this->enable_consent('required', (int) $this->create_consent_policy()->get('policyid'));
        rollup::fold_category((int) $category->id, \core_date::get_server_timezone_object());
        $this->setAdminUser();

        $data = $this->courses((int) $category->id);
        consent::reset_cache();

        $this->assertCount(1, $data['rows']);
        $row = $data['rows'][0];
        $this->assertFalse($row['aggregable']);
        $this->assertNull($row['population']);
        $this->assertNull($row['activeusers']);
        $this->assertNull($row['reachpct']);
    }

    /**
     * R9/perf: the number of DB reads a page render costs never depends on how many courses the
     * category has, only on the fixed page size.
     *
     * Both categories are seeded past one page of 50 and read at page 0, so
     * both renders return exactly 50 course rows: a small-vs-big category with an *equal* number
     * of rendered rows is what actually isolates "reads don't scale with total category size" from
     * the one-time DB cost of rendering a course row at all (format_string()/get_string() warm
     * their caches on first use, a fixed cost paid once per process, not per category or per row).
     * Comparing a category whose requested page happens to be empty against one whose page is not
     * would conflate that warm-up cost with the invariant under test.
     */
    public function test_reads_are_the_same_for_sixty_and_two_hundred_courses(): void {
        global $DB;
        $this->resetAfterTest();
        $warmup = $this->getDataGenerator()->create_category();
        $small = $this->getDataGenerator()->create_category();
        $big = $this->getDataGenerator()->create_category();
        $this->seed_courses((int) $warmup->id, 1);
        $this->seed_courses((int) $small->id, 60);
        $this->seed_courses((int) $big->id, 200);
        $this->setAdminUser();

        // Warm up the process-wide, one-time caches (format_string filters, lang strings) that a
        // real site would already have warm long before an admin opens either page, on a THIRD,
        // otherwise-unused category: warming small or big itself would also cache that specific
        // category's own context/record, which is a separate, category-identity-bound saving this
        // test must not conflate with the size-independence guarantee under test.
        $this->courses((int) $warmup->id);

        $before = $DB->perf_get_reads();
        $this->courses((int) $small->id);
        $smallreads = $DB->perf_get_reads() - $before;

        $before = $DB->perf_get_reads();
        $this->courses((int) $big->id);
        $bigreads = $DB->perf_get_reads() - $before;

        $this->assertSame($smallreads, $bigreads);
    }

    /**
     * Cap matrix (R1): a manager holding the capability in the category context is allowed, an
     * editingteacher assigned the same context is not. Skipped before release: the capability
     * lands in db/access.php only with the 0.10.0 commit, so has_capability() would otherwise
     * always be false regardless of role.
     *
     * Case: MDL-INT-033.
     * Case: MDL-INT-038.
     */
    public function test_capability_matrix_manager_allowed_teacher_denied(): void {
        global $DB;
        $this->resetAfterTest();
        $category = $this->getDataGenerator()->create_category();
        $context = \context_coursecat::instance($category->id);

        $manager = $this->getDataGenerator()->create_user();
        $managerroleid = (int) $DB->get_field('role', 'id', ['shortname' => 'manager']);
        role_assign($managerroleid, $manager->id, $context);
        $this->assertTrue(has_capability(self::CAP, $context, $manager));

        $teacher = $this->getDataGenerator()->create_user();
        $teacherroleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        role_assign($teacherroleid, $teacher->id, $context);
        $this->assertFalse(has_capability(self::CAP, $context, $teacher));
    }

    /**
     * Seed $count minimal courses directly in a category with fresh inst rows, then fold the
     * category once. Avoids per-course builder computation; only the read path is under test.
     *
     * @param int $categoryid Category id.
     * @param int $count Number of courses to create.
     * @return void
     */
    private function seed_courses(int $categoryid, int $count): void {
        for ($i = 0; $i < $count; $i++) {
            $this->seed_course($categoryid, $i % 3 === 0 ? 'noactivity' : 'active', 10 + $i, 5);
        }
        rollup::fold_category($categoryid, \core_date::get_server_timezone_object());
    }

    /**
     * Create one course with both inst rows persisted for the given status.
     *
     * @param int $categoryid Category id.
     * @param string $status One of {@see course_stats::STATUSES}.
     * @param int $population Trackable population (aggregable statuses only).
     * @param int $active Active users (aggregable statuses only).
     * @return \stdClass Created course.
     */
    private function seed_course(int $categoryid, string $status, int $population = 10, int $active = 5): \stdClass {
        $course = $this->getDataGenerator()->create_course(['category' => $categoryid]);
        $payload = in_array($status, course_stats::AGGREGABLE, true)
            ? [
                'status' => $status, 'population' => $population, 'activeusers' => $active,
                'reachpct' => round($active / $population * 100, 1), 'trackablecms' => 4, 'coldcount' => 0,
                'cold' => [], 'bymod' => [],
            ]
            : ['status' => $status];
        $tz = \core_date::get_server_timezone_object();
        foreach (['inst:last30', 'inst:prev30'] as $key) {
            snapshot::persist((int) $course->id, 0, $key, $tz->getName(), 0, 1, 0, 0, 'x', $payload);
        }
        return $course;
    }

    /**
     * The freshness card follows the last aggregation when the category was built after it.
     *
     * Case: MDL-INT-034.
     */
    public function test_freshness_follows_an_old_aggregation(): void {
        $this->resetAfterTest();
        $category = $this->getDataGenerator()->create_category();
        $this->seed_course((int) $category->id, 'active');
        rollup::fold_category((int) $category->id, \core_date::get_server_timezone_object());
        $this->setAdminUser();
        state::set('lastrun', time() - (3 * DAYSECS));

        $data = (new institutional_page(\core_course_category::get((int) $category->id), 2))
            ->export_for_template($this->renderer());

        $this->assertStringContainsString('3 days', $data['freshnesstext']);
    }

    /**
     * With no aggregation recorded the card says the freshness is unknown.
     */
    public function test_freshness_is_unknown_without_a_recorded_aggregation(): void {
        $this->resetAfterTest();
        $category = $this->getDataGenerator()->create_category();
        $this->seed_course((int) $category->id, 'active');
        rollup::fold_category((int) $category->id, \core_date::get_server_timezone_object());
        $this->setAdminUser();

        $data = (new institutional_page(\core_course_category::get((int) $category->id), 2))
            ->export_for_template($this->renderer());

        $this->assertSame(get_string('freshnessunknown', 'local_datacurso_heatmap'), $data['freshnesstext']);
    }

    /**
     * One page of 50 own courses of a category, at the current minimum group size.
     *
     * @param int $categoryid Category id.
     * @param int $page Zero-based page.
     * @param string $status Status filter, or ''.
     * @return array{rows: array[], total: int}
     */
    private function courses(int $categoryid, int $page = 0, string $status = ''): array {
        return course_list::page($categoryid, \local_datacurso_heatmap\local\config::min_cohort_size(), $page, 50, $status);
    }

    /**
     * The four cards of a built category, keyed by region.
     *
     * @param int $categoryid Category id.
     * @return array[]
     */
    private function cards(int $categoryid): array {
        $data = (new institutional_page(\core_course_category::get($categoryid), 2))->export_for_template($this->renderer());
        return array_column($data['cards'], null, 'region');
    }

    /**
     * One course with 5 of 10 active enrolments and 50 % reach in the last 30 days, and the given
     * figures in the 30 days before (null: no figures then, the course was out of period).
     *
     * @param int $categoryid Category id.
     * @param array|null $previous population, activeusers and reachpct of the previous window.
     * @return void
     */
    private function seed_trend_course(int $categoryid, ?array $previous): void {
        $course = $this->getDataGenerator()->create_course(['category' => $categoryid]);
        $tz = \core_date::get_server_timezone_object();
        $base = ['status' => 'active', 'trackablecms' => 4, 'coldcount' => 0, 'cold' => [], 'bymod' => []];
        $windows = [
            'inst:last30' => $base + ['population' => 10, 'activeusers' => 5, 'reachpct' => 50.0],
            'inst:prev30' => $previous === null ? ['status' => 'outofperiod'] : $base + $previous,
        ];
        foreach ($windows as $key => $payload) {
            snapshot::persist((int) $course->id, 0, $key, $tz->getName(), 0, 1, 0, 0, 'x', $payload);
        }
    }

    /**
     * A renderer_base instance on the institutional page URL.
     */
    private function renderer(): \renderer_base {
        global $PAGE;
        // The Report Builder tables of export_page() read the page URL.
        $PAGE->set_url(new \moodle_url('/local/datacurso_heatmap/institutional.php'));
        return $PAGE->get_renderer('core');
    }

    /**
     * Category and course names are escaped once by the template, never twice.
     *
     * Case: MDL-INT-057.
     */
    public function test_names_are_plain_text(): void {
        $this->resetAfterTest();
        $category = $this->getDataGenerator()->create_category(['name' => 'I+D & Calidad']);
        $child = $this->getDataGenerator()->create_category(['name' => 'Q&A', 'parent' => $category->id]);
        $course = $this->seed_course((int) $category->id, 'active');
        $this->seed_course((int) $child->id, 'active');
        update_course((object) ['id' => $course->id, 'fullname' => 'Física & Química']);
        $tz = \core_date::get_server_timezone_object();
        rollup::fold_category((int) $child->id, $tz);
        rollup::fold_category((int) $category->id, $tz);
        $this->setAdminUser();

        $data = (new institutional_page(\core_course_category::get((int) $category->id), 2))
            ->export_for_template($this->renderer());

        $this->assertSame('I+D & Calidad', $data['categoryname']);
        $this->assertSame('Física & Química', $this->courses((int) $category->id)['rows'][0]['fullname']);
    }

    /**
     * The course list has the Course, Status, Enrolments, Reach and Cold activities columns, and the
     * page says the view does not classify people and that the reach counts enrolments.
     *
     * Case: MDL-INT-057.
     */
    public function test_course_list_columns_and_policy_notice_are_rendered(): void {
        $this->resetAfterTest();
        $category = $this->getDataGenerator()->create_category();
        $this->seed_course((int) $category->id, 'active');
        rollup::fold_category((int) $category->id, \core_date::get_server_timezone_object());
        $this->setAdminUser();
        $renderer = $this->renderer();
        $data = (new institutional_page(\core_course_category::get((int) $category->id), 2))->export_page($renderer);

        $html = $renderer->render_from_template('local_datacurso_heatmap/institutional', $data);

        foreach (['course', 'status', 'population', 'reach', 'cold'] as $column) {
            $this->assertStringContainsString(get_string('inst:col:' . $column, 'local_datacurso_heatmap'), $html, $column);
        }
        $this->assertStringContainsString(s(get_string('inst:policy', 'local_datacurso_heatmap', 5)), $html);
    }

    /**
     * Percentages of the institutional view use the decimal separator of the user's language, like
     * its trend.
     *
     * Case: MDL-UNIT-042.
     */
    public function test_percentages_use_the_language_decimal_separator(): void {
        global $PAGE;
        $this->resetAfterTest();
        $category = $this->getDataGenerator()->create_category();
        $child = $this->getDataGenerator()->create_category(['parent' => $category->id]);
        // Four of six enrolments active: 66.7% everywhere.
        $this->seed_course((int) $category->id, 'active', 6, 4);
        $this->seed_course((int) $child->id, 'active', 6, 4);
        $tz = \core_date::get_server_timezone_object();
        rollup::fold_category((int) $child->id, $tz);
        rollup::fold_category((int) $category->id, $tz);
        $this->setAdminUser();
        $render = function (): string {
            global $PAGE;
            $data = (new institutional_page(\core_course_category::get((int) func_get_arg(0)), 2))
                ->export_page($this->renderer());
            return $PAGE->get_renderer('local_datacurso_heatmap')
                ->render_from_template('local_datacurso_heatmap/institutional', $data);
        };

        // English keeps the point.
        $html = $render($category->id);
        $this->assertStringContainsString('66.7%', $html);

        // A language with a decimal comma uses it in the KPIs, the subcategories and the course list.
        $this->get_mocked_string_manager()->mock_string('decsep', 'langconfig', ',');
        $html = $render($category->id);
        // Only text is localised: the reach bar keeps a CSS width with a point.
        $this->assertDoesNotMatchRegularExpression('/>[^<]*66\.7/', $html);
        foreach (['participation', 'meanreach'] as $card) {
            preg_match('/data-region="kpi-' . $card . '".*?data-region="kpi-value">([^<]*)</s', $html, $match);
            $this->assertSame('66,7%', $match[1] ?? null, $card);
        }
        foreach (['institutional-subcategories', 'institutional-courses'] as $region) {
            $start = strpos($html, 'data-region="' . $region . '"');
            $this->assertNotFalse($start, $region);
            $section = substr($html, $start, strpos($html, '</section>', $start) - $start);
            $this->assertStringContainsString('66,7%', $section, $region);
        }
    }

    /**
     * The Site administration > Reports entry of the institutional view is only for site
     * administrators, also against a manager assigned at site level.
     *
     * Case: MDL-INT-033.
     */
    public function test_reports_entry_is_only_for_site_administrators(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/adminlib.php');
        $this->resetAfterTest();
        $visible = function (): bool {
            $node = admin_get_root(true, true)->locate('local_datacurso_heatmap_institutional');
            return $node !== null && $node->check_access() && !$node->is_hidden();
        };

        $this->setAdminUser();
        $this->assertTrue($visible(), 'A site administrator sees the Reports entry.');

        $manager = $this->getDataGenerator()->create_user();
        $managerroleid = (int) $DB->get_field('role', 'id', ['shortname' => 'manager']);
        role_assign($managerroleid, $manager->id, \context_system::instance());
        $this->setUser($manager);
        $this->assertTrue(has_capability(self::CAP, \context_system::instance()));
        $this->assertFalse($visible(), 'A site-level manager does not see the Reports entry.');

        // Whoever has the capability in a category still reaches the view from that category.
        $category = $this->getDataGenerator()->create_category();
        $catmanager = $this->getDataGenerator()->create_user();
        role_assign($managerroleid, $catmanager->id, \context_coursecat::instance($category->id));
        $this->setUser($catmanager);
        $navigation = new \navigation_node('test');
        local_datacurso_heatmap_extend_navigation_category_settings($navigation, \context_coursecat::instance($category->id));
        $this->assertNotFalse($navigation->find('local_datacurso_heatmap_institutional', null));
    }

    /**
     * The site-wide download leaves out the site front page, like the screen.
     *
     * Case: MDL-INT-034.
     */
    public function test_site_wide_download_leaves_out_the_front_page(): void {
        global $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        rollup::fold_category(0, \core_date::get_server_timezone_object());

        $document = \local_datacurso_heatmap\local\export\institutional_exporter::build(0, (int) $USER->id);
        $keys = array_map(fn($section): string => $section->key, $document->sections);
        $page = (new institutional_page(\core_course_category::get(0), (int) $USER->id))->export_for_template($this->renderer());

        // The site holds no course of its own: neither the screen nor the download lists one.
        $this->assertNotContains('courses', $keys);
        $this->assertFalse($page['hascourses']);
        $this->assertSame([], $this->courses(0)['rows']);
    }

    /**
     * After an availability change the institutional view shows the new state of a course within
     * about 20 minutes, without waiting for the nightly build.
     *
     * Case: MDL-INT-012.
     */
    public function test_availability_change_reaches_the_institutional_view_within_minutes(): void {
        $this->resetAfterTest();
        $category = $this->getDataGenerator()->create_category();
        $course = $this->seed_course((int) $category->id, 'active');
        $tz = \core_date::get_server_timezone_object();
        rollup::fold_category((int) $category->id, $tz);
        state::set(rollup::SITE_STATE, time());
        $this->setAdminUser();
        $statuses = fn(): array => array_column($this->courses((int) $category->id)['rows'], 'status', 'id');
        $this->assertSame('active', $statuses()[$course->id] ?? null);

        // The administrator disables the course on the Availability tab.
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        $setting = new \local_datacurso_heatmap\admin\setting_availability(
            'local_datacurso_heatmap/courseavailability',
            'Courses',
            '',
            'course'
        );
        $this->assertSame('', $setting->write_setting(['mode' => 'hide', 'ids' => [$course->id]]));

        // The next cron run (every few minutes) rebuilds the view: no nightly build needed.
        $this->assertCount(1, \core\task\manager::get_adhoc_tasks('\\local_datacurso_heatmap\\task\\institutional_build_adhoc'));
        \local_datacurso_heatmap\local\availability::reset_cache();
        $this->runAdhocTasks('\\local_datacurso_heatmap\\task\\institutional_build_adhoc');
        $this->assertSame('notracked', $statuses()[$course->id] ?? null);
    }
}
