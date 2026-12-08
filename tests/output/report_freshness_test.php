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

use local_datacurso_heatmap\local\course_revision;
use local_datacurso_heatmap\local\population;
use local_datacurso_heatmap\local\snapshot;
use local_datacurso_heatmap\local\state;
use local_datacurso_heatmap\local\viewkey;

/**
 * The "data from ... ago" label follows the last aggregation merge, not the snapshot build time.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\output\report_page
 * @covers \local_datacurso_heatmap\local\state
 */
final class report_freshness_test extends \advanced_testcase {
    /**
     * Reset the per-request caches before each case.
     */
    protected function setUp(): void {
        parent::setUp();
        snapshot::reset_request_state();
        course_revision::reset_cache();
        $this->resetAfterTest();
    }

    /**
     * Serve one matrix snapshot built right now, so the request registry holds it.
     *
     * The course has an enrolled student and a minimum group size of one: a stored row is never
     * served for a course under the minimum group size today.
     *
     * @return \stdClass The course.
     */
    private function serve_fresh_snapshot(): \stdClass {
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->create_and_enrol($course, 'student');
        population::reset_cache();
        $window = viewkey::window($course, 'last30', \core_date::get_user_timezone_object());
        snapshot::fetch(
            'matrix',
            $course,
            $window['start'],
            $window['end'],
            0,
            fn() => ['population' => 5, 'suppressed' => false, 'metrics' => []]
        );
        return $course;
    }

    /**
     * A snapshot built now on top of a 3 day old aggregation reads as about 3 days.
     *
     * Case: MDL-INT-049.
     */
    public function test_label_follows_an_old_aggregation_even_when_the_snapshot_is_new(): void {
        $this->serve_fresh_snapshot();
        state::set('lastrun', time() - (3 * DAYSECS));

        $freshness = report_page::freshness();

        $this->assertStringContainsString('3 days', $freshness['freshnesstext']);
    }

    /**
     * A recent aggregation does not hide an old snapshot: the older of the two wins.
     *
     * Case: MDL-INT-049.
     */
    public function test_label_uses_the_snapshot_age_when_it_is_older_than_the_aggregation(): void {
        global $DB;
        $course = $this->serve_fresh_snapshot();
        $DB->set_field('local_datacurso_heatmap_snap', 'builtat', time() - (2 * HOURSECS), ['courseid' => $course->id]);
        snapshot::reset_request_state();
        $window = viewkey::window($course, 'last30', \core_date::get_user_timezone_object());
        snapshot::fetch('matrix', $course, $window['start'], $window['end'], 0, fn() => []);
        state::set('lastrun', time() - MINSECS);

        $freshness = report_page::freshness();

        $this->assertStringContainsString('2 hours', $freshness['freshnesstext']);
    }

    /**
     * Within the last hour the label counts minutes, from the aggregation time.
     *
     * Case: MDL-INT-049.
     */
    public function test_label_counts_minutes_from_the_aggregation(): void {
        $this->serve_fresh_snapshot();
        state::set('lastrun', time() - (10 * MINSECS));

        $freshness = report_page::freshness();

        $this->assertSame(get_string('snapshotageminutes', 'local_datacurso_heatmap', 10), $freshness['freshnesstext']);
    }

    /**
     * With no aggregation ever recorded, no age is claimed and the caller shows "unknown".
     *
     * Case: MDL-INT-049.
     */
    public function test_no_label_before_the_first_aggregation(): void {
        $this->serve_fresh_snapshot();

        $this->assertSame([], report_page::freshness());
    }

    /**
     * The helper never reports data newer than the snapshot or the last merge allow.
     *
     * Case: MDL-INT-049.
     */
    public function test_state_data_current_as_of(): void {
        $now = time();
        $this->assertSame(0, state::data_current_as_of($now));
        state::set('lastrun', $now - 100);
        $this->assertSame($now - 100, state::data_current_as_of($now));
        $this->assertSame($now - 500, state::data_current_as_of($now - 500));
    }

    /**
     * A view served from an out-of-date snapshot still shows, flagged so the page adds the
     * "Updating in the background" notice, and an age under a minute reads as one minute.
     *
     * Case: MDL-INT-011.
     * Case: MDL-INT-049.
     */
    public function test_stale_snapshot_is_served_with_the_background_update_flag(): void {
        $course = $this->serve_fresh_snapshot();
        state::set('lastrun', time());
        $this->assertFalse(report_page::freshness()['freshnessstale']);
        $this->assertSame(
            get_string('snapshotageminute', 'local_datacurso_heatmap'),
            report_page::freshness()['freshnesstext']
        );

        course_revision::bump([(int) $course->id]);
        snapshot::reset_request_state();
        $calls = 0;
        $window = viewkey::window($course, 'last30', \core_date::get_user_timezone_object());
        snapshot::fetch('matrix', $course, $window['start'], $window['end'], 0, function () use (&$calls) {
            $calls++;
            return [];
        });

        $this->assertSame(0, $calls, 'the out-of-date view is shown, not recomputed');
        $this->assertTrue(report_page::freshness()['freshnessstale']);
        $this->assertNotEmpty(get_string('snapshotstale', 'local_datacurso_heatmap'));
    }
}
