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

use local_datacurso_heatmap\local\consent;
use local_datacurso_heatmap\local\population;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/datacurso_heatmap/tests/fixtures/ai_fixtures.php');
require_once($CFG->dirroot . '/local/datacurso_heatmap/tests/fixtures/consent_fixtures.php');

/**
 * Distinct tracked students with activity in a period, for the story's "how many came in".
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\story\active_students
 */
final class active_students_test extends \advanced_testcase {
    use \local_datacurso_heatmap\ai_fixtures;
    use \local_datacurso_heatmap\consent_fixtures;

    protected function tearDown(): void {
        population::reset_cache();
        consent::reset_cache();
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

    public function test_counts_each_student_once_across_activities_and_days(): void {
        $data = $this->ai_course(6);
        // Student 0 also opened the second page, and the first again two days ago.
        $this->ai_views($data['course'], $data['cmids'][0], array_slice($data['students'], 0, 2), 2);
        [$start, $end] = $this->last_days(10);

        $this->assertSame(6, active_students::count($data['course'], $start, $end, 0));
    }

    public function test_students_without_any_row_do_not_count(): void {
        $data = $this->ai_course(6);
        $this->getDataGenerator()->create_and_enrol($data['course'], 'student');
        [$start, $end] = $this->last_days(10);

        $this->assertSame(6, active_students::count($data['course'], $start, $end, 0));
    }

    public function test_rows_outside_the_period_do_not_count(): void {
        $data = $this->ai_course(5, ['startdate' => time() - 60 * DAYSECS]);
        $late = $this->getDataGenerator()->create_and_enrol($data['course'], 'student');
        $this->ai_views($data['course'], $data['cmids'][2], [$late], 40);
        [$start, $end] = $this->last_days(10);

        $this->assertSame(5, active_students::count($data['course'], $start, $end, 0));
    }

    public function test_a_row_with_no_view_time_or_click_does_not_count(): void {
        global $DB;
        $data = $this->ai_course(5);
        $idle = $this->getDataGenerator()->create_and_enrol($data['course'], 'student');
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $data['course']->id, 'cmid' => $data['cmids'][2], 'userid' => $idle->id,
            'day' => time() - (time() % DAYSECS), 'clicks' => 0, 'seconds' => 0, 'maxscroll' => 0,
            'views' => 0, 'rageclicks' => 0, 'deadclicks' => 0, 'timemodified' => time(),
        ]);
        [$start, $end] = $this->last_days(10);

        $this->assertSame(5, active_students::count($data['course'], $start, $end, 0));
    }

    public function test_teachers_and_other_courses_never_count(): void {
        $data = $this->ai_course(5);
        $other = $this->getDataGenerator()->create_course();
        $outsider = $this->getDataGenerator()->create_and_enrol($other, 'student');
        $this->ai_views($data['course'], $data['cmids'][0], [$data['teacher'], $outsider], 0);
        [$start, $end] = $this->last_days(10);

        $this->assertSame(5, active_students::count($data['course'], $start, $end, 0));
    }

    public function test_students_who_declined_consent_do_not_count(): void {
        $data = $this->ai_course(6);
        $version = $this->create_consent_policy();
        foreach (array_slice($data['students'], 0, 5) as $student) {
            $this->accept_policy($version->get('id'), (int) $student->id);
        }
        $this->decline_policy($version->get('id'), (int) $data['students'][5]->id);
        $this->enable_consent('required', (int) $version->get('policyid'));
        population::reset_cache();
        [$start, $end] = $this->last_days(10);

        $this->assertSame(5, active_students::count($data['course'], $start, $end, 0));
    }

    public function test_a_group_counts_only_its_members(): void {
        $data = $this->ai_course(8);
        $group = $this->getDataGenerator()->create_group(['courseid' => $data['course']->id]);
        foreach (array_slice($data['students'], 0, 6) as $student) {
            $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $student->id]);
        }
        [$start, $end] = $this->last_days(10);

        $this->assertSame(6, active_students::count($data['course'], $start, $end, (int) $group->id));
    }

    public function test_a_population_under_the_minimum_group_size_gives_null(): void {
        $data = $this->ai_course(4);
        [$start, $end] = $this->last_days(10);

        $this->assertNull(active_students::count($data['course'], $start, $end, 0));
    }

    public function test_a_period_without_rows_gives_zero(): void {
        $data = $this->ai_course(5, ['startdate' => time() - 90 * DAYSECS]);
        $end = usergetmidnight(time()) - 30 * DAYSECS;

        $this->assertSame(0, active_students::count($data['course'], $end - 10 * DAYSECS, $end, 0));
    }
}
