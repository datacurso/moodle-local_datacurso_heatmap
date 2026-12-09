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

namespace local_datacurso_heatmap\local\charts;

/**
 * {@see series}: distinct active students per day, per block of seven days and per month, read
 * from the daily rows of the trackable students. Only counts leave the class.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\charts\series
 */
final class series_test extends \advanced_testcase {
    /** @var int Midnight UTC of 2026-11-01. */
    private const START = 1793491200;

    /**
     * One daily row.
     *
     * @param int $dayoffset Days after the start.
     * @param int $userid User.
     * @param int $cmid Activity (0 = course page).
     * @param int $views Views.
     * @param int $seconds Seconds.
     * @return \stdClass
     */
    private function row(int $dayoffset, int $userid, int $cmid, int $views = 1, int $seconds = 0): \stdClass {
        return (object) ['day' => self::START + $dayoffset * DAYSECS, 'userid' => $userid, 'cmid' => $cmid,
            'views' => $views, 'seconds' => $seconds, 'clicks' => 0];
    }

    public function test_from_rows_counts_distinct_students_activities_and_pairs_per_day(): void {
        $rows = [
            $this->row(0, 1, 10), $this->row(0, 1, 11), $this->row(0, 2, 10), $this->row(0, 3, 0),
            $this->row(2, 1, 10, 4),
        ];
        $result = series::from_rows($rows, [1 => 1, 2 => 2, 3 => 3], self::START, 3);
        $this->assertSame(['2026-11-01', '2026-11-02', '2026-11-03'], array_column($result['days'], 'date'));
        $this->assertSame([3, 0, 1], array_column($result['days'], 'active'));
        $this->assertSame([2, 0, 1], array_column($result['days'], 'visited'));
        $this->assertSame([3, 0, 1], array_column($result['days'], 'pairs'));
        $this->assertSame([3, 0, 4], array_column($result['days'], 'views'));
    }

    public function test_from_rows_ignores_students_that_are_not_tracked_and_rows_without_activity(): void {
        $rows = [$this->row(0, 1, 10), $this->row(0, 9, 10), $this->row(0, 2, 10, 0, 0)];
        $result = series::from_rows($rows, [1 => 1, 2 => 2], self::START, 1);
        $this->assertSame([1], array_column($result['days'], 'active'));
    }

    public function test_from_rows_counts_a_student_once_per_block_of_seven_days(): void {
        $rows = [$this->row(0, 1, 10), $this->row(3, 1, 10), $this->row(6, 2, 10), $this->row(7, 1, 10), $this->row(9, 3, 10)];
        $result = series::from_rows($rows, [1 => 1, 2 => 2, 3 => 3], self::START, 10);
        $this->assertSame(['2026-11-01', '2026-11-08'], array_column($result['blocks'], 'label'));
        $this->assertSame([2, 2], array_column($result['blocks'], 'count'));
    }

    public function test_from_rows_counts_the_activities_and_pairs_of_each_block_of_seven_days(): void {
        $rows = [
            $this->row(0, 1, 10), $this->row(1, 1, 10), $this->row(2, 2, 11), $this->row(3, 3, 0),
            $this->row(8, 1, 12),
        ];
        $result = series::from_rows($rows, [1 => 1, 2 => 2, 3 => 3], self::START, 10);
        $this->assertSame([3, 1], array_column($result['blocks'], 'count'));
        $this->assertSame([2, 1], array_column($result['blocks'], 'visited'));
        $this->assertSame([2, 1], array_column($result['blocks'], 'pairs'));
    }

    public function test_from_rows_groups_the_days_by_calendar_month(): void {
        // 2026-10-30 to 2026-11-03.
        $start = self::START - 2 * DAYSECS;
        $rows = [
            (object) ['day' => $start, 'userid' => 1, 'cmid' => 10, 'views' => 2, 'seconds' => 0, 'clicks' => 0],
            (object) ['day' => $start + DAYSECS, 'userid' => 2, 'cmid' => 10, 'views' => 3, 'seconds' => 0, 'clicks' => 0],
            (object) ['day' => $start + 2 * DAYSECS, 'userid' => 1, 'cmid' => 10, 'views' => 1, 'seconds' => 0, 'clicks' => 0],
            (object) ['day' => $start + 3 * DAYSECS, 'userid' => 1, 'cmid' => 10, 'views' => 1, 'seconds' => 0, 'clicks' => 0],
        ];
        $result = series::from_rows($rows, [1 => 1, 2 => 2], $start, 5);
        $this->assertSame(['2026-10', '2026-11'], array_column($result['months'], 'label'));
        $this->assertSame([2, 1], array_column($result['months'], 'active'));
        $this->assertSame([5, 2], array_column($result['months'], 'views'));
    }

    public function test_load_reads_the_daily_table_of_the_course_for_the_trackable_students_only(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $page = $generator->create_module('page', ['course' => $course->id]);
        $student = $generator->create_and_enrol($course, 'student');
        $teacher = $generator->create_and_enrol($course, 'editingteacher');
        foreach ([$student, $teacher] as $user) {
            $DB->insert_record('local_datacurso_heatmap_daily', (object) [
                'courseid' => $course->id, 'cmid' => $page->cmid, 'chapterid' => 0, 'userid' => $user->id,
                'day' => self::START, 'clicks' => 1, 'seconds' => 30, 'maxscroll' => 10, 'views' => 1,
                'rageclicks' => 0, 'deadclicks' => 0,
            ]);
        }
        $result = series::load($course, self::START, self::START + 2 * DAYSECS, 0);
        $this->assertSame([1, 0], array_column($result['days'], 'active'));
    }
}
