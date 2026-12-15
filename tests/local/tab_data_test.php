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
 * {@see tab_data::load()}: the ONE loader both view.php and export.php use for the calendar,
 * compare and findings tabs. The map tab's data stays inside
 * report_page::map_context(), so load('map') returns no raw data.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\tab_data
 */
final class tab_data_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        population::reset_cache();
        report::reset_request_cache();
    }

    /**
     * Course with one page and one student with a view today, as admin.
     */
    private function course(): array {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['startdate' => time() - 10 * DAYSECS]);
        $cmid = (int) $generator->create_module('page', ['course' => $course->id])->cmid;
        $student = $generator->create_user();
        $generator->enrol_user($student->id, $course->id, 'student');
        $now = time();
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $course->id, 'cmid' => $cmid, 'userid' => $student->id,
            'day' => $now - ($now % DAYSECS), 'clicks' => 1, 'seconds' => 30, 'maxscroll' => 50,
            'views' => 2, 'rageclicks' => 0, 'deadclicks' => 0, 'timemodified' => $now,
        ]);
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        return [$course, $cmid];
    }

    /**
     * Today, shifted, as Y-m-d in the user's timezone.
     *
     * @param int $days Offset in days (negative = past).
     * @return string
     */
    private function day(int $days): string {
        return (new \DateTimeImmutable('today', \core_date::get_user_timezone_object()))
            ->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
    }

    public function test_map_returns_no_raw_data(): void {
        [$course] = $this->course();
        $loaded = tab_data::load(view_state::from_array($course, []), 'map', time());
        $this->assertSame(['raw' => [], 'pending' => null, 'noaccess' => false, 'emptycause' => null], $loaded);
        $this->assertSame(0, snapshot::computecount());
    }

    /**
     * Calendar loads grid and trend like view php.
     *
     * Case: MDL-INT-024.
     */
    public function test_calendar_loads_grid_and_trend_like_view_php(): void {
        [$course] = $this->course();
        $state = view_state::from_array($course, []);
        $loaded = tab_data::load($state, 'calendar', time());
        $this->assertFalse($loaded['noaccess']);
        $this->assertNull($loaded['pending']);
        $dates = $state->tab('calendar')['dates'];
        report::reset_request_cache();
        $this->assertEquals(calendar::build($course, $dates['start'], $dates['end'], 0), $loaded['raw']['grid']);
        $this->assertEquals(calendar::daily_trend($course, $dates['start'], $dates['end'], 0), $loaded['raw']['trend']);
    }

    /**
     * Compare loads the compare result only.
     *
     * Case: MDL-INT-025.
     */
    public function test_compare_loads_the_compare_result_only(): void {
        [$course, $cmid] = $this->course();
        $state = view_state::from_array($course, ['cmpfrom' => $this->day(-6), 'cmpto' => $this->day(0)]);
        $loaded = tab_data::load($state, 'compare', time());
        $this->assertNull($loaded['pending']);
        $this->assertSame('', $loaded['raw']['error']);
        $this->assertArrayHasKey('before', $loaded['raw']['compare']);
        $this->assertArrayHasKey('after', $loaded['raw']['compare']);
        // The default comparison range is the period BEFORE the tab's own one: today's view is "after".
        $this->assertSame(2, $loaded['raw']['compare']['rows'][$cmid]['after']['views']);
        $this->assertNull($loaded['raw']['compare']['rows'][$cmid]['before']);
        $this->assertGreaterThan(0, $loaded['raw']['compare']['rows'][$cmid]['deltareachpp']);
        $this->assertArrayNotHasKey('trend', $loaded['raw'], 'Trend findings belong to the findings tab.');
    }

    /**
     * Compare later custom range is the after side.
     *
     * Case: MDL-UNIT-013.
     * Case: MDL-E2E-008.
     */
    public function test_compare_later_custom_range_is_the_after_side(): void {
        [$course, $cmid] = $this->course();
        $state = view_state::from_array($course, [
            'cmpfrom' => $this->day(-9), 'cmpto' => $this->day(-7),
            'comparefrom' => $this->day(-2), 'compareto' => $this->day(0),
        ]);
        $loaded = tab_data::load($state, 'compare', time());
        $this->assertSame('', $loaded['raw']['error']);
        $this->assertSame(2, $loaded['raw']['compare']['rows'][$cmid]['after']['views']);
        $this->assertNull($loaded['raw']['compare']['rows'][$cmid]['before']);
    }

    /**
     * Compare submitted overlap is an error not data.
     *
     * Case: MDL-UNIT-013.
     */
    public function test_compare_submitted_overlap_is_an_error_not_data(): void {
        [$course] = $this->course();
        $state = view_state::from_array($course, [
            'cmpfrom' => $this->day(-6), 'cmpto' => $this->day(0),
            'comparefrom' => $this->day(-3), 'compareto' => $this->day(-1),
        ]);
        $loaded = tab_data::load($state, 'compare', time());
        $this->assertNull($loaded['raw']['compare']);
        $this->assertSame(get_string('invalidcomparerange', 'local_datacurso_heatmap'), $loaded['raw']['error']);
        $this->assertNull($loaded['pending']);
    }

    /**
     * "Previous period" compares with the period before the current one even when the form still
     * sends the old previous-period dates, which now overlap the current period.
     *
     * Case: MDL-UNIT-013.
     */
    public function test_compare_previous_preset_with_stale_dates_loads_the_comparison(): void {
        [$course, $cmid] = $this->course();
        $state = view_state::from_array($course, [
            'cmpfrom' => $this->day(-6), 'cmpto' => $this->day(0),
            'comparefrom' => $this->day(-3), 'compareto' => $this->day(-1),
            'cmpcomparepreset' => 'previous',
        ]);
        $loaded = tab_data::load($state, 'compare', time());
        $this->assertSame('', $loaded['raw']['error']);
        $this->assertNull($loaded['pending']);
        $this->assertSame(2, $loaded['raw']['compare']['rows'][$cmid]['after']['views']);
        $this->assertNull($loaded['raw']['compare']['rows'][$cmid]['before']);
    }

    /**
     * Compare invalid submitted range never queries.
     *
     * Case: MDL-UNIT-013.
     */
    public function test_compare_invalid_submitted_range_never_queries(): void {
        [$course] = $this->course();
        $state = view_state::from_array($course, ['comparefrom' => 'bad', 'compareto' => 'worse']);
        $loaded = tab_data::load($state, 'compare', time());
        $this->assertNull($loaded['raw']['compare']);
        $this->assertSame(get_string('invalidcomparerange', 'local_datacurso_heatmap'), $loaded['raw']['error']);
        $this->assertSame(0, snapshot::computecount());
    }

    /**
     * Findings loads findings and trend from compare params.
     *
     * Case: MDL-UNIT-031.
     */
    public function test_findings_loads_findings_and_trend_from_compare_params(): void {
        [$course] = $this->course();
        $state = view_state::from_array($course, ['cmpfrom' => $this->day(-6), 'cmpto' => $this->day(0)]);
        $loaded = tab_data::load($state, 'findings', time());
        $this->assertNull($loaded['pending']);
        $this->assertIsArray($loaded['raw']['findings']);
        $this->assertIsArray($loaded['raw']['trend']);

        $fnd = $state->tab('findings')['dates'];
        $cmp = $state->tab('compare')['dates'];
        $compare = $state->compare()['dates'];
        report::reset_request_cache();
        $this->assertEquals(findings::compute($course, $fnd['start'], $fnd['end'], 0), $loaded['raw']['findings']);
        // Findings::trend() takes the EARLIER range first: the default comparison range precedes the tab's own.
        $this->assertLessThan($cmp['start'], $compare['start']);
        $this->assertEquals(findings::trend(
            $course,
            ['start' => $compare['start'], 'end' => $compare['end']],
            ['start' => $cmp['start'], 'end' => $cmp['end']],
            0,
            'all'
        ), $loaded['raw']['trend']);
    }

    /**
     * Findings trend reports a rise when the current period has more reach.
     *
     * Case: MDL-INT-026.
     */
    public function test_findings_trend_reports_a_rise_when_the_current_period_has_more_reach(): void {
        global $DB;
        [$course, $cmid] = $this->course();
        $generator = $this->getDataGenerator();
        $other = $generator->create_user();
        $generator->enrol_user($other->id, $course->id, 'student');
        $today = time() - (time() % DAYSECS);
        // Current period (last 7 days): both students; previous period: only the second one.
        foreach ([[$other->id, $today], [$other->id, $today - 9 * DAYSECS]] as [$userid, $day]) {
            $DB->insert_record('local_datacurso_heatmap_daily', (object) [
                'courseid' => $course->id, 'cmid' => $cmid, 'userid' => $userid, 'day' => $day,
                'clicks' => 0, 'seconds' => 10, 'maxscroll' => 0, 'views' => 1, 'rageclicks' => 0,
                'deadclicks' => 0, 'timemodified' => time(),
            ]);
        }
        $state = view_state::from_array($course, ['cmpfrom' => $this->day(-6), 'cmpto' => $this->day(0)]);
        $loaded = tab_data::load($state, 'findings', time());
        $this->assertCount(1, $loaded['raw']['trend']);
        $finding = $loaded['raw']['trend'][0];
        $this->assertEquals(100, $finding['value'], 'The value is the later (current) period.');
        $this->assertEquals(50, $finding['baseline'], 'The baseline is the earlier period.');
        $expected = get_string('finding:trendup', 'local_datacurso_heatmap', (object) [
            'droppp' => 50,
            'before' => percent::format(50),
            'after' => percent::format(100),
            'beforerange' => '@@',
            'afterrange' => '@@',
        ]);
        $this->assertStringStartsWith(explode('@@', $expected)[0], $finding['text']);
    }

    /**
     * Findings cohort filter keeps agnostic and matching only.
     *
     * Case: MDL-INT-017.
     */
    public function test_findings_cohort_filter_keeps_agnostic_and_matching_only(): void {
        [$course] = $this->course();
        $state = view_state::from_array($course, ['fndcohort' => 'high']);
        $loaded = tab_data::load($state, 'findings', time());
        foreach ($loaded['raw']['findings'] as $finding) {
            $this->assertContains($finding['cohort'], [null, 'high']);
        }
        $this->assertSame(array_values($loaded['raw']['findings']), $loaded['raw']['findings'], 'List, re-indexed.');
    }

    /**
     * Long custom findings range is pending with poll context.
     *
     * Case: MDL-UNIT-021.
     * Case: MDL-INT-011.
     */
    public function test_long_custom_findings_range_is_pending_with_poll_context(): void {
        [$course] = $this->course();
        $since = time();
        $state = view_state::from_array($course, ['fndfrom' => $this->day(-100), 'fndto' => $this->day(-1)]);
        $loaded = tab_data::load($state, 'findings', $since);
        $this->assertNotNull($loaded['pending']);
        $this->assertSame(0, $loaded['pending']['groupid']);
        $this->assertSame($since, $loaded['pending']['since']);
        $this->assertStringContainsString('findings:c:', $loaded['pending']['keys']);
        $this->assertSame([], $loaded['raw']['findings']);
    }

    public function test_unknown_tab_is_a_coding_exception(): void {
        [$course] = $this->course();
        $this->expectException(\coding_exception::class);
        tab_data::load(view_state::from_array($course, []), 'bogus', time());
    }

    /**
     * A tab with activity in its period has no empty cause; a short empty period names it.
     */
    public function test_calendar_and_findings_name_why_the_period_is_empty(): void {
        [$course] = $this->course();
        state::set('lastrun', time());
        $withdata = view_state::from_array($course, []);
        $this->assertNull(tab_data::load($withdata, 'calendar', time())['emptycause']);

        $empty = view_state::from_array($course, [
            'calfrom' => $this->day(-30), 'calto' => $this->day(-20),
            'fndfrom' => $this->day(-30), 'fndto' => $this->day(-20),
        ]);
        $this->assertSame(empty_state::NOACTIVITY, tab_data::load($empty, 'calendar', time())['emptycause']);
        $this->assertSame(empty_state::NOACTIVITY, tab_data::load($empty, 'findings', time())['emptycause']);

        state::set('lastrun', 0);
        $this->assertSame(empty_state::NOTCOMPUTED, tab_data::load($empty, 'calendar', time())['emptycause']);
    }

    /**
     * Findings that exist never come with an empty cause.
     */
    public function test_findings_with_findings_have_no_empty_cause(): void {
        [$course] = $this->course();
        $state = view_state::from_array($course, []);
        $loaded = tab_data::load($state, 'findings', time());
        if ($loaded['raw']['findings']) {
            $this->assertNull($loaded['emptycause']);
        }
        $this->assertArrayHasKey('emptycause', $loaded);
    }

    /**
     * The comparison names a cause only when BOTH periods have no data: with data in either one the tab
     * shows that period's figures instead of the welcome screen.
     */
    public function test_compare_names_the_empty_period(): void {
        [$course] = $this->course();
        state::set('lastrun', time());
        // Today has activity; the default comparison range is the period before it, which has none.
        $state = view_state::from_array($course, ['cmpfrom' => $this->day(-6), 'cmpto' => $this->day(0)]);
        $this->assertNull(tab_data::load($state, 'compare', time())['emptycause']);

        // Both ranges without activity: now the welcome screen applies.
        $both = view_state::from_array($course, [
            'cmpfrom' => $this->day(-30), 'cmpto' => $this->day(-20),
            'cmpcomparepreset' => 'custom', 'comparefrom' => $this->day(-60), 'compareto' => $this->day(-40),
        ]);
        $this->assertSame(empty_state::NOACTIVITY, tab_data::load($both, 'compare', time())['emptycause']);

        // An invalid range is an error message of its own, not an empty state.
        $overlap = view_state::from_array($course, [
            'cmpfrom' => $this->day(-6), 'cmpto' => $this->day(0),
            'comparefrom' => $this->day(-3), 'compareto' => $this->day(-1),
        ]);
        $this->assertNull(tab_data::load($overlap, 'compare', time())['emptycause']);
    }
}
