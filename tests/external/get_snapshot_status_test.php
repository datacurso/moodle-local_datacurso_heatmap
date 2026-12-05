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

namespace local_datacurso_heatmap\external;

use core_external\external_api;
use local_datacurso_heatmap\local\availability;
use local_datacurso_heatmap\local\population;
use local_datacurso_heatmap\local\report;

/**
 * The "Calculating…" poll as a web service function: declaration, input checks, permissions,
 * group access and the session lock.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\external\get_snapshot_status
 */
final class get_snapshot_status_test extends \advanced_testcase {
    /**
     * A course with an editing teacher and a student.
     *
     * @return array{course: \stdClass, teacher: \stdClass, student: \stdClass}
     */
    private function course_fixture(): array {
        $this->resetAfterTest();
        population::reset_cache();
        report::reset_request_cache();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $generator->create_module('page', ['course' => $course->id]);
        return [
            'course' => $course,
            'teacher' => $generator->create_and_enrol($course, 'editingteacher'),
            'student' => $generator->create_and_enrol($course, 'student'),
        ];
    }

    /**
     * Call the function and return the error code it answers with.
     *
     * @param int $courseid Course id.
     * @param array $keys View keys.
     * @param int $since Page render time.
     * @param int $groupid Group id.
     * @return string Error code.
     */
    private function error_code(int $courseid, array $keys, int $since, int $groupid = 0): string {
        try {
            get_snapshot_status::execute($courseid, $groupid, $since, $keys);
        } catch (\moodle_exception $exception) {
            return $exception->errorcode;
        }
        $this->fail('The poll must be refused.');
    }

    public function test_function_is_declared_for_ajax_as_a_read_with_a_read_only_session(): void {
        $this->resetAfterTest();
        $info = external_api::external_function_info('local_datacurso_heatmap_get_snapshot_status');

        $this->assertSame(get_snapshot_status::class, ltrim($info->classname, '\\'));
        $this->assertSame('read', $info->type);
        $this->assertTrue((bool) $info->allowed_from_ajax);
        $this->assertTrue((bool) $info->loginrequired);
        $this->assertTrue((bool) $info->readonlysession);
        $this->assertSame('local/datacurso_heatmap:viewreport', $info->capabilities);
    }

    /**
     * Case: MDL-CTR-002.
     * Case: MDL-UNIT-021.
     */
    public function test_a_teacher_gets_the_readiness_flags(): void {
        $fixture = $this->course_fixture();
        $this->setUser($fixture['teacher']);

        $result = get_snapshot_status::execute((int) $fixture['course']->id, 0, time(), ['matrix:last30']);

        $result = external_api::clean_returnvalue(get_snapshot_status::execute_returns(), $result);
        $this->assertSame(['ready', 'retryafter'], array_keys($result));
        $this->assertIsBool($result['ready']);
        $this->assertGreaterThanOrEqual(0, $result['retryafter']);
    }

    /**
     * Case: MDL-CTR-002.
     */
    public function test_malformed_input_is_an_invalid_request(): void {
        $fixture = $this->course_fixture();
        $courseid = (int) $fixture['course']->id;
        $this->setUser($fixture['teacher']);
        $elevenkeys = array_map(fn(int $day): string => 'matrix:last' . $day, range(1, 11));

        $this->assertSame('invalidrequest', $this->error_code($courseid, ['NOT A KEY'], time()));
        $this->assertSame('invalidrequest', $this->error_code($courseid, [], time()));
        $this->assertSame('invalidrequest', $this->error_code($courseid, $elevenkeys, time()));
        $this->assertSame('invalidrequest', $this->error_code($courseid, ['matrix:last30'], -1));
        $this->assertSame('invalidrequest', $this->error_code($courseid, ['matrix:last30'], time(), -5));
        $this->assertSame('invalidrequest', $this->error_code(999999, ['matrix:last30'], time()));
    }

    /**
     * Case: MDL-CTR-002.
     */
    public function test_a_student_cannot_poll_the_build_state(): void {
        $fixture = $this->course_fixture();
        $this->setUser($fixture['student']);

        $this->assertSame('accessdenied', $this->error_code((int) $fixture['course']->id, ['matrix:last30'], time()));
    }

    public function test_a_user_outside_the_course_must_log_into_it(): void {
        $fixture = $this->course_fixture();
        $this->setUser($this->getDataGenerator()->create_user());

        $this->assertSame('requirelogin', $this->error_code((int) $fixture['course']->id, ['matrix:last30'], time()));
    }

    public function test_a_course_where_the_heatmap_is_off_answers_unavailable(): void {
        $fixture = $this->course_fixture();
        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', (string) $fixture['course']->id, 'local_datacurso_heatmap');
        availability::reset_cache();
        $this->setUser($fixture['teacher']);

        $this->assertSame('unavailable', $this->error_code((int) $fixture['course']->id, ['matrix:last30'], time()));
    }

    /**
     * Case: MDL-CTR-002.
     */
    public function test_a_separate_groups_teacher_cannot_poll_another_group(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $generator->create_module('page', ['course' => $course->id]);
        $own = $generator->create_group(['courseid' => $course->id]);
        $other = $generator->create_group(['courseid' => $course->id]);
        $teacher = $generator->create_and_enrol($course, 'teacher');
        $generator->create_group_member(['groupid' => $own->id, 'userid' => $teacher->id]);
        $this->setUser($teacher);

        $this->assertSame('invalidgroup', $this->error_code((int) $course->id, ['matrix:last30'], time(), (int) $other->id));
    }

    /**
     * Case: MDL-CTR-002.
     * Case: MDL-INT-022.
     */
    public function test_a_teacher_without_any_group_builds_nothing(): void {
        global $DB;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $generator->create_module('page', ['course' => $course->id]);
        $generator->create_group(['courseid' => $course->id]);
        $this->setUser($generator->create_and_enrol($course, 'teacher'));

        $result = get_snapshot_status::execute((int) $course->id, 0, time() - HOURSECS, ['matrix:last30']);

        $this->assertSame(['ready' => true, 'retryafter' => 0], $result);
        $this->assertFalse($DB->record_exists('local_datacurso_heatmap_snap', ['courseid' => $course->id]));
    }

    /**
     * The session lock is released before the availability check and the (possibly long) inline
     * build, so other requests of the same user never wait behind a poll.
     */
    public function test_the_session_lock_is_released_before_the_build(): void {
        $source = file_get_contents(__DIR__ . '/../../classes/external/get_snapshot_status.php');

        $contextposition = strpos($source, 'self::validate_context(');
        $closeposition = strpos($source, '\core\session\manager::write_close()');
        $availabilityposition = strpos($source, 'availability::require_enabled(');
        $statusposition = strpos($source, '= snapshot::status(');

        $this->assertNotFalse($contextposition);
        $this->assertNotFalse($closeposition);
        $this->assertNotFalse($availabilityposition);
        $this->assertNotFalse($statusposition);
        $this->assertLessThan($closeposition, $contextposition);
        $this->assertLessThan($availabilityposition, $closeposition);
        $this->assertLessThan($statusposition, $availabilityposition);
    }
}
