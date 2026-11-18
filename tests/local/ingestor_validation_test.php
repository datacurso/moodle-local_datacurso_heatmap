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

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/ingestor_fixtures.php');

/**
 * Malformed visit summaries and readings reject the whole send, and nothing is written.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\ingestor
 * @covers \local_datacurso_heatmap\local\ingest\visit_summary
 * @covers \local_datacurso_heatmap\local\ingest\reading_validator
 */
final class ingestor_validation_test extends \advanced_testcase {
    use \local_datacurso_heatmap\ingestor_fixtures;

    /**
     * Set up an enrolled student and a visible activity.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->setup_tracked_student();
    }

    /**
     * Malformed summaries are rejected as a whole, even next to a valid one.
     *
     * Case: MDL-INT-005.
     * Case: MDL-INT-056.
     */
    public function test_invalid_summaries_are_rejected(): void {
        $invalid = [
            ['visitid' => 'not-a-uuid'],
            ['visitid' => []],
            ['seq' => 0],
            ['seq' => -1],
            ['seq' => '1'],
            ['seconds' => -1],
            ['seconds' => 3600.01],
            ['seconds' => INF],
            ['seconds' => '40'],
            ['scroll' => 101],
            ['scroll' => -1],
            ['scroll' => '50'],
            ['scroll' => INF],
            ['scroll' => NAN],
            ['cmid' => 0],
            ['cmid' => '12'],
            ['cmid' => 999999],
            ['chapterid' => -1],
            ['chapterid' => '7'],
            ['frustration' => 'rage'],
            ['frustration' => ['first' => []]],
        ];
        foreach ($invalid as $override) {
            $this->assert_rejected([$this->visit(2), $this->visit(1, $override)], json_encode($override));
        }
    }

    /**
     * The extremes of each measured field are accepted.
     *
     * Case: MDL-INT-056.
     */
    public function test_boundary_values_are_accepted(): void {
        $visits = [
            $this->visit(1, ['visitid' => $this->visitid(1), 'seconds' => 0.01, 'scroll' => 0]),
            $this->visit(1, ['visitid' => $this->visitid(2), 'seconds' => 3600, 'scroll' => 100]),
        ];

        $this->assertSame(2, ingestor::save_visits($this->course->id, $visits));
    }

    /**
     * A summary without one of its required fields is rejected.
     *
     * Case: MDL-INT-005.
     */
    public function test_missing_fields_rejected(): void {
        foreach (['visitid', 'seq', 'seconds', 'cmid'] as $field) {
            $visit = $this->visit();
            unset($visit[$field]);
            $this->assert_rejected([$visit], $field);
        }
    }

    /**
     * A summary that is not an array is rejected.
     *
     * Case: MDL-INT-005.
     */
    public function test_non_array_summary_rejected(): void {
        $this->assert_rejected(['visit'], 'string');
    }

    /**
     * The request carries a bounded list of summaries.
     *
     * Case: MDL-INT-005.
     */
    public function test_visit_list_limit(): void {
        $visits = [];
        for ($seq = 1; $seq <= ingestor::MAX_VISITS + 1; $seq++) {
            $visits[] = $this->visit($seq);
        }
        $this->expectException(\invalid_parameter_exception::class);
        ingestor::save_visits($this->course->id, $visits);
    }

    /**
     * An associative list is rejected and an empty one stores nothing.
     *
     * Case: MDL-INT-005.
     */
    public function test_list_shape(): void {
        $this->assertSame(0, ingestor::save_visits($this->course->id, []));
        $this->expectException(\invalid_parameter_exception::class);
        ingestor::save_visits($this->course->id, ['visit' => $this->visit()]);
    }

    /**
     * Cross-course, hidden and being-deleted activities are not tracking targets.
     *
     * Case: MDL-INT-007.
     * Case: MDL-INT-056.
     */
    public function test_unreachable_activities_rejected(): void {
        global $DB;

        $generator = $this->getDataGenerator();
        $othercourse = $generator->create_course();
        $outsider = $generator->create_module('page', ['course' => $othercourse->id]);
        $hidden = $generator->create_module('page', ['course' => $this->course->id, 'visible' => 0]);
        $deleting = $generator->create_module('page', ['course' => $this->course->id]);
        $DB->set_field('course_modules', 'deletioninprogress', 1, ['id' => $deleting->cmid]);
        rebuild_course_cache($this->course->id, true);

        foreach ([$outsider, $hidden, $deleting] as $activity) {
            $this->assert_rejected([$this->visit(1, ['cmid' => (int) $activity->cmid])], $activity->name);
        }
    }

    /**
     * A frustration reading with a wrong type, an unknown kind, a missing kind or too many
     * readings is rejected.
     *
     * Case: MDL-INT-056.
     * Case: MDL-UNIT-017.
     */
    public function test_invalid_frustration_rejected(): void {
        set_config('tracktypes', 'scroll,time,frustration', 'local_datacurso_heatmap');
        $toomany = array_fill(0, ingest\visit_summary::MAX_FRUSTRATION + 1, $this->reading('deadclick', 1));
        $nokind = $this->reading('deadclick', 1);
        unset($nokind['element_kind']);
        $cases = [
            'click' => [$this->reading('click', 1)],
            'too many' => $toomany,
            'unknown kind' => [$this->reading('deadclick', 1, 'svg-canvas-widget')],
            'no kind' => [$nokind],
            'kind not text' => [['event_type' => 'deadclick', 'value' => 1, 'element_kind' => 3]],
            'not an array' => ['rageclick'],
        ];
        foreach ($cases as $label => $frustration) {
            $this->assert_rejected([$this->visit(1, ['frustration' => $frustration])], $label);
        }
    }

    /**
     * The largest number of readings one summary may carry is accepted.
     *
     * Case: MDL-INT-056.
     */
    public function test_frustration_reading_limit_is_accepted(): void {
        set_config('tracktypes', 'scroll,time,frustration', 'local_datacurso_heatmap');
        $readings = array_fill(0, ingest\visit_summary::MAX_FRUSTRATION, $this->reading('deadclick', 1));

        $this->assertSame(1, ingestor::save_visits($this->course->id, [$this->visit(1, ['frustration' => $readings])]));
        $this->assertEquals(ingest\visit_summary::MAX_FRUSTRATION, $this->rows()[0]->deadclicks);
    }

    /**
     * Frustration needs an activity: unlike scroll and time, there is no course-page equivalent.
     *
     * Case: MDL-INT-056.
     */
    public function test_frustration_without_activity_rejected(): void {
        set_config('tracktypes', 'frustration', 'local_datacurso_heatmap');
        $visit = $this->visit(1, ['cmid' => null, 'frustration' => [$this->reading('rageclick', 4)]]);

        $this->assert_rejected([$visit], 'course page');
    }

    /**
     * A rage-click burst must be between 3 and 50 clicks, both included.
     *
     * Case: MDL-INT-056.
     */
    public function test_rageclick_burst_range(): void {
        set_config('tracktypes', 'frustration', 'local_datacurso_heatmap');
        foreach ([2, 51] as $value) {
            $this->assert_rejected([$this->visit(1, ['frustration' => [$this->reading('rageclick', $value)]])], (string) $value);
        }

        $readings = [$this->reading('rageclick', 3), $this->reading('rageclick', 50)];
        $this->assertSame(1, ingestor::save_visits($this->course->id, [$this->visit(1, ['frustration' => $readings])]));
        $this->assertEquals(2, $this->rows()[0]->rageclicks);
    }

    /**
     * A dead click always reports value 1; anything else is malformed.
     *
     * Case: MDL-INT-056.
     */
    public function test_deadclick_value_other_than_one_rejected(): void {
        set_config('tracktypes', 'frustration', 'local_datacurso_heatmap');

        $this->assert_rejected([$this->visit(1, ['frustration' => [$this->reading('deadclick', 2)]])], 'dead click 2');
    }

    /**
     * A malformed reading is rejected even when its type is not tracked.
     *
     * Case: MDL-INT-003.
     */
    public function test_untracked_reading_is_still_validated(): void {
        set_config('tracktypes', 'scroll,time', 'local_datacurso_heatmap');

        $this->assert_rejected([$this->visit(1, ['frustration' => [$this->reading('rageclick', 99)]])], 'untracked');
    }

    /**
     * Assert that a send is rejected as invalid and that nothing was stored.
     *
     * @param array $visits Visit summaries to send.
     * @param string $label What the case is about, for the failure message.
     * @return void
     */
    private function assert_rejected(array $visits, string $label): void {
        try {
            ingestor::save_visits($this->course->id, $visits);
            $this->fail('Expected rejection for ' . $label);
        } catch (\invalid_parameter_exception $exception) {
            $this->assertSame(0, $this->row_count(), $label);
        }
    }
}
