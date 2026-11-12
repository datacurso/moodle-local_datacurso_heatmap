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

require_once(__DIR__ . '/../fixtures/consent_fixtures.php');

/**
 * save_batch under the consent gate: errornoconsent, zero rows, precedence kept.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\ingestor
 */
final class ingestor_consent_test extends \advanced_testcase {
    use \local_datacurso_heatmap\consent_fixtures;

    /** @var \stdClass Course. */
    private \stdClass $course;

    /** @var \stdClass Enrolled student. */
    private \stdClass $student;

    /** @var \stdClass Activity. */
    private \stdClass $activity;

    /** @var \tool_policy\policy_version Current policy version. */
    private \tool_policy\policy_version $version;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        consent::reset_cache();
        availability::reset_cache();
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $this->student = $generator->create_user();
        $generator->enrol_user($this->student->id, $this->course->id, 'student');
        $this->activity = $generator->create_module('page', ['course' => $this->course->id]);
        $this->version = $this->create_consent_policy();
        $this->setUser($this->student);
    }

    protected function tearDown(): void {
        consent::reset_cache();
        availability::reset_cache();
        parent::tearDown();
    }

    /**
     * One valid time event.
     *
     * @return array
     */
    private function event(): array {
        return [
            'eventid' => 'dddddddd-dddd-4ddd-8ddd-000000000001',
            'event_type' => 'time',
            'cmid' => (int) $this->activity->cmid,
            'element_selector' => '#module-' . $this->activity->cmid,
            'value' => 1,
        ];
    }

    /**
     * A non-consented user in required mode is rejected with errornoconsent and nothing is stored.
     *
     * Case: MDL-INT-013.
     */
    public function test_required_mode_rejects_without_consent(): void {
        global $DB;
        $this->enable_consent('required', (int) $this->version->get('policyid'));
        try {
            ingestor::save_batch((int) $this->course->id, [$this->event()]);
            $this->fail('Expected errornoconsent.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('errornoconsent', $exception->errorcode);
        }
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_logs'));
    }

    /**
     * An accepted user is stored as usual.
     *
     * Case: MDL-INT-013.
     */
    public function test_required_mode_accepts_with_consent(): void {
        $this->accept_policy($this->version->get('id'), (int) $this->student->id);
        $this->enable_consent('required', (int) $this->version->get('policyid'));
        $this->assertSame(1, ingestor::save_batch((int) $this->course->id, [$this->event()]));
    }

    /**
     * Objection mode: silence is trackable, an objection is not.
     *
     * Case: MDL-INT-013.
     */
    public function test_objection_mode(): void {
        $this->enable_consent('objection', (int) $this->version->get('policyid'));
        $this->assertSame(1, ingestor::save_batch((int) $this->course->id, [$this->event()]));

        $this->decline_policy($this->version->get('id'), (int) $this->student->id);
        $this->expectException(\moodle_exception::class);
        ingestor::save_batch((int) $this->course->id, [$this->event()]);
    }

    /**
     * Consent limited to another course: this course stores without acceptance; once the course
     * itself is selected it is rejected.
     *
     * @return void
     */
    public function test_selected_scope_accepts_outside_and_rejects_inside(): void {
        global $DB;
        $other = $this->getDataGenerator()->create_course();
        $this->enable_consent('required', (int) $this->version->get('policyid'));
        $this->set_consent_scope('selected', [(int) $other->id]);
        $this->assertSame(1, ingestor::save_batch((int) $this->course->id, [$this->event()]));

        $this->set_consent_scope('selected', [(int) $this->course->id]);
        try {
            ingestor::save_batch((int) $this->course->id, [$this->event()]);
            $this->fail('Expected errornoconsent.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('errornoconsent', $exception->errorcode);
        }
        $this->assertSame(1, $DB->count_records('local_datacurso_heatmap_logs'));
    }

    /**
     * Global off keeps its silent precedence over the consent gate.
     *
     * Case: MDL-INT-013.
     */
    public function test_global_off_precedence(): void {
        set_config('enabled', 0, 'local_datacurso_heatmap');
        $this->enable_consent('required', (int) $this->version->get('policyid'));
        $this->assertSame(0, ingestor::save_batch((int) $this->course->id, [$this->event()]));
    }

    /**
     * Availability is reported before consent.
     *
     * Case: MDL-INT-013.
     */
    public function test_availability_precedence(): void {
        $this->enable_consent('required', (int) $this->version->get('policyid'));
        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', (string) $this->course->id, 'local_datacurso_heatmap');
        availability::reset_cache();
        try {
            ingestor::save_batch((int) $this->course->id, [$this->event()]);
            $this->fail('Expected errornotavailable.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('errornotavailable', $exception->errorcode);
        }
    }
}
