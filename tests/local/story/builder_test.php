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

namespace local_datacurso_heatmap\local\story;

use local_datacurso_heatmap\local\population;
use local_datacurso_heatmap\local\report;
use local_datacurso_heatmap\local\snapshot;
use local_datacurso_heatmap\local\snapshot_pending;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/datacurso_heatmap/tests/fixtures/ai_fixtures.php');

/**
 * The data of the course story: the same figures the map shows, ordered from the general to the
 * detail, with nothing that identifies a student.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\story\builder
 */
final class builder_test extends \advanced_testcase {
    use \local_datacurso_heatmap\ai_fixtures;

    protected function setUp(): void {
        parent::setUp();
        snapshot::reset_request_state();
    }

    protected function tearDown(): void {
        snapshot::set_serveonly(false);
        snapshot::reset_request_state();
        population::reset_cache();
        parent::tearDown();
    }

    /**
     * The period of the last $days days, ending tomorrow at midnight.
     *
     * @param int $days Length in days.
     * @return int[] [start, end].
     */
    private function last_days(int $days): array {
        $end = usergetmidnight(time()) + DAYSECS;
        return [$end - $days * DAYSECS, $end];
    }

    /**
     * The demo course with the snapshot layer off, so every view is computed in the test.
     *
     * @param int $students Number of students.
     * @return array {@see ai_fixtures::ai_course()}.
     */
    private function course(int $students = 6): array {
        $data = $this->ai_course($students);
        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');
        return $data;
    }

    public function test_movement_figures_match_the_map_for_the_same_period(): void {
        $data = $this->course();
        $this->setUser($data['teacher']);
        [$start, $end] = $this->last_days(10);

        $story = builder::build($data['course'], $start, $end, 0);

        $matrix = report::matrix($data['course'], $start, $end, 0);
        $this->assertSame(6, $story['population']);
        $this->assertFalse($story['suppressed']);
        $this->assertSame(6, $story['movement']['active']);
        $this->assertSame(21, $story['movement']['views']);
        $this->assertSame(840, $story['movement']['seconds']);
        $this->assertSame((int) $matrix['metrics'][$data['cmids'][0]]['views'], $story['activities'][0]['views']);
        $this->assertSame(['cmid', 'name', 'type', 'section', 'visible', 'reachcount', 'reachpct', 'views',
            'avgtimeseconds', 'scrollpct', 'level'], array_keys($story['activities'][0]));
        $this->assertSame([100, 17, 0], array_column($story['activities'], 'reachpct'));
        $this->assertSame([6, 2, 1], array_column($story['activities'], 'level'));
        $this->assertSame(10, $story['days']);
        // Zero-padded ISO dates: the fourth argument keeps userdate() from dropping the leading zero of the day.
        $this->assertSame(userdate($start, '%Y-%m-%d', 99, false), $story['from']);
        $this->assertSame(userdate($end - 1, '%Y-%m-%d', 99, false), $story['to']);
        $this->assertSame('', $story['groupname']);
    }

    public function test_change_against_the_previous_period_of_the_same_length(): void {
        $data = $this->course();
        $this->setUser($data['teacher']);
        // 4 students x 3 views on the first page, 15 days ago: 12 views in the previous 10 days.
        $this->ai_views($data['course'], $data['cmids'][0], array_slice($data['students'], 0, 4), 15);
        [$start, $end] = $this->last_days(10);

        $story = builder::build($data['course'], $start, $end, 0);

        $this->assertSame(12, $story['previous']['views']);
        $this->assertSame(480, $story['previous']['seconds']);
        // 21 views now against 12 before: 75 % more.
        $this->assertSame(75, $story['previous']['change']);
    }

    public function test_no_change_is_given_without_views_in_the_previous_period(): void {
        $data = $this->course();
        $this->setUser($data['teacher']);
        [$start, $end] = $this->last_days(10);

        $story = builder::build($data['course'], $start, $end, 0);

        $this->assertSame(0, $story['previous']['views']);
        $this->assertNull($story['previous']['change']);
    }

    public function test_stars_and_nudges_follow_reach_then_time_then_reading(): void {
        global $DB;
        $data = $this->course();
        $this->setUser($data['teacher']);
        $generator = $this->getDataGenerator();
        // A fourth page opened by every student but with less time than the first.
        $fourth = (int) $generator->create_module('page', ['course' => $data['course']->id, 'name' => 'Unit 4'])->cmid;
        $this->ai_views($data['course'], $fourth, $data['students'], 0);
        $DB->set_field('local_datacurso_heatmap_daily', 'seconds', 60, ['cmid' => $fourth]);
        [$start, $end] = $this->last_days(10);

        $story = builder::build($data['course'], $start, $end, 0);

        $this->assertSame([$data['cmids'][0], $fourth, $data['cmids'][1]], array_column($story['stars'], 'cmid'));
        $this->assertSame([$data['cmids'][2]], array_column($story['nudges'], 'cmid'));
    }

    public function test_ties_keep_the_course_order(): void {
        $data = $this->course();
        $this->setUser($data['teacher']);
        $generator = $this->getDataGenerator();
        $cmids = [];
        foreach (['A', 'B', 'C', 'D'] as $name) {
            $cmids[] = (int) $generator->create_module('page', ['course' => $data['course']->id, 'name' => $name])->cmid;
        }
        [$start, $end] = $this->last_days(10);

        $story = builder::build($data['course'], $start, $end, 0);

        // Nobody opened the third page nor the four new ones: the nudges are the first three of them.
        $this->assertSame([$data['cmids'][2], $cmids[0], $cmids[1]], array_column($story['nudges'], 'cmid'));
    }

    public function test_hidden_activities_are_never_stars_or_nudges(): void {
        $data = $this->course();
        $this->setUser($data['teacher']);
        set_coursemodule_visible($data['cmids'][2], 0);
        [$start, $end] = $this->last_days(10);

        $story = builder::build($data['course'], $start, $end, 0);

        $this->assertSame([], $story['nudges']);
        $this->assertCount(3, $story['activities']);
    }

    public function test_a_nudge_carries_the_finding_that_names_it_and_suggestions_follow_findings(): void {
        $data = $this->course();
        $this->setUser($data['teacher']);
        // Two more pages opened by everybody: the second page (3 views) falls under a quarter of
        // the median (18 views) and is cold, while the stars are the three opened by everybody.
        foreach (['Unit 4', 'Unit 5'] as $name) {
            $page = $this->getDataGenerator()->create_module('page', ['course' => $data['course']->id, 'name' => $name]);
            $cmid = (int) $page->cmid;
            $this->ai_views($data['course'], $cmid, $data['students'], 0);
        }
        [$start, $end] = $this->last_days(10);

        $story = builder::build($data['course'], $start, $end, 0);

        $this->assertSame([$data['cmids'][2], $data['cmids'][1]], array_column($story['nudges'], 'cmid'));
        $this->assertNull($story['nudges'][0]['finding']);
        $this->assertSame('coldactivity', $story['nudges'][1]['finding']);
        $coldname = $story['nudges'][1]['name'];
        $this->assertSame([[
            'type' => 'coldactivity',
            'name' => $coldname,
            'cmid' => $data['cmids'][1],
            'modname' => 'page',
            'section' => $story['sections'][0]['name'],
        ]], $story['suggestions'], 'each suggestion carries its activity, icon type and section');
        $this->assertSame('', $story['emptyreason']);
    }

    public function test_sections_take_the_highest_reach_of_their_activities(): void {
        $data = $this->course();
        $this->setUser($data['teacher']);
        [$start, $end] = $this->last_days(10);

        $story = builder::build($data['course'], $start, $end, 0);

        $this->assertCount(1, $story['sections']);
        $this->assertSame(100, $story['sections'][0]['reachpct']);
        $this->assertSame(6, $story['sections'][0]['reachcount']);
        $this->assertSame(6, $story['sections'][0]['level']);
        $this->assertNotSame('', $story['sections'][0]['name']);
    }

    public function test_two_sections_with_the_same_name_stay_two_rows(): void {
        global $DB;
        $data = $this->course();
        $this->setUser($data['teacher']);
        $second = (int) $this->getDataGenerator()->create_module('page', ['course' => $data['course']->id, 'section' => 2])->cmid;
        $this->ai_views($data['course'], $second, array_slice($data['students'], 0, 3), 0);
        $DB->set_field('course_sections', 'name', 'New section', ['course' => $data['course']->id]);
        rebuild_course_cache((int) $data['course']->id, true);
        [$start, $end] = $this->last_days(10);

        $story = builder::build(get_course($data['course']->id), $start, $end, 0);

        $this->assertSame(['New section', 'New section'], array_column($story['sections'], 'name'));
        $this->assertSame([6, 3], array_column($story['sections'], 'reachcount'));
    }

    public function test_a_section_without_a_name_is_called_by_its_number(): void {
        global $DB;
        $data = $this->course();
        $this->setUser($data['teacher']);
        $generator = $this->getDataGenerator();
        $generator->create_module('page', ['course' => $data['course']->id, 'section' => 1]);
        $generator->create_module('page', ['course' => $data['course']->id, 'section' => 2]);
        $DB->set_field('course_sections', 'name', 'Week one', ['course' => $data['course']->id, 'section' => 1]);
        $DB->set_field('course_sections', 'name', null, ['course' => $data['course']->id, 'section' => 2]);
        rebuild_course_cache((int) $data['course']->id, true);
        [$start, $end] = $this->last_days(10);

        $story = builder::build(get_course($data['course']->id), $start, $end, 0);

        $names = array_column($story['sections'], 'name');
        $this->assertCount(3, $names);
        $fallback = get_string('story:sections:fallback', 'local_datacurso_heatmap', 2);
        $this->assertSame(['Week one', $fallback], array_slice($names, 1));
        $this->assertNotSame(
            get_string('story:sections:fallback', 'local_datacurso_heatmap', 0),
            $names[0],
            'the first section keeps its Moodle name'
        );
    }

    public function test_the_trend_window_and_its_quiet_end(): void {
        global $DB;
        $data = $this->course();
        $this->setUser($data['teacher']);
        // Every visit a week ago: the last days of the chart have nobody.
        $DB->delete_records('local_datacurso_heatmap_daily', ['courseid' => $data['course']->id]);
        $this->ai_views($data['course'], $data['cmids'][0], $data['students'], 7);
        [$start, $end] = $this->last_days(10);

        $story = builder::build($data['course'], $start, $end, 0);

        $days = $story['trend']['days'];
        $this->assertSame($days[0]['date'], $story['trend']['windowfrom']);
        $this->assertSame(end($days)['date'], $story['trend']['windowto']);
        $quiet = $story['trend']['quiet'];
        $this->assertNotNull($quiet);
        $this->assertGreaterThanOrEqual(5, $quiet['days']);
        $this->assertSame(count($days) - $quiet['start'], $quiet['days']);
        $this->assertSame($days[$quiet['start']]['date'], $quiet['from']);
    }

    public function test_trend_lists_each_day_and_the_busiest_one(): void {
        // Daily rows are UTC days: in UTC the last day of the period lines up with today's row at any hour.
        $this->setTimezone('UTC');
        $data = $this->course();
        $this->setUser($data['teacher']);
        [$start, $end] = $this->last_days(10);

        $story = builder::build($data['course'], $start, $end, 0);

        $this->assertFalse($story['trend']['truncated']);
        $this->assertCount(10, $story['trend']['days']);
        $this->assertSame(6, $story['trend']['busiest']['count']);
        $this->assertNull($story['trend']['quiet'], 'students came in today');
    }

    public function test_a_period_longer_than_31_days_shows_the_last_31_and_says_so(): void {
        $data = $this->course();
        $this->setUser($data['teacher']);
        [$start, $end] = $this->last_days(60);

        $story = builder::build($data['course'], $start, $end, 0);

        $this->assertTrue($story['trend']['truncated']);
        $this->assertCount(31, $story['trend']['days']);
    }

    public function test_a_course_without_data_has_zero_movement_and_no_stars(): void {
        $this->resetAfterTest();
        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');
        set_config('mincohortsize', 5, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        for ($i = 0; $i < 5; $i++) {
            $this->getDataGenerator()->create_and_enrol($course, 'student');
        }
        $this->setAdminUser();
        [$start, $end] = $this->last_days(10);

        $story = builder::build($course, $start, $end, 0);

        $this->assertSame(0, $story['movement']['views']);
        $this->assertSame(0, $story['movement']['active']);
        $this->assertSame([], $story['stars']);
        $this->assertNull($story['trend']['busiest']);
    }

    public function test_a_course_without_trackable_students_says_so_instead_of_failing(): void {
        $this->resetAfterTest();
        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');
        set_config('mincohortsize', 5, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $this->setAdminUser();
        [$start, $end] = $this->last_days(10);

        $story = builder::build($course, $start, $end, 0);

        $this->assertSame(0, $story['population']);
        $this->assertFalse($story['suppressed']);
        $this->assertSame(0, $story['movement']['active']);
        $this->assertSame('nostudents', $story['emptyreason']);
    }

    public function test_an_empty_group_says_there_are_no_students_instead_of_failing(): void {
        $data = $this->course();
        $this->setUser($data['teacher']);
        $group = $this->getDataGenerator()->create_group(['courseid' => $data['course']->id, 'name' => 'Empty']);
        [$start, $end] = $this->last_days(10);

        $story = builder::build($data['course'], $start, $end, (int) $group->id);

        $this->assertSame(0, $story['population']);
        $this->assertSame(0, $story['movement']['active']);
        $this->assertSame('nostudents', $story['emptyreason']);
    }

    public function test_a_stored_matrix_counting_more_students_than_today_hides_every_figure(): void {
        global $DB;
        $data = $this->ai_course(6);
        set_config('snapshotsenabled', 1, 'local_datacurso_heatmap');
        $this->setUser($data['teacher']);
        [$start, $end] = $this->last_days(10);
        // The first story stores the matrix of the six students.
        builder::build($data['course'], $start, $end, 0);
        // Four students leave without any event, so the stored matrix still counts six.
        foreach (array_slice($data['students'], 0, 4) as $student) {
            $DB->delete_records('user_enrolments', ['userid' => $student->id]);
        }
        snapshot::reset_request_state();
        population::reset_cache();

        $story = builder::build($data['course'], $start, $end, 0);

        $this->assertTrue($story['suppressed']);
        $this->assertSame(2, $story['population']);
        $this->assertNull($story['movement']['active']);
        $this->assertSame([], $story['activities']);
    }

    /**
     * Rows of the stored views of a course, as they are in the table now.
     *
     * @param int $courseid Course id.
     * @param callable|null $rewrite Optional change applied to the decoded payload of every matrix row.
     * @return \stdClass[] The rows.
     */
    private function stored_rows(int $courseid, ?callable $rewrite = null): array {
        global $DB;
        $rows = array_values($DB->get_records('local_datacurso_heatmap_snap', ['courseid' => $courseid]));
        foreach ($rows as $row) {
            if ($rewrite !== null && strpos($row->viewkey, 'matrix') === 0) {
                $row->payload = json_encode($rewrite(json_decode($row->payload, true)));
            }
            unset($row->id);
        }
        return $rows;
    }

    /**
     * Put stored rows back, as if no enrolment event had ever refreshed them (a row built before
     * the observers existed, or enrolments that end by their end date, which fire no event).
     *
     * @param \stdClass[] $rows Rows from {@see self::stored_rows()}.
     * @return void
     */
    private function restore_rows(array $rows): void {
        global $DB;
        foreach ($rows as $row) {
            $DB->insert_record('local_datacurso_heatmap_snap', $row);
        }
        snapshot::reset_request_state();
        population::reset_cache();
    }

    public function test_finding_1_students_enrolled_after_a_stored_empty_matrix_are_not_reported_as_no_students(): void {
        global $DB;
        $data = $this->ai_course(6);
        set_config('snapshotsenabled', 1, 'local_datacurso_heatmap');
        $this->setUser($data['teacher']);
        [$start, $end] = $this->last_days(10);
        builder::build($data['course'], $start, $end, 0);
        // A matrix stored when the course still had no students (a row built before the floor guard).
        $legacy = $this->stored_rows($data['course']->id, function (array $payload): array {
            $payload['data']['all'] = ['population' => 0, 'suppressed' => false, 'metrics' => []];
            return $payload;
        });
        $DB->delete_records('local_datacurso_heatmap_snap', ['courseid' => $data['course']->id]);
        $this->restore_rows($legacy);
        $newstudents = [];
        for ($i = 0; $i < 5; $i++) {
            $newstudents[] = $this->getDataGenerator()->create_and_enrol($data['course'], 'student');
        }
        $this->ai_views($data['course'], $data['cmids'][0], $newstudents, 0);
        snapshot::reset_request_state();
        population::reset_cache();

        $story = builder::build($data['course'], $start, $end, 0);

        $this->assertNotSame('nostudents', $story['emptyreason']);
        $this->assertGreaterThan(0, $story['population']);
    }

    public function test_finding_1_a_stored_empty_matrix_never_says_no_students_over_today_students_even_without_an_event(): void {
        global $DB;
        $data = $this->ai_course(6);
        set_config('snapshotsenabled', 1, 'local_datacurso_heatmap');
        $this->setUser($data['teacher']);
        [$start, $end] = $this->last_days(10);
        builder::build($data['course'], $start, $end, 0);
        $legacy = $this->stored_rows($data['course']->id, function (array $payload): array {
            $payload['data']['all'] = ['population' => 0, 'suppressed' => false, 'metrics' => []];
            return $payload;
        });
        $DB->delete_records('local_datacurso_heatmap_snap', ['courseid' => $data['course']->id]);
        // The row is fresh for the course revision and nothing refreshes it.
        $this->restore_rows($legacy);

        $story = builder::build($data['course'], $start, $end, 0);

        $this->assertNotSame('nostudents', $story['emptyreason']);
        $this->assertSame(6, $story['population']);
    }

    public function test_finding_2_participation_never_exceeds_the_population_after_more_students_enrol(): void {
        $data = $this->ai_course(6);
        set_config('snapshotsenabled', 1, 'local_datacurso_heatmap');
        $this->setUser($data['teacher']);
        [$start, $end] = $this->last_days(10);
        // The first story stores the matrix of the six students.
        builder::build($data['course'], $start, $end, 0);
        $newstudents = [];
        for ($i = 0; $i < 4; $i++) {
            $newstudents[] = $this->getDataGenerator()->create_and_enrol($data['course'], 'student');
        }
        $this->ai_views($data['course'], $data['cmids'][0], $newstudents, 0);
        snapshot::reset_request_state();
        population::reset_cache();

        $story = builder::build($data['course'], $start, $end, 0);

        $this->assertLessThanOrEqual($story['population'], $story['movement']['active']);
        $this->assertSame(10, $story['population']);
        $this->assertSame(10, $story['movement']['active']);
    }

    public function test_finding_2_participation_never_exceeds_the_population_when_no_event_refreshed_the_matrix(): void {
        global $DB;
        $data = $this->ai_course(6);
        set_config('snapshotsenabled', 1, 'local_datacurso_heatmap');
        $this->setUser($data['teacher']);
        [$start, $end] = $this->last_days(10);
        builder::build($data['course'], $start, $end, 0);
        $stored = $this->stored_rows($data['course']->id);
        $newstudents = [];
        for ($i = 0; $i < 4; $i++) {
            $newstudents[] = $this->getDataGenerator()->create_and_enrol($data['course'], 'student');
        }
        $this->ai_views($data['course'], $data['cmids'][0], $newstudents, 0);
        // Put back the six-student rows, as an enrolment that fires no event would leave them.
        $DB->delete_records('local_datacurso_heatmap_snap', ['courseid' => $data['course']->id]);
        $this->restore_rows($stored);

        $story = builder::build($data['course'], $start, $end, 0);

        $this->assertLessThanOrEqual($story['population'], $story['movement']['active']);
    }

    public function test_a_group_under_the_minimum_hides_every_figure(): void {
        $data = $this->course();
        $this->setUser($data['teacher']);
        $group = $this->getDataGenerator()->create_group(['courseid' => $data['course']->id, 'name' => 'Small']);
        $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $data['students'][0]->id]);
        [$start, $end] = $this->last_days(10);

        $story = builder::build($data['course'], $start, $end, (int) $group->id);

        $this->assertTrue($story['suppressed']);
        $this->assertSame('Small', $story['groupname']);
        $this->assertNull($story['movement']['active']);
        $this->assertSame([], $story['activities']);
        $this->assertSame([], $story['stars']);
        $this->assertSame([], $story['sections']);
        $this->assertNull($story['previous']);
    }

    public function test_separate_groups_refuse_a_foreign_group(): void {
        $data = $this->course();
        $course = $data['course'];
        $course->groupmode = SEPARATEGROUPS;
        $course->groupmodeforce = 1;
        update_course($course);
        $mine = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $other = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        $this->getDataGenerator()->create_group_member(['groupid' => $mine->id, 'userid' => $teacher->id]);
        $this->setUser($teacher);
        [$start, $end] = $this->last_days(10);

        $this->expectException(\moodle_exception::class);
        builder::build(get_course($course->id), $start, $end, (int) $other->id);
    }

    public function test_serve_only_without_prepared_data_is_pending_with_every_missing_view(): void {
        $data = $this->ai_course(6);
        $this->setUser($data['teacher']);
        set_config('snapshotsenabled', 1, 'local_datacurso_heatmap');
        snapshot::set_serveonly(true);
        [$start, $end] = $this->last_days(10);

        try {
            builder::build($data['course'], $start, $end, 0);
            $this->fail('A story of unprepared data must be pending');
        } catch (snapshot_pending $exception) {
            $this->assertGreaterThanOrEqual(2, count($exception->keys));
        }
    }

    public function test_no_key_or_value_identifies_a_student(): void {
        $data = $this->course();
        $this->setUser($data['teacher']);
        [$start, $end] = $this->last_days(10);

        $story = builder::build($data['course'], $start, $end, 0);

        $this->assert_no_student_data($story, $data['students']);
    }
}
