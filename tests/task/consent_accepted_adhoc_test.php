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

namespace local_datacurso_heatmap\task;

use local_datacurso_heatmap\local\consent;
use local_datacurso_heatmap\local\course_revision;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/consent_fixtures.php');

/**
 * The acceptance task: refreshes the prepared views of the user's courses inside the consent scope.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\task\consent_accepted_adhoc
 */
final class consent_accepted_adhoc_test extends \advanced_testcase {
    use \local_datacurso_heatmap\consent_fixtures;

    protected function setUp(): void {
        parent::setUp();
        consent::reset_cache();
        course_revision::reset_cache();
    }

    protected function tearDown(): void {
        consent::reset_cache();
        parent::tearDown();
    }

    /**
     * Build the task for a user.
     *
     * @param int $userid User id.
     * @return consent_accepted_adhoc
     */
    private function task_for(int $userid): consent_accepted_adhoc {
        $task = new consent_accepted_adhoc();
        $task->set_custom_data(['userid' => $userid]);
        return $task;
    }

    /**
     * Running the task refreshes only the user's courses inside the consent scope.
     */
    public function test_refreshes_only_the_courses_in_scope_the_user_is_in(): void {
        $this->resetAfterTest();
        $inside = $this->getDataGenerator()->create_course();
        $outside = $this->getDataGenerator()->create_course();
        $elsewhere = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $inside->id, 'student');
        $this->getDataGenerator()->enrol_user($student->id, $outside->id, 'student');
        $version = $this->create_consent_policy();
        $this->enable_consent('objection', (int) $version->get('policyid'));
        $this->set_consent_scope('selected', [(int) $inside->id, (int) $elsewhere->id]);
        $before = [];
        foreach ([$inside, $outside, $elsewhere] as $course) {
            $before[$course->id] = course_revision::get((int) $course->id)->datarev;
        }
        course_revision::reset_cache();

        $this->task_for((int) $student->id)->execute();

        course_revision::reset_cache();
        $this->assertGreaterThan($before[$inside->id], course_revision::get((int) $inside->id)->datarev);
        $this->assertSame($before[$outside->id], course_revision::get((int) $outside->id)->datarev);
        $this->assertSame($before[$elsewhere->id], course_revision::get((int) $elsewhere->id)->datarev);
    }

    /**
     * With the gate switched off by the time cron runs, nothing is touched.
     */
    public function test_does_nothing_when_the_gate_is_off(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $before = course_revision::get((int) $course->id)->datarev;
        course_revision::reset_cache();

        $this->task_for((int) $student->id)->execute();

        course_revision::reset_cache();
        $this->assertSame($before, course_revision::get((int) $course->id)->datarev);
    }
}
