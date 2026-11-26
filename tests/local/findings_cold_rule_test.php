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
 * The shared cold-activity rule: one pure helper, used by the teacher
 * findings and by the institutional build, so the two can never drift.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\findings
 */
final class findings_cold_rule_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        population::reset_cache();
        report::reset_request_cache();
    }

    /**
     * RULE_VERSION is part of every settings hash: 6 since the text uses the language's percent format.
     */
    public function test_rule_version_unchanged(): void {
        $this->assertSame(6, findings::RULE_VERSION);
    }

    /**
     * A cm at or below 25% of the median is cold; the pct is returned unrounded.
     *
     * Case: MDL-UNIT-032.
     */
    public function test_flags_cms_at_or_below_a_quarter_of_the_median(): void {
        $this->resetAfterTest();
        $result = findings::cold_rule([11 => 20, 12 => 10, 13 => 2, 14 => 10], 5);

        $this->assertSame(10.0, $result['median']);
        $this->assertSame([13 => 20.0], $result['cold']);
    }

    /**
     * Exactly 25% is still cold (the rule skips only pct > 25), and the order follows the input.
     *
     * Case: MDL-UNIT-032.
     */
    public function test_boundary_is_inclusive_and_order_is_stable(): void {
        $this->resetAfterTest();
        $result = findings::cold_rule([7 => 1, 5 => 4, 6 => 4, 8 => 0], 5);

        $this->assertSame(2.5, $result['median']);
        $this->assertSame([8 => 0.0], $result['cold']);

        $result = findings::cold_rule([3 => 1, 1 => 4, 2 => 4], 5);
        $this->assertSame(4.0, $result['median']);
        $this->assertSame([3 => 25.0], $result['cold']);
    }

    /**
     * Fewer than 2 cms: nothing to compare against.
     */
    public function test_fewer_than_two_cms_is_empty(): void {
        $this->resetAfterTest();
        $this->assertSame(['median' => 0.0, 'cold' => []], findings::cold_rule([4 => 0], 5));
        $this->assertSame(['median' => 0.0, 'cold' => []], findings::cold_rule([], 5));
    }

    /**
     * A median of 0 never flags anything (every cm would be "0% of 0").
     */
    public function test_zero_median_is_empty(): void {
        $this->resetAfterTest();
        $this->assertSame(['median' => 0.0, 'cold' => []], findings::cold_rule([1 => 0, 2 => 0, 3 => 5], 5));
    }

    /**
     * A population under k never flags anything.
     *
     * Case: MDL-UNIT-032.
     */
    public function test_population_under_k_is_empty(): void {
        $this->resetAfterTest();
        set_config('mincohortsize', 5, 'local_datacurso_heatmap');
        $this->assertSame(['median' => 0.0, 'cold' => []], findings::cold_rule([1 => 20, 2 => 10, 3 => 1], 4));
        $this->assertSame(10.0, findings::cold_rule([1 => 20, 2 => 10, 3 => 1], 5)['median']);
    }

    /**
     * Golden parity: the teacher findings' cold entries are exactly what they were before the
     * extraction (values captured from the pre-change rule on this same fixture).
     *
     * Case: MDL-UNIT-032.
     * Case: MDL-INT-026.
     */
    public function test_findings_cold_output_is_unchanged(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$course, $cms] = $this->fixture();

        $cold = array_values(array_filter(
            findings::compute($course, time() - 60, time() + 60),
            fn(array $f): bool => $f['type'] === findings::TYPE_COLD_ACTIVITY
        ));

        $expected = [[
            'type' => 'coldactivity',
            'ruleversion' => findings::RULE_VERSION,
            'cmid' => $cms[2],
            'cohort' => null,
            'metric' => 'alcance',
            'value' => 20.0,
            'baseline' => 10.0,
            'severity' => 'info',
            'suggestedcauses' => ['notpromoted', 'duedatefar'],
            'text' => get_string(
                'finding:coldactivity',
                'local_datacurso_heatmap',
                (object) ['pct' => \local_datacurso_heatmap\local\percent::format(20), 'views' => 2, 'median' => 10]
            ),
            'sectionid' => null,
        ]];
        $this->assertSame($expected, $cold);
    }

    /**
     * The helper and the findings rule agree on the same views and population.
     */
    public function test_helper_matches_findings_on_the_same_data(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$course, $cms] = $this->fixture();

        $findingcmids = array_column(array_filter(
            findings::compute($course, time() - 60, time() + 60),
            fn(array $f): bool => $f['type'] === findings::TYPE_COLD_ACTIVITY
        ), 'value', 'cmid');
        $rule = findings::cold_rule([$cms[0] => 20, $cms[1] => 10, $cms[2] => 2, $cms[3] => 10], 5);

        $this->assertSame($findingcmids, array_map(fn($pct) => round($pct, 1), $rule['cold']));
    }

    /**
     * Five students, four pages: views 20 / 10 / 2 / 10, so the median is 10 and only the third
     * page (20% of the median) is cold.
     *
     * @return array{0:\stdClass,1:int[]} Course and its four cmids in creation order.
     */
    private function fixture(): array {
        global $DB;
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $cms = [];
        foreach (range(1, 4) as $unused) {
            $cms[] = (int) $gen->create_module('page', ['course' => $course->id])->cmid;
        }
        $day = time() - (time() % DAYSECS);
        $perstudent = [4, 2, 0, 2];
        foreach (range(1, 5) as $i) {
            $student = $gen->create_user();
            $gen->enrol_user($student->id, $course->id, 'student');
            $perstudent[2] = $i === 1 ? 2 : 0;
            foreach ($cms as $n => $cmid) {
                $DB->insert_record('local_datacurso_heatmap_daily', (object) [
                    'courseid' => $course->id, 'cmid' => $cmid, 'userid' => $student->id, 'day' => $day,
                    'clicks' => 0, 'seconds' => 0, 'maxscroll' => 0, 'views' => $perstudent[$n],
                    'rageclicks' => 0, 'deadclicks' => 0, 'timemodified' => time(),
                ]);
            }
        }
        return [$course, $cms];
    }
}
