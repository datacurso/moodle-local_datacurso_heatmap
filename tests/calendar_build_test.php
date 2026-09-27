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
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle. If not, see <http://www.gnu.org/licenses/>.

namespace local_datcursoheatmap\local;

/**
 * UX round 7 (item 2, binding user feedback: "if I choose the last 7 days I expect to see those
 * 7 days up to today, but it shows the same grid with other colours"): {@see calendar::build()}
 * now returns real per-date rows (`mode` = `date`) for a short range, or the original weekday-
 * averaged rows (`mode` = `weekly`) for a longer one.
 *
 * @package local_datcursoheatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datcursoheatmap\local\calendar
 */
final class calendar_build_test extends \advanced_testcase {
    /** A course + one trackable student, with `mincohortsize` relaxed to 1 so results are never suppressed. */
    private function course_with_one_student(): array {
        set_config('mincohortsize', 1, 'local_datcursoheatmap');
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        return [$course, $student];
    }

    /** Insert one hourly aggregate row. */
    private function insert_hourly(int $courseid, int $groupid, int $hourstart, int $activeusers): void {
        global $DB;
        $DB->insert_record('local_datcursoheatmap_hourly', (object) [
            'courseid' => $courseid,
            'groupid' => $groupid,
            'hourstart' => $hourstart,
            'activeusers' => $activeusers,
            'seconds' => 0,
        ]);
    }

    /** A range of at most 31 days returns one row per REAL date, with exact (never averaged) counts. */
    public function test_short_range_uses_date_mode_with_one_row_per_real_date(): void {
        $this->resetAfterTest();
        [$course] = $this->course_with_one_student();

        $timezone = \core_date::get_user_timezone_object();
        $today = new \DateTimeImmutable('today', $timezone);
        $start = $today->modify('-6 days');
        $end = $today->modify('+1 day');

        // One real, exact recording: day 2 of the range at 10:00, 3 active users.
        $day2 = $start->modify('+2 days')->modify('10:00');
        $this->insert_hourly($course->id, 0, $day2->getTimestamp(), 3);

        $result = calendar::build($course, $start->getTimestamp(), $end->getTimestamp(), 0);

        $this->assertTrue($result['available']);
        $this->assertFalse($result['suppressed']);
        $this->assertSame('date', $result['mode']);
        // 7 real calendar dates in the range, not 7 weekdays.
        $this->assertCount(7, $result['grid']);
        $expecteddate = $day2->format('Y-m-d');
        $this->assertSame($expecteddate, $result['grid'][2]['date']);

        $cell = $result['grid'][2]['cells'][10];
        $this->assertFalse($cell['nodata']);
        $this->assertSame(3, $cell['count'], 'date mode must show the EXACT recorded count, never an average.');

        // Every other hour on every other date has no row at all -- genuinely no data, not a zero.
        $othercell = $result['grid'][0]['cells'][10];
        $this->assertTrue($othercell['nodata']);
    }

    /** A range longer than 31 days falls back to the original weekday x hour AVERAGED grid. */
    public function test_long_range_uses_weekly_averaged_mode(): void {
        $this->resetAfterTest();
        [$course] = $this->course_with_one_student();

        $timezone = \core_date::get_user_timezone_object();
        $today = new \DateTimeImmutable('today', $timezone);
        $start = $today->modify('-89 days');
        $end = $today->modify('+1 day');

        $result = calendar::build($course, $start->getTimestamp(), $end->getTimestamp(), 0);

        $this->assertTrue($result['available']);
        $this->assertSame('weekly', $result['mode']);
        // 7 weekday rows, never one per real date.
        $this->assertCount(7, $result['grid']);
        foreach ($result['grid'] as $row) {
            $this->assertArrayHasKey('dow', $row);
            $this->assertCount(24, $row['cells']);
            foreach ($row['cells'] as $cell) {
                $this->assertArrayHasKey('avg', $cell);
            }
        }
    }

    /** A range of exactly 31 days is still date mode; 32 days tips over into weekly mode. */
    public function test_31_days_is_the_boundary_between_date_and_weekly_mode(): void {
        $this->resetAfterTest();
        [$course] = $this->course_with_one_student();
        $timezone = \core_date::get_user_timezone_object();
        $today = new \DateTimeImmutable('today', $timezone);

        $result31 = calendar::build($course, $today->modify('-30 days')->getTimestamp(), $today->modify('+1 day')->getTimestamp(), 0);
        $this->assertSame('date', $result31['mode']);
        $this->assertCount(31, $result31['grid']);

        $result32 = calendar::build($course, $today->modify('-31 days')->getTimestamp(), $today->modify('+1 day')->getTimestamp(), 0);
        $this->assertSame('weekly', $result32['mode']);
    }
}
