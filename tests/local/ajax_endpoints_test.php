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

use local_datacurso_heatmap\task\aggregate_now_adhoc;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/endpoint_runner.php');

/**
 * Executes the real ajax/*.php endpoints: parameters, login, sesskey, permissions, the service
 * call and the HTTP status and JSON body each one answers with.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\refresh
 * @covers \local_datacurso_heatmap\local\snapshot_status_endpoint
 * @covers \local_datacurso_heatmap\local\ingestor
 * @covers \local_datacurso_heatmap\local\intervention
 */
final class ajax_endpoints_test extends \advanced_testcase {
    use \local_datacurso_heatmap\endpoint_runner;

    /** @var \stdClass Course fixture. */
    private \stdClass $course;

    /** @var \stdClass Visible activity of the course. */
    private \stdClass $activity;

    /** @var \stdClass Editing teacher (viewreport + intervene). */
    private \stdClass $teacher;

    /** @var \stdClass Enrolled student (track). */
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
        $this->teacher = $generator->create_user();
        $generator->enrol_user($this->teacher->id, $this->course->id, 'editingteacher');
        $this->student = $generator->create_user(['firstname' => 'Ana', 'lastname' => 'Pérez']);
        $generator->enrol_user($this->student->id, $this->course->id, 'student');
    }

    /**
     * Restore the request method other tests may rely on.
     */
    protected function tearDown(): void {
        unset($_SERVER['REQUEST_METHOD']);
        parent::tearDown();
    }

    /**
     * Criterion request parameters for the intervention endpoints.
     *
     * @return array
     */
    private function criterion_params(): array {
        return [
            'courseid' => $this->course->id,
            'cmid' => $this->activity->cmid,
            'criterion' => 'notviewed',
            'from' => userdate(time() - DAYSECS, '%Y-%m-%d'),
            'to' => userdate(time(), '%Y-%m-%d'),
        ];
    }

    /**
     * Refresh: a teacher's request queues the aggregation and answers 200.
     *
     * Case: MDL-INT-019.
     */
    public function test_refresh_queues_for_teacher(): void {
        $this->setUser($this->teacher);

        $response = $this->run_endpoint('ajax/refresh.php', ['courseid' => $this->course->id]);

        $this->assertSame(200, $response['status'], $response['raw']);
        $this->assertTrue($response['body']['success']);
        $this->assertTrue($response['body']['queued']);
        $this->assertNotEmpty(\core\task\manager::get_adhoc_tasks(aggregate_now_adhoc::class));
    }

    /**
     * Refresh status: a teacher gets the data token of the course, a student is denied without the
     * reason being disclosed.
     *
     * Case: MDL-E2E-012.
     */
    public function test_refresh_status_answers_the_data_token(): void {
        $this->setUser($this->teacher);
        $response = $this->run_endpoint('ajax/refresh_status.php', ['courseid' => $this->course->id]);
        $this->assertSame(200, $response['status'], $response['raw']);
        $this->assertTrue($response['body']['success']);
        $this->assertSame(refresh::data_token((int) $this->course->id), $response['body']['token']);

        $this->setUser($this->student);
        $response = $this->run_endpoint('ajax/refresh_status.php', ['courseid' => $this->course->id]);
        $this->assertSame(403, $response['status']);
        $this->assertSame('accessdenied', $response['body']['errorcode']);
    }

    /**
     * Refresh status: the token covers the groups the page shows, and a group outside the
     * teacher's scope is refused.
     */
    public function test_refresh_status_token_covers_the_page_groups(): void {
        $group = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        $foreign = $this->getDataGenerator()->create_group(['courseid' => $this->getDataGenerator()->create_course()->id]);
        $this->setUser($this->teacher);

        $response = $this->run_endpoint('ajax/refresh_status.php', ['courseid' => $this->course->id, 'groupids' => [$group->id]]);

        $this->assertSame(200, $response['status'], $response['raw']);
        $this->assertSame(refresh::data_token((int) $this->course->id, [(int) $group->id]), $response['body']['token']);
        $this->assertNotSame(refresh::data_token((int) $this->course->id), $response['body']['token']);

        $response = $this->run_endpoint('ajax/refresh_status.php', ['courseid' => $this->course->id, 'groupids' => [$foreign->id]]);
        $this->assertSame(400, $response['status']);
    }

    /**
     * Refresh: a second request inside the throttle window answers 429 with a retry time.
     *
     * Case: MDL-INT-019.
     */
    public function test_refresh_throttled_answers_429(): void {
        $this->setUser($this->teacher);
        $this->run_endpoint('ajax/refresh.php', ['courseid' => $this->course->id]);

        $response = $this->run_endpoint('ajax/refresh.php', ['courseid' => $this->course->id]);

        $this->assertSame(429, $response['status']);
        $this->assertFalse($response['body']['queued']);
        $this->assertGreaterThan(0, $response['body']['retryafter']);
    }

    /**
     * Refresh: a student is denied without the reason being disclosed.
     *
     * Case: MDL-INT-019.
     */
    public function test_refresh_denied_for_student(): void {
        $this->setUser($this->student);

        $response = $this->run_endpoint('ajax/refresh.php', ['courseid' => $this->course->id]);

        $this->assertSame(403, $response['status']);
        $this->assertSame(['success' => false, 'errorcode' => 'accessdenied'], $response['body']);
    }

    /**
     * Refresh: a request without a valid sesskey is rejected and queues nothing.
     *
     * Case: MDL-INT-019.
     */
    public function test_refresh_rejects_missing_sesskey(): void {
        $this->setUser($this->teacher);

        $response = $this->run_endpoint('ajax/refresh.php', ['courseid' => $this->course->id], 'POST', false);

        $this->assertSame(400, $response['status']);
        $this->assertSame('invalidrequest', $response['body']['errorcode']);
        $this->assertEmpty(\core\task\manager::get_adhoc_tasks(aggregate_now_adhoc::class));
    }

    /**
     * Refresh: a user not enrolled in the course cannot reach the service.
     *
     * Case: MDL-INT-019.
     */
    public function test_refresh_rejects_user_outside_course(): void {
        $this->setUser($this->getDataGenerator()->create_user());

        $response = $this->run_endpoint('ajax/refresh.php', ['courseid' => $this->course->id]);

        $this->assertSame(400, $response['status']);
        $this->assertFalse($response['body']['success']);
        $this->assertEmpty(\core\task\manager::get_adhoc_tasks(aggregate_now_adhoc::class));
    }

    /**
     * Snapshot status: a teacher's well-formed poll answers 200 with the readiness flags.
     *
     * Case: MDL-CTR-002.
     * Case: MDL-UNIT-021.
     */
    public function test_snapshot_status_answers_for_teacher(): void {
        $this->setUser($this->teacher);

        $response = $this->run_endpoint('ajax/snapshot_status.php', [
            'courseid' => $this->course->id,
            'since' => time(),
            'keys' => ['matrix:last30'],
        ]);

        $this->assertSame(200, $response['status'], $response['raw']);
        $this->assertTrue($response['body']['success']);
        $this->assertArrayHasKey('ready', $response['body']);
        $this->assertArrayHasKey('retryafter', $response['body']);
    }

    /**
     * Snapshot status: a malformed key is rejected as an invalid request.
     *
     * Case: MDL-CTR-002.
     */
    public function test_snapshot_status_rejects_malformed_key(): void {
        $this->setUser($this->teacher);

        $response = $this->run_endpoint('ajax/snapshot_status.php', [
            'courseid' => $this->course->id,
            'since' => time(),
            'keys' => ['NOT A KEY'],
        ]);

        $this->assertSame(400, $response['status']);
        $this->assertSame('invalidrequest', $response['body']['errorcode']);
    }

    /**
     * Snapshot status: a student cannot poll the report's build state.
     *
     * Case: MDL-CTR-002.
     */
    public function test_snapshot_status_denied_for_student(): void {
        $this->setUser($this->student);

        $response = $this->run_endpoint('ajax/snapshot_status.php', [
            'courseid' => $this->course->id,
            'since' => time(),
            'keys' => ['matrix:last30'],
        ]);

        $this->assertSame(403, $response['status']);
        $this->assertSame('accessdenied', $response['body']['errorcode']);
    }

    /**
     * Snapshot status: a separate-groups teacher without any group never triggers a course-wide
     * build by polling; the poll answers as if ready and nothing is computed.
     *
     * Case: MDL-CTR-002.
     * Case: MDL-INT-022.
     */
    public function test_snapshot_status_without_group_builds_nothing(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course(['groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'teacher');
        $this->setUser($teacher);

        $response = $this->run_endpoint('ajax/snapshot_status.php', [
            'courseid' => $course->id,
            'since' => time() - HOURSECS,
            'keys' => ['matrix:last30'],
        ]);

        $this->assertSame(200, $response['status'], $response['raw']);
        $this->assertSame(['success' => true, 'ready' => true, 'retryafter' => 0], $response['body']);
        $this->assertFalse($DB->record_exists('local_datacurso_heatmap_snap', ['courseid' => $course->id]));
    }

    /**
     * Save batch: a student's visit summary is stored as one visit row.
     *
     * Case: MDL-CTR-001.
     * Case: MDL-INT-005.
     */
    public function test_save_batch_stores_student_visit(): void {
        global $DB;
        $this->setUser($this->student);
        $visit = [
            'visitid' => 'cccccccc-cccc-4ccc-8ccc-000000000001',
            'seq' => 1,
            'cmid' => (int) $this->activity->cmid,
            'seconds' => 40,
            'scroll' => 75,
        ];

        $response = $this->run_endpoint('ajax/save_batch.php', [
            'courseid' => $this->course->id,
            'visits' => json_encode([$visit]),
        ]);

        $this->assertSame(200, $response['status'], $response['raw']);
        $this->assertSame(['success' => true, 'accepted' => 1], $response['body']);
        $this->assertSame(1, $DB->count_records('local_datacurso_heatmap_logs', ['userid' => $this->student->id]));
    }

    /**
     * Save batch: a body that is not a JSON array answers 400 and stores nothing.
     *
     * Case: MDL-CTR-001.
     * Case: MDL-INT-005.
     */
    public function test_save_batch_rejects_malformed_batch(): void {
        global $DB;
        $this->setUser($this->student);

        $response = $this->run_endpoint('ajax/save_batch.php', [
            'courseid' => $this->course->id,
            'visits' => '{"not": "a list"}',
        ]);

        $this->assertSame(400, $response['status']);
        $this->assertSame('invalidbatch', $response['body']['errorcode']);
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_logs'));
    }

    /**
     * Save batch: a teacher (report viewer) is never tracked.
     *
     * Case: MDL-CTR-001.
     * Case: MDL-INT-007.
     */
    public function test_save_batch_denied_for_teacher(): void {
        global $DB;
        $this->setUser($this->teacher);

        $response = $this->run_endpoint('ajax/save_batch.php', [
            'courseid' => $this->course->id,
            'visits' => json_encode([[
                'visitid' => 'cccccccc-cccc-4ccc-8ccc-000000000002',
                'seq' => 1,
                'cmid' => (int) $this->activity->cmid,
                'seconds' => 40,
                'scroll' => 75,
            ]]),
        ]);

        $this->assertSame(403, $response['status']);
        $this->assertSame('accessdenied', $response['body']['errorcode']);
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_logs'));
    }

    /**
     * Recipients: a teacher gets the students who did not open the activity, by name only.
     *
     * Case: MDL-CTR-003.
     * Case: MDL-INT-027.
     */
    public function test_get_recipients_lists_candidates_for_teacher(): void {
        $this->setUser($this->teacher);

        $response = $this->run_endpoint('ajax/get_recipients.php', $this->criterion_params());

        $this->assertSame(200, $response['status'], $response['raw']);
        $this->assertTrue($response['body']['success']);
        $this->assertSame([(int) $this->student->id], array_column($response['body']['recipients'], 'id'));
        $this->assertNotEmpty($response['body']['defaultsubject']);
        $this->assertNotEmpty($response['body']['defaultbody']);
    }

    /**
     * Recipients: a student can never resolve names.
     *
     * Case: MDL-CTR-003.
     */
    public function test_get_recipients_denied_for_student(): void {
        $this->setUser($this->student);

        $response = $this->run_endpoint('ajax/get_recipients.php', $this->criterion_params());

        $this->assertSame(403, $response['status']);
        $this->assertSame(['success' => false, 'errorcode' => 'accessdenied'], $response['body']);
    }

    /**
     * Recipients: an unknown criterion is rejected as an invalid request.
     *
     * Case: MDL-CTR-003.
     */
    public function test_get_recipients_rejects_unknown_criterion(): void {
        $this->setUser($this->teacher);
        $params = ['criterion' => 'everyone'] + $this->criterion_params();

        $response = $this->run_endpoint('ajax/get_recipients.php', $params);

        $this->assertSame(400, $response['status']);
        $this->assertSame('invalidrequest', $response['body']['errorcode']);
    }

    /**
     * Send intervention: the message reaches the selected student and the send is recorded.
     *
     * Case: MDL-CTR-002.
     * Case: MDL-INT-029.
     */
    public function test_send_intervention_delivers_message(): void {
        global $DB;
        $this->setUser($this->teacher);
        $sink = $this->redirectMessages();

        $response = $this->run_endpoint('ajax/send_intervention.php', $this->criterion_params() + [
            'subject' => 'Reminder',
            'body' => 'Please open the activity.',
            'userids' => [$this->student->id],
        ]);

        $this->assertSame(200, $response['status'], $response['raw']);
        $this->assertTrue($response['body']['success']);
        $this->assertSame(1, $response['body']['sent']);
        $this->assertNotEmpty($response['body']['nextallowedtext']);
        $this->assertSame(1, $DB->count_records('local_datacurso_heatmap_interventions', ['courseid' => $this->course->id]));
        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $this->assertEquals($this->student->id, $messages[0]->useridto);
    }

    /**
     * Send intervention: a second send for the same activity inside the cooldown answers 429.
     *
     * Case: MDL-CTR-002.
     * Case: MDL-INT-027.
     */
    public function test_send_intervention_cooldown_answers_429(): void {
        $this->setUser($this->teacher);
        $this->redirectMessages();
        $params = $this->criterion_params() + [
            'subject' => 'Reminder',
            'body' => 'Please open the activity.',
            'userids' => [$this->student->id],
        ];
        $this->run_endpoint('ajax/send_intervention.php', $params);

        $response = $this->run_endpoint('ajax/send_intervention.php', $params);

        $this->assertSame(429, $response['status']);
        $this->assertSame('interventioncooldown', $response['body']['errorcode']);
    }

    /**
     * Send intervention: an internal error code is never disclosed; the client gets a closed list.
     *
     * Case: MDL-CTR-002.
     */
    public function test_send_intervention_hides_internal_error_codes(): void {
        $this->setUser($this->teacher);
        $params = ['from' => '2026-13-45'] + $this->criterion_params() + [
            'subject' => 'Reminder',
            'body' => 'Please open the activity.',
            'userids' => [$this->student->id],
        ];

        $response = $this->run_endpoint('ajax/send_intervention.php', $params);

        $this->assertSame(400, $response['status']);
        $this->assertSame(['success' => false, 'errorcode' => 'invalidrequest'], $response['body']);
    }

    /**
     * Send intervention: an over-long message is rejected with its own code and nothing is sent.
     *
     * Case: MDL-CTR-002.
     * Case: MDL-UNIT-033.
     */
    public function test_send_intervention_rejects_long_message(): void {
        global $DB;
        $this->setUser($this->teacher);
        $sink = $this->redirectMessages();

        $response = $this->run_endpoint('ajax/send_intervention.php', $this->criterion_params() + [
            'subject' => 'Reminder',
            'body' => str_repeat('a', 4001),
            'userids' => [$this->student->id],
        ]);

        $this->assertSame(400, $response['status']);
        $this->assertSame('interventionmessagetoolong', $response['body']['errorcode']);
        $this->assertSame(0, $sink->count());
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_interventions'));
    }

    /**
     * Send intervention: a student cannot send anything.
     *
     * Case: MDL-CTR-002.
     */
    public function test_send_intervention_denied_for_student(): void {
        global $DB;
        $this->setUser($this->student);

        $response = $this->run_endpoint('ajax/send_intervention.php', $this->criterion_params() + [
            'subject' => 'Reminder',
            'body' => 'Body',
            'userids' => [$this->student->id],
        ]);

        $this->assertSame(403, $response['status']);
        $this->assertSame('accessdenied', $response['body']['errorcode']);
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_interventions'));
    }

    /**
     * One visit summary of the fixture activity, posted as the tracker does.
     *
     * @param int $number Unique visit suffix.
     * @return array Request parameters.
     */
    private function visit_params(int $number = 1): array {
        return [
            'courseid' => $this->course->id,
            'visits' => json_encode([[
                'visitid' => sprintf('dddddddd-dddd-4ddd-8ddd-%012d', $number),
                'seq' => 1,
                'cmid' => (int) $this->activity->cmid,
                'seconds' => 10,
                'scroll' => 50,
            ]]),
        ];
    }

    /**
     * Save batch: a post without the session key is denied and stores nothing.
     *
     * Case: MDL-INT-005.
     * Case: MDL-CTR-001.
     */
    public function test_save_batch_rejects_missing_sesskey(): void {
        global $DB;
        $this->setUser($this->student);

        $response = $this->run_endpoint('ajax/save_batch.php', $this->visit_params(), 'POST', false);

        $this->assertSame(403, $response['status']);
        $this->assertSame(['success' => false, 'errorcode' => 'accessdenied'], $response['body']);
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_logs'));
    }

    /**
     * Save batch: a user without a session or not enrolled in the course is denied.
     *
     * Case: MDL-INT-005.
     * Case: MDL-CTR-001.
     */
    public function test_save_batch_rejects_logged_out_and_unenrolled_users(): void {
        global $DB;
        $this->setUser($this->getDataGenerator()->create_user());
        $response = $this->run_endpoint('ajax/save_batch.php', $this->visit_params(1));
        $this->assertSame(403, $response['status']);
        $this->assertSame('accessdenied', $response['body']['errorcode']);

        $this->setUser(null);
        $response = $this->run_endpoint('ajax/save_batch.php', $this->visit_params(2), 'POST', false);
        $this->assertSame(403, $response['status']);
        $this->assertSame('accessdenied', $response['body']['errorcode']);
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_logs'));
    }

    /**
     * Save batch: an oversized list is an invalid batch and nothing is stored.
     *
     * Case: MDL-INT-005.
     * Case: MDL-CTR-001.
     */
    public function test_save_batch_rejects_an_oversized_batch(): void {
        global $DB;
        $this->setUser($this->student);
        $params = $this->visit_params();
        $params['visits'] = '[' . str_repeat(' ', 32768) . ']';

        $response = $this->run_endpoint('ajax/save_batch.php', $params);

        $this->assertSame(400, $response['status']);
        $this->assertSame(['success' => false, 'errorcode' => 'invalidbatch'], $response['body']);
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_logs'));
    }

    /**
     * Save batch: over the per-minute limit, counted across every course of the student, the site
     * answers "retry later" and stores nothing.
     *
     * Case: MDL-INT-004.
     * Case: MDL-CTR-001.
     */
    public function test_save_batch_answers_retry_later_over_the_rate_limit(): void {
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

        $response = $this->run_endpoint('ajax/save_batch.php', $this->visit_params());

        $this->assertSame(429, $response['status']);
        $this->assertSame(['success' => false, 'errorcode' => 'retrylater'], $response['body']);
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_logs', ['courseid' => $this->course->id]));
    }

    /**
     * Save batch contract: the method, size, invalid, denied, retry and failure answers each carry
     * their stable code; every processed answer forbids browser caching, and "retry later" asks
     * for a 20 second wait. The method and size guards end the request before Moodle's test
     * runner could observe them, so they are read from the entry point itself.
     *
     * Case: MDL-CTR-001.
     * Case: MDL-INT-004.
     * Case: MDL-INT-005.
     */
    public function test_save_batch_declares_its_stable_error_codes_and_headers(): void {
        global $CFG;
        $source = file_get_contents($CFG->dirroot . '/local/datacurso_heatmap/ajax/save_batch.php');

        foreach (['methodnotallowed', 'requesttoolarge', 'invalidbatch', 'accessdenied', 'retrylater', 'savefailed'] as $code) {
            $this->assertStringContainsString("'$code'", $source, $code);
        }
        $this->assertStringContainsString('http_response_code(405)', $source);
        $this->assertStringContainsString('http_response_code(413)', $source);
        $this->assertStringContainsString("header('Cache-Control: no-store');", $source);
        $this->assertStringContainsString("header('Retry-After: 20');", $source);
        $this->assertLessThan(
            strpos($source, 'try {'),
            strpos($source, "header('Cache-Control: no-store');"),
            'the no-cache header is sent before any processed answer'
        );
    }

    /**
     * Recipients: the list is sorted by name and carries only the internal id and the full name of
     * each student, plus the default subject and message.
     *
     * Case: MDL-CTR-003.
     * Case: MDL-INT-027.
     */
    public function test_get_recipients_answers_only_id_and_fullname_sorted_by_name(): void {
        $zoe = $this->getDataGenerator()->create_user(['firstname' => 'Zoe', 'lastname' => 'Zapata']);
        $bea = $this->getDataGenerator()->create_user(['firstname' => 'Bea', 'lastname' => 'Arias']);
        $this->getDataGenerator()->enrol_user($zoe->id, $this->course->id, 'student');
        $this->getDataGenerator()->enrol_user($bea->id, $this->course->id, 'student');
        population::reset_cache();
        $this->setUser($this->teacher);

        $response = $this->run_endpoint('ajax/get_recipients.php', $this->criterion_params());

        $this->assertSame(200, $response['status'], $response['raw']);
        $this->assertSame(['success', 'recipients', 'defaultsubject', 'defaultbody'], array_keys($response['body']));
        $names = array_column($response['body']['recipients'], 'fullname');
        $sorted = $names;
        sort($sorted, SORT_STRING);
        $this->assertSame($sorted, $names);
        foreach ($response['body']['recipients'] as $recipient) {
            $this->assertSame(['id', 'fullname'], array_keys($recipient));
        }
    }

    /**
     * Recipients: with fewer students than the minimum group size the list is empty.
     *
     * Case: MDL-CTR-003.
     * Case: MDL-INT-021.
     */
    public function test_get_recipients_is_empty_below_the_minimum_group_size(): void {
        set_config('mincohortsize', 5, 'local_datacurso_heatmap');
        population::reset_cache();
        $this->setUser($this->teacher);

        $response = $this->run_endpoint('ajax/get_recipients.php', $this->criterion_params());

        $this->assertSame(200, $response['status'], $response['raw']);
        $this->assertSame([], $response['body']['recipients']);
    }

    /**
     * Send intervention: an empty subject or message, and a selection with nobody left to message,
     * each answer their own stable code.
     *
     * Case: MDL-CTR-002.
     * Case: MDL-UNIT-033.
     */
    public function test_send_intervention_answers_empty_message_and_no_recipients_codes(): void {
        $this->setUser($this->teacher);
        $this->redirectMessages();

        $response = $this->run_endpoint('ajax/send_intervention.php', $this->criterion_params() + [
            'subject' => '',
            'body' => 'Body',
            'userids' => [$this->student->id],
        ]);
        $this->assertSame(400, $response['status']);
        $this->assertSame('invalidinterventionmessage', $response['body']['errorcode']);

        $outsider = $this->getDataGenerator()->create_user();
        $response = $this->run_endpoint('ajax/send_intervention.php', $this->criterion_params() + [
            'subject' => 'Reminder',
            'body' => 'Body',
            'userids' => [$outsider->id],
        ]);
        $this->assertSame(400, $response['status']);
        $this->assertSame('nointerventionrecipients', $response['body']['errorcode']);
    }

    /**
     * Send intervention: the closed list of client codes is exactly the documented limits and
     * message errors.
     *
     * Case: MDL-CTR-002.
     * Case: MDL-UNIT-034.
     */
    public function test_send_intervention_client_codes_are_the_documented_ones(): void {
        $this->assertEqualsCanonicalizing([
            'interventioncooldown', 'toomanyinterventionstoday', 'toomanyinterventionrecipients',
            'nointerventionrecipients', 'invalidinterventionmessage', 'interventionmessagetoolong',
        ], intervention::CLIENT_ERRORCODES);
        foreach (intervention::CLIENT_ERRORCODES as $code) {
            $this->assertTrue(get_string_manager()->string_exists($code, 'local_datacurso_heatmap'), $code);
        }
    }
}
