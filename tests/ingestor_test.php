<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_datcursoheatmap;

use local_datcursoheatmap\local\ingestor;

/**
 * Checks ingestion boundaries without trusting browser identity or selectors.
 *
 * @package local_datcursoheatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datcursoheatmap\local\ingestor
 */
final class ingestor_test extends \advanced_testcase {
    /** @var \stdClass Course fixture. */
    private \stdClass $course;

    /** @var \stdClass Enrolled student fixture. */
    private \stdClass $student;

    /** @var \stdClass Activity fixture. */
    private \stdClass $activity;

    /** Set up an enrolled student and visible activity. */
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

    /** The browser cannot choose the user, timestamp or stored selector. */
    public function test_server_owns_identity_and_selector(): void {
        global $DB;

        $event = $this->event();
        $event['userid'] = 999999;
        $event['timecreated'] = 1;
        $event['element_selector'] = 'button[data-name="private-name"]';
        $before = time();
        $this->assertSame(1, ingestor::save_batch($this->course->id, [$event]));
        $record = $DB->get_record('local_datcursoheatmap_logs', [], '*', MUST_EXIST);
        $this->assertEquals($this->student->id, $record->userid);
        $this->assertSame('#module-' . $this->activity->cmid, $record->element_selector);
        $this->assertGreaterThanOrEqual($before, $record->timecreated);
    }

    /** Course-level scroll and time events use a canonical non-identifying selector. */
    public function test_course_level_events_and_boundaries(): void {
        global $DB;

        $events = [];
        foreach ([['scroll', 0], ['scroll', 100], ['time', 0.01], ['time', 60]] as $index => $pair) {
            $event = $this->event($index + 1);
            $event['cmid'] = null;
            $event['event_type'] = $pair[0];
            $event['value'] = $pair[1];
            $events[] = $event;
        }
        $this->assertSame(4, ingestor::save_batch($this->course->id, $events));
        foreach ($DB->get_records('local_datcursoheatmap_logs') as $record) {
            $this->assertNull($record->cmid);
            $this->assertSame('#region-main', $record->element_selector);
        }
    }

    /** Invalid values reject the entire batch, not just the bad event. */
    public function test_invalid_events_are_atomic(): void {
        global $DB;

        $invalid = [
            ['event_type' => 'click', 'value' => 2],
            ['event_type' => 'scroll', 'value' => -1],
            ['event_type' => 'scroll', 'value' => 101],
            ['event_type' => 'time', 'value' => 0],
            ['event_type' => 'time', 'value' => 60.01],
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
                $this->assertSame(0, $DB->count_records('local_datcursoheatmap_logs'));
            }
        }
    }

    /** The number of events is bounded before any insert occurs. */
    public function test_batch_limit(): void {
        $events = [];
        for ($number = 1; $number <= 101; $number++) {
            $events[] = $this->event($number);
        }
        $this->expectException(\invalid_parameter_exception::class);
        ingestor::save_batch($this->course->id, $events);
    }

    /** Empty batches are harmless. */
    public function test_empty_batch(): void {
        $this->assertSame(0, ingestor::save_batch($this->course->id, []));
    }

    /** A list is required, not an associative JSON object. */
    public function test_associative_batch_rejected(): void {
        $this->expectException(\invalid_parameter_exception::class);
        ingestor::save_batch($this->course->id, ['event' => $this->event()]);
    }

    /** Cross-course module identifiers must not enter the selected course. */
    public function test_outsider_module_rejected(): void {
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $event = $this->event();
        $event['cmid'] = (int) $activity->cmid;
        $this->expectException(\invalid_parameter_exception::class);
        ingestor::save_batch($this->course->id, [$event]);
    }

    /** Hidden activities are not accessible tracking targets for students. */
    public function test_hidden_module_rejected(): void {
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id, 'visible' => 0]);
        $event = $this->event();
        $event['cmid'] = (int) $activity->cmid;
        $this->expectException(\invalid_parameter_exception::class);
        ingestor::save_batch($this->course->id, [$event]);
    }

    /** Activities pending asynchronous deletion cannot receive new interactions. */
    public function test_deleting_module_rejected(): void {
        global $DB;

        $DB->set_field('course_modules', 'deletioninprogress', 1, ['id' => $this->activity->cmid]);
        rebuild_course_cache($this->course->id, true);
        $this->expectException(\invalid_parameter_exception::class);
        ingestor::save_batch($this->course->id, [$this->event()]);
    }

    /** Users not actively enrolled cannot contribute data. */
    public function test_non_enrolled_user_rejected(): void {
        $this->setUser($this->getDataGenerator()->create_user());
        $this->expectException(\required_capability_exception::class);
        ingestor::save_batch($this->course->id, [$this->event()]);
    }

    /** Suspended enrolments cannot contribute data. */
    public function test_suspended_enrolment_rejected(): void {
        global $DB;

        $DB->set_field('user_enrolments', 'status', ENROL_USER_SUSPENDED, ['userid' => $this->student->id]);
        $this->expectException(\required_capability_exception::class);
        ingestor::save_batch($this->course->id, [$this->event()]);
    }

    /** Report viewers remain excluded even when also enrolled as students. */
    public function test_teacher_also_enrolled_as_student_rejected(): void {
        $this->getDataGenerator()->enrol_user($this->student->id, $this->course->id, 'editingteacher');
        $this->expectException(\required_capability_exception::class);
        ingestor::save_batch($this->course->id, [$this->event()]);
    }

    /** Real teacher enrolment must not become learner telemetry through role simulation. */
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
        $this->assertTrue(has_capability('local/datcursoheatmap:viewreport', $context));
        $this->assertFalse(has_capability('local/datcursoheatmap:track', $context));

        $denied = false;
        try {
            role_switch($studentroleid, $context);
            $this->assertTrue(is_role_switched($this->course->id));
            $this->assertTrue(is_enrolled($context, $teacher, '', true));
            $this->assertTrue(has_capability('local/datcursoheatmap:track', $context));
            $this->assertFalse(has_capability('local/datcursoheatmap:viewreport', $context));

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
                'storedrows' => $DB->count_records('local_datcursoheatmap_logs', ['courseid' => $this->course->id]),
            ],
            'A teacher using Switch role to student must be rejected without storing any course interaction.'
        );
    }

    /** Guests cannot contribute tracking data. */
    public function test_guest_rejected(): void {
        $this->setGuestUser();
        $this->expectException(\required_capability_exception::class);
        ingestor::save_batch($this->course->id, [$this->event()]);
    }

    /** Repeated events within a batch or retry request remain idempotent. */
    public function test_duplicate_events_and_retries(): void {
        global $DB;

        $this->assertSame(1, ingestor::save_batch($this->course->id, [$this->event(), $this->event()]));
        $this->assertSame(0, ingestor::save_batch($this->course->id, [$this->event()]));
        $this->assertSame(1, ingestor::save_batch($this->course->id, [$this->event(), $this->event(2)]));
        $this->assertSame(2, $DB->count_records('local_datcursoheatmap_logs'));
    }

    /** A rolling ceiling bounds abuse while allowing retries of existing events. */
    public function test_rate_ceiling_preserves_retry_idempotency(): void {
        global $DB;

        $records = [];
        for ($number = 1; $number <= ingestor::MAX_EVENTS_PER_MINUTE; $number++) {
            $record = $this->event($number);
            $record['courseid'] = $this->course->id;
            $record['userid'] = $this->student->id;
            $record['timecreated'] = time();
            $records[] = (object) $record;
        }
        $DB->insert_records('local_datcursoheatmap_logs', $records);
        $this->assertSame(0, ingestor::save_batch($this->course->id, [$this->event()]));
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('errorratelimit', 'local_datcursoheatmap'));
        ingestor::save_batch($this->course->id, [$this->event(601)]);
    }
}
