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
use local_datacurso_heatmap\local\refresh;
use local_datacurso_heatmap\task\aggregate_now_adhoc;

/**
 * "Refresh now" and its data token as web service functions: declaration, permissions, the
 * 5-minute cooldown and the closed error codes.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\external\request_refresh
 * @covers \local_datacurso_heatmap\external\get_refresh_status
 */
final class refresh_functions_test extends \advanced_testcase {
    /**
     * A course with an editing teacher and a student.
     *
     * @return array{course: \stdClass, teacher: \stdClass, student: \stdClass}
     */
    private function course_fixture(): array {
        $this->resetAfterTest();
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
     * Call a function and return the error code it answers with.
     *
     * @param callable $call The call.
     * @return string Error code.
     */
    private function error_code(callable $call): string {
        try {
            $call();
        } catch (\moodle_exception $exception) {
            return $exception->errorcode;
        }
        $this->fail('The call must be refused.');
    }

    public function test_functions_are_declared_for_ajax_with_their_type_and_capability(): void {
        $this->resetAfterTest();
        $expected = [
            'local_datacurso_heatmap_request_refresh' => [request_refresh::class, 'write'],
            'local_datacurso_heatmap_get_refresh_status' => [get_refresh_status::class, 'read'],
        ];
        foreach ($expected as $name => [$class, $type]) {
            $info = external_api::external_function_info($name);
            $this->assertSame(ltrim($class, '\\'), ltrim($info->classname, '\\'), $name);
            $this->assertSame($type, $info->type, $name);
            $this->assertTrue((bool) $info->allowed_from_ajax, $name);
            $this->assertTrue((bool) $info->loginrequired, $name);
            $this->assertSame('local/datacurso_heatmap:viewreport', $info->capabilities, $name);
        }
    }

    /**
     * Case: MDL-INT-019.
     */
    public function test_a_teacher_queues_a_refresh(): void {
        $fixture = $this->course_fixture();
        $this->setUser($fixture['teacher']);

        $result = request_refresh::execute((int) $fixture['course']->id);

        $result = external_api::clean_returnvalue(request_refresh::execute_returns(), $result);
        $this->assertSame(['queued' => true, 'retryafter' => 0], $result);
        $this->assertNotEmpty(\core\task\manager::get_adhoc_tasks(aggregate_now_adhoc::class));
    }

    /**
     * Case: MDL-INT-019.
     */
    public function test_a_second_refresh_inside_the_cooldown_answers_the_wait(): void {
        $fixture = $this->course_fixture();
        $this->setUser($fixture['teacher']);
        request_refresh::execute((int) $fixture['course']->id);

        $result = request_refresh::execute((int) $fixture['course']->id);

        $this->assertFalse($result['queued']);
        $this->assertGreaterThan(0, $result['retryafter']);
        $this->assertLessThanOrEqual(300, $result['retryafter']);
        $this->assertCount(1, \core\task\manager::get_adhoc_tasks(aggregate_now_adhoc::class));
    }

    /**
     * Case: MDL-INT-019.
     */
    public function test_a_student_is_denied_without_the_reason(): void {
        $fixture = $this->course_fixture();
        $this->setUser($fixture['student']);

        $code = $this->error_code(fn() => request_refresh::execute((int) $fixture['course']->id));

        $this->assertSame('accessdenied', $code);
        $this->assertEmpty(\core\task\manager::get_adhoc_tasks(aggregate_now_adhoc::class));
    }

    /**
     * Case: MDL-INT-019.
     */
    public function test_a_user_outside_the_course_cannot_refresh(): void {
        $fixture = $this->course_fixture();
        $this->setUser($this->getDataGenerator()->create_user());

        $code = $this->error_code(fn() => request_refresh::execute((int) $fixture['course']->id));

        $this->assertSame('invalidrequest', $code);
        $this->assertEmpty(\core\task\manager::get_adhoc_tasks(aggregate_now_adhoc::class));
    }

    public function test_a_missing_course_is_an_invalid_request(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $this->assertSame('invalidrequest', $this->error_code(fn() => request_refresh::execute(999999)));
        $this->assertSame('invalidrequest', $this->error_code(fn() => get_refresh_status::execute(999999)));
    }

    public function test_a_course_where_the_heatmap_is_off_cannot_refresh(): void {
        $fixture = $this->course_fixture();
        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', (string) $fixture['course']->id, 'local_datacurso_heatmap');
        availability::reset_cache();
        $this->setUser($fixture['teacher']);

        $code = $this->error_code(fn() => request_refresh::execute((int) $fixture['course']->id));

        $this->assertSame('invalidrequest', $code);
        $this->assertEmpty(\core\task\manager::get_adhoc_tasks(aggregate_now_adhoc::class));
    }

    /**
     * Case: MDL-E2E-012.
     */
    public function test_the_status_answers_the_data_token_and_denies_a_student(): void {
        $fixture = $this->course_fixture();
        $courseid = (int) $fixture['course']->id;
        $this->setUser($fixture['teacher']);

        $result = get_refresh_status::execute($courseid);

        $result = external_api::clean_returnvalue(get_refresh_status::execute_returns(), $result);
        $this->assertSame(['token' => refresh::data_token($courseid)], $result);

        $this->setUser($fixture['student']);
        $this->assertSame('accessdenied', $this->error_code(fn() => get_refresh_status::execute($courseid)));
    }

    public function test_the_status_token_covers_the_page_groups_and_refuses_a_foreign_group(): void {
        $fixture = $this->course_fixture();
        $courseid = (int) $fixture['course']->id;
        $group = $this->getDataGenerator()->create_group(['courseid' => $courseid]);
        $foreign = $this->getDataGenerator()->create_group(['courseid' => $this->getDataGenerator()->create_course()->id]);
        $this->setUser($fixture['teacher']);

        $result = get_refresh_status::execute($courseid, [(int) $group->id]);

        $this->assertSame(refresh::data_token($courseid, [(int) $group->id]), $result['token']);
        $this->assertNotSame(refresh::data_token($courseid), $result['token']);
        $foreigncall = fn() => get_refresh_status::execute($courseid, [(int) $foreign->id]);
        $this->assertSame('invalidrequest', $this->error_code($foreigncall));
    }
}
