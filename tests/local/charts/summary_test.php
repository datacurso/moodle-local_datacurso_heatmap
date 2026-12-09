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

use local_datacurso_heatmap\local\population;
use local_datacurso_heatmap\local\report;
use local_datacurso_heatmap\local\snapshot_pending;

/**
 * {@see summary}: the figures of the Summary tab of the course report, from the same views the
 * course map reads (the matrix of the period and of the previous one).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\charts\summary
 */
final class summary_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        population::reset_cache();
        \local_datacurso_heatmap\local\snapshot::reset_request_state();
        report::reset_request_cache();
        set_config('mincohortsize', 5, 'local_datacurso_heatmap');
    }

    /**
     * A course with page A, quiz B and forum C and the given number of students.
     *
     * @param int $students Students to enrol.
     * @return array{0: \stdClass, 1: int[], 2: \stdClass[]} Course, cmids (a, b, c), students.
     */
    private function course(int $students): array {
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['startdate' => time() - 60 * DAYSECS]);
        $cmids = [
            (int) $generator->create_module('page', ['course' => $course->id, 'name' => 'Page A'])->cmid,
            (int) $generator->create_module('quiz', ['course' => $course->id, 'name' => 'Quiz B'])->cmid,
            (int) $generator->create_module('forum', ['course' => $course->id, 'name' => 'Forum C'])->cmid,
        ];
        $users = [];
        for ($i = 0; $i < $students; $i++) {
            $users[] = $generator->create_and_enrol($course, 'student');
        }
        return [$course, $cmids, $users];
    }

    /**
     * A period of seven days ending today, as the report resolves it.
     *
     * @param int $shift Days to move it back.
     * @return array{start: int, end: int}
     */
    private function period(int $shift = 0): array {
        $today = new \DateTimeImmutable('today', \core_date::get_user_timezone_object());
        $end = $today->modify('+1 day -' . $shift . ' days');
        return ['start' => $end->modify('-7 days')->getTimestamp(), 'end' => $end->getTimestamp()];
    }

    /**
     * A daily row on the n-th day of a period.
     *
     * @param \stdClass $course Course.
     * @param int $cmid Activity.
     * @param \stdClass $user Student.
     * @param array $period Period.
     * @param int $offset Day of the period, from 0.
     * @return void
     */
    private function view(\stdClass $course, int $cmid, \stdClass $user, array $period, int $offset = 3): void {
        global $DB;
        $day = $period['start'] - ($period['start'] % DAYSECS) + $offset * DAYSECS;
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $course->id, 'cmid' => $cmid, 'chapterid' => 0, 'userid' => $user->id, 'day' => $day,
            'clicks' => 1, 'seconds' => 30, 'maxscroll' => 50, 'views' => 2, 'rageclicks' => 0, 'deadclicks' => 0,
        ]);
    }

    public function test_a_population_under_the_minimum_has_no_figures_at_all(): void {
        [$course, $cmids, $users] = $this->course(3);
        $period = $this->period();
        $this->view($course, $cmids[0], $users[0], $period);
        $summary = summary::build($course, $period['start'], $period['end'], 0);
        $this->assertTrue($summary['suppressed']);
        $this->assertNull($summary['figures']);
        $this->assertSame([], $summary['types']);
    }

    public function test_figures_count_the_activities_students_opened_and_the_average_reach(): void {
        [$course, $cmids, $users] = $this->course(6);
        $period = $this->period();
        foreach ($users as $user) {
            $this->view($course, $cmids[0], $user, $period);
        }
        foreach (array_slice($users, 0, 2) as $user) {
            $this->view($course, $cmids[1], $user, $period, 4);
        }
        $summary = summary::build($course, $period['start'], $period['end'], 0);
        $this->assertFalse($summary['suppressed']);
        $figures = $summary['figures'];
        $this->assertSame(6, $figures['active']);
        $this->assertSame(3, $figures['total']);
        $this->assertSame(2, $figures['visited']);
        $this->assertSame(1, $figures['unvisited']);
        // Reach: 100 %, 33 % and 0 % of the students.
        $this->assertSame(44, $figures['reach']);
        $this->assertNull($figures['previous']);
        $this->assertSame('Page A', $summary['top']);
    }

    public function test_the_previous_period_gives_the_figures_to_compare_with(): void {
        [$course, $cmids, $users] = $this->course(6);
        $period = $this->period();
        $before = $this->period(7);
        foreach ($users as $user) {
            $this->view($course, $cmids[0], $user, $period);
        }
        foreach (array_slice($users, 0, 5) as $user) {
            $this->view($course, $cmids[0], $user, $before);
            $this->view($course, $cmids[1], $user, $before, 4);
        }
        $summary = summary::build($course, $period['start'], $period['end'], 0);
        $previous = $summary['figures']['previous'];
        $this->assertSame(5, $previous['active']);
        $this->assertSame(2, $previous['visited']);
        $this->assertSame(1, $previous['unvisited']);
        $this->assertSame(55, $previous['reach']);
    }

    public function test_fewer_active_students_than_the_minimum_hide_the_figures_but_not_the_series(): void {
        [$course, $cmids, $users] = $this->course(8);
        $period = $this->period();
        $this->view($course, $cmids[0], $users[0], $period);
        $this->view($course, $cmids[0], $users[1], $period);
        $summary = summary::build($course, $period['start'], $period['end'], 0);
        $this->assertFalse($summary['suppressed']);
        $this->assertNull($summary['figures']);
        $this->assertSame(7, count($summary['activeseries']['day']['labels']));
        $this->assertSame(1, $summary['activeseries']['day']['hidden']);
    }

    public function test_the_series_follow_the_days_of_the_period_and_hide_the_small_ones(): void {
        [$course, $cmids, $users] = $this->course(6);
        $period = $this->period();
        foreach ($users as $user) {
            $this->view($course, $cmids[0], $user, $period, 1);
        }
        $this->view($course, $cmids[0], $users[0], $period, 2);
        $summary = summary::build($course, $period['start'], $period['end'], 0);
        $day = $summary['activeseries']['day'];
        $this->assertSame([0, 6, null, 0, 0, 0, 0], $day['current']);
        $this->assertSame([6], $summary['activeseries']['week']['current']);
        $this->assertSame([6], $summary['sparklines']['active'], 'one point per week, not per day');
    }

    public function test_the_trend_of_the_tiles_has_one_point_per_week_and_hides_a_week_with_few_students(): void {
        [$course, $cmids, $users] = $this->course(6);
        $week = $this->period();
        $period = ['start' => $week['start'] - 7 * DAYSECS, 'end' => $week['end']];
        foreach ($users as $user) {
            $this->view($course, $cmids[0], $user, $period, 1);
        }
        $this->view($course, $cmids[1], $users[0], $period, 9);
        $summary = summary::build($course, $period['start'], $period['end'], 0);
        $lines = $summary['sparklines'];
        $this->assertSame([6, null], $lines['active']);
        $this->assertSame([1, null], $lines['visited']);
        $this->assertSame([2, null], $lines['unvisited']);
        $this->assertCount(2, $lines['reach']);
        $this->assertNull($lines['reach'][1]);
    }

    public function test_a_view_that_is_still_being_prepared_is_reported_not_guessed(): void {
        [$course, $cmids, $users] = $this->course(6);
        $period = $this->period();
        $this->view($course, $cmids[0], $users[0], $period);
        \local_datacurso_heatmap\local\snapshot::set_serveonly(true);
        $this->expectException(snapshot_pending::class);
        summary::build($course, $period['start'], $period['end'], 0);
    }
}
