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
 * The compare tab's second ("compare with") range in {@see view_state}: the previous-period
 * default, a submitted custom range, the "Compare with" choice (`cmpcomparepreset`) and how the
 * range travels in the report's own params.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\view_state
 * @covers \local_datacurso_heatmap\local\compare_range
 */
final class view_state_compare_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        population::reset_cache();
        report::reset_request_cache();
    }

    /**
     * A course as the admin (group_filter() requires viewreport).
     *
     * @return \stdClass
     */
    private function course(): \stdClass {
        $this->resetAfterTest();
        $this->setAdminUser();
        return $this->getDataGenerator()->create_course();
    }

    /**
     * Today, shifted, as Y-m-d in the user's timezone.
     *
     * @param int $days Offset in days (negative = past).
     * @return string
     */
    private function day(int $days): string {
        $today = new \DateTimeImmutable('today', \core_date::get_user_timezone_object());
        if ($days >= 0) {
            return $today->modify('+' . $days . ' days')->format('Y-m-d');
        }
        return $today->modify($days . ' days')->format('Y-m-d');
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
            'cmpfrom', 'cmpto', 'cmpgroupid', 'cmpcohort', 'comparefrom', 'compareto', 'cmpcomparepreset',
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
     * "Previous period" ignores the compare-with dates the form still sends: after the current
     * period changes, those dates are the OLD previous period and may overlap the new one.
     *
     * Case: MDL-UNIT-013.
     */
    public function test_previous_preset_ignores_stale_compare_dates(): void {
        $course = $this->course();
        $state = view_state::from_array($course, [
            'cmpfrom' => $this->day(-89), 'cmpto' => $this->day(0),
            'comparefrom' => $this->day(-59), 'compareto' => $this->day(-30),
            'cmpcomparepreset' => 'previous',
        ]);
        $compare = $state->compare();
        $expected = report::default_compare_range($this->day(-89), $this->day(0), report::MAX_COMPARE_RANGE_DAYS);

        $this->assertFalse($compare['submitted']);
        $this->assertSame('', $compare['error']);
        $this->assertSame('previous', $compare['preset']);
        $this->assertSame($expected['from'], $compare['from']);
        $this->assertSame($expected['to'], $compare['to']);
        $this->assertSame($expected['start'], $compare['dates']['start']);
        $this->assertSame($expected['end'], $compare['dates']['end']);
    }

    /**
     * "Previous period" never reports an error for malformed compare-with dates it does not use.
     *
     * Case: MDL-UNIT-013.
     */
    public function test_previous_preset_ignores_malformed_compare_dates(): void {
        $course = $this->course();
        $compare = view_state::from_array($course, [
            'comparefrom' => 'nope', 'compareto' => '', 'cmpcomparepreset' => 'previous',
        ])->compare();

        $this->assertFalse($compare['submitted']);
        $this->assertSame('', $compare['error']);
        $this->assertNotNull($compare['dates']);
    }

    /**
     * "Custom" uses the submitted compare-with dates, even when they overlap the current period
     * (report::compare() rejects the overlap later, see tab_data).
     *
     * Case: MDL-UNIT-013.
     */
    public function test_custom_preset_uses_the_submitted_dates(): void {
        $course = $this->course();
        $compare = view_state::from_array($course, [
            'cmpfrom' => $this->day(-9), 'cmpto' => $this->day(0),
            'comparefrom' => $this->day(-5), 'compareto' => $this->day(-1),
            'cmpcomparepreset' => 'custom',
        ])->compare();

        $this->assertTrue($compare['submitted']);
        $this->assertSame('custom', $compare['preset']);
        $this->assertSame($this->day(-5), $compare['from']);
        $this->assertSame($this->day(-1), $compare['to']);
        $this->assertSame('', $compare['error']);
    }

    /**
     * "Custom" with both dates empty has nothing to compare with: the previous period is used.
     *
     * Case: MDL-UNIT-013.
     */
    public function test_custom_preset_without_dates_falls_back_to_the_previous_period(): void {
        $course = $this->course();
        $compare = view_state::from_array($course, [
            'cmpfrom' => $this->day(-9), 'cmpto' => $this->day(0),
            'comparefrom' => '', 'compareto' => '', 'cmpcomparepreset' => 'custom',
        ])->compare();
        $expected = report::default_compare_range($this->day(-9), $this->day(0), report::MAX_COMPARE_RANGE_DAYS);

        $this->assertFalse($compare['submitted']);
        $this->assertSame('previous', $compare['preset']);
        $this->assertSame($expected['from'], $compare['from']);
        $this->assertSame('', $compare['error']);
    }

    /**
     * Old links send the compare-with dates without the choice: they stay a custom range, and an
     * unknown choice behaves the same way.
     *
     * Case: MDL-UNIT-013.
     */
    public function test_dates_without_a_known_preset_are_a_custom_range(): void {
        $course = $this->course();
        foreach ([null, 'junk'] as $preset) {
            $raw = ['comparefrom' => $this->day(-40), 'compareto' => $this->day(-31)];
            if ($preset !== null) {
                $raw['cmpcomparepreset'] = $preset;
            }
            $compare = view_state::from_array($course, $raw)->compare();
            $this->assertTrue($compare['submitted'], (string) $preset);
            $this->assertSame('custom', $compare['preset'], (string) $preset);
            $this->assertSame($this->day(-40), $compare['from'], (string) $preset);
        }
        $none = view_state::from_array($course, [])->compare();
        $this->assertFalse($none['submitted']);
        $this->assertSame('previous', $none['preset']);
    }

    /**
     * The resolved choice travels in the report's own params, so a period link or another tab's
     * form keeps "Previous period" instead of turning the old dates into a custom range.
     *
     * Case: MDL-UNIT-014.
     */
    public function test_to_params_carries_the_resolved_preset(): void {
        $course = $this->course();
        $previous = view_state::from_array($course, ['cmpfrom' => $this->day(-29), 'cmpto' => $this->day(0)]);
        $params = $previous->to_params();
        $this->assertSame('previous', $params['cmpcomparepreset']);

        // The period changes (a period link keeps every other param): still the previous period.
        $params['cmpfrom'] = $this->day(-89);
        $moved = view_state::from_array($course, $params)->compare();
        $expected = report::default_compare_range($this->day(-89), $this->day(0), report::MAX_COMPARE_RANGE_DAYS);
        $this->assertFalse($moved['submitted']);
        $this->assertSame($expected['from'], $moved['from']);

        $custom = view_state::from_array($course, ['comparefrom' => $this->day(-40), 'compareto' => $this->day(-31)]);
        $this->assertSame('custom', $custom->to_params()['cmpcomparepreset']);
    }
}
