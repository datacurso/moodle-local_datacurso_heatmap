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

require_once(__DIR__ . '/../fixtures/digest_fixtures.php');

/**
 * Weekly digest sending: one localized, aggregate-only message per teacher per week.
 *
 * Every test that reaches message_send() needs the `weeklydigest` provider installed; on a site
 * that has not been through the bump yet those tests are skipped ({@see digest_fixtures::require_provider()}).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\digest
 * @covers \local_datacurso_heatmap\task\digest_send_adhoc
 */
final class digest_send_adhoc_test extends \advanced_testcase {
    use digest_fixtures;

    /** @var string Week used by every test. */
    private const WEEK = '2026-W40';

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->reset_digest_statics();
    }

    protected function tearDown(): void {
        force_current_language('');
        $this->reset_digest_statics();
        parent::tearDown();
    }

    /**
     * A course with one page and one assignment, both carrying findings in last7.
     *
     * @param string $name Course full name.
     * @return array{0:\stdClass,1:\stdClass,2:\stdClass} Course, page and assign module records.
     */
    private function course_with_findings(string $name): array {
        $course = $this->create_active_course(['fullname' => $name]);
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'name' => "Reading of $name"]);
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id, 'name' => "Essay of $name"]);
        $this->seed_demo_findings($course, $page, $assign);
        return [get_course($course->id), $page, $assign];
    }

    /**
     * Store the two demo findings of a course. Enrolling a student drops the stored views of a
     * course (its population changed), so a test that enrols students afterwards stores them again.
     *
     * @param \stdClass $course Course.
     * @param \stdClass $page The page module.
     * @param \stdClass $assign The assignment module.
     * @return void
     */
    private function seed_demo_findings(\stdClass $course, \stdClass $page, \stdClass $assign): void {
        $this->seed_findings($course, [
            $this->finding(findings::TYPE_MATERIAL_SKIPPED, 'high', (int) $assign->cmid, 40.0, 10.0),
            $this->finding(findings::TYPE_SHALLOW_READ, 'warn', (int) $page->cmid, 25.0, 40.0),
        ]);
    }

    /**
     * One teacher in 3 active courses gets exactly 1 message with 3 course blocks and links.
     *
     * Case: MDL-INT-035.
     * Case: MDL-E2E-011.
     */
    public function test_one_message_for_three_courses(): void {
        $this->require_provider();
        [$c1, $page1, $assign1] = $this->course_with_findings('Course Alpha');
        [$c2, $page2, $assign2] = $this->course_with_findings('Course Beta');
        [$c3, $page3, $assign3] = $this->course_with_findings('Course Gamma');
        $teacher = $this->create_enrolled([$c1, $c2, $c3], 'editingteacher', ['lang' => 'en']);
        $student = $this->create_enrolled([$c1, $c2, $c3], 'student', ['firstname' => 'Zebedee', 'lastname' => 'Quxworth']);
        // The student's enrolment changed each population: store the findings again.
        $this->seed_demo_findings($c1, $page1, $assign1);
        $this->seed_demo_findings($c2, $page2, $assign2);
        $this->seed_demo_findings($c3, $page3, $assign3);

        $sink = $this->redirectMessages();
        $this->assertTrue(digest::send_for((int) $teacher->id, self::WEEK));
        $messages = $sink->get_messages();
        $sink->close();

        $this->assertCount(1, $messages);
        $message = $messages[0];
        $this->assertSame('weeklydigest', $message->eventtype);
        $this->assertEquals($teacher->id, $message->useridto);
        foreach (['Course Alpha', 'Course Beta', 'Course Gamma'] as $name) {
            $this->assertStringContainsString($name, $message->fullmessage);
            $this->assertStringContainsString("Essay of $name", $message->fullmessage);
        }
        foreach ([$c1, $c2, $c3] as $course) {
            $this->assertStringContainsString('courseid=' . $course->id, $message->fullmessagehtml);
        }
        $this->assertStringContainsString('40%', $message->fullmessage);
        $this->assertStringNotContainsString('STORED-TEXT-NEVER-REUSED', $message->fullmessage . $message->fullmessagehtml);
        foreach ([$student->firstname, $student->lastname, fullname($student)] as $identity) {
            $this->assertStringNotContainsString($identity, $message->fullmessage . $message->fullmessagehtml);
        }
        $this->assertNotEmpty($assign3->cmid);
    }

    /**
     * A second run in the same week sends nothing: the week marker preference dedupes.
     *
     * Case: MDL-INT-035.
     * Case: MDL-UNIT-038.
     */
    public function test_rerun_same_week_sends_nothing(): void {
        $this->require_provider();
        [$course] = $this->course_with_findings('Course Alpha');
        $teacher = $this->create_enrolled([$course]);

        $sink = $this->redirectMessages();
        $this->assertTrue(digest::send_for((int) $teacher->id, self::WEEK));
        $this->assertFalse(digest::send_for((int) $teacher->id, self::WEEK));
        $this->assertCount(1, $sink->get_messages());
        $sink->close();
        $this->assertSame(self::WEEK, get_user_preferences(digest::PREF, null, $teacher->id));
    }

    /**
     * No findings in any course: no message and no marker.
     *
     * Case: MDL-INT-035.
     * Case: MDL-E2E-011.
     */
    public function test_empty_week_sends_nothing(): void {
        $this->require_provider();
        $course = $this->create_active_course();
        $this->seed_findings($course, []);
        $teacher = $this->create_enrolled([$course]);

        $sink = $this->redirectMessages();
        $this->assertFalse(digest::send_for((int) $teacher->id, self::WEEK));
        $this->assertCount(0, $sink->get_messages());
        $sink->close();
        $this->assertNull(get_user_preferences(digest::PREF, null, $teacher->id));
    }

    /**
     * Only findings of deleted activities: no message and no marker.
     */
    public function test_course_with_only_deleted_targets_sends_nothing(): void {
        $this->require_provider();
        $course = $this->create_active_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $teacher = $this->create_enrolled([$course]);
        $this->seed_findings($course, [
            $this->finding(findings::TYPE_SHALLOW_READ, 'warn', (int) $page->cmid + 1000),
            $this->finding(findings::TYPE_SECTION_DROP, 'high', null, 40.0, 10.0, 987654),
        ]);

        $sink = $this->redirectMessages();
        $this->assertFalse(digest::send_for((int) $teacher->id, self::WEEK));
        $this->assertCount(0, $sink->get_messages());
        $sink->close();
        $this->assertNull(get_user_preferences(digest::PREF, null, $teacher->id));
    }

    /**
     * A course with no snapshot yet is skipped (never computed); the others are still sent.
     */
    public function test_pending_snapshot_course_is_skipped(): void {
        $this->require_provider();
        [$ready] = $this->course_with_findings('Course Ready');
        $pending = $this->create_active_course(['fullname' => 'Course Pending']);
        $teacher = $this->create_enrolled([$ready, $pending]);

        $sink = $this->redirectMessages();
        $this->assertTrue(digest::send_for((int) $teacher->id, self::WEEK));
        $messages = $sink->get_messages();
        $sink->close();

        $this->assertCount(1, $messages);
        $this->assertStringContainsString('Course Ready', $messages[0]->fullmessage);
        $this->assertStringNotContainsString('Course Pending', $messages[0]->fullmessage);
        $this->assertSame(0, snapshot::computecount(), 'The digest must never compute findings.');
    }

    /**
     * es and en recipients each get their own language from the same snapshot; cron lang is restored.
     *
     * Case: MDL-INT-035.
     * Case: MDL-E2E-011.
     */
    public function test_each_recipient_gets_own_language(): void {
        $this->require_provider();
        $this->install_es_langpack();
        [$course] = $this->course_with_findings('Course Alpha');
        $en = $this->create_enrolled([$course], 'editingteacher', ['lang' => 'en']);
        $es = $this->create_enrolled([$course], 'editingteacher', ['lang' => 'es']);
        $before = current_language();

        $sink = $this->redirectMessages();
        digest::send_for((int) $en->id, self::WEEK);
        digest::send_for((int) $es->id, self::WEEK);
        $messages = $sink->get_messages();
        $sink->close();

        $this->assertCount(2, $messages);
        $byuser = [];
        foreach ($messages as $message) {
            $byuser[(int) $message->useridto] = $message;
        }
        $enstr = get_string_manager()->get_string('digest:link', 'local_datacurso_heatmap', null, 'en');
        $esstr = get_string_manager()->get_string('digest:link', 'local_datacurso_heatmap', null, 'es');
        $this->assertNotSame($enstr, $esstr);
        $this->assertStringContainsString($enstr, $byuser[(int) $en->id]->fullmessage);
        $this->assertStringContainsString($esstr, $byuser[(int) $es->id]->fullmessage);
        $this->assertStringNotContainsString($enstr, $byuser[(int) $es->id]->fullmessage);
        $this->assertSame($before, current_language());

        // The period reads as part of the intro sentence in both languages (no "de del ...").
        $this->assertStringContainsString('hallazgos más relevantes del ', $byuser[(int) $es->id]->fullmessage);
        $this->assertStringNotContainsString(' de del ', $byuser[(int) $es->id]->fullmessage);
        $this->assertStringContainsString('most relevant findings from ', $byuser[(int) $en->id]->fullmessage);
    }

    /**
     * Dates are rendered in each recipient's own timezone.
     *
     * Case: MDL-INT-035.
     */
    public function test_dates_use_recipient_timezone(): void {
        $this->require_provider();
        [$course] = $this->course_with_findings('Course Alpha');
        $east = $this->create_enrolled([$course], 'editingteacher', ['timezone' => 'Pacific/Kiritimati']);
        $west = $this->create_enrolled([$course], 'editingteacher', ['timezone' => 'Pacific/Pago_Pago']);
        $window = viewkey::window($course, 'last7', \core_date::get_user_timezone_object());
        $format = get_string('strftimedate', 'langconfig');
        $eastdate = userdate($window['start'], $format, 'Pacific/Kiritimati');
        $westdate = userdate($window['start'], $format, 'Pacific/Pago_Pago');
        $this->assertNotSame($eastdate, $westdate);

        $sink = $this->redirectMessages();
        digest::send_for((int) $east->id, self::WEEK);
        digest::send_for((int) $west->id, self::WEEK);
        $messages = $sink->get_messages();
        $sink->close();

        $byuser = [];
        foreach ($messages as $message) {
            $byuser[(int) $message->useridto] = $message->fullmessage;
        }
        $this->assertStringContainsString($eastdate, $byuser[(int) $east->id]);
        $this->assertStringContainsString($westdate, $byuser[(int) $west->id]);
    }

    /**
     * The adhoc task delegates to send_for() with its custom data, and no-ops when disabled.
     *
     * Case: MDL-INT-035.
     */
    public function test_adhoc_task_delegates_and_respects_setting(): void {
        $this->require_provider();
        [$course] = $this->course_with_findings('Course Alpha');
        $teacher = $this->create_enrolled([$course]);
        $task = new \local_datacurso_heatmap\task\digest_send_adhoc();
        $task->set_custom_data(['userid' => (int) $teacher->id, 'week' => self::WEEK]);

        $sink = $this->redirectMessages();
        set_config('digestenabled', 0, 'local_datacurso_heatmap');
        $task->execute();
        $this->assertCount(0, $sink->get_messages());

        set_config('digestenabled', 1, 'local_datacurso_heatmap');
        $task->execute();
        $this->assertCount(1, $sink->get_messages());
        $sink->close();
    }
}
