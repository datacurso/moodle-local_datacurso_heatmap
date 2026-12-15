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

require_once(__DIR__ . '/../fixtures/consent_fixtures.php');

/**
 * {@see empty_state}: why a tab of the report, or the institutional view, has nothing to show.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\empty_state
 */
final class empty_state_test extends \advanced_testcase {
    use \local_datacurso_heatmap\consent_fixtures;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        population::reset_cache();
        consent::reset_cache();
        report::reset_request_cache();
        set_config('mincohortsize', 5, 'local_datacurso_heatmap');
    }

    /**
     * A course with the given number of students.
     *
     * @param int $students Students to enrol.
     * @return \stdClass
     */
    private function course(int $students): \stdClass {
        $course = $this->getDataGenerator()->create_course(['timecreated' => time() - 10 * DAYSECS]);
        for ($i = 0; $i < $students; $i++) {
            $this->getDataGenerator()->create_and_enrol($course, 'student');
        }
        return $course;
    }

    /**
     * Record that the aggregation completed, after the course was created.
     *
     * @return void
     */
    private function aggregation_ran(): void {
        state::set('lastrun', time() - HOURSECS);
    }

    /**
     * One student's view of an activity today.
     *
     * @param \stdClass $course Course.
     * @return void
     */
    private function add_activity(\stdClass $course): void {
        global $DB;
        $cmid = (int) $this->getDataGenerator()->create_module('page', ['course' => $course->id])->cmid;
        $student = $DB->get_records_sql(
            "SELECT DISTINCT u.id FROM {user} u JOIN {user_enrolments} ue ON ue.userid = u.id
               JOIN {enrol} e ON e.id = ue.enrolid WHERE e.courseid = :courseid",
            ['courseid' => $course->id],
            0,
            1
        );
        $now = time();
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $course->id, 'cmid' => $cmid, 'userid' => reset($student)->id,
            'day' => $now - ($now % DAYSECS), 'clicks' => 1, 'seconds' => 30, 'maxscroll' => 50,
            'views' => 1, 'rageclicks' => 0, 'deadclicks' => 0, 'timemodified' => $now,
        ]);
    }

    /**
     * The causes are the five named in the design, and each one is a known course status.
     */
    public function test_the_causes_are_the_five_of_the_design(): void {
        $this->assertSame(
            ['notcomputed', 'nostudents', 'privacy', 'fewstudents', 'noactivity'],
            empty_state::CAUSES
        );
    }

    /**
     * A course without students says so, whatever else is true.
     */
    public function test_course_without_students(): void {
        $course = $this->course(0);
        $this->aggregation_ran();
        $this->assertSame(
            empty_state::NOSTUDENTS,
            empty_state::for_course($course, 0, time() - 7 * DAYSECS, time() + DAYSECS)
        );
    }

    /**
     * Fewer students than the minimum group size: a floor, not an absence.
     */
    public function test_course_under_the_minimum_group_size(): void {
        $course = $this->course(3);
        $this->aggregation_ran();
        $this->assertSame(
            empty_state::FEWSTUDENTS,
            empty_state::for_course($course, 0, time() - 7 * DAYSECS, time() + DAYSECS)
        );
        set_config('mincohortsize', 3, 'local_datacurso_heatmap');
        $this->assertNotSame(
            empty_state::FEWSTUDENTS,
            empty_state::for_course($course, 0, time() - 7 * DAYSECS, time() + DAYSECS),
            'The minimum group size of the site is the one used.'
        );
    }

    /**
     * A grade level (or any other selection) already hidden by the floor reads as too few students.
     */
    public function test_a_selection_hidden_by_the_floor(): void {
        $course = $this->course(6);
        $this->aggregation_ran();
        $this->assertSame(
            empty_state::FEWSTUDENTS,
            empty_state::for_course($course, 0, time() - 7 * DAYSECS, time() + DAYSECS, true)
        );
    }

    /**
     * Students who did not consent are not counted: the cause is their privacy choice.
     */
    public function test_students_without_consent(): void {
        $this->setAdminUser();
        $version = $this->create_consent_policy(true, 0);
        $this->enable_consent('required', (int) $version->get('policyid'));
        $course = $this->course(6);
        $this->aggregation_ran();
        population::reset_cache();
        $this->assertSame(
            empty_state::PRIVACY,
            empty_state::for_course($course, 0, time() - 7 * DAYSECS, time() + DAYSECS)
        );
    }

    /**
     * Enough students and no activity: before the first aggregation after the course appeared the
     * data was never calculated; afterwards nobody took part.
     */
    public function test_not_computed_yet_and_no_activity(): void {
        $course = $this->course(6);
        $start = time() - 7 * DAYSECS;
        $end = time() + DAYSECS;

        $this->assertSame(empty_state::NOTCOMPUTED, empty_state::for_course($course, 0, $start, $end), 'no aggregation yet');

        state::set('lastrun', time() - 20 * DAYSECS);
        $this->assertSame(
            empty_state::NOTCOMPUTED,
            empty_state::for_course($course, 0, $start, $end),
            'the course is newer than the last aggregation'
        );

        $this->aggregation_ran();
        $this->assertSame(empty_state::NOACTIVITY, empty_state::for_course($course, 0, $start, $end));
    }

    /**
     * With activity in the period there is no empty state, even before the first aggregation.
     */
    public function test_a_period_with_activity_is_not_empty(): void {
        $course = $this->course(6);
        $this->add_activity($course);
        $start = time() - 7 * DAYSECS;
        $end = time() + DAYSECS;
        $this->assertNull(empty_state::for_course($course, 0, $start, $end));
        $this->aggregation_ran();
        $this->assertNull(empty_state::for_course($course, 0, $start, $end));
        $this->assertSame(
            empty_state::NOACTIVITY,
            empty_state::for_course($course, 0, $start - 30 * DAYSECS, $start - 20 * DAYSECS),
            'a short empty period of a course that has activity elsewhere'
        );
    }

    /**
     * The population of the chosen group decides, not the one of the whole course.
     */
    public function test_the_group_is_the_one_that_counts(): void {
        $course = $this->course(6);
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $this->aggregation_ran();
        $start = time() - 7 * DAYSECS;
        $end = time() + DAYSECS;
        $this->assertSame(empty_state::NOSTUDENTS, empty_state::for_course($course, (int) $group->id, $start, $end));
        $this->assertSame(empty_state::NOACTIVITY, empty_state::for_course($course, 0, $start, $end));
    }

    /**
     * Two compared periods: the welcome screen is for a comparison with nothing at all, so the cause is
     * only given when BOTH periods are empty; with data in either one the tab shows that period's figures.
     */
    public function test_two_periods_are_empty_only_when_both_are(): void {
        $course = $this->course(6);
        $this->add_activity($course);
        $this->aggregation_ran();
        $now = time();
        $with = ['start' => $now - 3 * DAYSECS, 'end' => $now + DAYSECS];
        $without = ['start' => $now - 30 * DAYSECS, 'end' => $now - 20 * DAYSECS];
        $without2 = ['start' => $now - 60 * DAYSECS, 'end' => $now - 40 * DAYSECS];
        $this->assertNull(empty_state::for_periods($course, 0, [$with, $with]));
        $this->assertNull(empty_state::for_periods($course, 0, [$without, $with]), 'only the earlier one is empty');
        $this->assertNull(empty_state::for_periods($course, 0, [$with, $without]), 'only the later one is empty');
        $this->assertSame(empty_state::NOACTIVITY, empty_state::for_periods($course, 0, [$without2, $without]));
    }

    /**
     * Both periods empty for a cause that does not depend on the period (no students): that cause.
     */
    public function test_two_empty_periods_keep_the_cause_of_the_earlier_one(): void {
        $course = $this->course(0);
        $this->aggregation_ran();
        $now = time();
        $earlier = ['start' => $now - 30 * DAYSECS, 'end' => $now - 20 * DAYSECS];
        $later = ['start' => $now - 3 * DAYSECS, 'end' => $now + DAYSECS];
        $this->assertSame(empty_state::NOSTUDENTS, empty_state::for_periods($course, 0, [$earlier, $later]));
    }

    /**
     * The institutional view: the cause is read off the statuses of the courses it counts.
     *
     * @dataProvider category_provider
     * @param array $counts Courses by status; the rest are 0.
     * @param int $aggregable Courses with figures.
     * @param bool $fewdata Whether the view has too little data.
     * @param bool $aggregated Whether the aggregation already ran.
     * @param ?string $expected Expected cause.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('category_provider')]
    public function test_category_cause(array $counts, int $aggregable, bool $fewdata, bool $aggregated, ?string $expected): void {
        if ($aggregated) {
            $this->aggregation_ran();
        }
        $kpis = [
            'fewdata' => $fewdata,
            'aggregable' => $aggregable,
            'counts' => $counts + array_fill_keys(institutional\course_stats::STATUSES, 0),
        ];
        $this->assertSame($expected, empty_state::for_category($kpis));
    }

    /**
     * Category cases.
     *
     * @return array
     */
    public static function category_provider(): array {
        return [
            'enough data' => [['active' => 3], 3, false, true, null],
            'never aggregated' => [['nostudents' => 2], 0, true, false, empty_state::NOTCOMPUTED],
            'no course at all' => [[], 0, true, true, empty_state::NOSTUDENTS],
            'courses without students' => [['nostudents' => 2, 'notracked' => 1], 0, true, true, empty_state::NOSTUDENTS],
            'consent leaves them out' => [['privacy' => 1, 'nostudents' => 1], 0, true, true, empty_state::PRIVACY],
            'few students' => [['fewstudents' => 2], 0, true, true, empty_state::FEWSTUDENTS],
            'courses with figures but few students' => [['active' => 1], 1, true, true, empty_state::FEWSTUDENTS],
            'nothing running in the period' => [['outofperiod' => 2], 0, true, true, empty_state::NOACTIVITY],
        ];
    }
}
