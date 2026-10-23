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
 * Finding — Submitted Without Material.
 *
 * Timeline used by every test: the report window is [today - 10 days, today + 1 day), the
 * course's tracking coverage starts at today - 8 days, and a "normal" submission happens at
 * 10:00 UTC on SUBDAY (today - 2 days). Every cm is backdated to before the window, because the
 * rule excludes material added after a student's submission and generators stamp `added = now`.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\findings
 */
final class findings_material_test extends \advanced_testcase {
    use \local_datacurso_heatmap\consent_fixtures;

    /** @var int Midnight UTC today. */
    private int $today;

    /** @var int Unique quiz_attempts.uniqueid counter. */
    private int $uniqueid = 700000;

    protected function setUp(): void {
        parent::setUp();
        $now = time();
        $this->today = $now - ($now % DAYSECS);
        population::reset_cache();
        report::reset_request_cache();
        snapshot::reset_request_state();
        availability::reset_cache();
        consent::reset_cache();
    }

    protected function tearDown(): void {
        population::reset_cache();
        availability::reset_cache();
        consent::reset_cache();
        parent::tearDown();
    }

    /**
     * Midnight UTC of the usual submission day.
     *
     * @return int
     */
    private function subday(): int {
        return $this->today - 2 * DAYSECS;
    }

    /**
     * Usual submission timestamp: 10:00 UTC on the submission day.
     *
     * @return int
     */
    private function subts(): int {
        return $this->subday() + 10 * HOURSECS;
    }

    /**
     * Compute the material findings for the standard window.
     *
     * @param \stdClass $course Course.
     * @param int $groupid Group id.
     * @return array materialskipped findings, keyed by cmid.
     */
    private function material(\stdClass $course, int $groupid = 0): array {
        $all = findings::compute($course, $this->today - 10 * DAYSECS, $this->today + DAYSECS, $groupid);
        $out = [];
        foreach ($all as $finding) {
            if ($finding['type'] === findings::TYPE_MATERIAL_SKIPPED) {
                $out[(int) $finding['cmid']] = $finding;
            }
        }
        return $out;
    }

    /**
     * A course with 2 sections, coverage starting at today - 8 days.
     *
     * @param array $options Extra course options.
     * @return \stdClass
     */
    private function course(array $options = []): \stdClass {
        global $DB;
        $course = $this->getDataGenerator()->create_course($options + ['numsections' => 4]);
        $coverageuser = $this->getDataGenerator()->create_user();
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $course->id, 'cmid' => 0, 'userid' => $coverageuser->id,
            'day' => $this->today - 8 * DAYSECS, 'clicks' => 0, 'seconds' => 0, 'maxscroll' => 0,
            'views' => 0, 'rageclicks' => 0, 'deadclicks' => 0, 'timemodified' => time(),
        ]);
        return $course;
    }

    /**
     * Create a module in a section.
     *
     * @param string $modname Module name.
     * @param \stdClass $course Course.
     * @param int $section Section number.
     * @param array $options Extra options.
     * @return \stdClass Module instance with ->cmid.
     */
    private function module(string $modname, \stdClass $course, int $section, array $options = []): \stdClass {
        return $this->getDataGenerator()->create_module($modname, ['course' => $course->id, 'section' => $section] + $options);
    }

    /**
     * Backdate every cm of the course to before the window (see class docblock).
     *
     * @param \stdClass $course Course.
     * @return void
     */
    private function backdate(\stdClass $course): void {
        global $DB;
        $DB->set_field('course_modules', 'added', $this->today - 20 * DAYSECS, ['course' => $course->id]);
        rebuild_course_cache($course->id, true);
    }

    /**
     * Enrol n students.
     *
     * @param \stdClass $course Course.
     * @param int $n How many.
     * @return int[] User ids.
     */
    private function students(\stdClass $course, int $n): array {
        $ids = [];
        for ($i = 0; $i < $n; $i++) {
            $user = $this->getDataGenerator()->create_user();
            $this->getDataGenerator()->enrol_user($user->id, $course->id, 'student');
            $ids[] = (int) $user->id;
        }
        return $ids;
    }

    /**
     * Insert one assign_submission row.
     *
     * @param \stdClass $assign Assign instance.
     * @param int $userid User id.
     * @param int $ts timemodified.
     * @param string $status Submission status.
     * @param int $attempt Attempt number.
     * @return void
     */
    private function submit(\stdClass $assign, int $userid, int $ts, string $status = 'submitted', int $attempt = 0): void {
        global $DB;
        $DB->insert_record('assign_submission', (object) [
            'assignment' => $assign->id, 'userid' => $userid, 'timecreated' => $ts, 'timemodified' => $ts,
            'status' => $status, 'groupid' => 0, 'attemptnumber' => $attempt, 'latest' => 1,
        ]);
    }

    /**
     * Insert one quiz_attempts row.
     *
     * @param \stdClass $quiz Quiz instance.
     * @param int $userid User id.
     * @param int $ts timefinish (0 for unfinished states).
     * @param string $state Attempt state.
     * @param int $preview Preview flag.
     * @return void
     */
    private function attempt(\stdClass $quiz, int $userid, int $ts, string $state = 'finished', int $preview = 0): void {
        global $DB;
        $this->uniqueid++;
        $attemptno = $DB->count_records('quiz_attempts', ['quiz' => $quiz->id, 'userid' => $userid]) + 1;
        $DB->insert_record('quiz_attempts', (object) [
            'quiz' => $quiz->id, 'userid' => $userid, 'attempt' => $attemptno, 'uniqueid' => $this->uniqueid,
            'layout' => '1,0', 'currentpage' => 0, 'preview' => $preview, 'state' => $state,
            'timestart' => $ts - HOURSECS, 'timefinish' => $state === 'finished' ? $ts : 0,
            'timemodified' => $ts, 'timemodifiedoffline' => 0, 'timecheckstate' => null, 'sumgrades' => 1,
        ]);
    }

    /**
     * Insert a daily row with one view.
     *
     * @param int $courseid Course id.
     * @param int $cmid Cm id.
     * @param int $userid User id.
     * @param int $day Midnight UTC.
     * @return void
     */
    private function view(int $courseid, int $cmid, int $userid, int $day): void {
        global $DB;
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $courseid, 'cmid' => $cmid, 'userid' => $userid, 'day' => $day,
            'clicks' => 0, 'seconds' => 30, 'maxscroll' => 0, 'views' => 1,
            'rageclicks' => 0, 'deadclicks' => 0, 'timemodified' => time(),
        ]);
    }

    /**
     * Standard fixture: page then assign in section 1; $n students submit at subts(), the first
     * $seen of them viewed the page on the day before.
     *
     * @param int $n Submitters.
     * @param int $seen How many viewed the material.
     * @return array{0:\stdClass,1:\stdClass,2:\stdClass,3:int[]} [course, page, assign, userids].
     */
    private function standard(int $n, int $seen): array {
        $course = $this->course();
        $page = $this->module('page', $course, 1);
        $assign = $this->module('assign', $course, 1);
        $this->backdate($course);
        $ids = $this->students($course, $n);
        foreach ($ids as $i => $uid) {
            $this->submit($assign, $uid, $this->subts());
            if ($i < $seen) {
                $this->view($course->id, $page->cmid, $uid, $this->subday() - DAYSECS);
            }
        }
        return [$course, $page, $assign, $ids];
    }

    /**
     * 10 qualifying submitters, 4 with no material view: one finding, 40.0 over 10.
     */
    public function test_skip_detected(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$course, , $assign] = $this->standard(10, 6);

        $found = $this->material($course);

        $this->assertCount(1, $found);
        $finding = $found[(int) $assign->cmid];
        $this->assertSame('material', $finding['metric']);
        $this->assertSame(40.0, $finding['value']);
        $this->assertSame(10.0, $finding['baseline']);
        $this->assertSame(['materialnotlinked', 'materialoptional'], $finding['suggestedcauses']);
        $this->assertSame('info', $finding['severity']);
        $this->assertNull($finding['sectionid']);
        $this->assertStringContainsString('40', $finding['text']);
        $this->assertStringNotContainsString('{$a', $finding['text']);
    }

    /**
     * Below 30% stays quiet: 2 of 10 skipped.
     */
    public function test_below_threshold_is_silent(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$course] = $this->standard(10, 8);
        $this->assertSame([], $this->material($course));
    }

    /**
     * Fewer submitters than min_cohort_size: no finding, even at 100%.
     */
    public function test_k_anonymity_on_submitters(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$course] = $this->standard(4, 0);
        $this->assertSame([], $this->material($course));
    }

    /**
     * A view on the same UTC day as the submission counts as seen, even if later that day.
     */
    public function test_same_day_view_counts_as_seen(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->course();
        $page = $this->module('page', $course, 1);
        $assign = $this->module('assign', $course, 1);
        $this->backdate($course);
        $ids = $this->students($course, 5);
        foreach ($ids as $i => $uid) {
            // Submitted at 01:00 UTC; the daily row for that same day has no time of day.
            $this->submit($assign, $uid, $this->subday() + HOURSECS);
            if ($i < 3) {
                $this->view($course->id, $page->cmid, $uid, $this->subday());
            } else {
                // The day after the submission: NOT seen before submitting.
                $this->view($course->id, $page->cmid, $uid, $this->subday() + DAYSECS);
            }
        }

        $found = $this->material($course);

        $this->assertSame(40.0, $found[(int) $assign->cmid]['value'], '2 of 5 skipped: same-day viewers count as seen');
        $this->assertSame(5.0, $found[(int) $assign->cmid]['baseline']);
    }

    /**
     * Drafts, quiz previews, in-progress, overdue and abandoned attempts are not submissions.
     */
    public function test_excluded_attempts(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->course();
        $this->module('page', $course, 1);
        $assign = $this->module('assign', $course, 1);
        $this->module('url', $course, 2);
        $quiz = $this->module('quiz', $course, 2);
        $this->backdate($course);
        $ids = $this->students($course, 9);

        foreach (array_slice($ids, 0, 5) as $uid) {
            $this->submit($assign, $uid, $this->subts());
            $this->attempt($quiz, $uid, $this->subts());
        }
        $this->submit($assign, $ids[5], $this->subts(), 'draft');
        $this->submit($assign, $ids[6], $this->subts(), 'new');
        $this->attempt($quiz, $ids[5], $this->subts(), 'finished', 1);
        $this->attempt($quiz, $ids[6], $this->subts(), 'inprogress');
        $this->attempt($quiz, $ids[7], $this->subts(), 'overdue');
        $this->attempt($quiz, $ids[8], $this->subts(), 'abandoned');

        $found = $this->material($course);

        $this->assertSame(5.0, $found[(int) $assign->cmid]['baseline'], 'drafts are not submissions');
        $this->assertSame(100.0, $found[(int) $assign->cmid]['value']);
        $this->assertSame(5.0, $found[(int) $quiz->cmid]['baseline'], 'preview/inprogress/overdue/abandoned excluded');
        $this->assertSame(100.0, $found[(int) $quiz->cmid]['value']);
    }

    /**
     * With 2 submitted attempts only the EARLIEST counts.
     */
    public function test_earliest_submission_counts(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->course();
        $page = $this->module('page', $course, 1);
        $assign = $this->module('assign', $course, 1);
        $quiz = $this->module('quiz', $course, 1);
        $this->backdate($course);
        $ids = $this->students($course, 5);
        foreach ($ids as $i => $uid) {
            if ($i === 0) {
                // First submitted on subday - 3, viewed on subday - 1, resubmitted on subday.
                $this->submit($assign, $uid, $this->subts() - 3 * DAYSECS, 'submitted', 0);
                $this->submit($assign, $uid, $this->subts(), 'submitted', 1);
                $this->attempt($quiz, $uid, $this->subts() - 3 * DAYSECS);
                $this->attempt($quiz, $uid, $this->subts());
                $this->view($course->id, $page->cmid, $uid, $this->subday() - DAYSECS);
                continue;
            }
            $this->submit($assign, $uid, $this->subts());
            $this->attempt($quiz, $uid, $this->subts());
            if ($i < 4) {
                $this->view($course->id, $page->cmid, $uid, $this->subday() - DAYSECS);
            }
        }

        $found = $this->material($course);

        $this->assertSame(40.0, $found[(int) $assign->cmid]['value'], 'the earliest assign submission predates the view');
        $this->assertSame(40.0, $found[(int) $quiz->cmid]['value'], 'the earliest quiz attempt predates the view');
    }

    /**
     * Hidden, availability-restricted or later-added material is ineligible (a target left with
     * none is skipped); material AFTER the target never counts.
     */
    public function test_material_eligibility(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->course();
        $this->module('page', $course, 1, ['visible' => 0]);
        $a1 = $this->module('assign', $course, 1);
        $restricted = $this->module('book', $course, 2);
        $a2 = $this->module('assign', $course, 2);
        $late = $this->module('folder', $course, 3);
        $a3 = $this->module('assign', $course, 3);
        $a4 = $this->module('assign', $course, 4);
        $after = $this->module('resource', $course, 4);
        $this->backdate($course);
        $availability = '{"op":"&","c":[{"type":"date","d":">=","t":' . ($this->today + 30 * DAYSECS) . '}],"showc":[true]}';
        $DB->set_field('course_modules', 'availability', $availability, ['id' => $restricted->cmid]);
        $DB->set_field('course_modules', 'added', $this->subts() + HOURSECS, ['id' => $late->cmid]);
        rebuild_course_cache($course->id, true);

        foreach ($this->students($course, 5) as $uid) {
            foreach ([$a1, $a2, $a3, $a4] as $assign) {
                $this->submit($assign, $uid, $this->subts());
            }
            // Viewing material that comes AFTER the target does not count as seen.
            $this->view($course->id, $after->cmid, $uid, $this->subday() - DAYSECS);
        }

        $found = $this->material($course);

        $this->assertArrayNotHasKey((int) $a1->cmid, $found, 'only hidden material: skipped');
        $this->assertArrayNotHasKey((int) $a2->cmid, $found, 'only restricted material: skipped');
        $this->assertArrayNotHasKey((int) $a3->cmid, $found, 'only later-added material: skipped');
        $this->assertArrayNotHasKey((int) $a4->cmid, $found, 'material after the target is not material');
        $this->assertSame([], $found);
    }

    /**
     * An eligible and an ineligible item side by side: only the eligible one decides.
     */
    public function test_ineligible_material_is_not_counted_as_unseen(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->course();
        $this->module('page', $course, 1, ['visible' => 0]);
        $url = $this->module('url', $course, 1);
        $assign = $this->module('assign', $course, 1);
        $this->backdate($course);
        foreach ($this->students($course, 5) as $i => $uid) {
            $this->submit($assign, $uid, $this->subts());
            if ($i < 3) {
                $this->view($course->id, $url->cmid, $uid, $this->subday());
            }
        }

        $found = $this->material($course);

        $this->assertSame(40.0, $found[(int) $assign->cmid]['value']);
    }

    /**
     * A submission before the course's first daily row is ignored (coverage floor).
     */
    public function test_coverage_floor(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->course();
        $page = $this->module('page', $course, 1);
        $assign = $this->module('assign', $course, 1);
        $this->backdate($course);
        foreach ($this->students($course, 5) as $uid) {
            // Inside the window, but before coverage (today - 8 days): ignored.
            $this->submit($assign, $uid, $this->today - 9 * DAYSECS);
        }
        foreach ($this->students($course, 5) as $i => $uid) {
            $this->submit($assign, $uid, $this->subts());
            if ($i < 3) {
                $this->view($course->id, $page->cmid, $uid, $this->subday());
            }
        }

        $found = $this->material($course);

        $this->assertSame(5.0, $found[(int) $assign->cmid]['baseline']);
        $this->assertSame(40.0, $found[(int) $assign->cmid]['value']);
    }

    /**
     * A submission before the window start is not a first submission in the window.
     */
    public function test_first_submission_before_window_is_ignored(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$course, , $assign, $ids] = $this->standard(5, 3);
        $this->submit($assign, $ids[4], $this->today - 12 * DAYSECS, 'submitted', 1);

        $found = $this->material($course);

        $this->assertArrayNotHasKey((int) $assign->cmid, $found, '4 in-window first submissions is below k');
    }

    /**
     * A declined student is excluded from the denominator.
     */
    public function test_consent_declined_excluded(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$course, , $assign, $ids] = $this->standard(7, 4);
        $version = $this->create_consent_policy();
        $this->decline_policy($version->get('id'), $ids[0]);
        $this->enable_consent('objection', (int) $version->get('policyid'));
        population::reset_cache();

        $found = $this->material($course);

        $this->assertSame(6.0, $found[(int) $assign->cmid]['baseline']);
        $this->assertSame(50.0, $found[(int) $assign->cmid]['value']);
    }

    /**
     * A group filter counts only that group's members; a foreign group throws.
     */
    public function test_group_filter_and_scope(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$course, , $assign, $ids] = $this->standard(10, 5);
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        foreach (array_slice($ids, 5) as $uid) {
            $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $uid]);
        }

        $whole = $this->material($course);
        $ingroup = $this->material($course, (int) $group->id);

        $this->assertSame(50.0, $whole[(int) $assign->cmid]['value']);
        $this->assertSame(10.0, $whole[(int) $assign->cmid]['baseline']);
        $this->assertSame(100.0, $ingroup[(int) $assign->cmid]['value']);
        $this->assertSame(5.0, $ingroup[(int) $assign->cmid]['baseline']);

        $other = $this->getDataGenerator()->create_course();
        $foreign = $this->getDataGenerator()->create_group(['courseid' => $other->id]);
        try {
            $this->material($course, (int) $foreign->id);
            $this->fail('A group from another course must be refused.');
        } catch (\moodle_exception $e) {
            $this->assertSame('errornogroupaccess', $e->errorcode);
        }
    }

    /**
     * A course where the heatmap is not available yields no material finding.
     */
    public function test_unavailable_course(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$course] = $this->standard(10, 0);
        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', (string) $course->id, 'local_datacurso_heatmap');
        availability::reset_cache();

        $this->assertSame([], $this->material($course));
    }

    /**
     * Single-activity format: no sections, so no material finding.
     */
    public function test_single_activity_format(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [$course] = $this->standard(10, 0);
        $DB->set_field('course', 'format', 'singleactivity', ['id' => $course->id]);
        rebuild_course_cache($course->id, true);
        $course = get_course($course->id);

        $this->assertSame([], $this->material($course));
    }

    /**
     * Team assignments are out of scope.
     */
    public function test_team_assignment_ignored(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->course();
        $this->module('page', $course, 1);
        $assign = $this->module('assign', $course, 1, ['teamsubmission' => 1]);
        $this->backdate($course);
        foreach ($this->students($course, 6) as $uid) {
            $this->submit($assign, $uid, $this->subts());
        }

        $this->assertSame([], $this->material($course));
    }

    /**
     * No `userid IN (...)` anywhere in the rule's SQL, and the core tables are queried by cm.
     */
    public function test_query_shape_has_no_userid_in_list(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [$course] = $this->standard(10, 6);

        $DB->set_debug(true);
        ob_start();
        try {
            $found = $this->material($course);
        } finally {
            $sql = ob_get_clean();
            $DB->set_debug(false);
        }

        $this->assertCount(1, $found);
        $this->assertStringContainsString('assign_submission', $sql, 'the rule must have run');
        $this->assertDoesNotMatchRegularExpression('/userid\s+(NOT\s+)?IN\s*\(/i', $sql);
    }

    /**
     * More than 200 material cmids are read in chunks of at most 200.
     */
    public function test_view_reads_are_chunked(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $method = new \ReflectionMethod(findings::class, 'first_view_days');

        $reads = $DB->perf_get_reads();
        $DB->set_debug(true);
        ob_start();
        try {
            $result = $method->invoke(null, (int) $course->id, range(1, 401), $this->today + DAYSECS);
        } finally {
            $sql = ob_get_clean();
            $DB->set_debug(false);
        }

        $this->assertSame([], $result);
        // The number of chunk queries is counted from the SELECTs actually issued below. The
        // driver's own read counter is only checked as a whole multiple of the chunk count: a
        // MySQL/MariaDB recordset is one read, a PostgreSQL one is three (DECLARE, FETCH, CLOSE).
        $delta = $DB->perf_get_reads() - $reads;
        $this->assertGreaterThanOrEqual(3, $delta, '401 cmids = 3 chunks of at most 200');
        $this->assertSame(0, $delta % 3, 'every chunk costs the same number of driver reads');
        $blocks = array_filter(explode('--------------------------------', $sql), fn($b) => str_contains($b, 'SELECT'));
        $this->assertCount(3, $blocks);
        $total = 0;
        foreach ($blocks as $block) {
            // Driver-agnostic: named params may be printed as positional ones; 2 are not cmids.
            $count = preg_match_all('/^\s*\S+ => /m', $block) - 2;
            $this->assertLessThanOrEqual(200, $count, 'at most 200 cmid params per query');
            $this->assertDoesNotMatchRegularExpression('/userid\s+(NOT\s+)?IN\s*\(/i', $block);
            $total += $count;
        }
        $this->assertSame(401, $total, 'every cmid is read exactly once');
    }

    /**
     * Invoke a private static helper of the rule.
     *
     * @param string $name Method name.
     * @param mixed ...$args Arguments.
     * @return mixed
     */
    private function helper(string $name, ...$args) {
        return (new \ReflectionMethod(findings::class, $name))->invoke(null, ...$args);
    }

    /**
     * The preconditions return the targets, the trackable set, the coverage floor and k, or null.
     */
    public function test_material_context(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [$course, $page, $assign, $ids] = $this->standard(5, 0);

        [$targets, $trackable, $coverage, $k] = $this->helper('material_context', $course, 0);

        $this->assertSame([(int) $assign->cmid], array_keys($targets));
        $this->assertSame([(int) $page->cmid], array_keys($targets[(int) $assign->cmid]['material']));
        $this->assertSame('assign', $targets[(int) $assign->cmid]['modname']);
        $this->assertEqualsCanonicalizing($ids, array_keys($trackable));
        $this->assertSame($this->today - 8 * DAYSECS, $coverage);
        $this->assertSame(5, $k);

        set_config('mincohortsize', 6, 'local_datacurso_heatmap');
        $this->assertNull($this->helper('material_context', $course, 0), 'trackable below k');
        set_config('mincohortsize', 5, 'local_datacurso_heatmap');
        $DB->delete_records('local_datacurso_heatmap_daily', ['courseid' => $course->id]);
        $this->assertNull($this->helper('material_context', $course, 0), 'no coverage yet');
        $empty = $this->course();
        $this->students($empty, 5);
        $this->assertNull($this->helper('material_context', $empty, 0), 'no targets');
    }

    /**
     * Only trackable submitters count, and a target below k is dropped with its material.
     */
    public function test_qualifying_submissions(): void {
        $targets = [
            10 => ['modname' => 'assign', 'material' => [1 => 100]],
            20 => ['modname' => 'quiz', 'material' => [2 => 100]],
        ];
        $submissions = [
            10 => [101 => 500, 102 => 600, 103 => 700, 999 => 800],
            20 => [101 => 500, 999 => 800],
        ];
        $trackable = [101 => 0, 102 => 1, 103 => 2];

        [$kept, $submitters, $material] = $this->helper('qualifying_submissions', $submissions, $trackable, $targets, 3);

        $this->assertSame([10 => [101 => 500, 102 => 600, 103 => 700]], $kept);
        $this->assertSame([101 => 500, 102 => 600, 103 => 700], $submitters);
        $this->assertSame([1 => 100], $material);
        $this->assertSame([[], [], []], $this->helper('qualifying_submissions', $submissions, $trackable, $targets, 4));
    }

    /**
     * Seen on or before the UTC submission day; material added later is ineligible for that student.
     */
    public function test_skipped_ratio(): void {
        $day = 20 * DAYSECS;
        $material = [1 => $day - DAYSECS, 2 => $day + 2 * HOURSECS];
        $users = [
            101 => $day + 10 * HOURSECS,
            102 => $day + 10 * HOURSECS,
            103 => $day + 10 * HOURSECS,
            104 => $day + HOURSECS,
        ];
        $views = [
            101 => [1 => $day],
            102 => [1 => $day + DAYSECS],
            103 => [2 => $day - 3 * DAYSECS],
        ];

        // 101 saw material 1 the same day, 102 only the day after, 103 saw material 2 before
        // submitting, and 104 submitted before material 2 was added and never saw material 1.
        $this->assertSame([4, 2], $this->helper('skipped_ratio', $users, $material, $views));
        $this->assertSame(
            [0, 0],
            $this->helper('skipped_ratio', [105 => $day - 2 * DAYSECS], $material, $views),
            'a submitter with no eligible material is not counted'
        );
    }

    /**
     * The k floor and the 30% threshold (inclusive) decide whether a finding is built.
     */
    public function test_material_finding(): void {
        $this->resetAfterTest();
        $this->assertNull($this->helper('material_finding', 7, 4, 4, 5), 'below k');
        $this->assertNull($this->helper('material_finding', 7, 10, 2, 5), '20% is below the threshold');

        $finding = $this->helper('material_finding', 7, 10, 3, 5);

        $this->assertSame(findings::TYPE_MATERIAL_SKIPPED, $finding['type']);
        $this->assertSame(7, $finding['cmid']);
        $this->assertSame(30.0, $finding['value']);
        $this->assertSame(10.0, $finding['baseline']);
        $this->assertSame('info', $finding['severity']);
        $this->assertSame('high', $this->helper('material_finding', 7, 10, 6, 5)['severity']);
    }

    /**
     * A cm takes part only when it exists, is visible and is not being deleted; material also
     * needs a material modname and no availability conditions.
     */
    public function test_usable_cm_and_material_added(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $page = $this->module('page', $course, 1);
        $hidden = $this->module('url', $course, 1, ['visible' => 0]);
        $restricted = $this->module('book', $course, 1);
        $deleting = $this->module('folder', $course, 1);
        $assign = $this->module('assign', $course, 1);
        $DB->set_field('course_modules', 'availability', '{"op":"&","c":[],"showc":[]}', ['id' => $restricted->cmid]);
        $DB->set_field('course_modules', 'deletioninprogress', 1, ['id' => $deleting->cmid]);
        $DB->set_field('course_modules', 'added', 12345, ['id' => $page->cmid]);
        rebuild_course_cache($course->id, true);
        $cms = get_fast_modinfo($course->id)->get_cms();

        $this->assertFalse($this->helper('usable_cm', null));
        $this->assertTrue($this->helper('usable_cm', $cms[$page->cmid]));
        $this->assertFalse($this->helper('usable_cm', $cms[$hidden->cmid]));
        $this->assertTrue($this->helper('usable_cm', $cms[$restricted->cmid]), 'restriction is material_added()\'s call');
        if (isset($cms[$deleting->cmid])) {
            $this->assertFalse($this->helper('usable_cm', $cms[$deleting->cmid]));
        }
        $this->assertSame(12345, $this->helper('material_added', $cms[$page->cmid]));
        $this->assertNull($this->helper('material_added', $cms[$restricted->cmid]));
        $this->assertNull($this->helper('material_added', $cms[$assign->cmid]));
    }
}
