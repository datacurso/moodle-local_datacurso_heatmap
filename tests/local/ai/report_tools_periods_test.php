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

namespace local_datacurso_heatmap\local\ai;

use local_datacurso_heatmap\local\report;
use local_datacurso_heatmap\local\snapshot;
use local_datacurso_heatmap\task\snapshot_build_adhoc;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/datacurso_heatmap/tests/fixtures/ai_fixtures.php');

/**
 * The report data for the AI over time: comparison, calendar, one activity and pending views.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\ai\report_tools
 * @covers \local_datacurso_heatmap\local\ai\compare_tool
 * @covers \local_datacurso_heatmap\local\ai\calendar_tool
 * @covers \local_datacurso_heatmap\local\ai\detail_tool
 * @covers \local_datacurso_heatmap\local\ai\finding_rows
 * @covers \local_datacurso_heatmap\local\ai\response
 */
final class report_tools_periods_test extends \advanced_testcase {
    use \local_datacurso_heatmap\ai_fixtures;

    /**
     * A date relative to today in the user's timezone.
     *
     * @param int $days Offset in days.
     * @return string Y-m-d.
     */
    private function day(int $days): string {
        $today = new \DateTimeImmutable('today', \core_date::get_user_timezone_object());
        return $today->modify($days . ' days')->format('Y-m-d');
    }

    public function test_compare_periods_puts_the_earlier_period_first(): void {
        $fixture = $this->ai_course();
        $this->ai_views($fixture['course'], $fixture['cmids'][1], $fixture['students'], 10);
        $this->setUser($fixture['teacher']);

        $answer = report_tools::compare_periods((int) $fixture['course']->id, [
            'from' => $this->day(-6), 'to' => $this->day(0),
            'comparefrom' => $this->day(-13), 'compareto' => $this->day(-7),
        ]);

        $this->assertSame($this->day(-13), $answer['before']['from']);
        $this->assertSame($this->day(0), $answer['after']['to']);
        $this->assertSame(6, $answer['before']['population']);
        $this->assertSame(6, $answer['after']['population']);
        $rows = array_column($answer['activities'], null, 'cmid');
        $video = $rows[$fixture['cmids'][1]];
        $this->assertSame(100, $video['reachpctbefore']);
        $this->assertSame(17, $video['reachpctafter']);
        $this->assertEqualsWithDelta(-83.3, $video['deltareachpp'], 0.05);
        $this->assertSame('Unit 2 video', $video['name']);
        $this->assertSame('down', $video['changestatus']);
        $this->assertSame(83, $video['changepoints']);
        $reading = $rows[$fixture['cmids'][0]];
        $this->assertSame(0, $reading['reachpctbefore']);
        $this->assertNull($reading['avgtimebefore']);
        $this->assertSame(120, $reading['avgtimeafter']);
        $order = array_column($answer['activities'], 'cmid');
        $this->assertSame([$fixture['cmids'][0], $fixture['cmids'][1]], $order, 'Biggest reach change first.');
        $this->assert_no_student_data($answer, $fixture['students']);
    }

    public function test_first_comparison_of_a_large_course_is_prepared_in_the_background(): void {
        $fixture = $this->ai_course();
        $this->ai_views($fixture['course'], $fixture['cmids'][1], $fixture['students'], 10);
        // Every period counts as large: no comparison is computed in the request while none is prepared.
        set_config('pairinlinemaxrows', 0, 'local_datacurso_heatmap');
        $this->setUser($fixture['teacher']);
        $courseid = (int) $fixture['course']->id;
        $filters = [
            'from' => $this->day(-6), 'to' => $this->day(0),
            'comparefrom' => $this->day(-13), 'compareto' => $this->day(-7),
        ];

        $first = report_tools::compare_periods($courseid, $filters);

        $this->assertTrue($first['meta']['pending']);
        $this->assertSame([], $first['activities']);
        $this->assertSame(0, snapshot::computecount(), 'Nothing is computed in the request.');

        $this->runAdhocTasks(snapshot_build_adhoc::class);
        snapshot::reset_request_state();
        report::reset_request_cache();
        $second = report_tools::compare_periods($courseid, $filters);

        // The same figures as a comparison computed in the request.
        $this->assertFalse($second['meta']['pending']);
        $this->assertSame(0, snapshot::computecount(), 'Both periods come from the background build.');
        $video = array_column($second['activities'], null, 'cmid')[$fixture['cmids'][1]];
        $this->assertSame(100, $video['reachpctbefore']);
        $this->assertSame(17, $video['reachpctafter']);
        $this->assertEqualsWithDelta(-83.3, $video['deltareachpp'], 0.05);
    }

    public function test_first_comparison_with_one_period_prepared_is_computed_in_the_request(): void {
        $fixture = $this->ai_course();
        $this->ai_views($fixture['course'], $fixture['cmids'][1], $fixture['students'], 10);
        set_config('pairinlinemaxrows', 0, 'local_datacurso_heatmap');
        $this->setUser($fixture['teacher']);
        $courseid = (int) $fixture['course']->id;
        report_tools::course_map($courseid, ['from' => $this->day(-6), 'to' => $this->day(0)]);
        snapshot::reset_request_state();
        report::reset_request_cache();

        $answer = report_tools::compare_periods($courseid, [
            'from' => $this->day(-6), 'to' => $this->day(0),
            'comparefrom' => $this->day(-13), 'compareto' => $this->day(-7),
        ]);

        $this->assertFalse($answer['meta']['pending']);
        $this->assertSame(1, snapshot::computecount(), 'Only the period that was not prepared is computed.');
        $this->assertNotEmpty($answer['activities']);
    }

    public function test_compare_periods_refuses_overlapping_ranges(): void {
        $fixture = $this->ai_course();
        $this->setUser($fixture['teacher']);

        $answer = report_tools::compare_periods((int) $fixture['course']->id, [
            'from' => $this->day(-6), 'to' => $this->day(0),
            'comparefrom' => $this->day(-8), 'compareto' => $this->day(-2),
        ]);

        $this->assertContains('invalidcomparerange', $answer['meta']['notices']);
        $this->assertSame([], $answer['activities']);
    }

    public function test_compare_periods_under_the_minimum_has_no_rows(): void {
        $fixture = $this->ai_course(3);
        $this->setUser($fixture['teacher']);

        $answer = report_tools::compare_periods((int) $fixture['course']->id, ['from' => $this->day(-6), 'to' => $this->day(0)]);

        $this->assertTrue($answer['meta']['suppressed']);
        $this->assertSame(0, $answer['before']['population']);
        $this->assertSame(0, $answer['after']['population']);
        $this->assertSame([], $answer['activities']);
    }

    public function test_calendar_adds_up_hours_weekdays_and_days(): void {
        global $DB;
        // Daily rows are UTC days: in UTC every day of the period lines up with one row.
        $this->setTimezone('UTC');
        $fixture = $this->ai_course();
        $this->setUser($fixture['teacher']);
        $timezone = \core_date::get_user_timezone_object();
        $tenam = (new \DateTimeImmutable('today', $timezone))->setTime(10, 0)->modify('-1 day');
        $DB->insert_record('local_datacurso_heatmap_hourly', (object) [
            'courseid' => $fixture['course']->id, 'groupid' => 0, 'hourstart' => $tenam->getTimestamp(),
            'activeusers' => 4, 'seconds' => 0,
        ]);
        $this->cover_hours($fixture['course'], $this->day(-6), $this->day(1));

        $answer = report_tools::activity_calendar((int) $fixture['course']->id, ['from' => $this->day(-6), 'to' => $this->day(0)]);

        $this->assertSame($timezone->getName(), $answer['timezone']);
        $this->assertCount(24, $answer['hours']);
        $this->assertSame(['hour' => 10, 'activestudenthours' => 4], $answer['hours'][10]);
        $this->assertCount(7, $answer['weekdays']);
        $weekday = (int) $tenam->format('N');
        $this->assertSame(4, $answer['weekdays'][$weekday - 1]['activestudenthours']);
        $this->assertSame($tenam->format('l'), $answer['weekdays'][$weekday - 1]['name']);
        $this->assertCount(7, $answer['days']);
        $this->assertSame(6, max(array_column($answer['days'], 'activestudents')));
        $this->assertNotContains('calendarpartial', $answer['meta']['notices']);
    }

    /**
     * Mark [from, to) as measured: one hourly row at the start and the aggregation watermark at the end.
     *
     * @param \stdClass $course Course.
     * @param string $from First measured day (Y-m-d, user timezone).
     * @param string $to Day the watermark stops at (Y-m-d, user timezone, exclusive).
     * @return void
     */
    private function cover_hours(\stdClass $course, string $from, string $to): void {
        global $DB;
        $timezone = \core_date::get_user_timezone_object();
        $first = (new \DateTimeImmutable($from, $timezone))->getTimestamp();
        $DB->insert_record('local_datacurso_heatmap_hourly', (object) [
            'courseid' => $course->id, 'groupid' => 0, 'hourstart' => $first, 'activeusers' => 1, 'seconds' => 0,
        ]);
        \local_datacurso_heatmap\local\state::set('wm_hour', (new \DateTimeImmutable($to, $timezone))->getTimestamp());
    }

    public function test_calendar_does_not_report_unmeasured_days_as_zero_students(): void {
        $this->setTimezone('UTC');
        $fixture = $this->ai_course();
        $this->setUser($fixture['teacher']);
        // Measured from three days ago until the start of tomorrow; the period asks for ten days.
        $this->cover_hours($fixture['course'], $this->day(-3), $this->day(1));

        $answer = report_tools::activity_calendar((int) $fixture['course']->id, ['from' => $this->day(-9), 'to' => $this->day(0)]);

        $this->assertContains('calendarpartial', $answer['meta']['notices']);
        $this->assertNotSame('', $answer['meta']['message']);
        $this->assertSame($this->day(-3), substr($answer['measuredfrom'], 0, 10));
        $this->assertSame($this->day(1), substr($answer['measuredto'], 0, 10));
        $bydate = array_column($answer['days'], 'activestudents', 'date');
        $this->assertCount(10, $bydate);
        foreach ([-9, -8, -7, -6, -5, -4] as $offset) {
            $this->assertNull($bydate[$this->day($offset)], 'Day ' . $offset . ' was never measured.');
        }
        $this->assertNotNull($bydate[$this->day(0)]);
    }

    public function test_calendar_does_not_report_days_after_the_watermark_as_zero_students(): void {
        $this->setTimezone('UTC');
        $fixture = $this->ai_course();
        $this->setUser($fixture['teacher']);
        // Measured from the period start but only until the start of yesterday.
        $this->cover_hours($fixture['course'], $this->day(-6), $this->day(-1));

        $answer = report_tools::activity_calendar((int) $fixture['course']->id, ['from' => $this->day(-6), 'to' => $this->day(0)]);

        $this->assertContains('calendarpartial', $answer['meta']['notices']);
        $bydate = array_column($answer['days'], 'activestudents', 'date');
        $this->assertNull($bydate[$this->day(-1)]);
        $this->assertNull($bydate[$this->day(0)]);
        $this->assertNotNull($bydate[$this->day(-2)]);
    }

    public function test_calendar_range_is_capped_at_31_days(): void {
        // Daily rows are UTC days: in UTC the last day of the range lines up with today's row at any hour.
        $this->setTimezone('UTC');
        $fixture = $this->ai_course();
        $this->setUser($fixture['teacher']);
        $this->cover_hours($fixture['course'], $this->day(-60), $this->day(1));

        $answer = report_tools::activity_calendar((int) $fixture['course']->id, ['from' => $this->day(-60), 'to' => $this->day(0)]);

        $this->assertSame($this->day(-30), $answer['meta']['from']);
        $this->assertContains('rangeclamped', $answer['meta']['notices']);
        $this->assertCount(31, $answer['days']);
    }

    public function test_activity_detail_gives_figures_levels_and_its_findings(): void {
        $fixture = $this->ai_course(10);
        $this->setUser($fixture['teacher']);
        $courseid = (int) $fixture['course']->id;
        $named = array_filter(report_tools::findings($courseid, [])['findings'], fn(array $row): bool => $row['cmid'] !== null);
        $this->assertNotEmpty($named);
        $cmid = reset($named)['cmid'];

        $answer = report_tools::activity_detail($courseid, $cmid, []);

        $this->assertSame($cmid, $answer['activity']['cmid']);
        $this->assertSame(10, $answer['activity']['reachcount'] + $answer['activity']['notyetcount']);
        $this->assertFalse($answer['levels']['available'], 'No course total: no grade levels.');
        $this->assertNull($answer['levels']['highreachpct']);
        $this->assertNotEmpty($answer['findings']);
        foreach ($answer['findings'] as $finding) {
            $this->assertSame($cmid, $finding['cmid']);
        }
        $this->assertArrayHasKey('deltareachpp', $answer['previous']);
        $this->assert_no_student_data($answer, $fixture['students']);
    }

    public function test_activity_detail_refuses_an_activity_of_another_course(): void {
        $fixture = $this->ai_course();
        $other = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $other->id]);
        $this->setUser($fixture['teacher']);

        $this->expectException(\moodle_exception::class);
        report_tools::activity_detail((int) $fixture['course']->id, (int) $page->cmid, []);
    }

    public function test_views_being_prepared_answer_pending_instead_of_failing(): void {
        $fixture = $this->ai_course();
        $this->setUser($fixture['teacher']);
        snapshot::set_serveonly(true);

        $answer = report_tools::course_map((int) $fixture['course']->id, []);

        $this->assertTrue($answer['meta']['pending']);
        $this->assertContains('pending', $answer['meta']['notices']);
        $this->assertSame(get_string('ai:pending', 'local_datacurso_heatmap'), $answer['meta']['message']);
        $this->assertSame([], $answer['activities']);
        snapshot::reset_request_state();
    }

    public function test_activity_detail_previous_period_is_prepared_with_the_period(): void {
        $fixture = $this->ai_course();
        $this->setUser($fixture['teacher']);
        $courseid = (int) $fixture['course']->id;
        $cmid = $fixture['cmids'][0];
        // 60 days: never computed inline, so the first answer is pending.
        $filters = ['from' => $this->day(-59), 'to' => $this->day(0)];

        $first = report_tools::activity_detail($courseid, $cmid, $filters);
        $this->assertTrue($first['meta']['pending']);

        $this->runAdhocTasks(snapshot_build_adhoc::class);
        snapshot::reset_request_state();
        report::reset_request_cache();
        $second = report_tools::activity_detail($courseid, $cmid, $filters);

        $this->assertFalse($second['meta']['pending']);
        $message = 'One background round prepares the period and the previous period of the same length.';
        $this->assertNotContains('previouspending', $second['meta']['notices'], $message);
        $this->assertTrue($second['previous']['available']);
    }

    public function test_activity_detail_previous_period_counts_whole_days_across_a_clock_change(): void {
        // The clocks go back on 25/10/2026 in London: the period below lasts 14 days and one hour.
        $this->setTimezone('Europe/London');
        $fixture = $this->ai_course();
        $this->setUser($fixture['teacher']);

        $filters = ['from' => '2026-10-20', 'to' => '2026-11-02'];
        $answer = report_tools::activity_detail((int) $fixture['course']->id, $fixture['cmids'][0], $filters);

        $this->assertSame('2026-10-06', $answer['previous']['from']);
        $this->assertSame('2026-10-19', $answer['previous']['to']);
    }

    public function test_compare_with_an_empty_earlier_period_gives_no_deltas(): void {
        $fixture = $this->ai_course();
        $this->setUser($fixture['teacher']);

        // The earlier week has students but no activity at all: nothing grows "from 0%".
        $answer = report_tools::compare_periods((int) $fixture['course']->id, [
            'from' => $this->day(-6), 'to' => $this->day(0),
            'comparefrom' => $this->day(-13), 'compareto' => $this->day(-7),
        ]);

        $this->assertContains('compareemptyside', $answer['meta']['notices']);
        $this->assertNotContains('nodata', $answer['meta']['notices']);
        $this->assertSame([], $answer['activities']);
        $this->assertTrue($answer['before']['empty']);
        $this->assertFalse($answer['after']['empty']);
        $this->assertNotSame('', $answer['meta']['message']);
    }
}
