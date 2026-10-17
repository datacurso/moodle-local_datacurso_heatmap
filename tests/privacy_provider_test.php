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

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use local_datacurso_heatmap\privacy\provider;

/**
 * Privacy ownership and course-context boundaries.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\privacy\provider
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
            'eventid' => sprintf('00000000-0000-4000-8000-%012d', $DB->count_records('local_datacurso_heatmap_logs') + 1),
            'event_type' => 'scroll',
            'element_selector' => 'course-content',
            'value' => 75,
            'timecreated' => time(),
        ];
        $record->id = $DB->insert_record('local_datacurso_heatmap_logs', $record);
        return $record;
    }

    /**
     * Create one daily aggregate record.
     *
     * @param int $courseid Course owning the record.
     * @param int $userid User owning the record.
     * @param int $cmid Activity id, 0 for the course page.
     * @param int|null $day Midnight-UTC unix timestamp; defaults to today.
     * @return \stdClass The persisted record.
     */
    private function create_daily(int $courseid, int $userid, int $cmid = 0, ?int $day = null): \stdClass {
        global $DB;
        $day ??= time() - (time() % DAYSECS);
        $record = (object) [
            'courseid' => $courseid,
            'cmid' => $cmid,
            'userid' => $userid,
            'day' => $day,
            'clicks' => 3,
            'seconds' => 120,
            'maxscroll' => 60,
            'views' => 2,
            'rageclicks' => 0,
            'deadclicks' => 0,
            'timemodified' => time(),
        ];
        $record->id = $DB->insert_record('local_datacurso_heatmap_daily', $record);
        return $record;
    }

    /**
     * Every personal field is declared to the privacy subsystem, for logs, daily, AND the
     * new interventions/intrecip tables -- `frustkind` is deliberately excluded (no userid, see
     * {@see \local_datacurso_heatmap\privacy\provider}'s own class docblock). This test predates the
     * interventions registrations and was never run, so it still
     * asserted the older count/field lists; updated here to match, not weakened.
     */
    public function test_metadata_declares_all_personal_fields(): void {
        $collection = provider::get_metadata(new collection('local_datacurso_heatmap'));
        $items = $collection->get_collection();
        $this->assertCount(6, $items);
        $bytable = [];
        foreach ($items as $item) {
            $bytable[$item->get_name()] = $item;
        }
        // Institutional view: aggregates only, so the catsnap table is deliberately not declared.
        $this->assertArrayNotHasKey('local_datacurso_heatmap_catsnap', $bytable);
        $preference = $bytable['local_datacurso_heatmap_digestweek'];
        $this->assertInstanceOf(\core_privacy\local\metadata\types\user_preference::class, $preference);
        // Interventions and the weekly digest are both sent through core_message's message_send().
        $this->assertInstanceOf(\core_privacy\local\metadata\types\subsystem_link::class, $bytable['core_message']);
        $this->assertEqualsCanonicalizing(
            [
                'local_datacurso_heatmap_logs',
                'local_datacurso_heatmap_daily',
                'local_datacurso_heatmap_interventions',
                'local_datacurso_heatmap_intrecip',
                'local_datacurso_heatmap_digestweek',
                'core_message',
            ],
            array_keys($bytable)
        );
        $this->assertEqualsCanonicalizing(
            ['courseid', 'userid', 'cmid', 'eventid', 'event_type', 'element_selector', 'value', 'timecreated',
                'element_kind'],
            array_keys($bytable['local_datacurso_heatmap_logs']->get_privacy_fields())
        );
        $this->assertEqualsCanonicalizing(
            ['courseid', 'cmid', 'userid', 'day', 'clicks', 'seconds', 'maxscroll', 'views', 'rageclicks', 'deadclicks',
                'timemodified'],
            array_keys($bytable['local_datacurso_heatmap_daily']->get_privacy_fields())
        );
        $this->assertEqualsCanonicalizing(
            ['courseid', 'cmid', 'criterion', 'criteriondata', 'senderid', 'recipientcount', 'returnedcount',
                'timecreated', 'closedat'],
            array_keys($bytable['local_datacurso_heatmap_interventions']->get_privacy_fields())
        );
        $this->assertEqualsCanonicalizing(
            ['interventionid', 'userid', 'returnedat'],
            array_keys($bytable['local_datacurso_heatmap_intrecip']->get_privacy_fields())
        );
    }

    /**
     * The weekly digest week marker preference is exported for its owner only.
     */
    public function test_export_user_preferences_exports_digest_week_marker(): void {
        $user = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        set_user_preference('local_datacurso_heatmap_digestweek', '2026-W40', $user);

        provider::export_user_preferences((int) $other->id);
        /** @var \core_privacy\tests\request\content_writer $writer */
        $writer = writer::with_context(\context_system::instance());
        $this->assertFalse($writer->has_any_data());

        provider::export_user_preferences((int) $user->id);
        /** @var \core_privacy\tests\request\content_writer $writer */
        $writer = writer::with_context(\context_system::instance());
        $prefs = $writer->get_user_preferences('local_datacurso_heatmap');
        $this->assertSame('2026-W40', $prefs->local_datacurso_heatmap_digestweek->value);
    }

    /**
     * Context discovery also finds a course where the user only has daily aggregate rows.
     */
    public function test_get_contexts_for_userid_includes_daily_only_courses(): void {
        $generator = $this->getDataGenerator();
        $student = $generator->create_user();
        $course = $generator->create_course();
        $othercourse = $generator->create_course();
        $this->create_daily($course->id, $student->id);
        $this->create_log($othercourse->id, $generator->create_user()->id);

        $contextids = provider::get_contexts_for_userid($student->id)->get_contextids();
        $this->assertEquals([\context_course::instance($course->id)->id], array_values($contextids));
    }

    /**
     * Export includes the requesting user's daily aggregate rows, never another user's.
     */
    public function test_export_user_data_includes_daily_rows(): void {
        $generator = $this->getDataGenerator();
        $student = $generator->create_user();
        $other = $generator->create_user();
        $course = $generator->create_course();
        $context = \context_course::instance($course->id);
        $mine = $this->create_daily($course->id, $student->id, 5);
        $this->create_daily($course->id, $other->id, 5);

        provider::export_user_data(new approved_contextlist($student, 'local_datacurso_heatmap', [$context->id]));

        /** @var \core_privacy\tests\request\content_writer $writer */
        $writer = writer::with_context($context);
        $data = $writer->get_data([get_string('privacy:export:daily', 'local_datacurso_heatmap'), '1']);
        $this->assertCount(1, $data->days);
        $this->assertEquals($mine->clicks, $data->days[0]->clicks);
        $this->assertFalse(property_exists($data->days[0], 'userid'));
    }

    /**
     * Deleting one user's data removes only that user's daily rows, others untouched.
     */
    public function test_delete_data_for_user_removes_only_own_daily_rows(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $student = $generator->create_user();
        $other = $generator->create_user();
        $course = $generator->create_course();
        $context = \context_course::instance($course->id);
        $removed = $this->create_daily($course->id, $student->id);
        $kept = $this->create_daily($course->id, $other->id);

        provider::delete_data_for_user(new approved_contextlist($student, 'local_datacurso_heatmap', [$context->id]));

        $this->assertFalse($DB->record_exists('local_datacurso_heatmap_daily', ['id' => $removed->id]));
        $this->assertTrue($DB->record_exists('local_datacurso_heatmap_daily', ['id' => $kept->id]));
    }

    /**
     * Context-wide erasure also removes daily rows, scoped to that course only.
     */
    public function test_delete_all_users_in_context_removes_daily_too(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $othercourse = $generator->create_course();
        $this->create_daily($course->id, $generator->create_user()->id);
        $kept = $this->create_daily($othercourse->id, $generator->create_user()->id);

        provider::delete_data_for_all_users_in_context(\context_course::instance($course->id));

        $this->assertEquals(0, $DB->count_records('local_datacurso_heatmap_daily', ['courseid' => $course->id]));
        $this->assertTrue($DB->record_exists('local_datacurso_heatmap_daily', ['id' => $kept->id]));
    }

    /**
     * User discovery also finds a user who only has daily aggregate rows in the course.
     */
    public function test_get_users_in_context_includes_daily_only_users(): void {
        $generator = $this->getDataGenerator();
        $dailyonly = $generator->create_user();
        $course = $generator->create_course();
        $this->create_daily($course->id, $dailyonly->id);

        $users = new userlist(\context_course::instance($course->id), 'local_datacurso_heatmap');
        provider::get_users_in_context($users);
        $this->assertEquals([$dailyonly->id], array_values($users->get_userids()));
    }

    /**
     * Bulk erasure removes daily rows for approved users only, in the approved course.
     */
    public function test_delete_data_for_users_respects_approved_list_for_daily(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $student = $generator->create_user();
        $other = $generator->create_user();
        $course = $generator->create_course();
        $context = \context_course::instance($course->id);
        $removed = $this->create_daily($course->id, $student->id);
        $kept = $this->create_daily($course->id, $other->id);

        provider::delete_data_for_users(new approved_userlist($context, 'local_datacurso_heatmap', [$student->id]));

        $this->assertFalse($DB->record_exists('local_datacurso_heatmap_daily', ['id' => $removed->id]));
        $this->assertTrue($DB->record_exists('local_datacurso_heatmap_daily', ['id' => $kept->id]));
    }

    /**
     * Seed one snapshot row for a course.
     *
     * @param int $courseid Course the row belongs to.
     * @return void
     */
    private function create_snapshot(int $courseid): void {
        global $DB;
        $DB->insert_record('local_datacurso_heatmap_snap', (object) [
            'courseid' => $courseid, 'groupid' => 0, 'viewkey' => 'matrix:last30', 'variant' => 'UTC',
            'windowstart' => 0, 'windowend' => 1, 'datarev' => 1, 'cacherev' => 0, 'settingshash' => 'x',
            'payload' => '{"v":1,"data":[]}', 'builtat' => time(), 'buildms' => 0,
        ]);
    }

    /**
     * Report-snapshots: context-wide erasure removes that course's snapshot + revision rows only.
     */
    public function test_delete_all_users_in_context_removes_snapshots_and_revision(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $othercourse = $generator->create_course();
        $this->create_snapshot($course->id);
        $this->create_snapshot($othercourse->id);
        \local_datacurso_heatmap\local\course_revision::bump([$course->id, $othercourse->id]);

        provider::delete_data_for_all_users_in_context(\context_course::instance($course->id));

        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $course->id]));
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_crev', ['courseid' => $course->id]));
        $this->assertSame(1, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $othercourse->id]));
        $this->assertSame(1, $DB->count_records('local_datacurso_heatmap_crev', ['courseid' => $othercourse->id]));
    }

    /**
     * Report-snapshots: one user's erasure drops the course's snapshots and bumps its datarev.
     */
    public function test_delete_data_for_user_invalidates_course_snapshots(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $student = $generator->create_user();
        $course = $generator->create_course();
        $othercourse = $generator->create_course();
        $this->create_daily($course->id, $student->id);
        $this->create_snapshot($course->id);
        $this->create_snapshot($othercourse->id);
        \local_datacurso_heatmap\local\course_revision::bump([$course->id]);

        provider::delete_data_for_user(new approved_contextlist(
            $student,
            'local_datacurso_heatmap',
            [\context_course::instance($course->id)->id]
        ));

        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $course->id]));
        $this->assertSame(2, (int) $DB->get_field('local_datacurso_heatmap_crev', 'datarev', ['courseid' => $course->id]));
        $this->assertSame(1, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $othercourse->id]));
    }

    /**
     * Institutional view: a user's erasure also drops the course's inst rows (they are rebuilt
     * from the remaining data by the next build), and the other course keeps its own.
     */
    public function test_delete_data_for_user_drops_institutional_rows(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $student = $generator->create_user();
        $course = $generator->create_course();
        $othercourse = $generator->create_course();
        $this->create_daily($course->id, $student->id);
        foreach ([$course->id, $othercourse->id] as $courseid) {
            foreach (['inst:last30', 'inst:prev30'] as $viewkey) {
                \local_datacurso_heatmap\local\snapshot::persist(
                    (int) $courseid,
                    0,
                    $viewkey,
                    'UTC',
                    0,
                    1,
                    0,
                    0,
                    'x',
                    ['status' => 'active']
                );
            }
        }

        provider::delete_data_for_user(new approved_contextlist(
            $student,
            'local_datacurso_heatmap',
            [\context_course::instance($course->id)->id]
        ));

        $inst = $DB->sql_like('viewkey', ':p');
        $this->assertSame(0, $DB->count_records_select(
            'local_datacurso_heatmap_snap',
            "courseid = :c AND $inst",
            ['c' => $course->id, 'p' => 'inst:%']
        ));
        $this->assertSame(2, $DB->count_records_select(
            'local_datacurso_heatmap_snap',
            "courseid = :c AND $inst",
            ['c' => $othercourse->id, 'p' => 'inst:%']
        ));
    }

    /**
     * Report-snapshots: bulk erasure in one course invalidates that course's snapshots too.
     */
    public function test_delete_data_for_users_invalidates_course_snapshots(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $student = $generator->create_user();
        $course = $generator->create_course();
        $context = \context_course::instance($course->id);
        $this->create_daily($course->id, $student->id);
        $this->create_snapshot($course->id);

        provider::delete_data_for_users(new approved_userlist($context, 'local_datacurso_heatmap', [$student->id]));

        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $course->id]));
        $this->assertSame(1, (int) $DB->get_field('local_datacurso_heatmap_crev', 'datarev', ['courseid' => $course->id]));
    }

    /**
     * Without the snapshot schema (pre-bump live site), erasure entry points still work.
     */
    public function test_provider_noops_gracefully_without_snapshot_schema(): void {
        global $DB;
        $dbman = $DB->get_manager();
        foreach (['local_datacurso_heatmap_snap', 'local_datacurso_heatmap_crev'] as $name) {
            $dbman->drop_table(new \xmldb_table($name));
        }
        try {
            $generator = $this->getDataGenerator();
            $student = $generator->create_user();
            $course = $generator->create_course();
            $context = \context_course::instance($course->id);
            $row = $this->create_daily($course->id, $student->id);

            provider::delete_data_for_user(new approved_contextlist($student, 'local_datacurso_heatmap', [$context->id]));
            provider::delete_data_for_users(new approved_userlist($context, 'local_datacurso_heatmap', [$student->id]));
            provider::delete_data_for_all_users_in_context($context);

            $this->assertFalse($DB->record_exists('local_datacurso_heatmap_daily', ['id' => $row->id]));
        } finally {
            $this->restore_table_from_install_xml('local_datacurso_heatmap_snap');
            $this->restore_table_from_install_xml('local_datacurso_heatmap_crev');
        }
    }

    /**
     * On a pre-upgrade site (no daily table yet), every provider entry point still works using
     * only the raw logs table, instead of fataling on a missing `local_datacurso_heatmap_daily`.
     */
    public function test_provider_noops_gracefully_without_daily_schema(): void {
        global $DB;
        $dbman = $DB->get_manager();
        $table = new \xmldb_table('local_datacurso_heatmap_daily');
        $this->assertTrue($dbman->table_exists($table));
        $dbman->drop_table($table);

        try {
            $generator = $this->getDataGenerator();
            $student = $generator->create_user();
            $course = $generator->create_course();
            $context = \context_course::instance($course->id);
            $log = $this->create_log($course->id, $student->id);

            $contextids = provider::get_contexts_for_userid($student->id)->get_contextids();
            $this->assertEquals([$context->id], array_values($contextids));

            provider::export_user_data(new approved_contextlist($student, 'local_datacurso_heatmap', [$context->id]));
            /** @var \core_privacy\tests\request\content_writer $writer */
            $writer = writer::with_context($context);
            $data = $writer->get_data([get_string('privacy:export:logs', 'local_datacurso_heatmap'), '1']);
            $this->assertCount(1, $data->events);

            $users = new userlist($context, 'local_datacurso_heatmap');
            provider::get_users_in_context($users);
            $this->assertEquals([$student->id], array_values($users->get_userids()));

            provider::delete_data_for_users(new approved_userlist($context, 'local_datacurso_heatmap', [$student->id]));
            $this->assertFalse($DB->record_exists('local_datacurso_heatmap_logs', ['id' => $log->id]));

            provider::delete_data_for_all_users_in_context($context);
        } finally {
            // MySQL/MariaDB DDL implicitly commits, so PHPUnit's per-test transaction rollback
            // cannot undo drop_table(): restore it so later tests in this process are unaffected.
            $this->restore_table_from_install_xml('local_datacurso_heatmap_daily');
        }
    }

    /**
     * Context discovery is based on stored data, not current enrolment.
     */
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

    /**
     * Export honours both the requested user and the approved contexts.
     */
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

        provider::export_user_data(new approved_contextlist($student, 'local_datacurso_heatmap', [
            $context->id, \context_system::instance()->id,
        ]));
        /** @var \core_privacy\tests\request\content_writer $writer */
        $writer = writer::with_context($context);
        $data = $writer->get_data([get_string('privacy:export:logs', 'local_datacurso_heatmap'), '1']);
        $this->assertCount(1, $data->events);
        $this->assertSame($log->eventid, $data->events[0]->eventid);
        $this->assertEquals($student->id, $data->events[0]->userid);
        /** @var \core_privacy\tests\request\content_writer $otherwriter */
        $otherwriter = writer::with_context($othercontext);
        $this->assertFalse($otherwriter->has_any_data());
        /** @var \core_privacy\tests\request\content_writer $systemwriter */
        $systemwriter = writer::with_context(\context_system::instance());
        $this->assertFalse($systemwriter->has_any_data());
    }

    /**
     * High-volume exports retain all events across bounded pages.
     */
    public function test_export_user_data_spans_pages_without_losing_records(): void {
        $generator = $this->getDataGenerator();
        $student = $generator->create_user();
        $course = $generator->create_course();
        $context = \context_course::instance($course->id);
        for ($i = 0; $i < 501; $i++) {
            $this->create_log($course->id, $student->id);
        }

        provider::export_user_data(new approved_contextlist($student, 'local_datacurso_heatmap', [$context->id]));
        /** @var \core_privacy\tests\request\content_writer $writer */
        $writer = writer::with_context($context);
        $first = $writer->get_data([get_string('privacy:export:logs', 'local_datacurso_heatmap'), '1']);
        $second = $writer->get_data([get_string('privacy:export:logs', 'local_datacurso_heatmap'), '2']);
        $this->assertCount(500, $first->events);
        $this->assertCount(1, $second->events);
        $eventids = array_column(array_merge($first->events, $second->events), 'eventid');
        $this->assertCount(501, array_unique($eventids));
    }

    /**
     * An empty approved list must not export anything.
     */
    public function test_export_user_data_empty_approval(): void {
        $student = $this->getDataGenerator()->create_user();
        $course = $this->getDataGenerator()->create_course();
        $this->create_log($course->id, $student->id);
        provider::export_user_data(new approved_contextlist($student, 'local_datacurso_heatmap', []));
        /** @var \core_privacy\tests\request\content_writer $writer */
        $writer = writer::with_context(\context_course::instance($course->id));
        $this->assertFalse($writer->has_any_data());
    }

    /**
     * Single-user erasure cannot delete another user or unapproved course.
     */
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

        provider::delete_data_for_user(new approved_contextlist($student, 'local_datacurso_heatmap', [
            \context_course::instance($course->id)->id, \context_system::instance()->id,
        ]));
        $this->assertFalse($DB->record_exists('local_datacurso_heatmap_logs', ['id' => $removed->id]));
        $this->assertTrue($DB->record_exists('local_datacurso_heatmap_logs', ['id' => $keptuser->id]));
        $this->assertTrue($DB->record_exists('local_datacurso_heatmap_logs', ['id' => $keptcourse->id]));
    }

    /**
     * Context erasure applies only to courses, never the entire site.
     */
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
        $this->assertEquals(3, $DB->count_records('local_datacurso_heatmap_logs'));
        provider::delete_data_for_all_users_in_context(\context_course::instance($course->id));
        $this->assertEquals(1, $DB->count_records('local_datacurso_heatmap_logs'));
        $this->assertTrue($DB->record_exists('local_datacurso_heatmap_logs', ['id' => $kept->id]));
    }

    /**
     * User discovery is limited to the supplied course and has no duplicates.
     */
    public function test_get_users_in_context_validates_course(): void {
        $generator = $this->getDataGenerator();
        $student = $generator->create_user();
        $other = $generator->create_user();
        $course = $generator->create_course();
        $othercourse = $generator->create_course();
        $this->create_log($course->id, $student->id);
        $this->create_log($course->id, $student->id);
        $this->create_log($othercourse->id, $other->id);

        $users = new userlist(\context_course::instance($course->id), 'local_datacurso_heatmap');
        provider::get_users_in_context($users);
        $this->assertEquals([$student->id], array_values($users->get_userids()));
        $invalid = new userlist(\context_system::instance(), 'local_datacurso_heatmap');
        provider::get_users_in_context($invalid);
        $this->assertEmpty($invalid->get_userids());
    }

    /**
     * Bulk erasure honours approved users, course, and empty approval.
     */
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

        provider::delete_data_for_users(new approved_userlist($context, 'local_datacurso_heatmap', []));
        provider::delete_data_for_users(new approved_userlist(\context_system::instance(), 'local_datacurso_heatmap', [
            $student->id,
        ]));
        $this->assertEquals(3, $DB->count_records('local_datacurso_heatmap_logs'));
        provider::delete_data_for_users(new approved_userlist($context, 'local_datacurso_heatmap', [$student->id]));
        $this->assertFalse($DB->record_exists('local_datacurso_heatmap_logs', ['id' => $removed->id]));
        $this->assertTrue($DB->record_exists('local_datacurso_heatmap_logs', ['id' => $keptuser->id]));
        $this->assertTrue($DB->record_exists('local_datacurso_heatmap_logs', ['id' => $keptcourse->id]));
    }

    /**
     * Create one intervention row, owned by the given sender.
     */
    private function create_intervention(
        int $courseid,
        int $cmid,
        int $senderid,
        int $recipientcount = 3,
        ?int $returnedcount = null,
        ?int $closedat = null
    ): \stdClass {
        global $DB;
        $record = (object) [
            'courseid' => $courseid,
            'cmid' => $cmid,
            'criterion' => 'lowreach',
            'criteriondata' => json_encode(['cmid' => $cmid]),
            'senderid' => $senderid,
            'recipientcount' => $recipientcount,
            'returnedcount' => $returnedcount,
            'timecreated' => time(),
            'closedat' => $closedat,
        ];
        $record->id = $DB->insert_record('local_datacurso_heatmap_interventions', $record);
        return $record;
    }

    /**
     * Create one intrecip row.
     */
    private function create_intrecip(int $interventionid, int $userid, ?int $returnedat = null): \stdClass {
        global $DB;
        $record = (object) [
            'interventionid' => $interventionid,
            'userid' => $userid,
            'returnedat' => $returnedat,
        ];
        $record->id = $DB->insert_record('local_datacurso_heatmap_intrecip', $record);
        return $record;
    }

    /**
     * A course an intervention was SENT in (never received) is discovered for the sender,
     * and export never leaks a per-recipient list -- only the aggregate counts.
     */
    public function test_intervention_sender_context_and_export(): void {
        $generator = $this->getDataGenerator();
        $teacher = $generator->create_user();
        $course = $generator->create_course();
        $context = \context_course::instance($course->id);
        $intervention = $this->create_intervention($course->id, 0, $teacher->id, 3, 2, time());

        $contextids = provider::get_contexts_for_userid($teacher->id)->get_contextids();
        $this->assertEquals([$context->id], array_values($contextids));

        provider::export_user_data(new approved_contextlist($teacher, 'local_datacurso_heatmap', [$context->id]));
        /** @var \core_privacy\tests\request\content_writer $writer */
        $writer = writer::with_context($context);
        $data = $writer->get_data([get_string('privacy:export:interventions', 'local_datacurso_heatmap')]);
        $this->assertCount(1, $data->interventions);
        $this->assertSame(3, $data->interventions[0]->recipientcount);
        $this->assertSame(2, $data->interventions[0]->returnedcount);
        $this->assertObjectNotHasProperty('senderid', $data->interventions[0]);
    }

    /**
     * A student who RECEIVED an intervention (intrecip row still open) is discovered and
     * exported for their own request, distinctly from the sender's export path above.
     */
    public function test_intervention_recipient_context_and_export(): void {
        $generator = $this->getDataGenerator();
        $teacher = $generator->create_user();
        $student = $generator->create_user();
        $course = $generator->create_course();
        $context = \context_course::instance($course->id);
        $intervention = $this->create_intervention($course->id, 0, $teacher->id);
        $this->create_intrecip($intervention->id, $student->id);

        $contextids = provider::get_contexts_for_userid($student->id)->get_contextids();
        $this->assertEquals([$context->id], array_values($contextids));

        provider::export_user_data(new approved_contextlist($student, 'local_datacurso_heatmap', [$context->id]));
        /** @var \core_privacy\tests\request\content_writer $writer */
        $writer = writer::with_context($context);
        $data = $writer->get_data([get_string('privacy:export:intrecip', 'local_datacurso_heatmap')]);
        $this->assertCount(1, $data->received);
        $this->assertNull($data->received[0]->returnedat);
    }

    /**
     * export_intrecip() must not collapse rows when several open recipients share the
     * same (null) returnedat. The query used to key get_records_sql() on ir.returnedat, so every
     * still-open row for a user overwrote the previous one in the result array.
     */
    public function test_export_intrecip_keeps_every_row_when_returnedat_repeats(): void {
        $generator = $this->getDataGenerator();
        $teacher = $generator->create_user();
        $student = $generator->create_user();
        $course = $generator->create_course();
        $context = \context_course::instance($course->id);
        $first = $this->create_intervention($course->id, 1, $teacher->id);
        $second = $this->create_intervention($course->id, 2, $teacher->id);
        $this->create_intrecip($first->id, $student->id);
        $this->create_intrecip($second->id, $student->id);

        provider::export_user_data(new approved_contextlist($student, 'local_datacurso_heatmap', [$context->id]));

        /** @var \core_privacy\tests\request\content_writer $writer */
        $writer = writer::with_context($context);
        $data = $writer->get_data([get_string('privacy:export:intrecip', 'local_datacurso_heatmap')]);
        $this->assertCount(2, $data->received);
    }

    /**
     * A sender's own privacy deletion anonymizes `senderid` to 0 and keeps the
     * row (the N/M aggregate counts are not personal), while a recipient's deletion removes their
     * `intrecip` row outright.
     */
    public function test_delete_data_for_user_anonymizes_sender_and_deletes_recipient_row(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $teacher = $generator->create_user();
        $student = $generator->create_user();
        $course = $generator->create_course();
        $context = \context_course::instance($course->id);
        $intervention = $this->create_intervention($course->id, 0, $teacher->id);
        $recipient = $this->create_intrecip($intervention->id, $student->id);

        provider::delete_data_for_user(new approved_contextlist($teacher, 'local_datacurso_heatmap', [$context->id]));
        $this->assertSame('0', $DB->get_field('local_datacurso_heatmap_interventions', 'senderid', ['id' => $intervention->id]));
        $this->assertTrue(
            $DB->record_exists('local_datacurso_heatmap_intrecip', ['id' => $recipient->id]),
            'Deleting the SENDER must never touch an unrelated recipient row.'
        );

        provider::delete_data_for_user(new approved_contextlist($student, 'local_datacurso_heatmap', [$context->id]));
        $this->assertFalse($DB->record_exists('local_datacurso_heatmap_intrecip', ['id' => $recipient->id]));
        $this->assertTrue(
            $DB->record_exists('local_datacurso_heatmap_interventions', ['id' => $intervention->id]),
            'The intervention row itself is never deleted, only the recipient identity within it.'
        );
    }

    /**
     * Bulk erasure (course-scoped) applies the same anonymize-sender / delete-recipient split.
     */
    public function test_delete_data_for_users_anonymizes_sender_and_deletes_recipient_row(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $teacher = $generator->create_user();
        $student = $generator->create_user();
        $course = $generator->create_course();
        $context = \context_course::instance($course->id);
        $intervention = $this->create_intervention($course->id, 0, $teacher->id);
        $recipient = $this->create_intrecip($intervention->id, $student->id);

        provider::delete_data_for_users(new approved_userlist($context, 'local_datacurso_heatmap', [
            $teacher->id, $student->id,
        ]));

        $this->assertSame('0', $DB->get_field('local_datacurso_heatmap_interventions', 'senderid', ['id' => $intervention->id]));
        $this->assertFalse($DB->record_exists('local_datacurso_heatmap_intrecip', ['id' => $recipient->id]));
    }

    /**
     * Course-context erasure removes only that course's intrecip rows, via their interventions.
     */
    public function test_delete_all_users_in_context_removes_intrecip_for_that_course_only(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $teacher = $generator->create_user();
        $student = $generator->create_user();
        $course = $generator->create_course();
        $othercourse = $generator->create_course();
        $intervention = $this->create_intervention($course->id, 0, $teacher->id);
        $removed = $this->create_intrecip($intervention->id, $student->id);
        $otherintervention = $this->create_intervention($othercourse->id, 0, $teacher->id);
        $kept = $this->create_intrecip($otherintervention->id, $student->id);

        provider::delete_data_for_all_users_in_context(\context_course::instance($course->id));

        $this->assertFalse($DB->record_exists('local_datacurso_heatmap_intrecip', ['id' => $removed->id]));
        $this->assertTrue($DB->record_exists('local_datacurso_heatmap_intrecip', ['id' => $kept->id]));
        // The intervention rows stay as aggregates, but no longer name their sender.
        $this->assertSame('0', $DB->get_field('local_datacurso_heatmap_interventions', 'senderid', ['id' => $intervention->id]));
        $this->assertSame(
            (string) $teacher->id,
            $DB->get_field('local_datacurso_heatmap_interventions', 'senderid', ['id' => $otherintervention->id])
        );
    }

    /**
     * get_users_in_context() finds both the sender and any still-open recipients.
     */
    public function test_get_users_in_context_includes_sender_and_recipients(): void {
        $generator = $this->getDataGenerator();
        $teacher = $generator->create_user();
        $student = $generator->create_user();
        $course = $generator->create_course();
        $context = \context_course::instance($course->id);
        $intervention = $this->create_intervention($course->id, 0, $teacher->id);
        $this->create_intrecip($intervention->id, $student->id);

        $users = new userlist($context, 'local_datacurso_heatmap');
        provider::get_users_in_context($users);

        // Note: assertContains() does a strict in_array() check, and $teacher->id/$student->id
        // come back from the data generator as numeric STRINGS (Moodle's user table id is not
        // cast to int the way get_users_in_context()'s own SQL-derived ids are -- add_from_sql()'s
        // wrapper query selects `u.id` fresh from {user} via get_records_sql(), whose array KEYS
        // are int per normal PHP numeric-string-key coercion, but that coercion never applies to
        // the id on a plain stdClass record). Cast both needles to int so this compares the same
        // "is this user present" fact the other assertions in this file already check, without
        // being tripped up by a representation difference that isn't the thing under test.
        $userids = $users->get_userids();
        $this->assertContains((int) $teacher->id, $userids);
        $this->assertContains((int) $student->id, $userids);
    }

    /**
     * On a pre-upgrade site (interventions/intrecip tables do not exist yet), every provider entry
     * point still works using only logs/daily, instead of fataling.
     */
    public function test_provider_noops_gracefully_without_intervention_schema(): void {
        global $DB;
        $dbman = $DB->get_manager();
        $interventionstable = new \xmldb_table('local_datacurso_heatmap_interventions');
        $intreciptable = new \xmldb_table('local_datacurso_heatmap_intrecip');
        $this->assertTrue($dbman->table_exists($interventionstable));
        $this->assertTrue($dbman->table_exists($intreciptable));
        $dbman->drop_table($intreciptable);
        $dbman->drop_table($interventionstable);

        try {
            $generator = $this->getDataGenerator();
            $student = $generator->create_user();
            $course = $generator->create_course();
            $context = \context_course::instance($course->id);
            $log = $this->create_log($course->id, $student->id);

            $contextids = provider::get_contexts_for_userid($student->id)->get_contextids();
            $this->assertEquals([$context->id], array_values($contextids));

            provider::export_user_data(new approved_contextlist($student, 'local_datacurso_heatmap', [$context->id]));
            provider::delete_data_for_user(new approved_contextlist($student, 'local_datacurso_heatmap', [$context->id]));
            $this->assertFalse($DB->record_exists('local_datacurso_heatmap_logs', ['id' => $log->id]));

            $users = new userlist($context, 'local_datacurso_heatmap');
            provider::get_users_in_context($users);
            provider::delete_data_for_users(new approved_userlist($context, 'local_datacurso_heatmap', [$student->id]));
            provider::delete_data_for_all_users_in_context($context);
        } finally {
            $this->restore_table_from_install_xml('local_datacurso_heatmap_interventions');
            $this->restore_table_from_install_xml('local_datacurso_heatmap_intrecip');
        }
    }

    /**
     * Seed every table that holds user data: two users in two courses.
     *
     * In each course each user owns one raw log, one daily row and one intervention they sent, and
     * is the open recipient of the other user's intervention in that course.
     *
     * @return array{0: \stdClass[], 1: \stdClass[]} The two users and the two courses.
     */
    private function seed_matrix(): array {
        $generator = $this->getDataGenerator();
        $users = [$generator->create_user(), $generator->create_user()];
        $courses = [$generator->create_course(), $generator->create_course()];
        foreach ($courses as $course) {
            $sent = [];
            foreach ($users as $index => $user) {
                $this->create_log($course->id, $user->id);
                $this->create_daily($course->id, $user->id);
                $sent[$index] = $this->create_intervention($course->id, 0, $user->id);
            }
            $this->create_intrecip($sent[0]->id, $users[1]->id);
            $this->create_intrecip($sent[1]->id, $users[0]->id);
        }
        return [$users, $courses];
    }

    /**
     * Every user-data row left in the plugin tables, as sorted "courseid:userid" labels.
     *
     * Intervention rows are labelled by sender, recipient rows by recipient.
     *
     * @return array<string,string[]> Labels keyed by table role.
     */
    private function matrix_remaining(): array {
        global $DB;
        $label = static function (iterable $rows): array {
            $out = [];
            foreach ($rows as $row) {
                $out[] = $row->courseid . ':' . $row->userid;
            }
            sort($out);
            return $out;
        };
        $interventions = $DB->get_records_sql(
            'SELECT id, courseid, senderid AS userid FROM {local_datacurso_heatmap_interventions}'
        );
        $recipients = $DB->get_records_sql(
            'SELECT ir.id, iv.courseid, ir.userid
               FROM {local_datacurso_heatmap_intrecip} ir
               JOIN {local_datacurso_heatmap_interventions} iv ON iv.id = ir.interventionid'
        );
        return [
            'logs' => $label($DB->get_records('local_datacurso_heatmap_logs')),
            'daily' => $label($DB->get_records('local_datacurso_heatmap_daily')),
            'interventions' => $label($interventions),
            'intrecip' => $label($recipients),
        ];
    }

    /**
     * Expected labels for a list of [course, user] pairs, sorted.
     *
     * @param array $pairs Pairs of course and user (a user of 0 means anonymised).
     * @return string[]
     */
    private function labels(array $pairs): array {
        $out = array_map(static fn(array $pair): string => $pair[0]->id . ':' . ($pair[1]->id ?? 0), $pairs);
        sort($out);
        return $out;
    }

    /**
     * Export returns only the requesting user's rows of every table, only in approved courses.
     */
    public function test_export_user_data_covers_every_table_for_two_users_in_two_courses(): void {
        [$users, $courses] = $this->seed_matrix();
        $context = \context_course::instance($courses[0]->id);

        provider::export_user_data(new approved_contextlist($users[0], 'local_datacurso_heatmap', [$context->id]));

        /** @var \core_privacy\tests\request\content_writer $writer */
        $writer = writer::with_context($context);
        $logs = $writer->get_data([get_string('privacy:export:logs', 'local_datacurso_heatmap'), '1']);
        $this->assertCount(1, $logs->events);
        $this->assertEquals($users[0]->id, $logs->events[0]->userid);
        $daily = $writer->get_data([get_string('privacy:export:daily', 'local_datacurso_heatmap'), '1']);
        $this->assertCount(1, $daily->days);
        $sent = $writer->get_data([get_string('privacy:export:interventions', 'local_datacurso_heatmap')]);
        $this->assertCount(1, $sent->interventions);
        $this->assertSame('{"cmid":0}', $sent->interventions[0]->criteriondata);
        $received = $writer->get_data([get_string('privacy:export:intrecip', 'local_datacurso_heatmap')]);
        $this->assertCount(1, $received->received);

        /** @var \core_privacy\tests\request\content_writer $other */
        $other = writer::with_context(\context_course::instance($courses[1]->id));
        $this->assertFalse($other->has_any_data());
    }

    /**
     * Course erasure empties every user-data table for that course and leaves the other course
     * alone. The intervention rows stay as aggregates, but nobody is identifiable on them.
     */
    public function test_delete_data_for_all_users_in_context_covers_every_table(): void {
        [$users, $courses] = $this->seed_matrix();

        provider::delete_data_for_all_users_in_context(\context_course::instance($courses[0]->id));

        $this->assertEquals([
            'logs' => $this->labels([[$courses[1], $users[0]], [$courses[1], $users[1]]]),
            'daily' => $this->labels([[$courses[1], $users[0]], [$courses[1], $users[1]]]),
            'interventions' => $this->labels([
                [$courses[0], null], [$courses[0], null], [$courses[1], $users[0]], [$courses[1], $users[1]],
            ]),
            'intrecip' => $this->labels([[$courses[1], $users[0]], [$courses[1], $users[1]]]),
        ], $this->matrix_remaining());
    }

    /**
     * One user's erasure in one course touches only that user's rows there.
     */
    public function test_delete_data_for_user_covers_every_table(): void {
        [$users, $courses] = $this->seed_matrix();

        provider::delete_data_for_user(new approved_contextlist(
            $users[0],
            'local_datacurso_heatmap',
            [\context_course::instance($courses[0]->id)->id]
        ));

        $this->assertEquals([
            'logs' => $this->labels([[$courses[0], $users[1]], [$courses[1], $users[0]], [$courses[1], $users[1]]]),
            'daily' => $this->labels([[$courses[0], $users[1]], [$courses[1], $users[0]], [$courses[1], $users[1]]]),
            'interventions' => $this->labels([
                [$courses[0], null], [$courses[0], $users[1]], [$courses[1], $users[0]], [$courses[1], $users[1]],
            ]),
            'intrecip' => $this->labels([[$courses[0], $users[1]], [$courses[1], $users[0]], [$courses[1], $users[1]]]),
        ], $this->matrix_remaining());
    }

    /**
     * Bulk erasure of an approved list touches only those users, in the approved course.
     */
    public function test_delete_data_for_users_covers_every_table(): void {
        [$users, $courses] = $this->seed_matrix();

        provider::delete_data_for_users(new approved_userlist(
            \context_course::instance($courses[1]->id),
            'local_datacurso_heatmap',
            [$users[1]->id]
        ));

        $this->assertEquals([
            'logs' => $this->labels([[$courses[0], $users[0]], [$courses[0], $users[1]], [$courses[1], $users[0]]]),
            'daily' => $this->labels([[$courses[0], $users[0]], [$courses[0], $users[1]], [$courses[1], $users[0]]]),
            'interventions' => $this->labels([
                [$courses[0], $users[0]], [$courses[0], $users[1]], [$courses[1], $users[0]], [$courses[1], null],
            ]),
            'intrecip' => $this->labels([[$courses[0], $users[0]], [$courses[0], $users[1]], [$courses[1], $users[0]]]),
        ], $this->matrix_remaining());
    }

    /**
     * Seed a teacher whose only data is one intervention sent in a second course.
     *
     * @return array{0: \stdClass, 1: \stdClass, 2: \stdClass} Teacher, the sender-only course, the intervention.
     */
    private function seed_sender_only(): array {
        $generator = $this->getDataGenerator();
        $teacher = $generator->create_user();
        $course = $generator->create_course();
        return [$teacher, $course, $this->create_intervention($course->id, 0, $teacher->id)];
    }

    /**
     * A user whose only data is a sent intervention is found, exported and erased like any other.
     */
    public function test_sender_only_user_is_discovered_exported_and_anonymised(): void {
        global $DB;
        [$teacher, $course, $intervention] = $this->seed_sender_only();
        $context = \context_course::instance($course->id);

        $this->assertEquals([$context->id], array_values(provider::get_contexts_for_userid($teacher->id)->get_contextids()));
        $users = new userlist($context, 'local_datacurso_heatmap');
        provider::get_users_in_context($users);
        $this->assertEquals([$teacher->id], array_values($users->get_userids()));

        provider::export_user_data(new approved_contextlist($teacher, 'local_datacurso_heatmap', [$context->id]));
        /** @var \core_privacy\tests\request\content_writer $writer */
        $writer = writer::with_context($context);
        $data = $writer->get_data([get_string('privacy:export:interventions', 'local_datacurso_heatmap')]);
        $this->assertCount(1, $data->interventions);

        provider::delete_data_for_user(new approved_contextlist($teacher, 'local_datacurso_heatmap', [$context->id]));
        $this->assertSame('0', (string) $DB->get_field(
            'local_datacurso_heatmap_interventions',
            'senderid',
            ['id' => $intervention->id]
        ));
        $this->assertEmpty(provider::get_contexts_for_userid($teacher->id)->get_contextids());
    }

    /**
     * Bulk erasure anonymises a sender-only user too.
     */
    public function test_delete_data_for_users_anonymises_a_sender_only_user(): void {
        global $DB;
        [$teacher, $course, $intervention] = $this->seed_sender_only();

        provider::delete_data_for_users(new approved_userlist(
            \context_course::instance($course->id),
            'local_datacurso_heatmap',
            [$teacher->id]
        ));

        $this->assertSame('0', (string) $DB->get_field(
            'local_datacurso_heatmap_interventions',
            'senderid',
            ['id' => $intervention->id]
        ));
    }

    /**
     * Recreate a plugin table from db/install.xml after a test intentionally dropped it.
     */
    private function restore_table_from_install_xml(string $tablename): void {
        global $DB;
        $dbman = $DB->get_manager();
        $table = new \xmldb_table($tablename);
        if ($dbman->table_exists($table)) {
            return;
        }
        $xmldbfile = new \xmldb_file(\core_component::get_component_directory('local_datacurso_heatmap') . '/db/install.xml');
        $xmldbfile->loadXMLStructure();
        $dbman->create_table($xmldbfile->getStructure()->getTable($tablename));
    }
}
