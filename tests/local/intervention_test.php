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

/**
 * Intervention candidate resolution, server-side revalidation and anti-spam limits.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\intervention
 * @covers \local_datacurso_heatmap\event\intervention_sent
 */
final class intervention_test extends \advanced_testcase {
    /**
     * Bugfix: {@see population::$cache} is a process-lifetime static memoized per "courseid:groupid"
     * (see its own docblock), with no per-test invalidation. Moodle's resetAfterTest() rolls back
     * the DB, so course ids get REUSED across tests in this same process --
     * {@see intervention::candidates()} calls {@see population::trackable_userids()} internally, so
     * without this reset a later test's course can reuse an earlier test's course id and silently
     * inherit its stale trackable-population list, exactly the kind of cross-test pollution
     * population_test::setUp(), report_page_test::setUp() and friends already guard against.
     *
     * Report-snapshots: {@see \local_datacurso_heatmap\local\report}'s per-request statics (memo,
     * crev memo) survive resetAfterTest() the same way and must be cleared alongside population's.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        population::reset_cache();
        report::reset_request_cache();
        // Most fixtures here use two or three students; the minimum group size has its own tests.
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
    }

    /**
     * Create a course with one activity, an editing teacher and a number of students.
     *
     * @param int $students Number of enrolled students.
     * @param array $courseoptions Extra course options.
     * @return array{0: \stdClass, 1: \stdClass, 2: \stdClass, 3: \stdClass[]} Course, activity, teacher, students.
     */
    private function course_with_students(int $students, array $courseoptions = []): array {
        $generator = $this->getDataGenerator();
        $course = $generator->create_course($courseoptions);
        $activity = $generator->create_module('page', ['course' => $course->id]);
        $teacher = $generator->create_user();
        $generator->enrol_user($teacher->id, $course->id, 'editingteacher');
        $users = [];
        for ($i = 0; $i < $students; $i++) {
            $users[] = $generator->create_user();
            $generator->enrol_user(end($users)->id, $course->id, 'student');
        }
        return [$course, $activity, $teacher, $users];
    }

    /**
     * A course whose trackable population is under the minimum group size yields no names.
     *
     * Case: MDL-INT-021.
     * Case: MDL-INT-027.
     */
    public function test_candidates_empty_below_minimum_group_size(): void {
        set_config('mincohortsize', 5, 'local_datacurso_heatmap');
        [$course, $activity, $teacher] = $this->course_with_students(2);
        $this->setUser($teacher);

        $candidates = intervention::candidates(
            $course,
            $activity->cmid,
            intervention::CRITERION_NOTVIEWED,
            time() - DAYSECS,
            time() + DAYSECS
        );

        $this->assertSame([], $candidates);
    }

    /**
     * A small group inside a large course yields no names, even though the course clears the floor.
     *
     * Case: MDL-INT-021.
     */
    public function test_candidates_empty_for_group_below_minimum_size(): void {
        set_config('mincohortsize', 5, 'local_datacurso_heatmap');
        [$course, $activity, $teacher, $students] = $this->course_with_students(6);
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $students[0]->id]);
        $this->setUser($teacher);

        $wholecourse = intervention::candidates(
            $course,
            $activity->cmid,
            intervention::CRITERION_NOTVIEWED,
            time() - DAYSECS,
            time() + DAYSECS
        );
        $smallgroup = intervention::candidates(
            $course,
            $activity->cmid,
            intervention::CRITERION_NOTVIEWED,
            time() - DAYSECS,
            time() + DAYSECS,
            (int) $group->id
        );

        $this->assertCount(6, $wholecourse);
        $this->assertSame([], $smallgroup);
    }

    /**
     * Sending to a group under the minimum size is refused: no message, no intervention record.
     *
     * Case: MDL-INT-021.
     */
    public function test_send_refused_below_minimum_group_size(): void {
        global $DB;
        set_config('mincohortsize', 5, 'local_datacurso_heatmap');
        $sink = $this->redirectMessages();
        [$course, $activity, $teacher, $students] = $this->course_with_students(2);
        $this->setUser($teacher);

        try {
            intervention::send(
                $course,
                $activity->cmid,
                intervention::CRITERION_NOTVIEWED,
                time() - DAYSECS,
                time() + DAYSECS,
                0,
                array_column($students, 'id'),
                'Subject',
                'Body'
            );
            $this->fail('Sending to a group under the minimum size must be refused.');
        } catch (\moodle_exception $exception) {
            $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_interventions'));
        }
        $messages = array_filter(
            $sink->get_messages(),
            fn($message): bool => $message->component === 'local_datacurso_heatmap'
        );
        $this->assertCount(0, $messages);
    }

    /**
     * Insert a daily aggregate row directly (bypassing the aggregator) so a student "has reach".
     *
     * @param \stdClass $course Course record.
     * @param int $cmid Course module id.
     * @param \stdClass $user Student record.
     * @param int $day Midnight UTC of the day.
     */
    private function give_reach(\stdClass $course, int $cmid, \stdClass $user, int $day): void {
        global $DB;
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $course->id, 'cmid' => $cmid, 'userid' => $user->id, 'day' => $day,
            'clicks' => 0, 'seconds' => 30, 'maxscroll' => 0, 'views' => 1,
            'rageclicks' => 0, 'deadclicks' => 0, 'timemodified' => time(),
        ]);
    }

    /**
     * Test bugfix: every "rejects with the right error" test in this file originally
     * asserted with `expectExceptionMessageMatches('/<errorcode>/')` -- but a {@see moodle_exception}'s
     * `getMessage()` is the RENDERED, localized lang-string sentence (e.g. "That activity cannot be
     * used as an intervention target."), never the raw errorcode identifier, so that regex could
     * never match and every one of those assertions was structurally broken (always red, regardless
     * of whether the production code raised the right error). The actual intent -- "the right kind
     * of error was raised" -- is `$exception->errorcode`, which every call site in
     * classes/local/intervention.php already sets correctly; this helper asserts on that instead.
     *
     * @param string $errorcode Expected {@see moodle_exception::$errorcode}.
     * @param callable $callback Code expected to throw a moodle_exception.
     * @return void
     */
    private function assert_throws_errorcode(string $errorcode, callable $callback): void {
        try {
            $callback();
            $this->fail("Expected a moodle_exception with errorcode '$errorcode', none was thrown.");
        } catch (\moodle_exception $exception) {
            $this->assertSame($errorcode, $exception->errorcode);
        }
    }

    /**
     * A student without `intervene` (default student archetype) cannot list candidates.
     *
     * Case: MDL-INT-027.
     */
    public function test_candidates_requires_capability(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $this->setUser($student);

        $this->expectException(\required_capability_exception::class);
        intervention::candidates($course, $activity->cmid, intervention::CRITERION_NOTVIEWED, time() - DAYSECS, time());
    }

    /**
     * A disabled course rejects candidates() with errornotavailable, even for a capable teacher.
     *
     * Case: MDL-INT-012.
     */
    public function test_candidates_rejects_disabled_course(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $this->setUser($teacher);
        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', (string) $course->id, 'local_datacurso_heatmap');
        availability::reset_cache();

        $this->assert_throws_errorcode('errornotavailable', fn() =>
            intervention::candidates($course, $activity->cmid, intervention::CRITERION_NOTVIEWED, time() - DAYSECS, time()));
    }

    /**
     * A disabled course rejects send() with errornotavailable, before any recipient is resolved.
     *
     * Case: MDL-INT-012.
     */
    public function test_send_rejects_disabled_course(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $this->setUser($teacher);
        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', (string) $course->id, 'local_datacurso_heatmap');
        availability::reset_cache();

        $this->assert_throws_errorcode('errornotavailable', fn() =>
            intervention::send(
                $course,
                $activity->cmid,
                intervention::CRITERION_NOTVIEWED,
                time() - DAYSECS,
                time(),
                0,
                [1],
                'Subject',
                'Body'
            ));
    }

    /**
     * cmid 0 (the course page) is never a valid intervention target.
     */
    public function test_candidates_rejects_course_page_target(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $this->setUser($teacher);

        $this->assert_throws_errorcode('invalidinterventiontarget', fn() =>
            intervention::candidates($course, 0, intervention::CRITERION_NOTVIEWED, time() - DAYSECS, time()));
    }

    /**
     * An unrecognised criterion id is rejected before any query runs.
     *
     * Case: MDL-INT-027.
     */
    public function test_candidates_rejects_unknown_criterion(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $this->setUser($teacher);

        $this->assert_throws_errorcode('invalidinterventioncriterion', fn() =>
            intervention::candidates($course, $activity->cmid, 'notarealcriterion', time() - DAYSECS, time()));
    }

    /**
     * "notviewed" returns exactly the trackable students with zero reach on that cm, by name.
     *
     * Case: MDL-INT-027.
     * Case: MDL-UNIT-033.
     */
    public function test_candidates_returns_only_students_with_zero_reach(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $teacher = $this->getDataGenerator()->create_user();
        $reached = $this->getDataGenerator()->create_user(['firstname' => 'Ana', 'lastname' => 'Reached']);
        $notviewed1 = $this->getDataGenerator()->create_user(['firstname' => 'Beto', 'lastname' => 'Notviewed']);
        $notviewed2 = $this->getDataGenerator()->create_user(['firstname' => 'Carla', 'lastname' => 'Notviewed']);
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        foreach ([$reached, $notviewed1, $notviewed2] as $user) {
            $this->getDataGenerator()->enrol_user($user->id, $course->id, 'student');
        }
        $today = (int) (time() - (time() % DAYSECS));
        $this->give_reach($course, $activity->cmid, $reached, $today);
        $this->setUser($teacher);

        $candidates = intervention::candidates(
            $course,
            $activity->cmid,
            intervention::CRITERION_NOTVIEWED,
            time() - (2 * DAYSECS),
            time() + DAYSECS
        );

        $ids = array_column($candidates, 'id');
        $this->assertCount(2, $candidates);
        $this->assertContains((int) $notviewed1->id, $ids);
        $this->assertContains((int) $notviewed2->id, $ids);
        $this->assertNotContains((int) $reached->id, $ids);
        // Sorted by full name (Beto before Carla).
        $this->assertSame('Beto Notviewed', $candidates[0]['fullname']);
    }

    /**
     * Server-side revalidation: a client payload that both drops a still-valid
     * candidate and adds a userid who does NOT match the criterion only ever sends to the
     * intersection of "currently valid" and "still selected".
     *
     * Case: MDL-INT-027.
     * Case: MDL-UNIT-033.
     * Case: MDL-E2E-007.
     */
    public function test_send_revalidates_selection_against_current_state(): void {
        $this->resetAfterTest();
        $sink = $this->redirectMessages();
        $eventsink = $this->redirectEvents();

        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $teacher = $this->getDataGenerator()->create_user();
        $keep = $this->getDataGenerator()->create_user();
        $deselected = $this->getDataGenerator()->create_user();
        $alreadyreached = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        foreach ([$keep, $deselected, $alreadyreached] as $user) {
            $this->getDataGenerator()->enrol_user($user->id, $course->id, 'student');
        }
        // Test bugfix: this test's own docblock/intent is that $alreadyreached "does
        // not match the criterion at all (never a candidate to begin with)" -- but nothing had
        // ever actually given $alreadyreached a reach signal, so notviewed_userids() correctly
        // (per its own logic) counted them as a REAL notviewed candidate too, and send() rightly
        // sent to them, making `sent` 2 instead of the 1 this test expected. Giving them reach here
        // is what actually establishes the "not a candidate" precondition the test claims to test.
        $today = (int) (time() - (time() % DAYSECS));
        $this->give_reach($course, $activity->cmid, $alreadyreached, $today);
        $this->setUser($teacher);

        $start = time() - (2 * DAYSECS);
        $end = time() + DAYSECS;
        // A manipulated payload: $alreadyreached does not match the criterion at all (never a
        // candidate to begin with), and $deselected is a real candidate the "client" chose not to
        // send to.
        $result = intervention::send(
            $course,
            $activity->cmid,
            intervention::CRITERION_NOTVIEWED,
            $start,
            $end,
            0,
            [$keep->id, $alreadyreached->id],
            'Subject',
            'Body text'
        );

        $this->assertSame(1, $result['sent']);
        // Test bugfix: $sink was started BEFORE the enrol_user() calls above, so it
        // also captures this site's own automatic enrolment/welcome messages (one per student
        // enrolled -- entirely unrelated to this plugin), inflating the raw count. Filtering to
        // this plugin's own component isolates exactly what this test is actually about: how many
        // INTERVENTION messages send() produced.
        $messages = array_values(array_filter(
            $sink->get_messages(),
            fn($message): bool => $message->component === 'local_datacurso_heatmap'
        ));
        $this->assertCount(1, $messages);
        $this->assertSame((int) $keep->id, (int) $messages[0]->useridto);
        $this->assertSame('intervention', $messages[0]->eventtype);
        $this->assertSame('Subject', $messages[0]->subject);

        global $DB;
        $intervention = $DB->get_record('local_datacurso_heatmap_interventions', ['id' => $result['interventionid']]);
        $this->assertSame(1, (int) $intervention->recipientcount);
        $this->assertTrue($DB->record_exists(
            'local_datacurso_heatmap_intrecip',
            ['interventionid' => $result['interventionid'], 'userid' => $keep->id]
        ));
        $this->assertFalse($DB->record_exists(
            'local_datacurso_heatmap_intrecip',
            ['interventionid' => $result['interventionid'], 'userid' => $deselected->id]
        ));

        $events = array_filter(
            $eventsink->get_events(),
            fn($event): bool => $event instanceof \local_datacurso_heatmap\event\intervention_sent
        );
        $this->assertCount(1, $events);
        $event = reset($events);
        $this->assertSame(1, $event->other['recipientcount']);
        $this->assertSame(intervention::CRITERION_NOTVIEWED, $event->other['criterion']);
    }

    /**
     * Separate groups: a teacher scoped to one group can never send to a student in another.
     *
     * Case: MDL-INT-022.
     * Case: MDL-INT-027.
     */
    public function test_send_enforces_group_access(): void {
        $this->resetAfterTest();
        $sink = $this->redirectMessages();
        global $DB;

        $course = $this->getDataGenerator()->create_course(['groupmode' => SEPARATEGROUPS, 'forcegroupmode' => 1]);
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $teacher = $this->getDataGenerator()->create_user();
        $ingroup = $this->getDataGenerator()->create_user();
        $outsidegroup = $this->getDataGenerator()->create_user();
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, $roleid);
        $this->getDataGenerator()->enrol_user($ingroup->id, $course->id, 'student');
        $this->getDataGenerator()->enrol_user($outsidegroup->id, $course->id, 'student');

        $context = \context_course::instance($course->id);
        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $roleid, $context->id, true);
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $teacher->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $ingroup->id]);
        $this->setUser($teacher);

        $start = time() - (2 * DAYSECS);
        $end = time() + DAYSECS;
        $result = intervention::send(
            $course,
            $activity->cmid,
            intervention::CRITERION_NOTVIEWED,
            $start,
            $end,
            $group->id,
            [$ingroup->id, $outsidegroup->id],
            'Subject',
            'Body'
        );

        $this->assertSame(1, $result['sent']);
        // Test bugfix: same as test_send_revalidates_selection_against_current_state --
        // $sink also captures this site's own automatic enrolment/welcome messages sent by the
        // enrol_user() calls above (unrelated to this plugin); filter to this plugin's own
        // component to isolate the actual intervention send this test cares about.
        $messages = array_values(array_filter(
            $sink->get_messages(),
            fn($message): bool => $message->component === 'local_datacurso_heatmap'
        ));
        $this->assertCount(1, $messages);
        $this->assertSame((int) $ingroup->id, (int) $messages[0]->useridto);
    }

    /**
     * An empty subject or body is rejected before any candidate/rate-limit check runs.
     *
     * Case: MDL-UNIT-033.
     */
    public function test_send_rejects_empty_message(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $this->setUser($teacher);

        $this->assert_throws_errorcode('invalidinterventionmessage', fn() => intervention::send(
            $course,
            $activity->cmid,
            intervention::CRITERION_NOTVIEWED,
            time() - DAYSECS,
            time(),
            0,
            [1],
            '  ',
            ''
        ));
    }

    /**
     * No selected id still matches the current criterion state: rejected, nothing sent.
     *
     * Case: MDL-UNIT-033.
     * Case: MDL-INT-027.
     */
    public function test_send_with_no_matching_recipients_throws(): void {
        $this->resetAfterTest();
        $sink = $this->redirectMessages();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $teacher = $this->getDataGenerator()->create_user();
        $reached = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $this->getDataGenerator()->enrol_user($reached->id, $course->id, 'student');
        $today = (int) (time() - (time() % DAYSECS));
        $this->give_reach($course, $activity->cmid, $reached, $today);
        $this->setUser($teacher);

        $this->assert_throws_errorcode('nointerventionrecipients', fn() => intervention::send(
            $course,
            $activity->cmid,
            intervention::CRITERION_NOTVIEWED,
            time() - (2 * DAYSECS),
            time() + DAYSECS,
            0,
            [$reached->id],
            'Subject',
            'Body'
        ));
        // Test bugfix: filter out this site's own automatic enrolment/welcome message
        // (unrelated to this plugin) the same way as the two tests above -- this test's real intent
        // is "this plugin sent no intervention message", not "the sink is empty".
        $ownmessages = array_filter(
            $sink->get_messages(),
            fn($message): bool => $message->component === 'local_datacurso_heatmap'
        );
        $this->assertCount(0, $ownmessages);
    }

    /**
     * Anti-spam: an immediate repeat send for the same (course, cmid, criterion) is blocked.
     *
     * Case: MDL-INT-027.
     * Case: MDL-UNIT-034.
     */
    public function test_send_cooldown_blocks_immediate_repeat(): void {
        $this->resetAfterTest();
        $this->redirectMessages();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $teacher = $this->getDataGenerator()->create_user();
        $student1 = $this->getDataGenerator()->create_user();
        $student2 = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $this->getDataGenerator()->enrol_user($student1->id, $course->id, 'student');
        $this->getDataGenerator()->enrol_user($student2->id, $course->id, 'student');
        $this->setUser($teacher);

        $start = time() - (2 * DAYSECS);
        $end = time() + DAYSECS;
        intervention::send(
            $course,
            $activity->cmid,
            intervention::CRITERION_NOTVIEWED,
            $start,
            $end,
            0,
            [$student1->id],
            'Subject',
            'Body'
        );

        $this->assert_throws_errorcode('interventioncooldown', fn() => intervention::send(
            $course,
            $activity->cmid,
            intervention::CRITERION_NOTVIEWED,
            $start,
            $end,
            0,
            [$student2->id],
            'Subject',
            'Body'
        ));
    }

    /**
     * Anti-spam under concurrency: while another send of the same course holds the course lock,
     * a send is refused with the retryable cooldown error, writes nothing and messages nobody.
     */
    public function test_send_refused_while_another_send_of_the_course_holds_the_lock(): void {
        global $CFG, $DB;
        [$course, $activity, $teacher, $students] = $this->course_with_students(2);
        $this->setUser($teacher);
        $sink = $this->redirectMessages();
        // GET_LOCK() is reentrant for the same MySQL connection: use the row-based factory so the
        // lock held here is a real mutex for the send below.
        $CFG->lock_factory = '\core\lock\db_record_lock_factory';
        $held = \core\lock\lock_config::get_lock_factory('local_datacurso_heatmap')
            ->get_lock('intervention-' . $course->id, 0);
        $this->assertNotFalse($held);

        try {
            $this->assert_throws_errorcode('interventioncooldown', fn() => intervention::send(
                $course,
                $activity->cmid,
                intervention::CRITERION_NOTVIEWED,
                time() - 2 * DAYSECS,
                time() + DAYSECS,
                0,
                [$students[0]->id],
                'Subject',
                'Body'
            ));
        } finally {
            $held->release();
        }

        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_interventions'));
        $this->assertSame(0, $sink->count());
    }

    /**
     * Anti-spam: a single send cannot exceed the configured recipient cap.
     *
     * Case: MDL-INT-027.
     * Case: MDL-UNIT-034.
     */
    public function test_send_rejects_too_many_recipients(): void {
        $this->resetAfterTest();
        $this->redirectMessages();
        set_config('interventionmaxrecipients', 2, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $teacher = $this->getDataGenerator()->create_user();
        $students = [];
        for ($i = 0; $i < 3; $i++) {
            $students[] = $this->getDataGenerator()->create_user();
        }
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        foreach ($students as $student) {
            $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        }
        $this->setUser($teacher);

        $this->assert_throws_errorcode('toomanyinterventionrecipients', fn() => intervention::send(
            $course,
            $activity->cmid,
            intervention::CRITERION_NOTVIEWED,
            time() - (2 * DAYSECS),
            time() + DAYSECS,
            0,
            array_column($students, 'id'),
            'Subject',
            'Body'
        ));
    }

    /**
     * Anti-spam: the per-course daily send cap applies across different cms/criteria too.
     *
     * Case: MDL-INT-027.
     * Case: MDL-UNIT-034.
     */
    public function test_send_rejects_beyond_daily_cap_across_different_activities(): void {
        $this->resetAfterTest();
        $this->redirectMessages();
        set_config('interventionmaxperday', 1, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course();
        $activitya = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $activityb = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $teacher = $this->getDataGenerator()->create_user();
        $student1 = $this->getDataGenerator()->create_user();
        $student2 = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $this->getDataGenerator()->enrol_user($student1->id, $course->id, 'student');
        $this->getDataGenerator()->enrol_user($student2->id, $course->id, 'student');
        $this->setUser($teacher);

        $start = time() - (2 * DAYSECS);
        $end = time() + DAYSECS;
        intervention::send(
            $course,
            $activitya->cmid,
            intervention::CRITERION_NOTVIEWED,
            $start,
            $end,
            0,
            [$student1->id],
            'Subject',
            'Body'
        );

        $this->assert_throws_errorcode('toomanyinterventionstoday', fn() => intervention::send(
            $course,
            $activityb->cmid,
            intervention::CRITERION_NOTVIEWED,
            $start,
            $end,
            0,
            [$student2->id],
            'Subject',
            'Body'
        ));
    }

    /**
     * H18: history_for_course() shows open interventions too, with the students who came back so
     * far, so the teacher sees the outcome before the 7-day window closes. Aggregate counts only.
     *
     * Case: MDL-INT-030.
     */
    public function test_history_for_course_shows_open_and_closed_aggregate_counts(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');

        $DB->insert_record('local_datacurso_heatmap_interventions', (object) [
            'courseid' => $course->id, 'cmid' => $activity->cmid, 'criterion' => 'notviewed',
            'criteriondata' => '{}', 'senderid' => $teacher->id, 'recipientcount' => 12,
            'returnedcount' => 7, 'timecreated' => time() - (10 * DAYSECS), 'closedat' => time() - (3 * DAYSECS),
        ]);
        $openid = $DB->insert_record('local_datacurso_heatmap_interventions', (object) [
            'courseid' => $course->id, 'cmid' => $activity->cmid, 'criterion' => 'notviewed',
            'criteriondata' => '{}', 'senderid' => $teacher->id, 'recipientcount' => 4,
            'returnedcount' => null, 'timecreated' => time() - DAYSECS, 'closedat' => null,
        ]);
        foreach ([time(), time(), null, null] as $index => $returnedat) {
            $DB->insert_record('local_datacurso_heatmap_intrecip', (object) [
                'interventionid' => $openid, 'userid' => 100 + $index, 'returnedat' => $returnedat,
            ]);
        }

        $history = intervention::history_for_course($course->id);

        $this->assertCount(2, $history[$activity->cmid]);
        [$open, $closed] = $history[$activity->cmid];
        $this->assertTrue($open['open']);
        $this->assertSame(4, $open['recipientcount']);
        $this->assertSame(2, $open['returnedcount']);
        $this->assertFalse($closed['open']);
        $this->assertSame(7, $closed['returnedcount']);
        $this->assertSame(['recipientcount', 'returnedcount', 'open', 'timecreated', 'closedat'], array_keys($open));
    }

    /**
     * H18: the send result and the per-activity wait both say when the next send is possible.
     *
     * Case: MDL-UNIT-034.
     * Case: MDL-E2E-007.
     */
    public function test_send_announces_when_the_next_send_is_possible(): void {
        $this->resetAfterTest();
        $this->redirectMessages();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($teacher);

        $before = time();
        $result = intervention::send(
            $course,
            $activity->cmid,
            intervention::CRITERION_NOTVIEWED,
            time() - 2 * DAYSECS,
            time() + DAYSECS,
            0,
            [$student->id],
            'Subject',
            'Body'
        );

        $wait = config::intervention_cooldown_seconds();
        $this->assertGreaterThanOrEqual($before + $wait, $result['nextallowed']);
        $nextallowed = intervention::next_allowed_for_course($course->id);
        $this->assertSame($result['nextallowed'], $nextallowed[(int) $activity->cmid]);
    }

    /**
     * A selection padded with more than a thousand ids that are not candidates (ids no user has)
     * still sends exactly to the real candidates it contains: the selection is intersected with
     * the current candidates and the recipients are read without one huge IN list.
     *
     * Case: MDL-INT-027.
     */
    public function test_send_handles_a_selection_of_more_than_a_thousand_ids(): void {
        $this->resetAfterTest();
        set_config('mincohortsize', 3, 'local_datacurso_heatmap');
        [$course, $activity, $teacher, $students] = $this->course_with_students(3);
        $this->setUser($teacher);
        $sink = $this->redirectMessages();
        $real = array_map(fn(\stdClass $user): int => (int) $user->id, $students);
        $requested = array_merge($real, range(900000, 901499));

        $result = intervention::send(
            $course,
            $activity->cmid,
            intervention::CRITERION_NOTVIEWED,
            time() - 2 * DAYSECS,
            time() + DAYSECS,
            0,
            $requested,
            'Subject',
            'Body text'
        );

        $this->assertSame(3, $result['sent']);
        $this->assertEqualsCanonicalizing($real, array_map(
            fn($message): int => (int) $message->useridto,
            $sink->get_messages_by_component('local_datacurso_heatmap')
        ));
    }

    /**
     * Scale bug: {@see intervention::notviewed_userids()} used to bind the whole trackable
     * population in one `userid IN (...)` clause (the same MSSQL/Oracle limit as above). The fix
     * intersects with the trackable set in PHP instead; this proves that intersection is still
     * correct once more than one page worth of unrelated daily rows exist for the same cm.
     *
     * Case: MDL-INT-027.
     */
    public function test_candidates_notviewed_correct_with_many_daily_rows(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $othercourse = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_user();
        $notviewed = $this->getDataGenerator()->create_user(['firstname' => 'Dana', 'lastname' => 'Notviewed']);
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $this->getDataGenerator()->enrol_user($notviewed->id, $course->id, 'student');
        $today = (int) (time() - (time() % DAYSECS));
        // Unrelated reach rows in another course, on other days (one row per day: courseid/cmid/
        // userid/day is unique): none of these are the trackable population for $course, so they
        // must never leak into the "not viewed" result.
        for ($i = 0; $i < 20; $i++) {
            $DB->insert_record('local_datacurso_heatmap_daily', (object) [
                'courseid' => $othercourse->id, 'cmid' => $activity->cmid, 'userid' => $notviewed->id,
                'day' => $today - ($i * DAYSECS), 'clicks' => 1, 'seconds' => 5, 'maxscroll' => 0, 'views' => 1,
                'rageclicks' => 0, 'deadclicks' => 0, 'timemodified' => time(),
            ]);
        }
        $this->setUser($teacher);

        $candidates = intervention::candidates(
            $course,
            $activity->cmid,
            intervention::CRITERION_NOTVIEWED,
            time() - (2 * DAYSECS),
            time() + DAYSECS
        );

        $this->assertCount(1, $candidates);
        $this->assertSame((int) $notviewed->id, $candidates[0]['id']);
    }

    /**
     * The default subject and body are plain text: the message is sent as FORMAT_PLAIN.
     *
     * Case: MDL-UNIT-033.
     */
    public function test_default_texts_are_plain_text(): void {
        $course = $this->getDataGenerator()->create_course(['fullname' => 'I+D & Calidad']);
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'name' => 'Q&A']);

        $texts = intervention::default_texts($course, (int) $activity->cmid);

        $this->assertStringContainsString('Q&A', $texts['subject']);
        $this->assertStringContainsString('Q&A', $texts['body']);
        $this->assertStringContainsString('I+D & Calidad', $texts['body']);
        $this->assertStringNotContainsString('&amp;', $texts['subject'] . $texts['body']);
    }

    /**
     * Subject and body have a length limit, checked before anything is sent.
     *
     * Case: MDL-UNIT-033.
     *
     * @dataProvider long_message_provider
     * @param int $subjectlength Subject length in characters.
     * @param int $bodylength Body length in characters.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('long_message_provider')]
    public function test_send_rejects_over_long_message(int $subjectlength, int $bodylength): void {
        global $DB;
        [$course, $activity, $teacher, $students] = $this->course_with_students(1);
        $this->setUser($teacher);
        $sink = $this->redirectMessages();

        try {
            intervention::send(
                $course,
                $activity->cmid,
                intervention::CRITERION_NOTVIEWED,
                time() - DAYSECS,
                time() + DAYSECS,
                0,
                [$students[0]->id],
                str_repeat('á', $subjectlength),
                str_repeat('é', $bodylength)
            );
            $this->fail('An over-long message must be rejected.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('interventionmessagetoolong', $exception->errorcode);
        }
        $this->assertSame(0, $sink->count());
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_interventions'));
    }

    /**
     * Over-long subject or body, counted in characters, not bytes.
     *
     * @return array<string, int[]>
     */
    public static function long_message_provider(): array {
        return [
            'subject' => [intervention::MAX_SUBJECT_LENGTH + 1, 10],
            'body' => [10, intervention::MAX_BODY_LENGTH + 1],
        ];
    }

    /**
     * A message exactly at the limits, in multibyte characters, is accepted.
     *
     * Case: MDL-UNIT-033.
     */
    public function test_send_accepts_message_at_the_limits(): void {
        [$course, $activity, $teacher, $students] = $this->course_with_students(1);
        $this->setUser($teacher);
        $this->redirectMessages();

        $result = intervention::send(
            $course,
            $activity->cmid,
            intervention::CRITERION_NOTVIEWED,
            time() - DAYSECS,
            time() + DAYSECS,
            0,
            [$students[0]->id],
            str_repeat('á', intervention::MAX_SUBJECT_LENGTH),
            str_repeat('é', intervention::MAX_BODY_LENGTH)
        );

        $this->assertSame(1, $result['sent']);
    }

    /**
     * The message goes through Moodle messaging as the teacher follow-up provider, by notification
     * and email by default; the send is logged as an event with the recipient count and no names,
     * and the plugin keeps neither the subject nor the text.
     *
     * Case: MDL-INT-029.
     * Case: MDL-E2E-007.
     */
    public function test_send_uses_moodle_messaging_and_keeps_no_identities_or_content(): void {
        global $DB, $CFG;
        $this->resetAfterTest();
        set_config('mincohortsize', 3, 'local_datacurso_heatmap');
        [$course, $activity, $teacher, $students] = $this->course_with_students(3);
        $this->setUser($teacher);
        $messages = $this->redirectMessages();
        $events = $this->redirectEvents();

        intervention::send(
            $course,
            $activity->cmid,
            intervention::CRITERION_NOTVIEWED,
            time() - 2 * DAYSECS,
            time() + DAYSECS,
            0,
            array_map(fn(\stdClass $user): int => (int) $user->id, $students),
            'Secret subject',
            'Secret message body'
        );

        $sent = $messages->get_messages_by_component('local_datacurso_heatmap');
        $this->assertCount(3, $sent);
        $this->assertSame('intervention', $sent[0]->eventtype);

        $logged = array_values(array_filter(
            $events->get_events(),
            fn($event): bool => $event instanceof \local_datacurso_heatmap\event\intervention_sent
        ));
        $this->assertCount(1, $logged);
        $this->assertSame(3, (int) $logged[0]->other['recipientcount']);
        $encoded = json_encode($logged[0]->get_data());
        foreach ($students as $student) {
            $this->assertStringNotContainsString(fullname($student), $encoded);
            $this->assertStringNotContainsString('"' . $student->id . '"', $encoded);
        }

        $stored = json_encode(array_merge(
            $DB->get_records('local_datacurso_heatmap_interventions'),
            $DB->get_records('local_datacurso_heatmap_intrecip')
        ));
        $this->assertStringNotContainsString('Secret', $stored);

        $messageproviders = [];
        require($CFG->dirroot . '/local/datacurso_heatmap/db/messages.php');
        $this->assertSame(MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED, $messageproviders['intervention']['defaults']['popup']);
        $this->assertSame(MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED, $messageproviders['intervention']['defaults']['email']);
    }

    /**
     * The default subject is "Follow-up on [activity]" and the default message names the activity
     * and the course.
     *
     * Case: MDL-UNIT-033.
     */
    public function test_default_texts_name_the_activity_and_the_course(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['fullname' => 'Biology 101']);
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'name' => 'Cell anatomy']);

        $texts = intervention::default_texts($course, (int) $activity->cmid);

        $this->assertSame(get_string('intervention:defaultsubject', 'local_datacurso_heatmap', 'Cell anatomy'), $texts['subject']);
        $this->assertStringContainsString('Cell anatomy', $texts['body']);
        $this->assertStringContainsString('Biology 101', $texts['body']);
    }

    /**
     * A non-editing teacher, who can read the report, cannot send follow-up messages.
     *
     * Case: MDL-INT-027.
     */
    public function test_non_editing_teacher_cannot_send(): void {
        $this->resetAfterTest();
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        [$course, $activity, , $students] = $this->course_with_students(1);
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'teacher');
        $this->setUser($teacher);

        $this->expectException(\required_capability_exception::class);
        intervention::send(
            $course,
            $activity->cmid,
            intervention::CRITERION_NOTVIEWED,
            time() - 2 * DAYSECS,
            time() + DAYSECS,
            0,
            [(int) $students[0]->id],
            'Subject',
            'Body'
        );
    }

    /**
     * With the map filtered by a grade level, the window lists the same students the button
     * announces.
     *
     * Case: MDL-INT-027.
     */
    public function test_recipient_list_follows_the_grade_level_of_the_map(): void {
        [$course, $activity, $teacher] = $this->course_with_students(0);
        $courseitem = \grade_item::fetch_course_item($course->id);
        $graded = [];
        foreach (['high' => 90, 'risk' => 20] as $level => $grade) {
            for ($i = 0; $i < 2; $i++) {
                $student = $this->getDataGenerator()->create_user();
                $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
                $courseitem->update_final_grade($student->id, $grade, 'test');
                $graded[$level][] = (int) $student->id;
            }
        }
        $this->setUser($teacher);
        $list = fn(string $cohort): array => array_column(intervention::candidates(
            $course,
            $activity->cmid,
            intervention::CRITERION_NOTVIEWED,
            time() - (2 * DAYSECS),
            time() + DAYSECS,
            0,
            $cohort
        ), 'id');

        $high = $list('high');
        sort($high);
        $this->assertSame($graded['high'], $high);
        $risk = $list('risk');
        sort($risk);
        $this->assertSame($graded['risk'], $risk);
        $this->assertCount(4, $list('all'), 'Without a level, everyone of the group who did not open it.');

        // The button counts the same students: the population of that level minus its reach.
        $matrix = report::matrix($course, time() - (2 * DAYSECS), time() + DAYSECS, 0, 'high');
        $this->assertSame(count($high), $matrix['population'] - (int) ($matrix['metrics'][$activity->cmid]['reach'] ?? 0));
    }

    /**
     * Candidate user ids of an activity, for the visibility tests below.
     *
     * @param \stdClass $course Course record.
     * @param int $cmid Course module id.
     * @return int[] Sorted candidate ids.
     */
    private function candidate_ids(\stdClass $course, int $cmid): array {
        $ids = array_column(intervention::candidates(
            $course,
            $cmid,
            intervention::CRITERION_NOTVIEWED,
            time() - DAYSECS,
            time() + DAYSECS
        ), 'id');
        sort($ids);
        return array_map('intval', $ids);
    }

    /**
     * A hidden activity has no candidates, while a visible one of the same course still lists everyone.
     *
     * Case: MDL-INT-028.
     */
    public function test_candidates_exclude_students_of_a_hidden_activity(): void {
        [$course, $visible, $teacher, $students] = $this->course_with_students(4);
        $hidden = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'visible' => 0]);
        $this->setUser($teacher);

        $this->assertCount(4, $this->candidate_ids($course, (int) $visible->cmid));
        $this->assertSame([], $this->candidate_ids($course, (int) $hidden->cmid));
    }

    /**
     * An activity inside a hidden section is not visible to students either.
     *
     * Case: MDL-INT-028.
     */
    public function test_candidates_exclude_students_of_an_activity_in_a_hidden_section(): void {
        [$course, , $teacher] = $this->course_with_students(4);
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'section' => 2]);
        set_section_visible($course->id, 2, 0);
        $this->setUser($teacher);

        $this->assertSame([], $this->candidate_ids($course, (int) $activity->cmid));
    }

    /**
     * A user who may view hidden activities still counts: only users who can see the activity remain.
     *
     * Case: MDL-INT-028.
     */
    public function test_candidates_keep_users_who_may_view_hidden_activities(): void {
        global $DB;
        [$course, , $teacher, $students] = $this->course_with_students(3);
        $hidden = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'visible' => 0]);
        $studentrole = $DB->get_record('role', ['shortname' => 'student'], '*', MUST_EXIST);
        assign_capability(
            'moodle/course:viewhiddenactivities',
            CAP_ALLOW,
            $studentrole->id,
            \context_module::instance($hidden->cmid)->id,
            true
        );
        $this->setUser($teacher);

        $this->assertSame(
            array_map('intval', array_column($students, 'id')),
            $this->candidate_ids($course, (int) $hidden->cmid)
        );
    }

    /**
     * A stealth activity (visible, but not listed on the course page) is still a valid target.
     *
     * Case: MDL-INT-028.
     */
    public function test_candidates_keep_students_of_a_stealth_activity(): void {
        set_config('allowstealth', 1);
        [$course, , $teacher] = $this->course_with_students(3);
        $stealth = $this->getDataGenerator()->create_module(
            'page',
            ['course' => $course->id, 'visible' => 1, 'visibleoncoursepage' => 0]
        );
        $this->setUser($teacher);

        $this->assertCount(3, $this->candidate_ids($course, (int) $stealth->cmid));
    }

    /**
     * An activity restricted by a date the students have not reached lists nobody.
     *
     * Case: MDL-INT-028.
     */
    public function test_candidates_exclude_students_who_do_not_meet_the_restriction(): void {
        [$course, $open, $teacher] = $this->course_with_students(4);
        $future = json_encode([
            'op' => '&',
            'c' => [['type' => 'date', 'd' => '>=', 't' => time() + (30 * DAYSECS)]],
            'showc' => [false],
        ]);
        $restricted = $this->getDataGenerator()->create_module(
            'page',
            ['course' => $course->id, 'availability' => $future]
        );
        $this->setUser($teacher);

        $this->assertCount(4, $this->candidate_ids($course, (int) $open->cmid));
        $this->assertSame([], $this->candidate_ids($course, (int) $restricted->cmid));
    }

    /**
     * A restriction on the section applies to its activities, and one the students meet lists them.
     *
     * Case: MDL-INT-028.
     */
    public function test_candidates_follow_the_availability_of_the_section(): void {
        global $DB;
        [$course, , $teacher] = $this->course_with_students(3);
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'section' => 3]);
        $section = $DB->get_record('course_sections', ['course' => $course->id, 'section' => 3], '*', MUST_EXIST);
        $this->setUser($teacher);

        $DB->set_field('course_sections', 'availability', json_encode([
            'op' => '&',
            'c' => [['type' => 'date', 'd' => '<', 't' => time() + DAYSECS]],
            'showc' => [false],
        ]), ['id' => $section->id]);
        rebuild_course_cache($course->id, true);
        $this->assertCount(3, $this->candidate_ids($course, (int) $activity->cmid), 'Open section.');

        $DB->set_field('course_sections', 'availability', json_encode([
            'op' => '&',
            'c' => [['type' => 'date', 'd' => '>=', 't' => time() + (30 * DAYSECS)]],
            'showc' => [false],
        ]), ['id' => $section->id]);
        rebuild_course_cache($course->id, true);
        $this->assertSame([], $this->candidate_ids($course, (int) $activity->cmid), 'Closed section.');
    }

    /**
     * Sending to the students of a hidden activity is refused: no message, no intervention record.
     *
     * Case: MDL-INT-028.
     */
    public function test_send_refused_for_a_hidden_activity(): void {
        global $DB;
        $sink = $this->redirectMessages();
        [$course, , $teacher, $students] = $this->course_with_students(4);
        $hidden = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'visible' => 0]);
        $this->setUser($teacher);

        $this->assert_throws_errorcode('nointerventionrecipients', fn() => intervention::send(
            $course,
            (int) $hidden->cmid,
            intervention::CRITERION_NOTVIEWED,
            time() - DAYSECS,
            time() + DAYSECS,
            0,
            array_column($students, 'id'),
            'Subject',
            'Body'
        ));

        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_interventions'));
        $messages = array_filter(
            $sink->get_messages(),
            fn($message): bool => $message->component === 'local_datacurso_heatmap'
        );
        $this->assertCount(0, $messages);
    }

    /**
     * The map can tell a hidden activity (itself or through its section) from a visible one.
     *
     * Case: MDL-INT-028.
     */
    public function test_is_hidden_from_students(): void {
        [$course, $visible] = $this->course_with_students(1);
        $hidden = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'visible' => 0]);
        $insection = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'section' => 2]);
        set_section_visible($course->id, 2, 0);

        $this->assertFalse(intervention::is_hidden_from_students($course, (int) $visible->cmid));
        $this->assertTrue(intervention::is_hidden_from_students($course, (int) $hidden->cmid));
        $this->assertTrue(intervention::is_hidden_from_students($course, (int) $insection->cmid));
    }

    /**
     * Restrictions by date, grade or group, on the activity or on its section, mark the activity as
     * one whose button count must come from the real recipient list (task 3507).
     */
    public function test_has_access_restrictions(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/gradelib.php');
        [$course, $open] = $this->course_with_students(1);
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $courseitem = \grade_item::fetch_course_item($course->id);
        $conditions = [
            'date' => ['type' => 'date', 'd' => '>=', 't' => time() + DAYSECS],
            'grade' => ['type' => 'grade', 'id' => (int) $courseitem->id, 'min' => 50],
            'group' => ['type' => 'group', 'id' => (int) $group->id],
        ];
        foreach ($conditions as $name => $condition) {
            $cm = $this->getDataGenerator()->create_module('page', [
                'course' => $course->id,
                'availability' => json_encode(['op' => '&', 'c' => [$condition], 'showc' => [true]]),
            ]);
            $this->assertTrue(intervention::has_access_restrictions($course, (int) $cm->cmid), $name);
        }
        $insection = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'section' => 2]);
        $DB->set_field('course_sections', 'availability', json_encode([
            'op' => '&', 'c' => [$conditions['date']], 'showc' => [true],
        ]), ['course' => $course->id, 'section' => 2]);
        rebuild_course_cache($course->id, true);

        $this->assertFalse(intervention::has_access_restrictions($course, (int) $open->cmid));
        $this->assertTrue(intervention::has_access_restrictions($course, (int) $insection->cmid));
        $this->assertFalse(intervention::has_access_restrictions($course, -1));
    }

    /**
     * A group restriction lists only the members of the group, so the count shown for it is the
     * number of members who have not opened it (task 3507).
     */
    public function test_candidates_follow_a_group_restriction(): void {
        [$course, , $teacher, $students] = $this->course_with_students(3);
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $students[0]->id]);
        $restricted = $this->getDataGenerator()->create_module('page', [
            'course' => $course->id,
            'availability' => json_encode([
                'op' => '&', 'c' => [['type' => 'group', 'id' => (int) $group->id]], 'showc' => [true],
            ]),
        ]);
        $this->setUser($teacher);

        $this->assertSame([(int) $students[0]->id], $this->candidate_ids($course, (int) $restricted->cmid));
    }

    /**
     * A grade restriction nobody has reached yet lists nobody (task 3507).
     */
    public function test_candidates_follow_a_grade_restriction(): void {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        [$course, , $teacher] = $this->course_with_students(3);
        $courseitem = \grade_item::fetch_course_item($course->id);
        $restricted = $this->getDataGenerator()->create_module('page', [
            'course' => $course->id,
            'availability' => json_encode([
                'op' => '&', 'c' => [['type' => 'grade', 'id' => (int) $courseitem->id, 'min' => 50]], 'showc' => [true],
            ]),
        ]);
        $this->setUser($teacher);

        $this->assertSame([], $this->candidate_ids($course, (int) $restricted->cmid));
    }
}
