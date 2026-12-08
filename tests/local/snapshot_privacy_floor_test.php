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

global $CFG;
require_once($CFG->dirroot . '/local/datacurso_heatmap/tests/fixtures/ai_fixtures.php');

/**
 * A stored snapshot is never served once today's population is under the minimum group size.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\snapshot
 * @covers \local_datacurso_heatmap\local\population::below_floor
 */
final class snapshot_privacy_floor_test extends \advanced_testcase {
    use \local_datacurso_heatmap\ai_fixtures;

    protected function setUp(): void {
        parent::setUp();
        snapshot::reset_request_state();
    }

    protected function tearDown(): void {
        snapshot::reset_request_state();
        population::reset_cache();
        parent::tearDown();
    }

    /**
     * The period of the last 10 days, ending tomorrow at midnight.
     *
     * @return int[] [start, end].
     */
    private function period(): array {
        $end = usergetmidnight(time()) + DAYSECS;
        return [$end - 10 * DAYSECS, $end];
    }

    /**
     * A six-student course whose map, calendar and findings are all stored.
     *
     * @return array {@see ai_fixtures::ai_course()} plus the period as 'start' and 'end'.
     */
    private function stored_course(): array {
        $data = $this->ai_course(6);
        set_config('snapshotsenabled', 1, 'local_datacurso_heatmap');
        $this->setUser($data['teacher']);
        [$start, $end] = $this->period();
        $course = $data['course'];
        $this->assertFalse(report::matrix_bundle($course, $start, $end, 0)['all']['suppressed']);
        $this->assertFalse(calendar::grid_payload($course, $start, $end, 0)['suppressed']);
        // A stored finding, whatever the rules would say today.
        snapshot::fetch('findings', $course, $start, $end, 0, fn() => [['id' => 'stored', 'population' => 6]]);
        $this->assertNotEmpty(findings::compute($course, $start, $end, 0));
        return $data + ['start' => $start, 'end' => $end];
    }

    /**
     * Four students leave without any event, so the stored rows are not marked stale.
     *
     * @param array $data {@see self::stored_course()}.
     */
    private function four_students_leave(array $data): void {
        global $DB;
        foreach (array_slice($data['students'], 0, 4) as $student) {
            $DB->delete_records('user_enrolments', ['userid' => $student->id]);
        }
        snapshot::reset_request_state();
        population::reset_cache();
    }

    public function test_the_map_is_suppressed_when_the_population_drops_under_the_floor(): void {
        $data = $this->stored_course();
        $this->four_students_leave($data);

        $bundle = report::matrix_bundle($data['course'], $data['start'], $data['end'], 0);

        $this->assertTrue($bundle['all']['suppressed']);
        $this->assertSame(2, $bundle['all']['population']);
        $this->assertSame([], $bundle['all']['metrics']);
        $matrix = report::matrix($data['course'], $data['start'], $data['end'], 0);
        $this->assertTrue($matrix['suppressed']);
        $this->assertSame([], $matrix['metrics']);
    }

    public function test_the_calendar_is_suppressed_when_the_population_drops_under_the_floor(): void {
        $data = $this->stored_course();
        $this->four_students_leave($data);

        $grid = calendar::grid_payload($data['course'], $data['start'], $data['end'], 0);
        $trend = calendar::daily_trend($data['course'], $data['start'], $data['end'], 0);

        $this->assertTrue($grid['suppressed']);
        $this->assertSame(2, $grid['population']);
        $this->assertArrayNotHasKey('cells', $grid);
        $this->assertTrue($trend['suppressed']);
        $this->assertSame([], $trend['days']);
    }

    public function test_the_findings_are_empty_when_the_population_drops_under_the_floor(): void {
        $data = $this->stored_course();
        $this->four_students_leave($data);

        $this->assertSame([], findings::compute($data['course'], $data['start'], $data['end'], 0));
    }

    public function test_a_stale_row_is_not_served_under_the_floor_either(): void {
        global $DB;
        $data = $this->stored_course();
        $this->four_students_leave($data);
        // Age the stored rows so they are stale rather than fresh.
        $DB->set_field('local_datacurso_heatmap_snap', 'datarev', -1, ['courseid' => $data['course']->id]);
        snapshot::reset_request_state();
        course_revision::reset_cache();

        $this->assertSame([], findings::compute($data['course'], $data['start'], $data['end'], 0));
        $this->assertTrue(report::matrix_bundle($data['course'], $data['start'], $data['end'], 0)['all']['suppressed']);
    }

    public function test_a_group_under_the_floor_is_not_served_from_the_course_snapshot(): void {
        $data = $this->stored_course();
        $group = $this->getDataGenerator()->create_group(['courseid' => $data['course']->id]);
        foreach ($data['students'] as $student) {
            $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $student->id]);
        }
        population::reset_cache();
        snapshot::reset_request_state();
        $groupid = (int) $group->id;
        $stored = snapshot::fetch('findings', $data['course'], $data['start'], $data['end'], $groupid, fn() => [['id' => 'g']]);
        $this->assertNotEmpty($stored);
        global $DB;
        foreach (array_slice($data['students'], 0, 4) as $student) {
            $DB->delete_records('groups_members', ['groupid' => $group->id, 'userid' => $student->id]);
        }
        population::reset_cache();
        snapshot::reset_request_state();

        $this->assertSame([], findings::compute($data['course'], $data['start'], $data['end'], $groupid));
    }

    public function test_above_the_floor_the_stored_snapshot_is_still_served(): void {
        $data = $this->stored_course();
        snapshot::reset_request_state();
        population::reset_cache();

        $found = findings::compute($data['course'], $data['start'], $data['end'], 0);
        $bundle = report::matrix_bundle($data['course'], $data['start'], $data['end'], 0);

        $this->assertSame([['id' => 'stored', 'population' => 6]], $found, 'The stored row is served as it was');
        $this->assertFalse($bundle['all']['suppressed']);
        $this->assertSame(6, $bundle['all']['population']);
        $this->assertSame(0, snapshot::computecount(), 'Nothing is recomputed above the floor');
    }

    public function test_below_floor_follows_the_minimum_group_size_setting(): void {
        $data = $this->ai_course(6);
        $courseid = (int) $data['course']->id;

        $this->assertFalse(population::below_floor($courseid, 0));
        set_config('mincohortsize', 10, 'local_datacurso_heatmap');
        $this->assertTrue(population::below_floor($courseid, 0));
    }
}
