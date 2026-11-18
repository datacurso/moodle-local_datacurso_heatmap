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

require_once(__DIR__ . '/../fixtures/endpoint_runner.php');

/**
 * Executes the real ajax/*.php endpoints: parameters, login, sesskey, permissions, the service
 * call and the HTTP status and JSON body each one answers with.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\ingestor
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
}
