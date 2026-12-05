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

use local_datacurso_heatmap\local\report;

/**
 * Periods stated everywhere (H08, H11): every tab says its own maximum span, and the detail panel
 * says which period its figures cover.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\output\filters_context
 * @covers \local_datacurso_heatmap\output\report_page
 */
final class periods_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        report::reset_request_cache();
    }

    /**
     * H11: the period card names this tab's own maximum span.
     *
     * Case: MDL-UNIT-011.
     * Case: MDL-UNIT-012.
     */
    public function test_period_card_states_the_tab_maximum(): void {
        $this->resetAfterTest();
        $dates = report::date_filters('', '', report::MAX_CALENDAR_RANGE_DAYS);
        $range = ['from' => 'a', 'to' => 'b'];
        $presets = ['7' => $range, '30' => $range, 'all' => $range];
        $labels = ['7' => '7', '30' => '30', 'all' => 'all'];

        $context = filters_context::period_context('cal', 'calendar', $presets, $labels, $dates, [], 2);

        $this->assertSame(
            get_string('period:tabmax', 'local_datacurso_heatmap', report::MAX_CALENDAR_RANGE_DAYS),
            $context['maxnote']
        );
    }

    /**
     * The filter card already has its "Showing" heading: the summary under it must not repeat
     * "Showing:" again.
     *
     * Case: MDL-UNIT-023.
     */
    public function test_filter_card_summary_does_not_repeat_the_heading(): void {
        $this->resetAfterTest();
        $dates = report::date_filters('', '', report::MAX_CALENDAR_RANGE_DAYS);
        $range = ['from' => 'a', 'to' => 'b'];
        $presets = ['7' => $range, '30' => $range, 'all' => $range];
        $labels = ['7' => '7', '30' => '30', 'all' => 'all'];
        $periodctx = filters_context::period_context('cal', 'calendar', $presets, $labels, $dates, [], 2);

        $context = filters_context::tabfilters(
            'cal',
            'calendar',
            'https://example.com/view.php',
            2,
            [],
            $periodctx,
            '',
            '',
            'https://example.com/reset',
            '27 Aug – 25 Sep · All participants',
            null,
            null,
            false,
            null,
            false
        );

        $this->assertSame('27 Aug – 25 Sep · All participants', $context['summarytext']);
    }

    /**
     * The collapsible "Filters" panel opens by itself only when it holds something the teacher
     * must read: the notice of a cut or invalid period, or an invalid comparison range.
     *
     * Case: MDL-UNIT-023.
     */
    public function test_filters_panel_opens_only_for_a_notice_or_a_compare_error(): void {
        $this->resetAfterTest();
        $range = ['from' => 'a', 'to' => 'b'];
        $presets = ['7' => $range, '30' => $range, 'all' => $range];
        $labels = ['7' => '7', '30' => '30', 'all' => 'all'];
        $today = new \DateTimeImmutable('today', \core_date::get_user_timezone_object());
        $short = report::date_filters($today->modify('-9 days')->format('Y-m-d'), $today->format('Y-m-d'), 31);
        $long = report::date_filters($today->modify('-59 days')->format('Y-m-d'), $today->format('Y-m-d'), 31);
        $build = function (array $dates, ?array $comparectx) use ($presets, $labels): array {
            $periodctx = filters_context::period_context('cal', 'calendar', $presets, $labels, $dates, [], 2);
            return filters_context::tabfilters(
                'cal',
                'calendar',
                'https://example.com/view.php',
                2,
                [],
                $periodctx,
                '',
                '',
                'https://example.com/reset',
                'summary',
                null,
                null,
                false,
                $comparectx,
                false
            );
        };
        $compare = fn(string $error): array => ['from' => '2026-01-01', 'to' => '2026-01-10', 'error' => $error,
            'presets' => [], 'iscustomactive' => true, 'summary' => ''];

        $this->assertFalse($build($short, null)['openfilters']);
        $this->assertTrue($build($long, null)['openfilters']);
        $this->assertFalse($build($short, $compare(''))['openfilters']);
        $this->assertTrue($build($short, $compare('The ranges overlap.'))['openfilters']);
    }

    /**
     * H08: the detail panel says which period its figures cover (the map's), since a finding can
     * describe another one.
     *
     * Case: MDL-UNIT-028.
     */
    public function test_detail_panel_names_its_period(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $start = mktime(0, 0, 0, 9, 1, 2026);
        $end = mktime(0, 0, 0, 9, 11, 2026);

        $context = (new report_page($course, 'alcance', 'all', 0, [
            'start' => $start, 'end' => $end, 'rawfindings' => [], 'rawtrendfindings' => [],
            'rawcalendar' => null, 'rawcompare' => null,
        ]))->export_for_template($this->renderer());
        $this->assertSame(get_string('detail:periodnote', 'local_datacurso_heatmap', (object) [
            'from' => userdate($start, get_string('strftimedateshort', 'langconfig')),
            'to' => userdate($end - DAYSECS, get_string('strftimedateshort', 'langconfig')),
        ]), $context['detailperiodnote']);
    }

    /**
     * A renderer.
     *
     * @return \renderer_base
     */
    private function renderer(): \renderer_base {
        global $PAGE;
        return $PAGE->get_renderer('core');
    }

    /**
     * A range longer than the tab maximum is cut to its last days and the tab says "Showing the
     * last N days of the chosen range."; a range within the maximum shows no notice.
     *
     * Case: MDL-UNIT-012.
     * Case: MDL-E2E-005.
     */
    public function test_clamped_range_shows_the_notice_and_a_short_range_does_not(): void {
        $this->resetAfterTest();
        $timezone = \core_date::get_user_timezone_object();
        $today = new \DateTimeImmutable('today', $timezone);
        $range = ['from' => 'a', 'to' => 'b'];
        $presets = ['7' => $range, '30' => $range, 'all' => $range];
        $labels = ['7' => '7', '30' => '30', 'all' => 'all'];

        $long = report::date_filters(
            $today->modify('-59 days')->format('Y-m-d'),
            $today->format('Y-m-d'),
            report::MAX_CALENDAR_RANGE_DAYS
        );
        $this->assertSame(31, (int) round(($long['end'] - $long['start']) / DAYSECS));
        $context = filters_context::period_context('cal', 'calendar', $presets, $labels, $long, [], 2);
        $this->assertTrue($context['rangeclamped']);
        $this->assertSame(get_string('period:rangeclamped', 'local_datacurso_heatmap', 31), $context['clampednotice']);

        $short = report::date_filters(
            $today->modify('-9 days')->format('Y-m-d'),
            $today->format('Y-m-d'),
            report::MAX_CALENDAR_RANGE_DAYS
        );
        $context = filters_context::period_context('cal', 'calendar', $presets, $labels, $short, [], 2);
        $this->assertFalse($context['rangeclamped']);
        $this->assertSame('', $context['clampednotice']);
    }

    /**
     * Malformed or reversed dates make the tab fall back to the last 30 days and say that the
     * chosen dates were not valid, with a message that matches today's limits.
     *
     * Case: MDL-UNIT-012.
     */
    public function test_invalid_dates_are_announced_on_the_tab(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['startdate' => time() - 10 * DAYSECS]);
        $range = ['from' => 'a', 'to' => 'b'];
        $presets = ['7' => $range, '30' => $range, 'all' => $range];
        $labels = ['7' => '7', '30' => '30', 'all' => 'all'];
        $state = \local_datacurso_heatmap\local\view_state::from_array($course, [
            'mapfrom' => '2026-13-01', 'mapto' => '2026-01-01',
            'fndfrom' => '2026-02-10', 'fndto' => '2026-02-01',
            'calfrom' => 'junk', 'calto' => '',
            'cmpfrom' => '2026-02-30', 'cmpto' => '2026-03-01',
        ]);

        foreach (['map' => 180, 'findings' => 180, 'calendar' => 31, 'compare' => 90] as $tab => $max) {
            $dates = $state->tab($tab)['dates'];
            $context = filters_context::period_context('x', $tab, $presets, $labels, $dates, [], 2);
            $this->assertTrue($context['rangeclamped'], $tab);
            $this->assertSame(get_string('period:invaliddates', 'local_datacurso_heatmap', (object) [
                'days' => min(30, $max),
                'max' => $max,
            ]), $context['clampednotice'], $tab);
            $this->assertStringContainsString((string) $max, $context['clampednotice'], $tab);
        }
        $this->assertStringNotContainsString('366', get_string('invaliddates', 'local_datacurso_heatmap'));
        $this->assertStringNotContainsString('366', get_string('period:invaliddates', 'local_datacurso_heatmap'));
    }

    /**
     * Each tab's filters carry the tab's own name, which its download menu shows (task 3219).
     *
     * Case: MDL-UNIT-035.
     */
    public function test_tabfilters_carries_the_tab_label_for_the_download_menu(): void {
        $this->resetAfterTest();
        $dates = report::date_filters('', '', report::MAX_CALENDAR_RANGE_DAYS);
        $range = ['from' => 'a', 'to' => 'b'];
        $presets = ['7' => $range, '30' => $range, 'all' => $range];
        $labels = ['7' => '7', '30' => '30', 'all' => 'all'];
        $tabs = ['map' => 'map', 'cal' => 'calendar', 'cmp' => 'compare', 'fnd' => 'findings'];
        foreach ($tabs as $prefix => $tabname) {
            $periodctx = filters_context::period_context($prefix, $tabname, $presets, $labels, $dates, [], 2);
            $context = filters_context::tabfilters(
                $prefix,
                $tabname,
                'https://example.com/view.php',
                2,
                [],
                $periodctx,
                '',
                '',
                'https://example.com/reset',
                'summary',
                null,
                null,
                false,
                null,
                false
            );
            $this->assertSame(get_string('tab:' . $tabname, 'local_datacurso_heatmap'), $context['tablabel'], $tabname);
        }
    }
    /**
     * The period select marks the shortcut whose dates are the applied ones; dates typed by hand
     * that match no shortcut leave "Custom" selected (task 3220).
     *
     * Case: MDL-UNIT-023.
     */
    public function test_period_select_marks_the_matching_shortcut_or_custom(): void {
        $this->resetAfterTest();
        $presets = [
            '7' => ['from' => '2026-09-19', 'to' => '2026-09-25'],
            '30' => ['from' => '2026-08-27', 'to' => '2026-09-25'],
            'all' => ['from' => '2026-06-01', 'to' => '2026-09-25', 'capped' => false],
        ];
        $labels = ['7' => '7', '30' => '30', 'all' => 'all'];
        $applied = report::date_filters('2026-08-27', '2026-09-25', report::MAX_STANDARD_RANGE_DAYS);

        $context = filters_context::period_context('map', 'map', $presets, $labels, $applied, [], 2);
        $selected = array_column($context['periodpresets'], 'selected', 'value');
        $this->assertSame(['7' => false, '30' => true, 'all' => false], $selected);
        $this->assertFalse($context['iscustomperiod']);

        $typed = report::date_filters('2026-09-02', '2026-09-20', report::MAX_STANDARD_RANGE_DAYS);
        $context = filters_context::period_context('map', 'map', $presets, $labels, $typed, [], 2);
        $this->assertSame([false, false, false], array_column($context['periodpresets'], 'selected'));
        $this->assertTrue($context['iscustomperiod']);

        $tabfilters = filters_context::tabfilters(
            'map',
            'map',
            'https://example.com/view.php',
            2,
            [],
            $context,
            '2026-09-02',
            '2026-09-20',
            'https://example.com/reset',
            'summary',
            null,
            null,
            true,
            null,
            false
        );
        $this->assertTrue($tabfilters['iscustomperiod']);
    }

    /**
     * When two shortcuts cover the same dates (a course that started a few days ago), only the
     * first one is selected.
     *
     * Case: MDL-UNIT-023.
     */
    public function test_period_select_marks_only_one_shortcut(): void {
        $this->resetAfterTest();
        $range = ['from' => '2026-09-19', 'to' => '2026-09-25'];
        $presets = ['7' => $range, '30' => $range, 'all' => $range + ['capped' => false]];
        $labels = ['7' => '7', '30' => '30', 'all' => 'all'];
        $applied = report::date_filters('2026-09-19', '2026-09-25', report::MAX_STANDARD_RANGE_DAYS);

        $context = filters_context::period_context('map', 'map', $presets, $labels, $applied, [], 2);
        $this->assertSame([true, false, false], array_column($context['periodpresets'], 'selected'));
    }

    /**
     * The "Since the start of the course" shortcut no longer carries the tab maximum: the maximum
     * stays only in the note under the filters (task 3220).
     *
     * Case: MDL-UNIT-011.
     */
    public function test_since_course_start_label_leaves_the_maximum_to_the_note(): void {
        // The plugin's own language files are read directly: the PHPUnit site has only English
        // installed, so get_string() in Spanish would fall back to English.
        $labels = [];
        foreach (['en', 'es'] as $lang) {
            $string = [];
            include(__DIR__ . '/../../lang/' . $lang . '/local_datacurso_heatmap.php');
            $labels[$lang] = $string['period:all'];
            $this->assertStringNotContainsString('{$a', $labels[$lang], $lang);
        }
        $this->assertSame('Since the start of the course', $labels['en']);
        $this->assertSame('Desde el inicio del curso', $labels['es']);
    }
}
