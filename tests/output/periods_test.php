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
     * H08: the detail panel says which period its figures cover (the map's), since a finding can
     * describe another one.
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
        $strings = json_decode($context['datajson'], true)['detailstrings'];

        $this->assertSame(get_string('detail:periodnote', 'local_datacurso_heatmap', (object) [
            'from' => userdate($start, get_string('strftimedateshort', 'langconfig')),
            'to' => userdate($end - DAYSECS, get_string('strftimedateshort', 'langconfig')),
        ]), $strings['periodnote']);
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
}
