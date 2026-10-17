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

namespace local_datacurso_heatmap;

use local_datacurso_heatmap\local\config;
use local_datacurso_heatmap\local\ingestor;

/**
 * Checks ingestion boundaries without trusting browser identity or selectors.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\ingestor
 */
final class ingestor_test extends \advanced_testcase {
    /** @var \stdClass Course fixture. */
    private \stdClass $course;

    /** @var \stdClass Enrolled student fixture. */
    private \stdClass $student;

    /** @var \stdClass Activity fixture. */
    private \stdClass $activity;

    /**
     * Set up an enrolled student and visible activity.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $this->student = $generator->create_user();
        $generator->enrol_user($this->student->id, $this->course->id, 'student');
        $this->activity = $generator->create_module('page', ['course' => $this->course->id]);
        $this->setUser($this->student);
    }

    /**
     * Build one valid event with a deterministic UUID.
     *
     * @param int $number Unique event suffix.
     * @return array
     */
    private function event(int $number = 1): array {
        return [
            'eventid' => sprintf('aaaaaaaa-aaaa-4aaa-8aaa-%012d', $number),
            'event_type' => 'click',
            'cmid' => (int) $this->activity->cmid,
            'element_selector' => '#module-' . $this->activity->cmid,
            'value' => 1,
        ];
    }

    /**
     * The browser cannot choose the user, timestamp or stored selector.
     */
    public function test_server_owns_identity_and_selector(): void {
        global $DB;

        $event = $this->event();
        $event['userid'] = 999999;
        $event['timecreated'] = 1;
        $event['element_selector'] = 'button[data-name="private-name"]';
        $before = time();
        $this->assertSame(1, ingestor::save_batch($this->course->id, [$event]));
        $record = $DB->get_record('local_datacurso_heatmap_logs', [], '*', MUST_EXIST);
        $this->assertEquals($this->student->id, $record->userid);
        $this->assertSame('#module-' . $this->activity->cmid, $record->element_selector);
        $this->assertGreaterThanOrEqual($before, $record->timecreated);
    }

    /**
     * Course-level scroll and time events use a canonical non-identifying selector.
     */
    public function test_course_level_events_and_boundaries(): void {
        global $DB;

        $events = [];
        foreach ([['scroll', 0], ['scroll', 100], ['time', 0.01], ['time', 3600]] as $index => $pair) {
            $event = $this->event($index + 1);
            $event['cmid'] = null;
            $event['event_type'] = $pair[0];
            $event['value'] = $pair[1];
            $events[] = $event;
        }
        $this->assertSame(4, ingestor::save_batch($this->course->id, $events));
        foreach ($DB->get_records('local_datacurso_heatmap_logs') as $record) {
            $this->assertNull($record->cmid);
            $this->assertSame('#region-main', $record->element_selector);
        }
    }

    /**
     * Invalid values reject the entire batch, not just the bad event.
     */
    public function test_invalid_events_are_atomic(): void {
        global $DB;

        $invalid = [
            ['event_type' => 'click', 'value' => 2],
            ['event_type' => 'scroll', 'value' => -1],
            ['event_type' => 'scroll', 'value' => 101],
            ['event_type' => 'time', 'value' => 0],
            ['event_type' => 'time', 'value' => 3600.01],
            ['event_type' => 'time', 'value' => INF],
            ['event_type' => 'time', 'value' => NAN],
            ['event_type' => 'time', 'value' => '12'],
            ['event_type' => 'other'],
            ['eventid' => 'invalid'],
            ['eventid' => []],
            ['cmid' => 0],
            ['cmid' => null],
            ['cmid' => '12'],
            ['element_selector' => str_repeat('a', 256)],
            ['element_selector' => []],
        ];
        foreach ($invalid as $override) {
            try {
                ingestor::save_batch($this->course->id, [$this->event(), array_replace($this->event(2), $override)]);
                $this->fail('An invalid batch was accepted.');
            } catch (\invalid_parameter_exception $exception) {
                $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_logs'));
            }
        }
    }

    /**
     * The number of events is bounded before any insert occurs.
     */
    public function test_batch_limit(): void {
        $events = [];
        for ($number = 1; $number <= 101; $number++) {
            $events[] = $this->event($number);
        }
        $this->expectException(\invalid_parameter_exception::class);
        ingestor::save_batch($this->course->id, $events);
    }

    /**
     * Empty batches are harmless.
     */
    public function test_empty_batch(): void {
        $this->assertSame(0, ingestor::save_batch($this->course->id, []));
    }

    /**
     * A list is required, not an associative JSON object.
     */
    public function test_associative_batch_rejected(): void {
        $this->expectException(\invalid_parameter_exception::class);
        ingestor::save_batch($this->course->id, ['event' => $this->event()]);
    }

    /**
     * Cross-course module identifiers must not enter the selected course.
     */
    public function test_outsider_module_rejected(): void {
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $event = $this->event();
        $event['cmid'] = (int) $activity->cmid;
        $this->expectException(\invalid_parameter_exception::class);
        ingestor::save_batch($this->course->id, [$event]);
    }

    /**
     * Hidden activities are not accessible tracking targets for students.
     */
    public function test_hidden_module_rejected(): void {
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id, 'visible' => 0]);
        $event = $this->event();
        $event['cmid'] = (int) $activity->cmid;
        $this->expectException(\invalid_parameter_exception::class);
        ingestor::save_batch($this->course->id, [$event]);
    }

    /**
     * Activities pending asynchronous deletion cannot receive new interactions.
     */
    public function test_deleting_module_rejected(): void {
        global $DB;

        $DB->set_field('course_modules', 'deletioninprogress', 1, ['id' => $this->activity->cmid]);
        rebuild_course_cache($this->course->id, true);
        $this->expectException(\invalid_parameter_exception::class);
        ingestor::save_batch($this->course->id, [$this->event()]);
    }

    /**
     * Users not actively enrolled cannot contribute data.
     */
    public function test_non_enrolled_user_rejected(): void {
        $this->setUser($this->getDataGenerator()->create_user());
        $this->expectException(\required_capability_exception::class);
        ingestor::save_batch($this->course->id, [$this->event()]);
    }

    /**
     * A "Log in as" session never stores events under the impersonated student.
     */
    public function test_logged_in_as_session_rejected(): void {
        global $DB;

        $this->setAdminUser();
        \core\session\manager::loginas($this->student->id, \context_course::instance($this->course->id));
        try {
            ingestor::save_batch($this->course->id, [$this->event()]);
            $this->fail('An impersonated session must not be able to save events.');
        } catch (\required_capability_exception $exception) {
            $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_logs'));
        }
    }

    /**
     * Suspended enrolments cannot contribute data.
     */
    public function test_suspended_enrolment_rejected(): void {
        global $DB;

        $DB->set_field('user_enrolments', 'status', ENROL_USER_SUSPENDED, ['userid' => $this->student->id]);
        $this->expectException(\required_capability_exception::class);
        ingestor::save_batch($this->course->id, [$this->event()]);
    }

    /**
     * Report viewers remain excluded even when also enrolled as students.
     */
    public function test_teacher_also_enrolled_as_student_rejected(): void {
        $this->getDataGenerator()->enrol_user($this->student->id, $this->course->id, 'editingteacher');
        $this->expectException(\required_capability_exception::class);
        ingestor::save_batch($this->course->id, [$this->event()]);
    }

    /**
     * Real teacher enrolment must not become learner telemetry through role simulation.
     */
    public function test_enrolled_teacher_switched_to_student_cannot_save_events(): void {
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

            try {
                ingestor::save_batch((int) $this->course->id, [$this->event()]);
            } catch (\required_capability_exception $exception) {
                $denied = true;
            }
        } finally {
            // Always remove the simulated role, including when an assertion fails.
            role_switch(0, $context);
        }

        $this->assertSame(
            ['denied' => true, 'storedrows' => 0],
            [
                'denied' => $denied,
                'storedrows' => $DB->count_records('local_datacurso_heatmap_logs', ['courseid' => $this->course->id]),
            ],
            'A teacher using Switch role to student must be rejected without storing any course interaction.'
        );
    }

    /**
     * Guests cannot contribute tracking data.
     */
    public function test_guest_rejected(): void {
        $this->setGuestUser();
        $this->expectException(\required_capability_exception::class);
        ingestor::save_batch($this->course->id, [$this->event()]);
    }

    /**
     * Repeated events within a batch or retry request remain idempotent.
     */
    public function test_duplicate_events_and_retries(): void {
        global $DB;

        $this->assertSame(1, ingestor::save_batch($this->course->id, [$this->event(), $this->event()]));
        $this->assertSame(0, ingestor::save_batch($this->course->id, [$this->event()]));
        $this->assertSame(1, ingestor::save_batch($this->course->id, [$this->event(), $this->event(2)]));
        $this->assertSame(2, $DB->count_records('local_datacurso_heatmap_logs'));
    }

    /**
     * A rolling ceiling bounds abuse while allowing retries of existing events.
     */
    public function test_rate_ceiling_preserves_retry_idempotency(): void {
        global $DB;

        $records = [];
        for ($number = 1; $number <= config::rate_limit(); $number++) {
            $record = $this->event($number);
            $record['courseid'] = $this->course->id;
            $record['userid'] = $this->student->id;
            $record['timecreated'] = time();
            $records[] = (object) $record;
        }
        $DB->insert_records('local_datacurso_heatmap_logs', $records);
        $this->assertSame(0, ingestor::save_batch($this->course->id, [$this->event()]));
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('errorratelimit', 'local_datacurso_heatmap'));
        ingestor::save_batch($this->course->id, [$this->event(config::rate_limit() + 1)]);
    }

    /**
     * The plugin ignores incoming events entirely while an administrator has disabled it.
     */
    public function test_disabled_plugin_ignores_batch(): void {
        global $DB;

        set_config('enabled', 0, 'local_datacurso_heatmap');
        $this->assertSame(0, ingestor::save_batch($this->course->id, [$this->event()]));
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_logs'));
    }

    /**
     * A disabled course rejects save_batch with errornotavailable and writes nothing.
     */
    public function test_disabled_course_rejects_batch(): void {
        global $DB;

        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', (string) $this->course->id, 'local_datacurso_heatmap');
        \local_datacurso_heatmap\local\availability::reset_cache();

        try {
            ingestor::save_batch($this->course->id, [$this->event()]);
            $this->fail('Expected a moodle_exception for a disabled course.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('errornotavailable', $exception->errorcode);
        }
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_logs'));
    }

    /**
     * Global-off precedence: a globally disabled plugin ignores the batch even for a disabled course.
     */
    public function test_global_off_precedence_kept_over_course_disabled(): void {
        global $DB;

        set_config('enabled', 0, 'local_datacurso_heatmap');
        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', (string) $this->course->id, 'local_datacurso_heatmap');
        \local_datacurso_heatmap\local\availability::reset_cache();

        // Global-off returns 0 silently (ignored, not rejected) -- it must never surface as the
        // availability exception even though the course is ALSO disabled.
        $this->assertSame(0, ingestor::save_batch($this->course->id, [$this->event()]));
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_logs'));
    }

    /**
     * An enabled course still accepts events once availability is configured but this course is not listed.
     */
    public function test_enabled_course_unaffected_by_other_course_restriction(): void {
        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', '999999', 'local_datacurso_heatmap');
        \local_datacurso_heatmap\local\availability::reset_cache();

        $this->assertSame(1, ingestor::save_batch($this->course->id, [$this->event()]));
    }

    /**
     * The server-side rate limit follows the admin setting, not a fixed constant.
     */
    public function test_rate_limit_follows_configured_value(): void {
        global $DB;

        set_config('ratelimit', 60, 'local_datacurso_heatmap');
        $records = [];
        for ($number = 1; $number <= 60; $number++) {
            $record = $this->event($number);
            $record['courseid'] = $this->course->id;
            $record['userid'] = $this->student->id;
            $record['timecreated'] = time();
            $records[] = (object) $record;
        }
        $DB->insert_records('local_datacurso_heatmap_logs', $records);
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('errorratelimit', 'local_datacurso_heatmap'));
        ingestor::save_batch($this->course->id, [$this->event(61)]);
    }

    /**
     * An event type an administrator has disabled is dropped, not stored, even mid-batch.
     */
    public function test_disabled_track_type_is_dropped(): void {
        global $DB;

        set_config('tracktypes', 'scroll,time', 'local_datacurso_heatmap');
        $click = $this->event(1);
        $scroll = $this->event(2);
        $scroll['event_type'] = 'scroll';
        $scroll['cmid'] = null;
        $scroll['value'] = 50;
        $this->assertSame(1, ingestor::save_batch($this->course->id, [$click, $scroll]));
        $this->assertSame(1, $DB->count_records('local_datacurso_heatmap_logs'));
        $this->assertSame('scroll', $DB->get_record('local_datacurso_heatmap_logs', [], '*', MUST_EXIST)->event_type);
    }

    /**
     * Build one valid rage/dead-click frustration event.
     *
     * @param string $type 'rageclick' or 'deadclick'.
     * @param int $number Unique event suffix.
     * @param float $value Reported value (burst size for rageclick, always 1 for deadclick).
     * @param string $kind One of config::VALID_ELEMENT_KINDS.
     * @return array
     */
    private function frustrationevent(string $type, int $number, float $value, string $kind = 'text'): array {
        $event = $this->event($number);
        $event['event_type'] = $type;
        $event['value'] = $value;
        $event['element_kind'] = $kind;
        return $event;
    }

    /**
     * Frustration capture is inert on a site not yet upgraded to the schema that adds element_kind:
     * even a valid, fully-formed rage/dead-click event, with 'frustration'
     * explicitly enabled by the admin, must never be stored while the column does not exist --
     * dropped silently, not a fatal DB error (the live tracker runs for real students right now).
     */
    public function test_frustration_events_are_dropped_gracefully_without_the_schema(): void {
        global $DB;

        // A fresh PHPUnit site already carries `element_kind` from install.xml (20260927),
        // so "the schema does not exist" is no longer this suite's default state -- it has to be
        // produced here, the same way every other "_once_schema_exists" test below produces the
        // opposite state with a transient, self-cleaning DDL change (never install.xml/upgrade.php
        // itself). DDL implicitly commits on MySQL/MariaDB, so the column is restored in `finally`
        // rather than relying on resetAfterTest()'s transaction rollback.
        $dbman = $DB->get_manager();
        $table = new \xmldb_table('local_datacurso_heatmap_logs');
        $field = new \xmldb_field('element_kind', XMLDB_TYPE_CHAR, '20', null, false, false, null, 'value');
        $dbman->drop_field($table, $field);
        try {
            $this->assertFalse(\local_datacurso_heatmap\local\config::frustration_schema_ready());
            set_config('tracktypes', 'click,scroll,time,frustration', 'local_datacurso_heatmap');
            $rage = $this->frustrationevent('rageclick', 1, 4);
            $dead = $this->frustrationevent('deadclick', 2, 1);
            $this->assertSame(0, ingestor::save_batch($this->course->id, [$rage, $dead]));
            $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_logs'));
        } finally {
            $dbman->add_field($table, $field);
        }
    }

    /**
     * Once the schema genuinely exists (a transient, self-cleaning test-only DDL change, never a
     * change to install.xml/upgrade.php), a valid rage-click event is stored with its element_kind
     * and nothing else identifying.
     */
    public function test_rageclick_stored_with_element_kind_once_schema_exists(): void {
        global $DB;

        $dbman = $DB->get_manager();
        $table = new \xmldb_table('local_datacurso_heatmap_logs');
        $field = new \xmldb_field('element_kind', XMLDB_TYPE_CHAR, '20', null, false, false, null, 'value');
        $addedhere = false;
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
            $addedhere = true;
        }
        try {
            set_config('tracktypes', 'click,scroll,time,frustration', 'local_datacurso_heatmap');
            $event = $this->frustrationevent('rageclick', 1, 4, 'button');
            $this->assertSame(1, ingestor::save_batch($this->course->id, [$event]));
            $record = $DB->get_record('local_datacurso_heatmap_logs', [], '*', MUST_EXIST);
            $this->assertSame('rageclick', $record->event_type);
            $this->assertSame('button', $record->element_kind);
            $this->assertSame((int) $this->activity->cmid, (int) $record->cmid);
            $this->assertEquals(4.0, $record->value);
        } finally {
            if ($addedhere) {
                $dbman->drop_field($table, $field);
            }
        }
    }

    /**
     * A dead-click event is stored the same way, always with value 1.
     */
    public function test_deadclick_stored_once_schema_exists(): void {
        global $DB;

        $dbman = $DB->get_manager();
        $table = new \xmldb_table('local_datacurso_heatmap_logs');
        $field = new \xmldb_field('element_kind', XMLDB_TYPE_CHAR, '20', null, false, false, null, 'value');
        $addedhere = false;
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
            $addedhere = true;
        }
        try {
            set_config('tracktypes', 'click,scroll,time,frustration', 'local_datacurso_heatmap');
            $event = $this->frustrationevent('deadclick', 1, 1, 'image');
            $this->assertSame(1, ingestor::save_batch($this->course->id, [$event]));
            $record = $DB->get_record('local_datacurso_heatmap_logs', [], '*', MUST_EXIST);
            $this->assertSame('deadclick', $record->event_type);
            $this->assertSame('image', $record->element_kind);
            $this->assertEquals(1.0, $record->value);
        } finally {
            if ($addedhere) {
                $dbman->drop_field($table, $field);
            }
        }
    }

    /**
     * Closed Vocabulary Enforcement: an element_kind outside config::VALID_ELEMENT_KINDS
     * is rejected, even once the schema exists.
     */
    public function test_unknown_element_kind_rejected_once_schema_exists(): void {
        global $DB;

        $dbman = $DB->get_manager();
        $table = new \xmldb_table('local_datacurso_heatmap_logs');
        $field = new \xmldb_field('element_kind', XMLDB_TYPE_CHAR, '20', null, false, false, null, 'value');
        $addedhere = false;
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
            $addedhere = true;
        }
        try {
            set_config('tracktypes', 'frustration', 'local_datacurso_heatmap');
            $event = $this->frustrationevent('rageclick', 1, 4, 'svg-canvas-widget');
            $this->expectException(\invalid_parameter_exception::class);
            ingestor::save_batch($this->course->id, [$event]);
        } finally {
            if ($addedhere) {
                $dbman->drop_field($table, $field);
            }
            $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_logs'));
        }
    }

    /**
     * No Selector or Text Ever Stored: a frustration event without cmid is rejected --
     * unlike scroll/time, there is no course-page equivalent for a specific element's frustration.
     */
    public function test_frustration_event_without_cmid_rejected_once_schema_exists(): void {
        global $DB;

        $dbman = $DB->get_manager();
        $table = new \xmldb_table('local_datacurso_heatmap_logs');
        $field = new \xmldb_field('element_kind', XMLDB_TYPE_CHAR, '20', null, false, false, null, 'value');
        $addedhere = false;
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
            $addedhere = true;
        }
        try {
            set_config('tracktypes', 'frustration', 'local_datacurso_heatmap');
            $event = $this->frustrationevent('rageclick', 1, 4);
            $event['cmid'] = null;
            $this->expectException(\invalid_parameter_exception::class);
            ingestor::save_batch($this->course->id, [$event]);
        } finally {
            if ($addedhere) {
                $dbman->drop_field($table, $field);
            }
            $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_logs'));
        }
    }

    /**
     * A rage-click burst value out of [3, 50] is rejected once the schema exists.
     */
    public function test_rageclick_value_out_of_range_rejected_once_schema_exists(): void {
        global $DB;

        $dbman = $DB->get_manager();
        $table = new \xmldb_table('local_datacurso_heatmap_logs');
        $field = new \xmldb_field('element_kind', XMLDB_TYPE_CHAR, '20', null, false, false, null, 'value');
        $addedhere = false;
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
            $addedhere = true;
        }
        try {
            set_config('tracktypes', 'frustration', 'local_datacurso_heatmap');
            foreach ([2, 51] as $index => $value) {
                $event = $this->frustrationevent('rageclick', $index + 1, $value);
                try {
                    ingestor::save_batch($this->course->id, [$event]);
                    $this->fail('An out-of-range rage-click value was accepted.');
                } catch (\invalid_parameter_exception $exception) {
                    $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_logs'));
                }
            }
        } finally {
            if ($addedhere) {
                $dbman->drop_field($table, $field);
            }
        }
    }

    /**
     * A dead-click event must always report value 1; anything else is malformed.
     */
    public function test_deadclick_value_other_than_one_rejected_once_schema_exists(): void {
        global $DB;

        $dbman = $DB->get_manager();
        $table = new \xmldb_table('local_datacurso_heatmap_logs');
        $field = new \xmldb_field('element_kind', XMLDB_TYPE_CHAR, '20', null, false, false, null, 'value');
        $addedhere = false;
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
            $addedhere = true;
        }
        try {
            set_config('tracktypes', 'frustration', 'local_datacurso_heatmap');
            $event = $this->frustrationevent('deadclick', 1, 2);
            $this->expectException(\invalid_parameter_exception::class);
            ingestor::save_batch($this->course->id, [$event]);
        } finally {
            if ($addedhere) {
                $dbman->drop_field($table, $field);
            }
            $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_logs'));
        }
    }

    /**
     * A non-frustration event carrying an element_kind is malformed, not just ignored.
     */
    public function test_element_kind_on_non_frustration_event_rejected(): void {
        $event = $this->event();
        $event['element_kind'] = 'text';
        $this->expectException(\invalid_parameter_exception::class);
        ingestor::save_batch($this->course->id, [$event]);
    }

    /**
     * Build a 'time' event for the fixture activity.
     *
     * @param int $number Unique event suffix.
     * @param float $seconds Reported active seconds.
     * @return array
     */
    private function timeevent(int $number, float $seconds): array {
        $event = $this->event($number);
        $event['event_type'] = 'time';
        $event['value'] = $seconds;
        return $event;
    }

    /**
     * Store an already accepted 'time' row for the student, as an earlier batch would have.
     *
     * @param int $courseid Course of the earlier row.
     * @param int $timecreated Server receipt time of the earlier row.
     * @return void
     */
    private function previous_time_row(int $courseid, int $timecreated): void {
        global $DB;
        $DB->insert_record('local_datacurso_heatmap_logs', (object) [
            'courseid' => $courseid,
            'userid' => $this->student->id,
            'cmid' => null,
            'eventid' => 'bbbbbbbb-bbbb-4bbb-8bbb-000000000001',
            'event_type' => 'time',
            'element_selector' => '#region-main',
            'value' => 30,
            'timecreated' => $timecreated,
        ]);
    }

    /**
     * Sum of the stored 'time' values for the fixture course.
     *
     * @return float
     */
    private function stored_seconds(): float {
        global $DB;
        return (float) $DB->get_field_sql(
            "SELECT COALESCE(SUM(value), 0) FROM {local_datacurso_heatmap_logs}
              WHERE courseid = :courseid AND userid = :userid AND event_type = 'time'",
            ['courseid' => $this->course->id, 'userid' => $this->student->id]
        );
    }

    /**
     * Reported time can never exceed the real time elapsed since the last accepted time report.
     */
    public function test_time_capped_to_elapsed_since_last_report(): void {
        $this->previous_time_row($this->course->id, time() - 60);

        ingestor::save_batch($this->course->id, [$this->timeevent(1, 600)]);

        $this->assertGreaterThanOrEqual(60, $this->stored_seconds() - 30);
        $this->assertLessThanOrEqual(60 + ingestor::ELAPSED_GRACE_SECONDS + 2, $this->stored_seconds() - 30);
    }

    /**
     * The elapsed budget is shared across courses: one person cannot be active in two places at once.
     */
    public function test_time_budget_shared_across_courses(): void {
        $other = $this->getDataGenerator()->create_course();
        $this->previous_time_row((int) $other->id, time() - 20);

        ingestor::save_batch($this->course->id, [$this->timeevent(1, 300)]);

        $this->assertLessThanOrEqual(20 + ingestor::ELAPSED_GRACE_SECONDS + 2, $this->stored_seconds());
    }

    /**
     * Several rows in one batch cannot add up to more than the budget (one hour without history).
     */
    public function test_time_batch_total_capped_without_history(): void {
        $events = [$this->timeevent(1, 3000), $this->timeevent(2, 3000), $this->timeevent(3, 3000)];

        ingestor::save_batch($this->course->id, $events);

        $this->assertLessThanOrEqual(3600 + ingestor::ELAPSED_GRACE_SECONDS, $this->stored_seconds());
        $this->assertGreaterThanOrEqual(3600, $this->stored_seconds());
    }

    /**
     * Legitimate time within the elapsed budget is stored unchanged.
     */
    public function test_time_within_elapsed_budget_is_kept(): void {
        $this->previous_time_row($this->course->id, time() - 120);

        ingestor::save_batch($this->course->id, [$this->timeevent(1, 45), $this->timeevent(2, 55)]);

        $this->assertEqualsWithDelta(130.0, $this->stored_seconds(), 0.001);
    }
}
