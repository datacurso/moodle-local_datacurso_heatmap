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
use local_datacurso_heatmap\local\consent;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/webservice/tests/helpers.php');
require_once($CFG->dirroot . '/local/datacurso_heatmap/tests/fixtures/consent_fixtures.php');

/**
 * The web service the browser tracker sends its visit summaries to.
 *
 * Calls go through {@see external_api::call_external_function()}, the same path lib/ajax/service.php
 * takes, so the login, session key and parameter checks are the real ones.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\external\save_visits
 * @covers \local_datacurso_heatmap\local\visit_payload
 */
final class save_visits_test extends \externallib_advanced_testcase {
    use \local_datacurso_heatmap\consent_fixtures;

    /** @var string Function name. */
    private const FUNCTION = 'local_datacurso_heatmap_save_visits';

    /** @var \stdClass Course. */
    private \stdClass $course;

    /** @var \stdClass Page activity. */
    private \stdClass $activity;

    /** @var \stdClass Enrolled student. */
    private \stdClass $student;

    /** @var \stdClass Enrolled editing teacher. */
    private \stdClass $teacher;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        consent::reset_cache();
        availability::reset_cache();
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $this->activity = $generator->create_module('page', ['course' => $this->course->id]);
        $this->student = $generator->create_user();
        $generator->enrol_user($this->student->id, $this->course->id, 'student');
        $this->teacher = $generator->create_user();
        $generator->enrol_user($this->teacher->id, $this->course->id, 'editingteacher');
    }

    protected function tearDown(): void {
        unset($_POST['sesskey'], $_GET['sesskey']);
        consent::reset_cache();
        availability::reset_cache();
        parent::tearDown();
    }

    /**
     * One visit summary as the tracker sends it.
     *
     * @param int $number Distinguishes visit ids.
     * @param int $seq Segment number.
     * @return array
     */
    private function visit(int $number = 1, int $seq = 1): array {
        return [
            'visitid' => sprintf('cccccccc-cccc-4ccc-8ccc-%012d', $number),
            'seq' => $seq,
            'cmid' => (int) $this->activity->cmid,
            'seconds' => 40,
            'scroll' => 75,
        ];
    }

    /**
     * Call the function the way lib/ajax/service.php does, with the current user's session key.
     *
     * @param string $visits JSON list of visit summaries.
     * @param string|null $sesskey Session key the request carries; null for the user's own.
     * @return array The answer: error flag plus data or exception.
     */
    private function call(string $visits, ?string $sesskey = null): array {
        unset($_POST['sesskey'], $_GET['sesskey']);
        $_POST['sesskey'] = $sesskey ?? sesskey();
        return external_api::call_external_function(
            self::FUNCTION,
            ['courseid' => (int) $this->course->id, 'visits' => $visits],
            true
        );
    }

    /**
     * Assert the call failed with this error code and nothing was stored.
     *
     * @param string $errorcode Expected exception error code.
     * @param array $answer Answer of {@see self::call()}.
     * @return void
     */
    private function assert_rejected(string $errorcode, array $answer): void {
        global $DB;
        $this->assertTrue($answer['error'], json_encode($answer));
        $this->assertSame($errorcode, $answer['exception']->errorcode);
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_logs'));
    }

    public function test_function_is_declared_as_an_ajax_write_with_a_read_only_session(): void {
        global $DB;
        $record = $DB->get_record('external_functions', ['name' => self::FUNCTION], '*', MUST_EXIST);
        $this->assertSame(save_visits::class, ltrim($record->classname, '\\'));
        $info = external_api::external_function_info(self::FUNCTION);
        $this->assertSame('write', $info->type);
        $this->assertTrue((bool) $info->allowed_from_ajax);
        $this->assertTrue((bool) $info->loginrequired);
        $this->assertTrue((bool) $info->readonlysession);
    }

    public function test_plugin_has_no_other_entry_point_for_visits(): void {
        $this->assertDirectoryDoesNotExist(__DIR__ . '/../../ajax');
    }

    public function test_student_visit_is_stored_once_and_counted(): void {
        global $DB;
        $this->setUser($this->student);

        $answer = $this->call(json_encode([$this->visit()]));

        $this->assertFalse($answer['error'], json_encode($answer));
        $this->assertSame(['accepted' => 1], $answer['data']);
        $row = $DB->get_record('local_datacurso_heatmap_logs', ['userid' => $this->student->id], '*', MUST_EXIST);
        $this->assertSame((int) $this->activity->cmid, (int) $row->cmid);
        $this->assertSame(75, (int) $row->maxscroll);

        // The same segment sent again (a retry, or the exit send after the periodic one) changes nothing.
        $again = $this->call(json_encode([$this->visit()]));
        $this->assertSame(['accepted' => 0], $again['data']);
        $this->assertSame(1, $DB->count_records('local_datacurso_heatmap_logs'));
    }

    public function test_later_segment_updates_the_same_visit_row(): void {
        global $DB;
        $this->setUser($this->student);
        $this->call(json_encode([$this->visit(1, 1)]));

        $answer = $this->call(json_encode([$this->visit(1, 2)]));

        $this->assertSame(['accepted' => 1], $answer['data']);
        $this->assertSame(1, $DB->count_records('local_datacurso_heatmap_logs'));
        $this->assertSame(2, (int) $DB->get_field('local_datacurso_heatmap_logs', 'lastseq', []));
    }

    public function test_empty_list_is_accepted_with_nothing_stored(): void {
        $this->setUser($this->student);

        $answer = $this->call('[]');

        $this->assertSame(['accepted' => 0], $answer['data']);
    }

    public function test_logged_out_request_is_rejected(): void {
        $this->setUser(null);

        $this->assert_rejected('servicerequireslogin', $this->call(json_encode([$this->visit()]), 'forged'));
    }

    public function test_request_with_another_session_key_is_rejected(): void {
        $this->setUser($this->student);

        $this->assert_rejected('invalidsesskey', $this->call(json_encode([$this->visit()]), 'forged'));
    }

    public function test_user_not_enrolled_is_rejected(): void {
        $this->setUser($this->getDataGenerator()->create_user());

        $this->assert_rejected('requireloginerror', $this->call(json_encode([$this->visit()])));
    }

    public function test_report_viewer_is_never_tracked(): void {
        $this->setUser($this->teacher);

        $this->assert_rejected('nopermissions', $this->call(json_encode([$this->visit()])));
    }

    public function test_teacher_switched_to_student_role_is_not_tracked(): void {
        global $DB;
        $this->setUser($this->teacher);
        $context = \context_course::instance($this->course->id);
        $studentroleid = (int) $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        try {
            role_switch($studentroleid, $context);
            $answer = $this->call(json_encode([$this->visit()]));
        } finally {
            role_switch(0, $context);
        }

        $this->assert_rejected('nopermissions', $answer);
    }

    public function test_course_where_the_heatmap_is_turned_off_is_rejected(): void {
        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', (string) $this->course->id, 'local_datacurso_heatmap');
        availability::reset_cache();
        $this->setUser($this->student);

        $this->assert_rejected('errornotavailable', $this->call(json_encode([$this->visit()])));
    }

    public function test_student_without_required_consent_is_rejected(): void {
        global $DB;
        $version = $this->create_consent_policy();
        $this->enable_consent('required', (int) $version->get('policyid'));
        // The student went through the site policies at login (the heatmap notice is optional and
        // was not accepted), so Moodle lets them in and only the heatmap consent gate refuses.
        $DB->set_field('user', 'policyagreed', 1, ['id' => $this->student->id]);
        $this->setUser($DB->get_record('user', ['id' => $this->student->id]));

        $this->assert_rejected('errornoconsent', $this->call(json_encode([$this->visit()])));
    }

    public function test_student_over_the_rate_limit_is_asked_to_retry_later(): void {
        global $DB;
        set_config('ratelimit', 60, 'local_datacurso_heatmap');
        $other = $this->getDataGenerator()->create_course();
        $now = time();
        for ($i = 1; $i <= 60; $i++) {
            $DB->insert_record('local_datacurso_heatmap_logs', (object) [
                'courseid' => $other->id, 'userid' => $this->student->id, 'cmid' => null,
                'visitid' => sprintf('eeeeeeee-eeee-4eee-8eee-%012d', $i),
                'seconds' => 0, 'timecreated' => $now, 'timemodified' => $now,
            ]);
        }
        $this->setUser($this->student);

        $answer = $this->call(json_encode([$this->visit()]));

        $this->assertTrue($answer['error']);
        $this->assertSame('errorratelimit', $answer['exception']->errorcode);
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_logs', ['courseid' => $this->course->id]));
    }

    /**
     * Payloads that are not a valid list of visit summaries.
     *
     * @return array
     */
    public static function invalid_payload_provider(): array {
        return [
            'not json' => ['{not json'],
            'object instead of a list' => ['{"not": "a list"}'],
            'scalar' => ['5'],
            'oversized' => ['[' . str_repeat(' ', 32768) . ']'],
            'too deep' => ['[[[[[[[[[[1]]]]]]]]]]'],
            'more visits than allowed' => [json_encode(array_fill(0, 21, [
                'visitid' => 'cccccccc-cccc-4ccc-8ccc-000000000009', 'seq' => 1, 'cmid' => null, 'seconds' => 1,
            ]))],
            'visit without its id' => ['[{"seq": 1, "cmid": null, "seconds": 1}]'],
        ];
    }

    /**
     * Every malformed payload is an invalid parameter and stores nothing.
     *
     * @dataProvider invalid_payload_provider
     * @param string $visits Raw payload.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalid_payload_provider')]
    public function test_malformed_payload_is_an_invalid_parameter(string $visits): void {
        $this->setUser($this->student);

        $this->assert_rejected('invalidparameter', $this->call($visits));
    }

    public function test_course_id_must_be_an_integer(): void {
        $this->setUser($this->student);
        $_POST['sesskey'] = sesskey();

        $answer = external_api::call_external_function(
            self::FUNCTION,
            ['courseid' => 'two', 'visits' => '[]'],
            true
        );

        $this->assert_rejected('invalidparameter', $answer);
    }

    public function test_execute_returns_the_declared_structure(): void {
        $this->setUser($this->student);

        $result = save_visits::execute((int) $this->course->id, json_encode([$this->visit()]));
        $clean = external_api::clean_returnvalue(save_visits::execute_returns(), $result);

        $this->assertSame(['accepted' => 1], $clean);
    }
}
