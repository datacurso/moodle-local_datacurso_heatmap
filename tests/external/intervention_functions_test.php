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
use local_datacurso_heatmap\local\intervention;
use local_datacurso_heatmap\local\population;
use local_datacurso_heatmap\local\report;

/**
 * Follow-up recipients and sending as web service functions: declaration, permissions, group
 * access, rate limits and the closed error codes.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\external\get_intervention_recipients
 * @covers \local_datacurso_heatmap\external\send_intervention
 */
final class intervention_functions_test extends \advanced_testcase {
    /** @var \stdClass Course fixture. */
    private \stdClass $course;

    /** @var \stdClass Visible activity of the course. */
    private \stdClass $activity;

    /** @var \stdClass Editing teacher (viewreport + intervene). */
    private \stdClass $teacher;

    /** @var \stdClass Enrolled student. */
    private \stdClass $student;

    /**
     * Course with one activity, an editing teacher and one student.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        population::reset_cache();
        report::reset_request_cache();
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');

        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $this->activity = $generator->create_module('page', ['course' => $this->course->id]);
        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher');
        $this->student = $generator->create_and_enrol($this->course, 'student', ['firstname' => 'Ana', 'lastname' => 'Pérez']);
    }

    /**
     * Ask for the recipients of the fixture's activity.
     *
     * @param array $overrides Parameters that replace the defaults.
     * @return array The answer.
     */
    private function recipients(array $overrides = []): array {
        $params = $overrides + $this->criterion();
        return get_intervention_recipients::execute(
            $params['courseid'],
            $params['cmid'],
            $params['criterion'],
            $params['from'],
            $params['to'],
            $params['groupid'] ?? 0,
            $params['cohort'] ?? 'all'
        );
    }

    /**
     * Send a follow-up about the fixture's activity.
     *
     * @param array $overrides Parameters that replace the defaults.
     * @return array The answer.
     */
    private function send(array $overrides = []): array {
        $params = $overrides + $this->criterion() + [
            'subject' => 'Reminder',
            'body' => 'Please open the activity.',
            'userids' => [(int) $this->student->id],
            'groupid' => 0,
        ];
        return send_intervention::execute(
            $params['courseid'],
            $params['cmid'],
            $params['criterion'],
            $params['from'],
            $params['to'],
            $params['subject'],
            $params['body'],
            $params['userids'],
            $params['groupid']
        );
    }

    /**
     * Criterion parameters of the fixture's activity.
     *
     * @return array
     */
    private function criterion(): array {
        return [
            'courseid' => (int) $this->course->id,
            'cmid' => (int) $this->activity->cmid,
            'criterion' => 'notviewed',
            // Zero-padded ISO dates: the fourth argument keeps userdate() from dropping the leading zero of the day.
            'from' => userdate(time() - DAYSECS, '%Y-%m-%d', 99, false),
            'to' => userdate(time(), '%Y-%m-%d', 99, false),
        ];
    }

    /**
     * Call a function and return the exception it answers with.
     *
     * @param callable $call The call.
     * @return \moodle_exception
     */
    private function refusal(callable $call): \moodle_exception {
        try {
            $call();
        } catch (\moodle_exception $exception) {
            return $exception;
        }
        $this->fail('The call must be refused.');
    }

    public function test_functions_are_declared_for_ajax_with_their_type_and_capability(): void {
        $expected = [
            'local_datacurso_heatmap_get_intervention_recipients' => [get_intervention_recipients::class, 'read'],
            'local_datacurso_heatmap_send_intervention' => [send_intervention::class, 'write'],
        ];
        foreach ($expected as $name => [$class, $type]) {
            $info = external_api::external_function_info($name);
            $this->assertSame(ltrim($class, '\\'), ltrim($info->classname, '\\'), $name);
            $this->assertSame($type, $info->type, $name);
            $this->assertTrue((bool) $info->allowed_from_ajax, $name);
            $this->assertTrue((bool) $info->loginrequired, $name);
            $this->assertSame('local/datacurso_heatmap:intervene', $info->capabilities, $name);
        }
    }

    /**
     * Case: MDL-CTR-003.
     * Case: MDL-INT-027.
     */
    public function test_a_teacher_gets_the_recipients_by_name_only_sorted(): void {
        $generator = $this->getDataGenerator();
        $generator->create_and_enrol($this->course, 'student', ['firstname' => 'Zoe', 'lastname' => 'Zapata']);
        $generator->create_and_enrol($this->course, 'student', ['firstname' => 'Bea', 'lastname' => 'Arias']);
        population::reset_cache();
        $this->setUser($this->teacher);

        $result = $this->recipients();

        $result = external_api::clean_returnvalue(get_intervention_recipients::execute_returns(), $result);
        $this->assertSame(['recipients', 'defaultsubject', 'defaultbody'], array_keys($result));
        $this->assertCount(3, $result['recipients']);
        $names = array_column($result['recipients'], 'fullname');
        $sorted = $names;
        sort($sorted, SORT_STRING);
        $this->assertSame($sorted, $names);
        foreach ($result['recipients'] as $recipient) {
            $this->assertSame(['id', 'fullname'], array_keys($recipient));
        }
        $this->assertNotEmpty($result['defaultsubject']);
        $this->assertNotEmpty($result['defaultbody']);
    }

    /**
     * Case: MDL-CTR-003.
     * Case: MDL-INT-021.
     */
    public function test_recipients_are_empty_below_the_minimum_group_size(): void {
        set_config('mincohortsize', 5, 'local_datacurso_heatmap');
        population::reset_cache();
        $this->setUser($this->teacher);

        $this->assertSame([], $this->recipients()['recipients']);
    }

    /**
     * Case: MDL-CTR-003.
     */
    public function test_a_student_never_resolves_names(): void {
        $this->setUser($this->student);

        $this->assertSame('accessdenied', $this->refusal(fn() => $this->recipients())->errorcode);
    }

    /**
     * Case: MDL-CTR-003.
     */
    public function test_bad_recipient_requests_are_invalid(): void {
        $this->setUser($this->teacher);

        $this->assertSame('invalidrequest', $this->refusal(fn() => $this->recipients(['criterion' => 'everyone']))->errorcode);
        $this->assertSame('invalidrequest', $this->refusal(fn() => $this->recipients(['cmid' => 0]))->errorcode);
        $this->assertSame('invalidrequest', $this->refusal(fn() => $this->recipients(['from' => '2026-13-45']))->errorcode);
        $this->assertSame('invalidrequest', $this->refusal(fn() => $this->recipients(['cohort' => 'middle']))->errorcode);
    }

    public function test_a_separate_groups_teacher_cannot_list_another_group(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $activity = $generator->create_module('page', ['course' => $course->id]);
        $own = $generator->create_group(['courseid' => $course->id]);
        $other = $generator->create_group(['courseid' => $course->id]);
        $teacher = $generator->create_and_enrol($course, 'teacher');
        $generator->create_group_member(['groupid' => $own->id, 'userid' => $teacher->id]);
        // A non-editing teacher allowed to send follow-ups, but without access to every group.
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'teacher']);
        assign_capability('local/datacurso_heatmap:intervene', CAP_ALLOW, $roleid, \context_course::instance($course->id));
        $this->setUser($teacher);
        $overrides = ['courseid' => (int) $course->id, 'cmid' => (int) $activity->cmid, 'groupid' => (int) $other->id];

        $this->assertSame('invalidrequest', $this->refusal(fn() => $this->recipients($overrides))->errorcode);
        $this->assertSame('invalidrequest', $this->refusal(fn() => $this->send($overrides))->errorcode);
    }

    /**
     * Case: MDL-CTR-002.
     * Case: MDL-INT-029.
     */
    public function test_a_teacher_sends_the_follow_up(): void {
        global $DB;
        $this->setUser($this->teacher);
        $sink = $this->redirectMessages();

        $result = $this->send();

        $result = external_api::clean_returnvalue(send_intervention::execute_returns(), $result);
        $this->assertSame(['interventionid', 'sent', 'nextallowed', 'nextallowedtext'], array_keys($result));
        $this->assertSame(1, $result['sent']);
        $this->assertGreaterThan(time(), $result['nextallowed']);
        $this->assertNotEmpty($result['nextallowedtext']);
        $this->assertSame(1, $DB->count_records('local_datacurso_heatmap_interventions', ['courseid' => $this->course->id]));
        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $this->assertEquals($this->student->id, $messages[0]->useridto);
    }

    /**
     * Case: MDL-CTR-002.
     * Case: MDL-INT-027.
     */
    public function test_a_second_send_inside_the_cooldown_is_refused(): void {
        $this->setUser($this->teacher);
        $this->redirectMessages();
        $this->send();

        $this->assertSame('interventioncooldown', $this->refusal(fn() => $this->send())->errorcode);
    }

    public function test_the_daily_limit_of_a_teacher_is_kept(): void {
        set_config('interventionmaxperday', 1, 'local_datacurso_heatmap');
        $this->setUser($this->teacher);
        $this->redirectMessages();
        $this->send();
        $second = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);

        $refusal = $this->refusal(fn() => $this->send(['cmid' => (int) $second->cmid]));

        $this->assertSame('toomanyinterventionstoday', $refusal->errorcode);
    }

    public function test_too_many_recipients_are_refused(): void {
        $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        population::reset_cache();
        set_config('interventionmaxrecipients', 1, 'local_datacurso_heatmap');
        $this->setUser($this->teacher);
        $userids = array_column($this->recipients()['recipients'], 'id');

        $this->assertSame('toomanyinterventionrecipients', $this->refusal(fn() => $this->send(['userids' => $userids]))->errorcode);
    }

    /**
     * Case: MDL-CTR-002.
     * Case: MDL-UNIT-033.
     */
    public function test_message_errors_keep_their_code_and_nothing_is_sent(): void {
        global $DB;
        $this->setUser($this->teacher);
        $sink = $this->redirectMessages();

        $toolong = $this->refusal(fn() => $this->send(['body' => str_repeat('a', 4001)]));
        $empty = $this->refusal(fn() => $this->send(['subject' => '']));
        $nobody = $this->refusal(fn() => $this->send(['userids' => [(int) $this->getDataGenerator()->create_user()->id]]));

        $this->assertSame('interventionmessagetoolong', $toolong->errorcode);
        $this->assertStringContainsString('4000', $toolong->getMessage());
        $this->assertSame('invalidinterventionmessage', $empty->errorcode);
        $this->assertSame('nointerventionrecipients', $nobody->errorcode);
        $this->assertSame(0, $sink->count());
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_interventions'));
    }

    /**
     * Case: MDL-CTR-002.
     */
    public function test_internal_errors_are_never_disclosed(): void {
        $this->setUser($this->teacher);

        $refusal = $this->refusal(fn() => $this->send(['from' => '2026-13-45']));

        $this->assertSame('invalidrequest', $refusal->errorcode);
        $this->assertEmpty($refusal->debuginfo);
    }

    /**
     * Case: MDL-CTR-002.
     */
    public function test_a_student_cannot_send_anything(): void {
        global $DB;
        $this->setUser($this->student);

        $this->assertSame('accessdenied', $this->refusal(fn() => $this->send())->errorcode);
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_interventions'));
    }

    /**
     * The send function lets through exactly the documented limits and message errors, each with
     * its own message, so the follow-up dialog can tell the teacher what to change.
     *
     * Case: MDL-CTR-002.
     * Case: MDL-UNIT-034.
     */
    public function test_send_client_codes_are_the_documented_ones(): void {
        $this->assertEqualsCanonicalizing([
            'interventioncooldown', 'toomanyinterventionstoday', 'toomanyinterventionrecipients',
            'nointerventionrecipients', 'invalidinterventionmessage', 'interventionmessagetoolong',
        ], intervention::CLIENT_ERRORCODES);
        foreach (intervention::CLIENT_ERRORCODES as $code) {
            $this->assertTrue(get_string_manager()->string_exists($code, 'local_datacurso_heatmap'), $code);
        }
    }
}
