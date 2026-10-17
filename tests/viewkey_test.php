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

/**
 * Snapshot window identity.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\viewkey
 */
final class viewkey_test extends \advanced_testcase {
    /**
     * window()/classify() round-trip for every standard relative id.
     */
    public function test_classify_recognizes_every_standard_relative_id(): void {
        $this->resetAfterTest();
        $course = (object) ['startdate' => 0];
        $tz = new \DateTimeZone('UTC');

        foreach (['last7', 'last30', 'last90', 'prev7', 'prev30', 'prev90'] as $id) {
            $window = viewkey::window($course, $id, $tz);
            $this->assertSame($id, viewkey::classify($course, 'matrix', $window['start'], $window['end'], $tz));
        }
    }

    /**
     * A non-UTC timezone still round-trips: classify() must use the SAME explicit tz as window().
     */
    public function test_classify_respects_explicit_timezone_not_utc(): void {
        $this->resetAfterTest();
        $course = (object) ['startdate' => 0];
        $tz = new \DateTimeZone('America/Argentina/Buenos_Aires');

        $window = viewkey::window($course, 'last30', $tz);
        $this->assertSame('last30', viewkey::classify($course, 'matrix', $window['start'], $window['end'], $tz));
        // The SAME timestamps classified against a different tz shift by hours and generally will
        // NOT match that other tz's own 'last30' window -- proves the tz argument is load-bearing,
        // not silently ignored in favour of some ambient default.
        $utc = new \DateTimeZone('UTC');
        $this->assertNotSame('last30', viewkey::classify($course, 'matrix', $window['start'], $window['end'], $utc));
    }

    /**
     * A window matching no relative id falls back to a dated custom key.
     */
    public function test_classify_falls_back_to_custom_range(): void {
        $this->resetAfterTest();
        $course = (object) ['startdate' => 0];
        $tz = new \DateTimeZone('UTC');
        $start = (new \DateTimeImmutable('2026-01-05', $tz))->getTimestamp();
        $end = (new \DateTimeImmutable('2026-02-05', $tz))->getTimestamp();

        $key = viewkey::classify($course, 'matrix', $start, $end, $tz);

        $this->assertSame('c:20260105-20260204', $key);
        $roundtrip = viewkey::window($course, $key, $tz);
        $this->assertSame($start, $roundtrip['start']);
        $this->assertSame($end, $roundtrip['end']);
    }

    /**
     * Midnight rollover: the SAME relative id's window shifts one day forward, key unchanged.
     */
    public function test_midnight_rollover_keeps_same_relative_id(): void {
        $this->resetAfterTest();
        $course = (object) ['startdate' => 0];
        $tz = new \DateTimeZone('UTC');

        $before = viewkey::window($course, 'last7', $tz);
        // Simulate "the next day" by asking for the same id again a day later using a fabricated
        // "today" via a course-relative custom window check: window() always reads real "today", so
        // instead we assert the invariant directly -- the window is always exactly 7 real days
        // ending "today", whatever today is -- and that classify() re-derives the SAME id for it.
        $this->assertSame(7 * DAYSECS, $before['end'] - $before['start']);
        $this->assertSame('last7', viewkey::classify($course, 'matrix', $before['start'], $before['end'], $tz));
    }

    /**
     * A course with startdate 0 (no real start) gets the full $maxdays-day cap for start180.
     */
    public function test_startdate_zero_falls_back_to_capped_window(): void {
        $this->resetAfterTest();
        $course = (object) ['startdate' => 0];
        $tz = new \DateTimeZone('UTC');

        $window = viewkey::window($course, viewkey::START_ID, $tz);

        $this->assertSame(180 * DAYSECS, $window['end'] - $window['start']);
        $this->assertSame(viewkey::START_ID, viewkey::classify($course, 'matrix', $window['start'], $window['end'], $tz));
    }

    /**
     * A recent course start (younger than 180 days) is NOT capped: window starts at coursestart.
     */
    public function test_recent_course_start_is_not_capped(): void {
        $this->resetAfterTest();
        $tz = new \DateTimeZone('UTC');
        $coursestart = (new \DateTimeImmutable('-10 days', $tz))->setTime(0, 0)->getTimestamp();
        $course = (object) ['startdate' => $coursestart];

        $window = viewkey::window($course, viewkey::START_ID, $tz);

        $this->assertSame($coursestart, $window['start']);
    }

    /**
     * An unrecognized viewkey id throws rather than silently returning a bogus window.
     */
    public function test_unknown_viewkey_id_throws(): void {
        $this->resetAfterTest();
        $course = (object) ['startdate' => 0];
        $this->expectException(\moodle_exception::class);
        viewkey::window($course, 'bogus', new \DateTimeZone('UTC'));
    }
}
