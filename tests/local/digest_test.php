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
 * Weekly digest: week key, ranking, message shape, recipients and bounded collection.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\digest
 */
final class digest_test extends \advanced_testcase {
    use digest_fixtures;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->reset_digest_statics();
    }

    protected function tearDown(): void {
        $this->reset_digest_statics();
        parent::tearDown();
    }

    /**
     * Queued send tasks' user ids.
     *
     * @return int[] Sorted user ids.
     */
    private function queued_send_userids(): array {
        $ids = [];
        foreach (\core\task\manager::get_adhoc_tasks('\\local_datacurso_heatmap\\task\\digest_send_adhoc') as $task) {
            $ids[] = (int) $task->get_custom_data()->userid;
        }
        sort($ids);
        return $ids;
    }

    /**
     * The week key is the ISO week in the server timezone, and stable within one week.
     *
     * Case: MDL-UNIT-038.
     */
    public function test_week_key_is_iso_week_in_server_timezone(): void {
        $this->setTimezone('UTC', 'UTC');
        // Monday 2026-09-28 is in ISO week 40; Sunday 2026-10-04 23:00 is still week 40.
        $monday = (new \DateTimeImmutable('2026-09-28 06:30', new \DateTimeZone('UTC')))->getTimestamp();
        $sunday = (new \DateTimeImmutable('2026-10-04 23:00', new \DateTimeZone('UTC')))->getTimestamp();
        $this->assertSame('2026-W40', digest::week_key($monday));
        $this->assertSame('2026-W40', digest::week_key($sunday));
        $this->assertSame('2026-W41', digest::week_key($sunday + 2 * HOURSECS));
        // ISO year differs from the calendar year at the boundary.
        $jan1 = (new \DateTimeImmutable('2027-01-01 12:00', new \DateTimeZone('UTC')))->getTimestamp();
        $this->assertSame('2026-W53', digest::week_key($jan1));
        $this->assertSame(202653, digest::week_number('2026-W53'));
    }

    /**
     * top() orders by severity, then type priority, then target id, and keeps 3.
     *
     * Case: MDL-UNIT-038.
     */
    public function test_top_orders_by_severity_priority_and_target(): void {
        $findings = [
            $this->finding(findings::TYPE_SHALLOW_READ, 'high', 30),
            $this->finding(findings::TYPE_COLD_ACTIVITY, 'info', 5),
            $this->finding(findings::TYPE_MATERIAL_SKIPPED, 'high', 40),
            $this->finding(findings::TYPE_MATERIAL_SKIPPED, 'high', 12),
            $this->finding(findings::TYPE_SECTION_DROP, 'warn', 0, 10, 60, 7),
        ];
        $top = digest::top($findings);
        $this->assertCount(3, $top);
        $expected = [findings::TYPE_MATERIAL_SKIPPED, findings::TYPE_MATERIAL_SKIPPED, findings::TYPE_SHALLOW_READ];
        $this->assertSame($expected, array_column($top, 'type'));
        $this->assertSame([12, 40, 30], array_column($top, 'cmid'));
    }

    /**
     * With fewer findings, top() keeps them all; with none it is empty.
     *
     * Case: MDL-UNIT-038.
     */
    public function test_top_with_few_or_no_findings(): void {
        $this->assertSame([], digest::top([]));
        $one = [$this->finding(findings::TYPE_SECTION_DROP, 'warn', 0, 10, 60, 9),
            $this->finding(findings::TYPE_SECTION_DROP, 'warn', 0, 10, 60, 3)];
        $this->assertSame([3, 9], array_column(digest::top($one), 'sectionid'));
    }

    /**
     * build_message() sets the noreply sender, notification, provider and a context url.
     *
     * Case: MDL-UNIT-038.
     * Case: MDL-INT-035.
     */
    public function test_build_message_shape(): void {
        $user = $this->getDataGenerator()->create_user();
        $course = $this->getDataGenerator()->create_course(['fullname' => 'Biology 101']);
        $url = new \moodle_url('/local/datacurso_heatmap/view.php', ['courseid' => $course->id]);
        $blocks = [[
            'name' => 'Biology 101', 'url' => $url->out(false), 'linktext' => 'Open',
            'heading' => 'Top findings in Biology 101', 'lines' => [['text' => 'Line one.', 'severity' => 'High']],
        ]];
        $message = digest::build_message($user, $blocks, 2, 'from 1 to 7');

        $this->assertInstanceOf(\core\message\message::class, $message);
        $this->assertSame('local_datacurso_heatmap', $message->component);
        $this->assertSame('weeklydigest', $message->name);
        $this->assertEquals(\core_user::get_noreply_user()->id, $message->userfrom->id);
        $this->assertSame($user->id, $message->userto->id);
        $this->assertSame(1, $message->notification);
        $this->assertSame($url->out(false), $message->contexturl);
        $this->assertSame('Biology 101', $message->contexturlname);
        $this->assertSame(FORMAT_PLAIN, $message->fullmessageformat);
        $this->assertStringContainsString('Line one.', $message->fullmessage);
        $this->assertStringContainsString('Line one.', $message->fullmessagehtml);
        $this->assertStringContainsString(get_string('digest:more', 'local_datacurso_heatmap', 2), $message->fullmessage);
        $this->assertSame($message->subject, $message->smallmessage);
    }

    /**
     * An enrolled, active viewreport holder gets their recently viewed, available courses.
     *
     * Case: MDL-INT-035.
     */
    public function test_courses_for_includes_active_viewreport_courses(): void {
        $c1 = $this->create_active_course();
        $c2 = $this->create_active_course();
        $teacher = $this->create_enrolled([$c1, $c2]);

        $ids = array_map(fn($c) => (int) $c->id, digest::courses_for($teacher));
        sort($ids);
        $this->assertSame([(int) $c1->id, (int) $c2->id], $ids);
    }

    /**
     * Courses are ordered by lastviewed, most recent first.
     *
     * Case: MDL-INT-035.
     */
    public function test_courses_for_orders_by_lastviewed_desc(): void {
        global $DB;
        $c1 = $this->create_active_course();
        $c2 = $this->create_active_course();
        $DB->set_field('local_datacurso_heatmap_crev', 'lastviewed', time() - DAYSECS, ['courseid' => $c1->id]);
        $DB->set_field('local_datacurso_heatmap_crev', 'lastviewed', time() - HOURSECS, ['courseid' => $c2->id]);
        $teacher = $this->create_enrolled([$c1, $c2]);

        $this->assertSame([(int) $c2->id, (int) $c1->id], array_map(fn($c) => (int) $c->id, digest::courses_for($teacher)));
    }

    /**
     * A course whose report was not opened within snapshot_keepdays is left out.
     *
     * Case: MDL-INT-035.
     */
    public function test_courses_for_excludes_inactive_course(): void {
        global $DB;
        $active = $this->create_active_course();
        $stale = $this->create_active_course();
        $old = time() - (config::snapshot_keepdays() + 1) * DAYSECS;
        $DB->set_field('local_datacurso_heatmap_crev', 'lastviewed', $old, ['courseid' => $stale->id]);
        $never = $this->getDataGenerator()->create_course();
        $teacher = $this->create_enrolled([$active, $stale, $never]);

        $this->assertSame([(int) $active->id], array_map(fn($c) => (int) $c->id, digest::courses_for($teacher)));
    }

    /**
     * A student (no viewreport) and a suspended enrolment get nothing.
     *
     * Case: MDL-INT-035.
     * Case: MDL-INT-038.
     */
    public function test_courses_for_requires_viewreport_and_active_enrolment(): void {
        $course = $this->create_active_course();
        $student = $this->create_enrolled([$course], 'student');
        $this->assertSame([], digest::courses_for($student));

        $suspended = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($suspended->id, $course->id, 'editingteacher', 'manual', 0, 0, ENROL_USER_SUSPENDED);
        $this->assertSame([], digest::courses_for($suspended));
    }

    /**
     * A separate-groups course needs accessallgroups; without it the course is left out.
     *
     * Case: MDL-INT-035.
     */
    public function test_courses_for_separate_groups_requires_accessallgroups(): void {
        global $DB;
        $open = $this->create_active_course();
        $separate = $this->create_active_course(['groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $teacher = $this->create_enrolled([$open, $separate]);
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        $contextid = \context_course::instance($separate->id)->id;
        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $roleid, $contextid, true);
        accesslib_clear_all_caches_for_unit_testing();

        $this->assertSame([(int) $open->id], array_map(fn($c) => (int) $c->id, digest::courses_for($teacher)));
    }

    /**
     * A course where the heatmap is unavailable is left out.
     *
     * Case: MDL-INT-035.
     * Case: MDL-INT-012.
     */
    public function test_courses_for_respects_availability(): void {
        $shown = $this->create_active_course();
        $hidden = $this->create_active_course();
        $teacher = $this->create_enrolled([$shown, $hidden]);
        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', (string) $hidden->id, 'local_datacurso_heatmap');
        availability::reset_cache();

        $this->assertSame([(int) $shown->id], array_map(fn($c) => (int) $c->id, digest::courses_for($teacher)));
    }

    /**
     * collect() queues exactly one deduped send per teacher across all active courses.
     *
     * Case: MDL-INT-035.
     */
    public function test_collect_queues_one_deduped_send_per_teacher(): void {
        $c1 = $this->create_active_course();
        $c2 = $this->create_active_course();
        $c3 = $this->create_active_course();
        $t1 = $this->create_enrolled([$c1, $c2, $c3]);
        $t2 = $this->create_enrolled([$c2]);
        $this->create_enrolled([$c1, $c2], 'student');
        $inactive = $this->getDataGenerator()->create_course();
        $this->create_enrolled([$inactive]);

        $cursor = digest::collect('2026-W40', 0, time() + 60);

        $this->assertNull($cursor);
        $expected = [(int) $t1->id, (int) $t2->id];
        sort($expected);
        $this->assertSame($expected, $this->queued_send_userids());
        foreach (\core\task\manager::get_adhoc_tasks('\\local_datacurso_heatmap\\task\\digest_send_adhoc') as $task) {
            $this->assertSame('2026-W40', $task->get_custom_data()->week);
        }
    }

    /**
     * A reached deadline returns the courseid cursor; continuing from it finishes without duplicates.
     *
     * Case: MDL-INT-035.
     */
    public function test_collect_deadline_returns_cursor_and_continues(): void {
        $c1 = $this->create_active_course();
        $c2 = $this->create_active_course();
        $teacher = $this->create_enrolled([$c1, $c2]);
        $other = $this->create_enrolled([$c2]);

        $cursor = digest::collect('2026-W40', 0, time() - 1);
        $this->assertSame((int) $c1->id, $cursor);
        $this->assertSame([(int) $teacher->id], $this->queued_send_userids());

        $cursor = digest::collect('2026-W40', $cursor, time() - 1);
        $this->assertSame((int) $c2->id, $cursor);
        $cursor = digest::collect('2026-W40', $cursor, time() - 1);
        $this->assertNull($cursor);

        $expected = [(int) $teacher->id, (int) $other->id];
        sort($expected);
        $this->assertSame($expected, $this->queued_send_userids());
    }

    /**
     * collect() skips unavailable courses and never builds a `userid IN` list.
     *
     * Case: MDL-INT-035.
     * Case: MDL-INT-012.
     */
    public function test_collect_skips_unavailable_and_has_no_userid_in(): void {
        $shown = $this->create_active_course();
        $hidden = $this->create_active_course();
        $teacher = $this->create_enrolled([$shown]);
        $this->create_enrolled([$hidden]);
        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', (string) $hidden->id, 'local_datacurso_heatmap');
        availability::reset_cache();

        $this->assertNull(digest::collect('2026-W40', 0, time() + 60));
        $this->assertSame([(int) $teacher->id], $this->queued_send_userids());

        $source = file_get_contents(__DIR__ . '/../../classes/local/digest.php');
        $this->assertDoesNotMatchRegularExpression('/userid\s+(\$|IN\b)/i', $source);
    }

    /**
     * A course name is escaped exactly once in the HTML digest and not at all in the plain one.
     */
    public function test_names_are_escaped_once(): void {
        $this->setAdminUser();
        $user = $this->getDataGenerator()->create_user();
        $course = $this->getDataGenerator()->create_course(['fullname' => 'I+D & Calidad']);
        $block = digest::course_block($course, [], $user);

        $this->assertSame('I+D & Calidad', $block['name']);
        $message = digest::build_message($user, [$block], 0, 'from 1 to 7');
        $this->assertStringContainsString('I+D & Calidad', $message->fullmessage);
        $this->assertStringContainsString('I+D &amp; Calidad', $message->fullmessagehtml);
        $this->assertStringNotContainsString('&amp;amp;', $message->fullmessagehtml);
    }

    /**
     * Course with one section holding one page, for the deleted-target cases.
     *
     * @return array{0:\stdClass,1:\stdClass,2:\stdClass,3:\section_info} Course, user, page module, section.
     */
    private function course_with_target(): array {
        $this->setAdminUser();
        $user = $this->getDataGenerator()->create_user();
        $course = $this->getDataGenerator()->create_course(['fullname' => 'Course Zeta', 'numsections' => 1]);
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'section' => 1, 'name' => 'Page Kappa']);
        $section = get_fast_modinfo($course)->get_section_info(1);
        return [$course, $user, $page, $section];
    }

    /**
     * Lines of a block, as plain text.
     *
     * @param array $block {@see digest::course_block()} result.
     * @return string[]
     */
    private function line_texts(array $block): array {
        return array_column($block['lines'], 'text');
    }

    /**
     * A finding whose activity was deleted yields no line (it used to be named after the course).
     */
    public function test_deleted_cm_finding_has_no_line(): void {
        [$course, $user, $page] = $this->course_with_target();
        $alive = $this->finding(findings::TYPE_SHALLOW_READ, 'warn', (int) $page->cmid);
        $gone = $this->finding(findings::TYPE_MATERIAL_SKIPPED, 'high', (int) $page->cmid + 1000);

        $block = digest::course_block($course, [$gone, $alive], $user);

        $texts = $this->line_texts($block);
        $this->assertCount(1, $texts);
        $this->assertStringContainsString('Page Kappa', $texts[0]);
        $this->assertStringNotContainsString('Course Zeta', implode(' ', $texts));
    }

    /**
     * A finding whose section was deleted yields no line (it used to start with an empty name).
     */
    public function test_deleted_section_finding_has_no_line(): void {
        [$course, $user, , $section] = $this->course_with_target();
        $gone = $this->finding(findings::TYPE_SECTION_DROP, 'high', null, 40.0, 10.0, (int) $section->id + 1000);

        $block = digest::course_block($course, [$gone], $user);

        $this->assertSame([], $block['lines']);
    }

    /**
     * A finding with neither section nor activity keeps the course name.
     */
    public function test_targetless_finding_keeps_course_name(): void {
        [$course, $user] = $this->course_with_target();
        $block = digest::course_block($course, [$this->finding(findings::TYPE_TREND, 'warn', null)], $user);

        $this->assertCount(1, $block['lines']);
        $this->assertStringContainsString('Course Zeta', $block['lines'][0]['text']);
    }

    /**
     * Deleted targets are filtered before the per-course cap, so valid findings fill the slots.
     */
    public function test_present_drops_deleted_targets_before_the_cap(): void {
        [$course, , $page, $section] = $this->course_with_target();
        $findings = [
            $this->finding(findings::TYPE_MATERIAL_SKIPPED, 'high', (int) $page->cmid + 1001),
            $this->finding(findings::TYPE_MATERIAL_SKIPPED, 'high', (int) $page->cmid + 1002),
            $this->finding(findings::TYPE_MATERIAL_SKIPPED, 'high', (int) $page->cmid + 1003),
            $this->finding(findings::TYPE_SECTION_DROP, 'high', null, 40.0, 10.0, (int) $section->id + 1000),
            $this->finding(findings::TYPE_SHALLOW_READ, 'info', (int) $page->cmid),
        ];

        $kept = digest::top(digest::present($findings, $course));

        $this->assertCount(1, $kept);
        $this->assertSame((int) $page->cmid, (int) $kept[0]['cmid']);
    }

    /**
     * The subject reads "Weekly heatmap summary: findings in N course(s)", at most 3 findings per
     * course are taken and at most 20 courses are reviewed.
     *
     * Case: MDL-UNIT-038.
     * Case: MDL-INT-035.
     */
    public function test_subject_and_documented_limits(): void {
        $user = $this->getDataGenerator()->create_user();
        $blocks = [];
        foreach (['A', 'B'] as $name) {
            $blocks[] = ['name' => $name, 'url' => 'https://example.com', 'linktext' => 'Open', 'heading' => $name,
                'lines' => [['text' => 'Line.', 'severity' => 'High']]];
        }

        $message = digest::build_message($user, $blocks, 0, 'from 1 to 7');

        $this->assertSame(get_string('digest:subject', 'local_datacurso_heatmap', 2), $message->subject);
        $this->assertSame(3, digest::TOP);
        $this->assertSame(20, digest::MAX_COURSES);
    }

    /**
     * A teacher with more than 20 recent courses whose findings are only outside the 20 most
     * recently opened still receives the summary.
     *
     * Case: MDL-INT-035.
     */
    public function test_teacher_with_findings_only_outside_the_twenty_recent_courses_gets_the_summary(): void {
        $this->require_provider();
        $this->setAdminUser();
        global $DB;
        // 22 recently opened courses: Course 21 and Course 22 were opened before the other 20,
        // so they are outside the 20 most recent. Only those two have findings.
        $courses = [];
        for ($i = 1; $i <= 22; $i++) {
            $courses[] = $this->create_active_course(['fullname' => sprintf('Course %02d', $i)]);
            $DB->set_field('local_datacurso_heatmap_crev', 'lastviewed', time() - $i * MINSECS, ['courseid' => end($courses)->id]);
        }
        course_revision::reset_cache();
        foreach ([20, 21] as $index) {
            $page = $this->getDataGenerator()->create_module('page', ['course' => $courses[$index]->id]);
            $finding = $this->finding(findings::TYPE_SHALLOW_READ, 'warn', (int) $page->cmid, 25.0, 40.0);
            $this->seed_findings($courses[$index], [$finding]);
        }
        $teacher = $this->create_enrolled($courses, 'editingteacher', ['lang' => 'en']);
        $quiet = $this->create_enrolled(array_slice($courses, 0, 20), 'editingteacher', ['lang' => 'en']);

        $sink = $this->redirectMessages();
        $this->assertTrue(digest::send_for((int) $teacher->id, '2026-W40'));
        $this->assertFalse(digest::send_for((int) $quiet->id, '2026-W40'), 'Without findings, no summary.');
        $messages = $sink->get_messages();
        $sink->close();

        $this->assertCount(1, $messages);
        $this->assertStringContainsString('Course 21', $messages[0]->fullmessage);
        $this->assertStringContainsString('Course 22', $messages[0]->fullmessage);
        $this->assertStringNotContainsString(get_string('digest:more', 'local_datacurso_heatmap', 2), $messages[0]->fullmessage);
    }
}
