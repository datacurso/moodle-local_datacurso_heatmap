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

namespace local_datcursoheatmap;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use local_datcursoheatmap\privacy\provider;

/**
 * Privacy ownership and course-context boundaries.
 *
 * @package local_datcursoheatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datcursoheatmap\privacy\provider
 */
final class privacy_provider_test extends \core_privacy\tests\provider_testcase {
    /**
     * Reset the test database before each case.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * Create one personal interaction record.
     *
     * @param int $courseid Course owning the record.
     * @param int $userid User owning the record.
     * @return \stdClass The persisted record.
     */
    private function create_log(int $courseid, int $userid): \stdClass {
        global $DB;
        $record = (object) [
            'courseid' => $courseid,
            'userid' => $userid,
            'cmid' => null,
            'eventid' => sprintf('00000000-0000-4000-8000-%012d', $DB->count_records('local_datcursoheatmap_logs') + 1),
            'event_type' => 'scroll',
            'element_selector' => 'course-content',
            'value' => 75,
            'timecreated' => time(),
        ];
        $record->id = $DB->insert_record('local_datcursoheatmap_logs', $record);
        return $record;
    }

    /** Every personal field is declared to the privacy subsystem. */
    public function test_metadata_declares_all_personal_fields(): void {
        $collection = provider::get_metadata(new collection('local_datcursoheatmap'));
        $items = $collection->get_collection();
        $this->assertCount(1, $items);
        $table = reset($items);
        $this->assertSame('local_datcursoheatmap_logs', $table->get_name());
        $this->assertEqualsCanonicalizing(
            ['courseid', 'userid', 'cmid', 'eventid', 'event_type', 'element_selector', 'value', 'timecreated'],
            array_keys($table->get_privacy_fields())
        );
    }

    /** Context discovery is based on stored data, not current enrolment. */
    public function test_get_contexts_for_userid_only_returns_owned_courses(): void {
        $generator = $this->getDataGenerator();
        $student = $generator->create_user();
        $other = $generator->create_user();
        $course = $generator->create_course();
        $othercourse = $generator->create_course();
        $this->create_log($course->id, $student->id);
        $this->create_log($course->id, $student->id);
        $this->create_log($othercourse->id, $other->id);

        $contextids = provider::get_contexts_for_userid($student->id)->get_contextids();
        $this->assertEquals([\context_course::instance($course->id)->id], array_values($contextids));
        $this->assertEmpty(provider::get_contexts_for_userid($generator->create_user()->id)->get_contextids());
    }

    /** Export honours both the requested user and the approved contexts. */
    public function test_export_user_data_uses_requested_user_not_session_user(): void {
        $generator = $this->getDataGenerator();
        $student = $generator->create_user();
        $other = $generator->create_user();
        $course = $generator->create_course();
        $othercourse = $generator->create_course();
        $context = \context_course::instance($course->id);
        $othercontext = \context_course::instance($othercourse->id);
        $log = $this->create_log($course->id, $student->id);
        $this->create_log($course->id, $other->id);
        $this->create_log($othercourse->id, $student->id);
        $this->setUser($other);

        provider::export_user_data(new approved_contextlist($student, 'local_datcursoheatmap', [
            $context->id, \context_system::instance()->id,
        ]));
        $data = writer::with_context($context)->get_data([get_string('privacy:export:logs', 'local_datcursoheatmap'), '1']);
        $this->assertCount(1, $data->events);
        $this->assertSame($log->eventid, $data->events[0]->eventid);
        $this->assertEquals($student->id, $data->events[0]->userid);
        $this->assertFalse(writer::with_context($othercontext)->has_any_data());
        $this->assertFalse(writer::with_context(\context_system::instance())->has_any_data());
    }

    /** High-volume exports retain all events across bounded pages. */
    public function test_export_user_data_spans_pages_without_losing_records(): void {
        $generator = $this->getDataGenerator();
        $student = $generator->create_user();
        $course = $generator->create_course();
        $context = \context_course::instance($course->id);
        for ($i = 0; $i < 501; $i++) {
            $this->create_log($course->id, $student->id);
        }

        provider::export_user_data(new approved_contextlist($student, 'local_datcursoheatmap', [$context->id]));
        $writer = writer::with_context($context);
        $first = $writer->get_data([get_string('privacy:export:logs', 'local_datcursoheatmap'), '1']);
        $second = $writer->get_data([get_string('privacy:export:logs', 'local_datcursoheatmap'), '2']);
        $this->assertCount(500, $first->events);
        $this->assertCount(1, $second->events);
        $eventids = array_column(array_merge($first->events, $second->events), 'eventid');
        $this->assertCount(501, array_unique($eventids));
    }

    /** An empty approved list must not export anything. */
    public function test_export_user_data_empty_approval(): void {
        $student = $this->getDataGenerator()->create_user();
        $course = $this->getDataGenerator()->create_course();
        $this->create_log($course->id, $student->id);
        provider::export_user_data(new approved_contextlist($student, 'local_datcursoheatmap', []));
        $this->assertFalse(writer::with_context(\context_course::instance($course->id))->has_any_data());
    }

    /** Single-user erasure cannot delete another user or unapproved course. */
    public function test_delete_data_for_user_respects_ownership_and_context(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $student = $generator->create_user();
        $other = $generator->create_user();
        $course = $generator->create_course();
        $othercourse = $generator->create_course();
        $removed = $this->create_log($course->id, $student->id);
        $keptuser = $this->create_log($course->id, $other->id);
        $keptcourse = $this->create_log($othercourse->id, $student->id);
        $this->setUser($other);

        provider::delete_data_for_user(new approved_contextlist($student, 'local_datcursoheatmap', [
            \context_course::instance($course->id)->id, \context_system::instance()->id,
        ]));
        $this->assertFalse($DB->record_exists('local_datcursoheatmap_logs', ['id' => $removed->id]));
        $this->assertTrue($DB->record_exists('local_datcursoheatmap_logs', ['id' => $keptuser->id]));
        $this->assertTrue($DB->record_exists('local_datcursoheatmap_logs', ['id' => $keptcourse->id]));
    }

    /** Context erasure applies only to courses, never the entire site. */
    public function test_delete_all_users_validates_course_context(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $student = $generator->create_user();
        $other = $generator->create_user();
        $course = $generator->create_course();
        $othercourse = $generator->create_course();
        $this->create_log($course->id, $student->id);
        $this->create_log($course->id, $other->id);
        $kept = $this->create_log($othercourse->id, $student->id);

        provider::delete_data_for_all_users_in_context(\context_system::instance());
        $this->assertEquals(3, $DB->count_records('local_datcursoheatmap_logs'));
        provider::delete_data_for_all_users_in_context(\context_course::instance($course->id));
        $this->assertEquals(1, $DB->count_records('local_datcursoheatmap_logs'));
        $this->assertTrue($DB->record_exists('local_datcursoheatmap_logs', ['id' => $kept->id]));
    }

    /** User discovery is limited to the supplied course and has no duplicates. */
    public function test_get_users_in_context_validates_course(): void {
        $generator = $this->getDataGenerator();
        $student = $generator->create_user();
        $other = $generator->create_user();
        $course = $generator->create_course();
        $othercourse = $generator->create_course();
        $this->create_log($course->id, $student->id);
        $this->create_log($course->id, $student->id);
        $this->create_log($othercourse->id, $other->id);

        $users = new userlist(\context_course::instance($course->id), 'local_datcursoheatmap');
        provider::get_users_in_context($users);
        $this->assertEquals([$student->id], array_values($users->get_userids()));
        $invalid = new userlist(\context_system::instance(), 'local_datcursoheatmap');
        provider::get_users_in_context($invalid);
        $this->assertEmpty($invalid->get_userids());
    }

    /** Bulk erasure honours approved users, course, and empty approval. */
    public function test_delete_data_for_users_respects_approved_list(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $student = $generator->create_user();
        $other = $generator->create_user();
        $course = $generator->create_course();
        $othercourse = $generator->create_course();
        $context = \context_course::instance($course->id);
        $removed = $this->create_log($course->id, $student->id);
        $keptuser = $this->create_log($course->id, $other->id);
        $keptcourse = $this->create_log($othercourse->id, $student->id);

        provider::delete_data_for_users(new approved_userlist($context, 'local_datcursoheatmap', []));
        provider::delete_data_for_users(new approved_userlist(\context_system::instance(), 'local_datcursoheatmap', [
            $student->id,
        ]));
        $this->assertEquals(3, $DB->count_records('local_datcursoheatmap_logs'));
        provider::delete_data_for_users(new approved_userlist($context, 'local_datcursoheatmap', [$student->id]));
        $this->assertFalse($DB->record_exists('local_datcursoheatmap_logs', ['id' => $removed->id]));
        $this->assertTrue($DB->record_exists('local_datcursoheatmap_logs', ['id' => $keptuser->id]));
        $this->assertTrue($DB->record_exists('local_datcursoheatmap_logs', ['id' => $keptcourse->id]));
    }
}
