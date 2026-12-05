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
 * {@see calendar::build()}
 * always returns one row per REAL calendar date now -- the old weekday-averaged `weekly` fallback
 * is gone. A range longer than {@see calendar::MAX_RANGE_DAYS} is clamped (never thrown), and
 * {@see calendar::daily_trend()} provides the distinct-active-student trend the chart below the
 * grid renders.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\calendar
 */
final class calendar_build_test extends \advanced_testcase {
    /**
     * Bugfix: {@see population::$cache} is a process-lifetime static memoized per "courseid:groupid"
     * (see its own docblock), with no per-test invalidation. Moodle's resetAfterTest() rolls back
     * the DB, so course ids get REUSED across tests in this same process -- without this reset, a
     * later test's course can reuse an earlier test's course id and silently inherit its stale
     * trackable-population list (e.g. a 1-student course's cached population leaking into a
     * different, 2-student course that happens to land on the same id), exactly the kind of
     * cross-test pollution population_test::setUp(), report_page_test::setUp() and friends already
     * guard against.
     *
     * Report-snapshots: the snapshot layer's per-request statics (memo, crev memo) survive
     * resetAfterTest() the same way and must be cleared alongside population's for the same reason.
     */
    protected function setUp(): void {
        parent::setUp();
        population::reset_cache();
        report::reset_request_cache();
    }

    /**
     * A course + one trackable student, with `mincohortsize` relaxed to 1 so results are never suppressed.
     */
    private function course_with_one_student(): array {
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        return [$course, $student];
    }

    /**
     * Insert one hourly aggregate row.
     *
     * @param int $courseid Course id.
     * @param int $groupid Group id, 0 for the whole course.
     * @param int $hourstart Hour boundary.
     * @param int $activeusers Active users in that hour.
     */
    private function insert_hourly(int $courseid, int $groupid, int $hourstart, int $activeusers): void {
        global $DB;
        $DB->insert_record('local_datacurso_heatmap_hourly', (object) [
            'courseid' => $courseid,
            'groupid' => $groupid,
            'hourstart' => $hourstart,
            'activeusers' => $activeusers,
            'seconds' => 0,
        ]);
    }

    /**
     * Insert one daily aggregate row (used by {@see calendar::daily_trend()}).
     *
     * @param int $courseid Course id.
     * @param int $userid User id.
     * @param int $day Midnight UTC of the day.
     */
    private function insert_daily(int $courseid, int $userid, int $day): void {
        global $DB;
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $courseid,
            'cmid' => 0,
            'userid' => $userid,
            'day' => $day,
            'clicks' => 1,
            'seconds' => 10,
            'maxscroll' => 0,
            'views' => 1,
            'rageclicks' => 0,
            'deadclicks' => 0,
            'timemodified' => time(),
        ]);
    }

    /**
     * A range of at most 31 days returns one row per REAL date, with exact (never averaged) counts.
     *
     * Case: MDL-UNIT-030.
     * Case: MDL-INT-024.
     */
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

        // Before the course's first aggregated hour there is genuinely no data, not a zero.
        $othercell = $result['grid'][0]['cells'][10];
        $this->assertTrue($othercell['nodata']);
    }

    /**
     * An hour the aggregator already processed without any activity is a real 0, not "no data".
     *
     * Case: MDL-UNIT-030.
     */
    public function test_processed_hour_without_activity_is_zero_not_nodata(): void {
        $this->resetAfterTest();
        [$course] = $this->course_with_one_student();

        $timezone = \core_date::get_user_timezone_object();
        $today = new \DateTimeImmutable('today', $timezone);
        $start = $today->modify('-6 days');
        $end = $today->modify('+1 day');

        $first = $start->modify('10:00');
        $this->insert_hourly($course->id, 0, $first->getTimestamp(), 2);
        \local_datacurso_heatmap\local\state::set('wm_hour', $end->getTimestamp());

        $result = calendar::build($course, $start->getTimestamp(), $end->getTimestamp(), 0);

        $quiet = $result['grid'][3]['cells'][15];
        $this->assertFalse($quiet['nodata'], 'a processed hour with no row must count as 0.');
        $this->assertSame(0, $quiet['count']);
        $beforefirst = $result['grid'][0]['cells'][9];
        $this->assertTrue($beforefirst['nodata'], 'hours before the first aggregated hour stay "no data".');
        $this->assertTrue($beforefirst['outofperiod'], 'and are flagged outside the available period.');
        $this->assertFalse($quiet['outofperiod']);
    }

    /**
     * H19: an hour after the aggregation watermark has no data yet, but it is not outside the
     * available period; with no hourly row at all nothing is flagged either.
     *
     * Case: MDL-UNIT-030.
     */
    public function test_pending_hours_are_nodata_not_outofperiod(): void {
        $this->resetAfterTest();
        [$course] = $this->course_with_one_student();
        $timezone = \core_date::get_user_timezone_object();
        $today = new \DateTimeImmutable('today', $timezone);
        $start = $today->modify('-2 days');
        $end = $today->modify('+1 day');
        $this->insert_hourly($course->id, 0, $start->modify('10:00')->getTimestamp(), 2);
        \local_datacurso_heatmap\local\state::set('wm_hour', $start->modify('12:00')->getTimestamp());

        $result = calendar::build($course, $start->getTimestamp(), $end->getTimestamp(), 0);

        $pending = $result['grid'][1]['cells'][5];
        $this->assertTrue($pending['nodata']);
        $this->assertFalse($pending['outofperiod']);
    }

    /**
     * A range longer than {@see calendar::MAX_RANGE_DAYS} is CLAMPED to that many days, ending at
     * $end -- never thrown, and never falls back to an averaged view (the weekly mode
     * no longer exists at all).
     *
     * Case: MDL-UNIT-012.
     * Case: MDL-UNIT-030.
     * Case: MDL-E2E-005.
     */
    public function test_range_over_the_cap_is_clamped_to_max_range_days(): void {
        $this->resetAfterTest();
        [$course] = $this->course_with_one_student();

        $timezone = \core_date::get_user_timezone_object();
        $today = new \DateTimeImmutable('today', $timezone);
        $start = $today->modify('-89 days');
        $end = $today->modify('+1 day');

        $result = calendar::build($course, $start->getTimestamp(), $end->getTimestamp(), 0);

        $this->assertTrue($result['available']);
        $this->assertSame('date', $result['mode']);
        $this->assertCount(calendar::MAX_RANGE_DAYS, $result['grid']);
    }

    /**
     * A range of exactly 31 days is untouched; a longer one is clamped to exactly 31 rows.
     *
     * Case: MDL-UNIT-012.
     * Case: MDL-UNIT-030.
     */
    public function test_31_days_is_the_boundary_before_clamping_kicks_in(): void {
        $this->resetAfterTest();
        [$course] = $this->course_with_one_student();
        $timezone = \core_date::get_user_timezone_object();
        $today = new \DateTimeImmutable('today', $timezone);

        $result31 = calendar::build(
            $course,
            $today->modify('-30 days')->getTimestamp(),
            $today->modify('+1 day')->getTimestamp(),
            0,
        );
        $this->assertSame('date', $result31['mode']);
        $this->assertCount(31, $result31['grid']);

        $result32 = calendar::build(
            $course,
            $today->modify('-31 days')->getTimestamp(),
            $today->modify('+1 day')->getTimestamp(),
            0,
        );
        $this->assertSame('date', $result32['mode']);
        $this->assertCount(31, $result32['grid']);
    }

    /**
     * The daily trend counts DISTINCT active students per day, with an explicit 0 on a quiet day.
     *
     * Case: MDL-INT-024.
     */
    public function test_daily_trend_counts_distinct_users_per_day_including_zero_days(): void {
        $this->resetAfterTest();
        [$course, $student] = $this->course_with_one_student();
        $other = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($other->id, $course->id, 'student');

        $timezone = \core_date::get_user_timezone_object();
        $today = new \DateTimeImmutable('today', $timezone);
        $start = $today->modify('-2 days');
        $end = $today->modify('+1 day');

        $day0 = (int) $start->getTimestamp();
        $day0 = $day0 - ($day0 % DAYSECS);
        $day1 = $day0 + DAYSECS;

        // Day 0: both students active (two distinct rows, even if one clicks twice via cmid 0/1).
        $this->insert_daily($course->id, $student->id, $day0);
        $this->insert_daily($course->id, $other->id, $day0);
        // Day 1: nobody active at all (must show an explicit 0, not a gap).
        // Day 2 (today): only $student active.
        $this->insert_daily($course->id, $student->id, $day1 + DAYSECS);

        $result = calendar::daily_trend($course, $start->getTimestamp(), $end->getTimestamp(), 0);

        $this->assertTrue($result['available']);
        $this->assertFalse($result['suppressed']);
        $this->assertCount(3, $result['days']);
        $this->assertSame(2, $result['days'][0]['count']);
        $this->assertSame(0, $result['days'][1]['count'], 'a quiet day must be an explicit 0, never a gap.');
        $this->assertSame(1, $result['days'][2]['count']);
    }

    /**
     * The daily trend is suppressed (k-anonymity) exactly like the grid, below the cohort floor.
     *
     * Case: MDL-INT-021.
     */
    public function test_daily_trend_is_suppressed_below_the_cohort_floor(): void {
        $this->resetAfterTest();
        set_config('mincohortsize', 5, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');

        $result = calendar::daily_trend($course, time() - 2 * DAYSECS, time(), 0);

        $this->assertTrue($result['available']);
        $this->assertTrue($result['suppressed']);
        $this->assertSame([], $result['days']);
    }

    /**
     * The grid uses the viewer's time zone, names it, and places an hour of activity in the
     * viewer's local hour.
     *
     * Case: MDL-UNIT-030.
     * Case: MDL-INT-052.
     */
    public function test_grid_uses_and_names_the_viewer_time_zone(): void {
        $this->resetAfterTest();
        $this->setTimezone('America/Bogota');
        [$course] = $this->course_with_one_student();
        $timezone = \core_date::get_user_timezone_object();
        $this->assertSame('America/Bogota', $timezone->getName());
        $today = new \DateTimeImmutable('today', $timezone);
        $start = $today->modify('-2 days');
        $end = $today->modify('+1 day');
        // 15:00 UTC is 10:00 in Bogota (UTC-5, no daylight saving time).
        $utc = new \DateTimeImmutable($start->modify('+1 day')->format('Y-m-d') . ' 15:00', new \DateTimeZone('UTC'));
        $this->insert_hourly($course->id, 0, $utc->getTimestamp(), 4);

        $result = calendar::build($course, $start->getTimestamp(), $end->getTimestamp(), 0);

        $this->assertStringContainsString('Bogota', $result['timezone']);
        $this->assertSame(4, $result['grid'][1]['cells'][10]['count']);
        $this->assertTrue($result['grid'][1]['cells'][15]['nodata'] || $result['grid'][1]['cells'][15]['count'] === 0);
    }

    /**
     * Hours before the oldest retained data are marked out of the available period, unlike hours
     * without data inside it, and each cell counts distinct active students.
     *
     * Case: MDL-UNIT-030.
     * Case: MDL-INT-024.
     */
    public function test_hours_before_retained_data_are_out_of_period(): void {
        $this->resetAfterTest();
        [$course] = $this->course_with_one_student();
        $timezone = \core_date::get_user_timezone_object();
        $today = new \DateTimeImmutable('today', $timezone);
        $start = $today->modify('-3 days');
        $end = $today->modify('+1 day');
        $this->insert_hourly($course->id, 0, $start->modify('+2 days')->modify('09:00')->getTimestamp(), 2);
        \local_datacurso_heatmap\local\state::set('wm_hour', $today->getTimestamp());

        $result = calendar::build($course, $start->getTimestamp(), $end->getTimestamp(), 0);

        $this->assertTrue($result['grid'][0]['cells'][9]['outofperiod']);
        $this->assertFalse($result['grid'][2]['cells'][9]['outofperiod']);
        $this->assertSame(2, $result['grid'][2]['cells'][9]['count']);
    }
}
