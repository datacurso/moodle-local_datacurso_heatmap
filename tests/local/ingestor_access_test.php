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

require_once(__DIR__ . '/../fixtures/ingestor_fixtures.php');

/**
 * Who may send visit summaries, when they are ignored or refused, and the per-user rate limit.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\ingestor
 * @covers \local_datacurso_heatmap\local\ingest\rate_limit
 */
final class ingestor_access_test extends \advanced_testcase {
    use \local_datacurso_heatmap\ingestor_fixtures;

    /**
     * Set up an enrolled student and a visible activity.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->setup_tracked_student();
        availability::reset_cache();
    }

    /**
     * Users not actively enrolled cannot contribute data.
     *
     * Case: MDL-INT-005.
     * Case: MDL-INT-007.
     */
    public function test_non_enrolled_user_rejected(): void {
        $this->setUser($this->getDataGenerator()->create_user());
        $this->expectException(\required_capability_exception::class);
        ingestor::save_visits($this->course->id, [$this->visit()]);
    }

    /**
     * A "Log in as" session never stores visits under the impersonated student.
     *
     * Case: MDL-INT-007.
     * Case: MDL-E2E-001.
     */
    public function test_logged_in_as_session_rejected(): void {
        $this->setAdminUser();
        \core\session\manager::loginas($this->student->id, \context_course::instance($this->course->id));
        try {
            ingestor::save_visits($this->course->id, [$this->visit()]);
            $this->fail('An impersonated session must not be able to save visits.');
        } catch (\required_capability_exception $exception) {
            $this->assertSame(0, $this->row_count());
        }
    }

    /**
     * Suspended enrolments cannot contribute data.
     *
     * Case: MDL-INT-007.
     */
    public function test_suspended_enrolment_rejected(): void {
        global $DB;

        $DB->set_field('user_enrolments', 'status', ENROL_USER_SUSPENDED, ['userid' => $this->student->id]);
        $this->expectException(\required_capability_exception::class);
        ingestor::save_visits($this->course->id, [$this->visit()]);
    }

    /**
     * Report viewers remain excluded even when also enrolled as students.
     *
     * Case: MDL-INT-007.
     * Case: MDL-E2E-001.
     */
    public function test_teacher_also_enrolled_as_student_rejected(): void {
        $this->getDataGenerator()->enrol_user($this->student->id, $this->course->id, 'editingteacher');
        $this->expectException(\required_capability_exception::class);
        ingestor::save_visits($this->course->id, [$this->visit()]);
    }

    /**
     * Real teacher enrolment must not become learner telemetry through role simulation.
     *
     * Case: MDL-INT-007.
     */
    public function test_enrolled_teacher_switched_to_student_cannot_save_visits(): void {
        global $DB;

        $generator = $this->getDataGenerator();
        $teacher = $generator->create_user();
        $generator->enrol_user($teacher->id, $this->course->id, 'editingteacher');
        $context = \context_course::instance($this->course->id);
        $studentroleid = (int) $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        $this->setUser($teacher);

        // Preconditions distinguish a real enrolled teacher from an actual student.
        $this->assertTrue(is_enrolled($context, $teacher, '', true));
        $this->assertTrue(has_capability('local/datacurso_heatmap:viewreport', $context));
        $this->assertFalse(has_capability('local/datacurso_heatmap:track', $context));

        $denied = false;
        try {
            role_switch($studentroleid, $context);
            $this->assertTrue(is_role_switched($this->course->id));
            $this->assertTrue(is_enrolled($context, $teacher, '', true));
            $this->assertTrue(has_capability('local/datacurso_heatmap:track', $context));
            $this->assertFalse(has_capability('local/datacurso_heatmap:viewreport', $context));
            $denied = $this->is_denied();
        } finally {
            // Always remove the simulated role, including when an assertion fails.
            role_switch(0, $context);
        }

        $this->assertSame(
            ['denied' => true, 'storedrows' => 0],
            ['denied' => $denied, 'storedrows' => $this->row_count()],
            'A teacher using Switch role to student must be rejected without storing any course interaction.'
        );
    }

    /**
     * Whether sending one visit summary for the current user is refused for lack of access.
     *
     * @return bool
     */
    private function is_denied(): bool {
        try {
            ingestor::save_visits((int) $this->course->id, [$this->visit()]);
        } catch (\required_capability_exception $exception) {
            return true;
        }
        return false;
    }

    /**
     * Guests cannot contribute tracking data.
     *
     * Case: MDL-INT-007.
     */
    public function test_guest_rejected(): void {
        $this->setGuestUser();
        $this->expectException(\required_capability_exception::class);
        ingestor::save_visits($this->course->id, [$this->visit()]);
    }

    /**
     * With tracking disabled a visit that still arrives, for example from a tab opened before the
     * change, is answered with 0 and stores nothing.
     *
     * Case: MDL-INT-003.
     * Case: MDL-E2E-002.
     */
    public function test_visit_is_discarded_while_tracking_is_disabled(): void {
        set_config('enabled', 0, 'local_datacurso_heatmap');

        $this->assertSame(0, ingestor::save_visits($this->course->id, [$this->visit()]));
        $this->assertSame(0, $this->row_count());
    }

    /**
     * A course where the heatmap is not available rejects visits with errornotavailable and
     * writes nothing.
     *
     * Case: MDL-INT-012.
     */
    public function test_disabled_course_rejects_visits(): void {
        $this->hide_course((string) $this->course->id);

        try {
            ingestor::save_visits($this->course->id, [$this->visit()]);
            $this->fail('Expected a moodle_exception for a disabled course.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('errornotavailable', $exception->errorcode);
        }
        $this->assertSame(0, $this->row_count());
    }

    /**
     * Global-off precedence: a globally disabled plugin ignores visits even for a disabled course.
     *
     * Case: MDL-INT-003.
     */
    public function test_global_off_precedence_kept_over_course_disabled(): void {
        set_config('enabled', 0, 'local_datacurso_heatmap');
        $this->hide_course((string) $this->course->id);

        // Global-off returns 0 silently (ignored, not rejected) -- it must never surface as the
        // availability exception even though the course is also disabled.
        $this->assertSame(0, ingestor::save_visits($this->course->id, [$this->visit()]));
        $this->assertSame(0, $this->row_count());
    }

    /**
     * A course still accepts visits when availability hides only other courses.
     *
     * Case: MDL-INT-012.
     */
    public function test_enabled_course_unaffected_by_other_course_restriction(): void {
        $this->hide_course('999999');

        $this->assertSame(1, ingestor::save_visits($this->course->id, [$this->visit()]));
    }

    /**
     * A rolling ceiling bounds abuse while a resent segment is still answered without error.
     *
     * Case: MDL-INT-004.
     */
    public function test_rate_ceiling_preserves_retry_idempotency(): void {
        $this->insert_visit($this->course->id, $this->student->id, [
            'visitid' => $this->visitid(),
            'cmid' => (int) $this->activity->cmid,
        ]);
        $this->fill_recent_rows((int) $this->course->id, config::rate_limit() - 1);

        $this->assertSame(0, ingestor::save_visits($this->course->id, [$this->visit()]));
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('errorratelimit', 'local_datacurso_heatmap'));
        ingestor::save_visits($this->course->id, [$this->timevisit(2, 5)]);
    }

    /**
     * The rate limit follows the admin setting, not a fixed constant.
     *
     * Case: MDL-INT-004.
     */
    public function test_rate_limit_follows_configured_value(): void {
        set_config('ratelimit', 60, 'local_datacurso_heatmap');
        $this->fill_recent_rows((int) $this->course->id, 59);
        $this->assertSame(1, ingestor::save_visits($this->course->id, [$this->timevisit(1, 5)]));

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('errorratelimit', 'local_datacurso_heatmap'));
        ingestor::save_visits($this->course->id, [$this->timevisit(2, 5)]);
    }

    /**
     * The per-minute limit counts the student's visit rows in every course: being enrolled in
     * many courses does not multiply it.
     *
     * Case: MDL-INT-004.
     */
    public function test_rate_limit_counts_every_course(): void {
        set_config('ratelimit', 60, 'local_datacurso_heatmap');
        $other = $this->getDataGenerator()->create_course();
        $this->fill_recent_rows((int) $other->id, 60);

        try {
            ingestor::save_visits($this->course->id, [$this->timevisit(1, 5)]);
            $this->fail('Expected errorratelimit.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('errorratelimit', $exception->errorcode);
        }
        $this->assertSame(60, $this->row_count());
    }

    /**
     * Rows updated more than a minute ago no longer count towards the limit.
     *
     * Case: MDL-INT-004.
     */
    public function test_rate_limit_counts_only_the_last_minute(): void {
        set_config('ratelimit', 60, 'local_datacurso_heatmap');
        $this->fill_recent_rows((int) $this->course->id, 60);
        $this->age_reports(MINSECS + 1);

        $this->assertSame(1, ingestor::save_visits($this->course->id, [$this->timevisit(1, 5)]));
    }

    /**
     * Insert rows of the student updated just now.
     *
     * @param int $courseid Course of the rows.
     * @param int $count How many rows.
     * @return void
     */
    private function fill_recent_rows(int $courseid, int $count): void {
        for ($number = 1; $number <= $count; $number++) {
            $this->insert_visit($courseid, $this->student->id);
        }
    }

    /**
     * Hide the heatmap in the listed courses.
     *
     * @param string $courseids Comma-separated course ids.
     * @return void
     */
    private function hide_course(string $courseids): void {
        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', $courseids, 'local_datacurso_heatmap');
        availability::reset_cache();
    }
}
