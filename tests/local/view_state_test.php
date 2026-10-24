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
 * Golden/parity tests for {@see view_state}: every case pins the behaviour view.php had BEFORE
 * its request parsing moved into view_state, so the move is
 * provably behaviour-preserving. The oracle for every date is {@see report::date_filters()} /
 * {@see report::default_compare_range()} themselves, exactly as view.php called them.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\view_state
 */
final class view_state_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        population::reset_cache();
        report::reset_request_cache();
    }

    /**
     * A course with a known start date, as the admin (group_filter() requires viewreport).
     *
     * @param int $startdaysago Course start, in days before today (0 = no start date).
     * @return \stdClass
     */
    private function course(int $startdaysago = 10): \stdClass {
        $this->resetAfterTest();
        $this->setAdminUser();
        $start = 0;
        if ($startdaysago > 0) {
            $start = (new \DateTimeImmutable('today', \core_date::get_user_timezone_object()))
                ->modify('-' . $startdaysago . ' days')->getTimestamp();
        }
        return $this->getDataGenerator()->create_course(['startdate' => $start]);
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

    /**
     * Tabs and ownkeys match view php.
     *
     * Case: MDL-UNIT-014.
     */
    public function test_tabs_and_ownkeys_match_view_php(): void {
        $this->assertSame(['map' => 'map', 'calendar' => 'cal', 'compare' => 'cmp', 'findings' => 'fnd'], view_state::TABS);
        $this->assertSame([
            'map' => ['mapfrom', 'mapto', 'mapgroupid', 'mapcohort', 'metric'],
            'cal' => ['calfrom', 'calto', 'calgroupid'],
            'cmp' => ['cmpfrom', 'cmpto', 'cmpgroupid', 'cmpcohort', 'comparefrom', 'compareto'],
            'fnd' => ['fndfrom', 'fndto', 'fndgroupid', 'fndcohort'],
        ], view_state::OWNKEYS);
    }

    /**
     * Legacy params default every tab.
     *
     * Case: MDL-UNIT-014.
     */
    public function test_legacy_params_default_every_tab(): void {
        $course = $this->course();
        $from = $this->day(-9);
        $to = $this->day(-2);
        $state = view_state::from_array($course, ['from' => $from, 'to' => $to, 'cohort' => 'high']);

        foreach (['map' => 180, 'calendar' => 31, 'compare' => 90, 'findings' => 180] as $tab => $maxdays) {
            $resolved = $state->tab($tab);
            $expected = report::date_filters($from, $to, $maxdays);
            $this->assertSame($from, $resolved['dates']['from'], $tab);
            $this->assertSame($to, $resolved['dates']['to'], $tab);
            $this->assertSame($expected['start'], $resolved['dates']['start'], $tab);
            $this->assertSame($expected['end'], $resolved['dates']['end'], $tab);
            $this->assertSame($maxdays, $resolved['maxdays'], $tab);
            $this->assertSame('', $resolved['dateserror'], $tab);
            $this->assertArrayNotHasKey('coursedefault', $resolved['dates'], $tab);
            $this->assertSame(view_state::TABS[$tab], $resolved['prefix']);
            $this->assertSame($tab, $resolved['tabname']);
        }
        $this->assertSame('high', $state->tab('map')['cohort']);
        $this->assertSame('high', $state->tab('compare')['cohort']);
        $this->assertSame('high', $state->tab('findings')['cohort']);
        $this->assertNull($state->tab('calendar')['cohort'], 'The calendar tab has no cohort control.');
        $this->assertSame('alcance', $state->metric());
        $this->assertSame('', $state->cmpsort());
    }

    /**
     * Prefixed params override legacy per tab only.
     *
     * Case: MDL-UNIT-014.
     * Case: MDL-E2E-005.
     */
    public function test_prefixed_params_override_legacy_per_tab_only(): void {
        $course = $this->course();
        $state = view_state::from_array($course, [
            'from' => $this->day(-9), 'to' => $this->day(-2),
            'calfrom' => $this->day(-5), 'calto' => $this->day(-1),
            'fndcohort' => 'risk', 'cohort' => 'high',
            'metric' => 'tiempo',
        ]);
        $this->assertSame($this->day(-5), $state->tab('calendar')['dates']['from']);
        $this->assertSame($this->day(-1), $state->tab('calendar')['dates']['to']);
        $this->assertSame($this->day(-9), $state->tab('map')['dates']['from']);
        $this->assertSame($this->day(-9), $state->tab('compare')['dates']['from']);
        $this->assertSame('risk', $state->tab('findings')['cohort']);
        $this->assertSame('high', $state->tab('map')['cohort']);
        $this->assertSame('tiempo', $state->metric());
    }

    public function test_present_but_empty_prefixed_param_does_not_fall_back_to_legacy(): void {
        // Note: optional_param('mapfrom', $legacyfrom) returns '' when mapfrom is present but empty.
        $course = $this->course(10);
        $state = view_state::from_array($course, [
            'from' => $this->day(-9), 'to' => $this->day(-2), 'mapfrom' => '', 'mapto' => '',
        ]);
        $map = $state->tab('map');
        $this->assertArrayHasKey('coursedefault', $map['dates'], 'Both map dates empty = course default.');
        $this->assertSame($this->day(-10), $map['dates']['from']);
    }

    /**
     * Invalid dates degrade to default with error.
     *
     * Case: MDL-UNIT-012.
     */
    public function test_invalid_dates_degrade_to_default_with_error(): void {
        $course = $this->course();
        $state = view_state::from_array($course, ['mapfrom' => '2026-13-01', 'mapto' => $this->day(0)]);
        $map = $state->tab('map');
        $default = report::date_filters('', '', report::MAX_STANDARD_RANGE_DAYS);
        $this->assertSame($default['from'], $map['dates']['from']);
        $this->assertSame($default['to'], $map['dates']['to']);
        $this->assertSame(get_string('invaliddates', 'local_datacurso_heatmap'), $map['dateserror']);
        $this->assertArrayNotHasKey('coursedefault', $map['dates'], 'A typed (invalid) range is not the course default.');

        $reversed = view_state::from_array($course, ['calfrom' => $this->day(-1), 'calto' => $this->day(-5)]);
        $this->assertSame(get_string('invaliddates', 'local_datacurso_heatmap'), $reversed->tab('calendar')['dateserror']);
    }

    /**
     * Long ranges are clamped per tab maxdays.
     *
     * Case: MDL-UNIT-012.
     * Case: MDL-E2E-005.
     */
    public function test_long_ranges_are_clamped_per_tab_maxdays(): void {
        $course = $this->course();
        $state = view_state::from_array($course, ['from' => $this->day(-300), 'to' => $this->day(0)]);
        foreach (['map' => 180, 'calendar' => 31, 'compare' => 90, 'findings' => 180] as $tab => $maxdays) {
            $dates = $state->tab($tab)['dates'];
            $this->assertTrue($dates['clamped'], $tab);
            $this->assertSame($this->day(-($maxdays - 1)), $dates['from'], $tab);
            $this->assertSame($this->day(-300), $dates['requestedfrom'], $tab);
            $this->assertSame($maxdays, $dates['maxdays'], $tab);
        }
    }

    /**
     * Course default uncapped.
     *
     * Case: MDL-UNIT-011.
     */
    public function test_course_default_uncapped(): void {
        $course = $this->course(10);
        $state = view_state::from_array($course, []);
        foreach (['map', 'findings'] as $tab) {
            $dates = $state->tab($tab)['dates'];
            $this->assertSame($this->day(-10), $dates['from'], $tab);
            $this->assertSame($this->day(0), $dates['to'], $tab);
            $this->assertFalse($dates['coursedefault']['capped'], $tab);
            $this->assertSame((int) $course->startdate, $dates['coursedefault']['coursestart'], $tab);
        }
        // Calendar/compare keep report::date_filters()'s own last-30/last-31 default.
        $cal = report::date_filters('', '', report::MAX_CALENDAR_RANGE_DAYS);
        $this->assertSame($cal['from'], $state->tab('calendar')['dates']['from']);
        $this->assertArrayNotHasKey('coursedefault', $state->tab('calendar')['dates']);
        $cmp = report::date_filters('', '', report::MAX_COMPARE_RANGE_DAYS);
        $this->assertSame($cmp['from'], $state->tab('compare')['dates']['from']);
    }

    /**
     * Course default capped.
     *
     * Case: MDL-UNIT-011.
     */
    public function test_course_default_capped(): void {
        $course = $this->course(400);
        $dates = view_state::from_array($course, [])->tab('map')['dates'];
        $this->assertTrue($dates['coursedefault']['capped']);
        $this->assertSame($this->day(-179), $dates['from']);
        $this->assertSame((int) $course->startdate, $dates['coursedefault']['coursestart']);
    }

    /**
     * Course default without start date.
     *
     * Case: MDL-UNIT-011.
     */
    public function test_course_default_without_start_date(): void {
        $course = $this->course(0);
        $dates = view_state::from_array($course, [])->tab('findings')['dates'];
        $this->assertTrue($dates['coursedefault']['capped']);
        $this->assertSame(0, $dates['coursedefault']['coursestart']);
        $this->assertSame($this->day(-179), $dates['from']);
    }

    /**
     * Course default future start is today.
     *
     * Case: MDL-UNIT-011.
     */
    public function test_course_default_future_start_is_today(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $future = (new \DateTimeImmutable('today', \core_date::get_user_timezone_object()))->modify('+20 days');
        $course = $this->getDataGenerator()->create_course(['startdate' => $future->getTimestamp()]);
        $dates = view_state::from_array($course, [])->tab('map')['dates'];
        $this->assertSame($this->day(0), $dates['from']);
        $this->assertSame($this->day(0), $dates['to']);
        $this->assertFalse($dates['coursedefault']['capped']);
    }

    /**
     * Junk cohort becomes all.
     *
     * Case: MDL-UNIT-014.
     */
    public function test_junk_cohort_becomes_all(): void {
        $course = $this->course();
        $state = view_state::from_array($course, ['cohort' => 'xyz']);
        $this->assertSame('all', $state->tab('map')['cohort']);
        $state = view_state::from_array($course, ['cohort' => 'high', 'mapcohort' => 'zzz']);
        $this->assertSame('all', $state->tab('map')['cohort'], 'A junk prefixed cohort is all, never the legacy one.');
        $this->assertSame('high', $state->tab('compare')['cohort']);
    }

    /**
     * Invalid group degrades with error and valid group is kept.
     *
     * Case: MDL-UNIT-014.
     * Case: MDL-INT-022.
     */
    public function test_invalid_group_degrades_with_error_and_valid_group_is_kept(): void {
        $course = $this->course();
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $state = view_state::from_array($course, ['groupid' => 999999, 'calgroupid' => (int) $group->id]);
        $map = $state->tab('map');
        $this->assertSame(0, $map['group']['groupid']);
        $this->assertSame(get_string('invalidgroup', 'local_datacurso_heatmap'), $map['grouperror']);
        $this->assertSame((int) $group->id, (int) $state->tab('calendar')['group']['groupid']);
        $this->assertSame('', $state->tab('calendar')['grouperror']);
        $this->assertFalse($state->group_empty('map'));
    }

    /**
     * Compare default is previous period.
     *
     * Case: MDL-UNIT-013.
     */
    public function test_compare_default_is_previous_period(): void {
        $course = $this->course();
        $state = view_state::from_array($course, ['cmpfrom' => $this->day(-9), 'cmpto' => $this->day(0)]);
        $compare = $state->compare();
        $expected = report::default_compare_range($this->day(-9), $this->day(0), report::MAX_COMPARE_RANGE_DAYS);
        $this->assertFalse($compare['submitted']);
        $this->assertSame('', $compare['error']);
        $this->assertSame($expected['from'], $compare['from']);
        $this->assertSame($expected['to'], $compare['to']);
        $this->assertSame($expected['start'], $compare['dates']['start']);
    }

    /**
     * Compare submitted valid and invalid.
     *
     * Case: MDL-UNIT-013.
     */
    public function test_compare_submitted_valid_and_invalid(): void {
        $course = $this->course();
        $valid = view_state::from_array($course, ['comparefrom' => $this->day(-40), 'compareto' => $this->day(-31)])->compare();
        $this->assertTrue($valid['submitted']);
        $this->assertSame('', $valid['error']);
        $this->assertSame($this->day(-40), $valid['from']);
        $this->assertNotNull($valid['dates']);

        $invalid = view_state::from_array($course, ['comparefrom' => 'nope', 'compareto' => ''])->compare();
        $this->assertTrue($invalid['submitted']);
        $this->assertNull($invalid['dates']);
        $this->assertSame(get_string('invalidcomparerange', 'local_datacurso_heatmap'), $invalid['error']);
        $this->assertSame('nope', $invalid['from'], 'An invalid submitted range stays as typed, like view.php.');
        $this->assertSame('', $invalid['to']);

        // Overlap is NOT a view_state error: it only surfaces from report::compare() (tab_data).
        $overlap = view_state::from_array($course, [
            'cmpfrom' => $this->day(-9), 'cmpto' => $this->day(0),
            'comparefrom' => $this->day(-5), 'compareto' => $this->day(-1),
        ])->compare();
        $this->assertSame('', $overlap['error']);
        $this->assertNotNull($overlap['dates']);
    }

    /**
     * To params keys order and round trip.
     *
     * Case: MDL-UNIT-014.
     */
    public function test_to_params_keys_order_and_round_trip(): void {
        $course = $this->course();
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $state = view_state::from_array($course, [
            'from' => $this->day(-20), 'to' => $this->day(-3), 'fndgroupid' => (int) $group->id,
            'cmpcohort' => 'risk', 'metric' => 'scroll', 'comparefrom' => $this->day(-60), 'compareto' => $this->day(-50),
        ]);
        $params = $state->to_params();
        $this->assertSame([
            'mapfrom', 'mapto', 'mapgroupid', 'mapcohort', 'metric',
            'calfrom', 'calto', 'calgroupid',
            'cmpfrom', 'cmpto', 'cmpgroupid', 'cmpcohort', 'comparefrom', 'compareto',
            'fndfrom', 'fndto', 'fndgroupid', 'fndcohort',
        ], array_keys($params));
        $this->assertSame((int) $group->id, (int) $params['fndgroupid']);
        $this->assertSame('risk', $params['cmpcohort']);
        $this->assertSame('scroll', $params['metric']);

        $again = view_state::from_array($course, $params);
        $this->assertEquals($params, $again->to_params());
        foreach (array_keys(view_state::TABS) as $tab) {
            foreach (['from', 'to', 'start', 'end'] as $key) {
                $this->assertSame($state->tab($tab)['dates'][$key], $again->tab($tab)['dates'][$key], "$tab/$key");
            }
            $this->assertSame($state->tab($tab)['group']['groupid'], $again->tab($tab)['group']['groupid']);
            $this->assertSame($state->tab($tab)['cohort'], $again->tab($tab)['cohort']);
        }
        $this->assertEquals($state->compare(), $again->compare());
    }

    /**
     * Cmpsort whitelist and to params.
     *
     * Case: MDL-UNIT-014.
     * Case: MDL-UNIT-029.
     */
    public function test_cmpsort_whitelist_and_to_params(): void {
        $course = $this->course();
        $this->assertSame('asc', view_state::from_array($course, ['cmpsort' => 'asc'])->cmpsort());
        $this->assertSame('desc', view_state::from_array($course, ['cmpsort' => 'desc'])->cmpsort());
        $junk = view_state::from_array($course, ['cmpsort' => 'random']);
        $this->assertSame('', $junk->cmpsort());
        $this->assertArrayNotHasKey('cmpsort', $junk->to_params());
        $sorted = view_state::from_array($course, ['cmpsort' => 'desc'])->to_params();
        $this->assertSame('desc', $sorted['cmpsort']);
        $this->assertSame('cmpsort', array_key_last($sorted));
    }

    /**
     * Url carries every param and tab anchor.
     *
     * Case: MDL-UNIT-014.
     */
    public function test_url_carries_every_param_and_tab_anchor(): void {
        $course = $this->course();
        $state = view_state::from_array($course, ['metric' => 'tiempo']);
        $url = $state->url('compare');
        $this->assertStringEndsWith('/local/datacurso_heatmap/view.php', $url->out_omit_querystring());
        $this->assertSame((string) $course->id, (string) $url->get_param('courseid'));
        $this->assertSame('tiempo', $url->get_param('metric'));
        $this->assertStringEndsWith('#dchm-tab=compare', $url->out(false));
        $this->assertStringNotContainsString('#', $state->url()->out(false));
        $this->assertSame($course, $state->course());
    }

    public function test_unknown_tab_is_a_coding_exception(): void {
        $course = $this->course();
        $state = view_state::from_array($course, []);
        $this->expectException(\coding_exception::class);
        $state->tab('bogus');
    }

    /**
     * Group empty for separate groups teacher without groups.
     *
     * Case: MDL-INT-022.
     */
    public function test_group_empty_for_separate_groups_teacher_without_groups(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['groupmode' => SEPARATEGROUPS, 'forcegroupmode' => 1]);
        $teacher = $this->getDataGenerator()->create_user();
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'teacher'], MUST_EXIST);
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, $roleid);
        $context = \context_course::instance($course->id);
        assign_capability('local/datacurso_heatmap:viewreport', CAP_ALLOW, $roleid, $context->id, true);
        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $roleid, $context->id, true);
        $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $this->setUser($teacher);

        $state = view_state::from_array($course, []);
        foreach (array_keys(view_state::TABS) as $tab) {
            $this->assertTrue($state->group_empty($tab), $tab);
            $this->assertSame(0, $state->tab($tab)['group']['groupid'], $tab);
        }
    }

    /**
     * "Reset" of one tab goes back to that tab's defaults without touching the filters of the
     * other tabs.
     *
     * Case: MDL-UNIT-023.
     * Case: MDL-UNIT-014.
     */
    public function test_reset_of_one_tab_keeps_the_other_tabs_filters(): void {
        $course = $this->course();
        $state = view_state::from_array($course, [
            'mapfrom' => $this->day(-20), 'mapto' => $this->day(-3), 'metric' => 'scroll', 'mapcohort' => 'high',
            'calfrom' => $this->day(-10), 'calto' => $this->day(-1),
        ]);
        $params = $state->to_params();

        $url = new \moodle_url(\local_datacurso_heatmap\output\filters_context::reset_url(
            (int) $course->id,
            $params,
            view_state::OWNKEYS,
            'map',
            'map'
        ));

        foreach (view_state::OWNKEYS['map'] as $key) {
            $this->assertNull($url->get_param($key), $key);
        }
        $this->assertSame($this->day(-10), $url->get_param('calfrom'));
        $this->assertSame($this->day(-1), $url->get_param('calto'));
    }

    /**
     * Changing the map metric without reloading and then applying a filter of another tab keeps
     * the metric chosen on the map.
     *
     * Case: MDL-UNIT-014.
     * Case: MDL-E2E-005.
     */
    public function test_metric_changed_without_reload_survives_another_tab_filter(): void {
        // The browser copies the metric chosen without reloading into every tab's hidden metric
        // field (amd/src/filters.js, tests/js/filters_test.cjs); the calendar form then submits it.
        $course = $this->course();
        $state = view_state::from_array($course, [
            'metric' => 'tiempo', 'mapcohort' => 'high', 'tab' => 'calendar',
            'calfrom' => $this->day(-6), 'calto' => $this->day(0),
        ]);
        $this->assertSame('tiempo', $state->metric());
        $this->assertSame('tiempo', $state->to_params()['metric']);
        $this->assertSame('high', $state->to_params()['mapcohort']);
        $this->assertSame($this->day(-6), $state->to_params()['calfrom']);
    }
}
