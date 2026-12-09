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

require_once(__DIR__ . '/../fixtures/failing_lock_factory.php');

/**
 * A course whose snapshot build throws must not stop the rest of the prebuild stage.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\snapshot_builder
 */
final class snapshot_builder_failure_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        \local_datacurso_heatmap\failing_lock_factory::$failon = '';
        snapshot::reset_request_state();
        course_revision::reset_cache();
        report::reset_request_cache();
    }

    /**
     * The first course of the stage throws: the others are still built and the failing one stays
     * dirty so the next run retries it.
     *
     * The failing build throws a RuntimeException: a lock factory test double throws when it is
     * asked for that course's lock. The failing course is the most recently viewed, so the stage
     * reaches it first.
     */
    public function test_a_failing_course_does_not_stop_the_stage_and_stays_dirty(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $broken = $gen->create_course();
        $okone = $gen->create_course();
        $oktwo = $gen->create_course();
        course_revision::bump([$broken->id, $okone->id, $oktwo->id]);
        foreach ([$broken->id, $okone->id, $oktwo->id] as $courseid) {
            course_revision::touch_viewed($courseid);
        }
        $DB->set_field('local_datacurso_heatmap_crev', 'lastviewed', time() + 100, ['courseid' => $broken->id]);
        course_revision::reset_cache();
        $CFG->lock_factory = '\\local_datacurso_heatmap\\failing_lock_factory';
        \local_datacurso_heatmap\failing_lock_factory::$failon = 'snapc_' . $broken->id;

        $this->expectOutputRegex('/course ' . $broken->id . ' failed/');
        $built = snapshot_builder::run_stage(time() + 60);

        $this->assertSame(2, $built);
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $broken->id]));
        $this->assertGreaterThan(0, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $okone->id]));
        $this->assertGreaterThan(0, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $oktwo->id]));
        $this->assertSame(1, (int) $DB->get_field('local_datacurso_heatmap_crev', 'dirty', ['courseid' => $broken->id]));
        $this->assertSame(0, (int) $DB->get_field('local_datacurso_heatmap_crev', 'dirty', ['courseid' => $okone->id]));
    }

    /**
     * A failing course is recorded in the failure store; once it builds fine again the entry is cleared.
     */
    public function test_a_failure_is_recorded_then_cleared_when_the_course_builds_again(): void {
        global $CFG;
        $this->resetAfterTest();
        $broken = $this->getDataGenerator()->create_course();
        course_revision::bump([$broken->id]);
        course_revision::touch_viewed($broken->id);
        $CFG->lock_factory = '\\local_datacurso_heatmap\\failing_lock_factory';
        \local_datacurso_heatmap\failing_lock_factory::$failon = 'snapc_' . $broken->id;

        $this->expectOutputRegex('/course ' . $broken->id . ' failed/');
        snapshot_builder::run_stage(time() + 60);

        $failed = course_failures::list();
        $this->assertCount(1, $failed);
        $this->assertSame((int) $broken->id, $failed[0]['courseid']);
        $this->assertSame('snap', $failed[0]['calc']);
        $this->assertSame(1, $failed[0]['count']);

        \local_datacurso_heatmap\failing_lock_factory::$failon = '';
        snapshot_builder::run_stage(time() + 60);

        $this->assertSame([], course_failures::list());
    }
}
