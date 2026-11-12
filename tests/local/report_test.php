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
 * Report aggregation and access tests.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\report
 */
final class report_test extends \advanced_testcase {
    /**
     * {@see population::$cache} is a process-lifetime static cache with no per-test invalidation
     * (see the matching note in population_test::setUp()); report::get_data() calls
     * population::trackable_userids() directly, outside any aggregator::run() cycle that would
     * otherwise clear it, so a stale entry from an earlier test can leak in here whenever Moodle's
     * PHPUnit id-reset makes two tests' courses share the same numeric id.
     *
     * {@see report::$matrixcache} is the same kind of process-lifetime static (added so
     * matrix() only pays for one MUC-cache round trip per distinct args per request); it needs the
     * same explicit reset for the same reason -- resetAfterTest() rolls back the DB and purges the
     * MUC cache, but never touches a plain PHP static array.
     */
    protected function setUp(): void {
        parent::setUp();
        population::reset_cache();
        report::reset_request_cache();
    }

    /**
     * H16/R14: with the snapshot layer switched off, the three cohort slices still come from ONE
     * bundle computed once per request: a second cohort read costs no further query.
     */
    public function test_matrix_without_snapshots_reads_every_cohort_from_one_bundle(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');
        \local_datacurso_heatmap\local\snapshot::reset_request_state();
        $course = $this->getDataGenerator()->create_course();
        $start = time() - 7 * DAYSECS;
        $end = time();

        report::matrix($course, $start, $end, 0, 'all');
        $before = $DB->perf_get_reads();
        report::matrix($course, $start, $end, 0, 'high');
        report::matrix($course, $start, $end, 0, 'risk');

        $this->assertSame(0, $DB->perf_get_reads() - $before);
    }

    /**
     * H16: the browser tracker only runs on activity pages, so the course page (cmid 0) is never a
     * map row, a compare row or a finding target, even if old rows for it exist.
     *
     * Case: MDL-INT-020.
     */
    public function test_matrix_has_no_course_page_row(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        foreach ([0, (int) $page->cmid] as $cmid) {
            $DB->insert_record('local_datacurso_heatmap_daily', (object) [
                'courseid' => $course->id, 'cmid' => $cmid, 'userid' => $student->id,
                'day' => intdiv(time(), DAYSECS) * DAYSECS - DAYSECS, 'seconds' => 60, 'views' => 1,
                'timemodified' => time(),
            ]);
        }

        $matrix = report::matrix($course, time() - 7 * DAYSECS, time() + DAYSECS);

        $this->assertSame([(int) $page->cmid], array_keys($matrix['metrics']));
    }

    /**
     * H16/R14: one reach share formula, clamped to 0-100 and 0 without a population.
     *
     * Case: MDL-INT-020.
     * Case: MDL-INT-008.
     */
    public function test_reach_share_is_one_clamped_formula(): void {
        $this->assertSame(75.0, report::reach_share(3, 4));
        $this->assertSame(100.0, report::reach_share(5, 4));
        $this->assertSame(0.0, report::reach_share(2, 0));
    }

    /**
     * Date filters use an exclusive end and reject invalid input.
     *
     * Case: MDL-UNIT-012.
     */
    public function test_date_filters(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $filters = report::date_filters('2026-01-01', '2026-01-01');
        $this->assertSame(86400, $filters['end'] - $filters['start']);
        $this->expectException(\moodle_exception::class);
        report::date_filters('2026-02-30', '2026-03-01');
    }

    /**
     * A range longer than $maxdays is CLAMPED to end
     * at the requested "to" date, never rejected with an exception -- the old "reject windows over
     * 365 days" behaviour this replaces.
     *
     * Case: MDL-UNIT-012.
     */
    public function test_date_range_over_the_cap_is_clamped_not_rejected(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $filters = report::date_filters('2024-01-01', '2026-01-01', 180);
        $this->assertTrue($filters['clamped']);
        $this->assertSame('2024-01-01', $filters['requestedfrom']);
        $this->assertSame('2026-01-01', $filters['to']);
        $this->assertSame(180, (int) round(($filters['end'] - $filters['start']) / DAYSECS));
    }

    /**
     * A range within the cap is never clamped.
     *
     * Case: MDL-UNIT-012.
     */
    public function test_date_range_within_the_cap_is_not_clamped(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $filters = report::date_filters('2026-01-01', '2026-01-10', 31);
        $this->assertFalse($filters['clamped']);
        $this->assertSame('2026-01-01', $filters['from']);
    }

    /**
     * An end before the beginning is invalid.
     *
     * Case: MDL-UNIT-012.
     */
    public function test_reversed_date_filters(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->expectException(\moodle_exception::class);
        report::date_filters('2026-09-02', '2026-09-01');
    }

    /**
     * Groups from another course can never be used as a filter.
     *
     * Case: MDL-INT-022.
     */
    public function test_foreign_course_group_is_rejected(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $other = $this->getDataGenerator()->create_course();
        $group = $this->getDataGenerator()->create_group(['courseid' => $other->id]);
        $this->expectException(\moodle_exception::class);
        report::get_data($course, time() - 60, time() + 60, $group->id);
    }

    /**
     * Reports isolate courses and keep page metrics separate from modules.
     *
     * Case: MDL-INT-020.
     */
    public function test_aggregates_and_course_isolation(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $other = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $course->id, 'student');
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        // Course-page row already carries the max of the two raw scroll samples
        // (80 and 50) an aggregator merge would have produced; the daily table stores one row per
        // (course, cm, user, day), not one per raw event.
        $this->insert_daily($course->id, $user->id, $activity->cmid, 1, 12, 0);
        $this->insert_daily($course->id, $user->id, 0, 0, 0, 80);
        $this->insert_daily($other->id, $user->id, 0, 0, 0, 100);
        $data = report::get_data($course, time() - 60, time() + 60);
        $this->assertCount(1, $data['modules']);
        $this->assertSame(1, $data['modules'][0]['clicks']);
        $this->assertSame(12.0, $data['modules'][0]['seconds']);
        $this->assertSame(80.0, $data['page']['scroll']);
        $this->assertArrayNotHasKey('userid', $data['modules'][0]);
    }

    /**
     * A course with no daily rows at all (before the first aggregator run) returns zeros.
     */
    public function test_no_aggregates_returns_zeroed_data(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $data = report::get_data($course, time() - 60, time() + 60);
        $this->assertSame([], $data['modules']);
        $this->assertSame(0.0, $data['page']['seconds']);
    }

    /**
     * A viewreport holder's own activity is never counted, even if daily rows exist for them.
     *
     * Case: MDL-INT-008.
     */
    public function test_viewreport_holder_own_activity_excluded(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        // A teacher's own course_module_viewed events do land in daily via stage_log (which does
        // not know about roles); population.php is what excludes them at report-read time.
        $this->insert_daily($course->id, $teacher->id, 0, 0, 45, 0);
        $this->setUser($teacher);
        $data = report::get_data($course, time() - 60, time() + 60);
        $this->assertSame(0.0, $data['page']['seconds']);
    }

    /**
     * A cache hit is reused until the aggregation revision changes.
     */
    public function test_cache_invalidates_only_on_aggregation_revision(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $course->id, 'student');
        $this->insert_daily($course->id, $user->id, 0, 0, 10, 0);
        // The cache key includes the range, so the range is frozen once: re-reading time() for
        // each call made this test fail whenever the clock ticked between two calls.
        $now = time();

        $first = report::get_data($course, $now - 60, $now + 60);
        $this->assertSame(10.0, $first['page']['seconds']);

        // Write more data directly (bypassing the aggregator) without bumping aggrevision: the
        // cached result must still be served unchanged.
        $DB->set_field(
            'local_datacurso_heatmap_daily',
            'seconds',
            999,
            ['courseid' => $course->id, 'userid' => $user->id, 'cmid' => 0]
        );
        $stale = report::get_data($course, $now - 60, $now + 60);
        $this->assertSame(10.0, $stale['page']['seconds'], 'unrelated writes must not bust the cache');

        \local_datacurso_heatmap\local\state::increment('aggrevision', 1);
        $fresh = report::get_data($course, $now - 60, $now + 60);
        $this->assertSame(999.0, $fresh['page']['seconds'], 'a bumped aggrevision must bust the cache');
    }

    /**
     * Separate groups never expose all users to a restricted teacher.
     *
     * Case: MDL-INT-022.
     */
    public function test_separate_groups_restrict_teacher(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['groupmode' => SEPARATEGROUPS]);
        $teacher = $this->getDataGenerator()->create_user();
        $student = $this->getDataGenerator()->create_user();
        $otherstudent = $this->getDataGenerator()->create_user();
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'teacher'], MUST_EXIST);
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, $roleid);
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $this->getDataGenerator()->enrol_user($otherstudent->id, $course->id, 'student');
        $context = \context_course::instance($course->id);
        assign_capability('local/datacurso_heatmap:viewreport', CAP_ALLOW, $roleid, $context->id);
        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $roleid, $context->id);
        $first = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $second = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $this->assertTrue($this->getDataGenerator()->create_group_member([
            'groupid' => $first->id, 'userid' => $teacher->id,
        ]));
        $this->assertTrue($this->getDataGenerator()->create_group_member([
            'groupid' => $first->id, 'userid' => $student->id,
        ]));
        $this->assertTrue($this->getDataGenerator()->create_group_member([
            'groupid' => $second->id, 'userid' => $otherstudent->id,
        ]));
        $this->insert_daily($course->id, $student->id, 0, 0, 10, 0);
        $this->insert_daily($course->id, $otherstudent->id, 0, 0, 50, 0);
        $this->setUser($teacher);
        $data = report::get_data($course, time() - 60, time() + 60);
        $this->assertSame(10.0, $data['page']['seconds']);
        $this->expectException(\moodle_exception::class);
        report::get_data($course, time() - 60, time() + 60, $second->id);
    }

    /**
     * A restricted teacher without groups gets no rows.
     *
     * Case: MDL-INT-022.
     */
    public function test_separate_groups_without_membership_returns_empty(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['groupmode' => SEPARATEGROUPS]);
        $teacher = $this->getDataGenerator()->create_user();
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'teacher'], MUST_EXIST);
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, $roleid);
        $context = \context_course::instance($course->id);
        assign_capability('local/datacurso_heatmap:viewreport', CAP_ALLOW, $roleid, $context->id);
        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $roleid, $context->id);
        $this->insert_daily($course->id, $teacher->id, 0, 0, 30, 0);
        $this->setUser($teacher);
        $data = report::get_data($course, time() - 60, time() + 60);
        $this->assertSame(0.0, $data['page']['seconds']);
        $this->assertSame([], $data['modules']);
    }

    /**
     * Matrix: separate groups and a cohort filter compose.
     *
     * Case: MDL-INT-017.
     * Case: MDL-INT-008.
     */
    public function test_matrix_group_and_cohort_combined(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $high = $this->getDataGenerator()->create_user();
        $risk = $this->getDataGenerator()->create_user();
        $outsidegroup = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($high->id, $course->id, 'student');
        $this->getDataGenerator()->enrol_user($risk->id, $course->id, 'student');
        $this->getDataGenerator()->enrol_user($outsidegroup->id, $course->id, 'student');
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $high->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $risk->id]);

        $gradeitem = $this->create_course_grade_item($course->id);
        $this->set_final_grade($gradeitem, $high->id, 90);
        $this->set_final_grade($gradeitem, $risk->id, 10);
        $this->set_final_grade($gradeitem, $outsidegroup->id, 10);

        $this->insert_daily_views($course->id, $high->id, $activity->cmid, 5);
        $this->insert_daily_views($course->id, $risk->id, $activity->cmid, 2);
        // Outside the selected group: must never contribute even though also "risk".
        $this->insert_daily_views($course->id, $outsidegroup->id, $activity->cmid, 100);

        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        $matrix = report::matrix($course, time() - 60, time() + 60, $group->id, 'risk');
        $this->assertFalse($matrix['suppressed']);
        $this->assertSame(1, $matrix['population']);
        $this->assertSame(2, $matrix['metrics'][$activity->cmid]['views']);
    }

    /**
     * Matrix never filters by the viewing teacher's own uservisible.
     *
     * Case: MDL-INT-020.
     */
    public function test_matrix_includes_hidden_activity_data(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'visible' => 0]);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        $this->insert_daily_views($course->id, $student->id, $activity->cmid, 7);

        $matrix = report::matrix($course, time() - 60, time() + 60);
        $this->assertSame(7, $matrix['metrics'][$activity->cmid]['views']);
    }

    /**
     * A population below the k-anonymity floor is suppressed with a true count, no metrics.
     *
     * Case: MDL-INT-021.
     */
    public function test_matrix_suppressed_under_k_anonymity(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $this->insert_daily_views($course->id, $student->id, $activity->cmid, 3);

        $matrix = report::matrix($course, time() - 60, time() + 60);
        $this->assertTrue($matrix['suppressed']);
        $this->assertSame(1, $matrix['population']);
        $this->assertSame([], $matrix['metrics']);
    }

    /**
     * A cm with zero rows in the period never appears in `metrics`.
     */
    public function test_matrix_omits_cm_with_no_rows(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $touched = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $untouched = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        $this->insert_daily_views($course->id, $student->id, $touched->cmid, 4);

        $matrix = report::matrix($course, time() - 60, time() + 60);
        $this->assertArrayHasKey($touched->cmid, $matrix['metrics']);
        $this->assertArrayNotHasKey($untouched->cmid, $matrix['metrics']);
    }

    /**
     * An invalid cohort argument is rejected before any query runs.
     *
     * Case: MDL-INT-017.
     */
    public function test_matrix_rejects_invalid_cohort(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $this->expectException(\moodle_exception::class);
        report::matrix($course, time() - 60, time() + 60, 0, 'bogus');
    }

    /**
     * {@see report::compute_matrix()}'s query groups by (cmid, userid), so `cmid`
     * alone is NOT a unique key across the resultset. `$DB->get_records_sql()` keys its return
     * array by the first selected column and silently drops every row but the last one sharing
     * that key (only a debugging() notice, never a fatal) — on any activity with more than one
     * trackable student, this discarded all but one student's row, corrupting reach/views/seconds
     * for the whole matrix. The fix switched to `get_recordset_sql()`. Asserting the SUMMED/
     * counted values (not just that `metrics` is non-empty) is what would catch a regression: a
     * reintroduced `get_records_sql()` would still produce a non-empty `metrics[$cmid]` entry,
     * just with only one student's contribution instead of all three.
     */
    public function test_matrix_daily_path_keeps_every_student_on_same_activity(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $students = [];
        foreach ([2, 3, 4] as $views) {
            $student = $this->getDataGenerator()->create_user();
            $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
            $this->insert_daily_views($course->id, $student->id, $activity->cmid, $views);
            $students[] = $student;
        }
        set_config('mincohortsize', 3, 'local_datacurso_heatmap');

        $matrix = report::matrix($course, time() - 60, time() + 60);

        $this->assertFalse($matrix['suppressed']);
        $this->assertSame(3, $matrix['population']);
        $this->assertSame(
            3,
            $matrix['metrics'][$activity->cmid]['reach'],
            'All three students must be counted, not just one surviving a first-column key collision.'
        );
        $this->assertSame(
            9,
            $matrix['metrics'][$activity->cmid]['views'],
            'Views must be the SUM across all three students (2 + 3 + 4), not one student\'s value.'
        );
    }

    /**
     * A book's matrix row carries its figures per chapter (total time, students measured, median
     * deepest scroll), and the book's own totals still add every chapter up.
     *
     * Case: MDL-INT-041.
     * Case: MDL-INT-060.
     */
    public function test_matrix_keeps_book_figures_per_chapter(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course();
        $book = $this->getDataGenerator()->create_module('book', ['course' => $course->id]);
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $first = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $second = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $day = intdiv(time(), DAYSECS) * DAYSECS;
        $rows = [
            [$first, $book->cmid, 0, 0, 0, 2],
            [$first, $book->cmid, 11, 120, 80, 0],
            [$first, $book->cmid, 12, 60, 40, 0],
            [$second, $book->cmid, 11, 60, 100, 0],
            [$second, $page->cmid, 0, 30, 50, 1],
        ];
        foreach ($rows as [$student, $cmid, $chapterid, $seconds, $scroll, $views]) {
            $DB->insert_record('local_datacurso_heatmap_daily', (object) [
                'courseid' => $course->id, 'cmid' => $cmid, 'chapterid' => $chapterid, 'userid' => $student->id,
                'day' => $day, 'seconds' => $seconds, 'maxscroll' => $scroll, 'views' => $views,
            ]);
        }

        $metrics = report::matrix($course, time() - 7 * DAYSECS, time() + DAYSECS)['metrics'];

        $this->assertEquals(240, $metrics[$book->cmid]['seconds']);
        $this->assertSame(2, $metrics[$book->cmid]['timereach']);
        $this->assertEquals([
            11 => ['seconds' => 180.0, 'readers' => 2, 'scroll' => 90.0, 'scrollreach' => 2],
            12 => ['seconds' => 60.0, 'readers' => 1, 'scroll' => 40.0, 'scrollreach' => 1],
        ], $metrics[$book->cmid]['chapters']);
        $this->assertArrayNotHasKey('chapters', $metrics[$page->cmid]);
    }

    /**
     * A book's chapter figures follow the map filters: only the period's days, only the selected
     * group's members and only the selected grade level are counted per chapter.
     *
     * Case: MDL-INT-060.
     */
    public function test_book_chapter_figures_follow_period_group_and_grade_level(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $book = $generator->create_module('book', ['course' => $course->id]);
        $high = $generator->create_and_enrol($course, 'student');
        $risk = $generator->create_and_enrol($course, 'student');
        $outsider = $generator->create_and_enrol($course, 'student');
        $group = $generator->create_group(['courseid' => $course->id]);
        $generator->create_group_member(['groupid' => $group->id, 'userid' => $high->id]);
        $generator->create_group_member(['groupid' => $group->id, 'userid' => $risk->id]);
        $gradeitem = $this->create_course_grade_item($course->id);
        $this->set_final_grade($gradeitem, $high->id, 90);
        $this->set_final_grade($gradeitem, $risk->id, 10);
        $this->set_final_grade($gradeitem, $outsider->id, 10);
        $today = intdiv(time(), DAYSECS) * DAYSECS;
        $rows = [
            [$high, 11, 120, 80, $today],
            [$risk, 11, 60, 40, $today],
            [$outsider, 11, 600, 100, $today],
            // Read twenty days ago: outside a one-week period, inside a thirty-day one.
            [$high, 12, 30, 50, $today - 20 * DAYSECS],
        ];
        foreach ($rows as [$student, $chapterid, $seconds, $scroll, $day]) {
            $DB->insert_record('local_datacurso_heatmap_daily', (object) [
                'courseid' => $course->id, 'cmid' => $book->cmid, 'chapterid' => $chapterid, 'userid' => $student->id,
                'day' => $day, 'seconds' => $seconds, 'maxscroll' => $scroll, 'views' => 1,
            ]);
        }
        $end = $today + DAYSECS;
        $chapters = fn(int $start, int $groupid, string $cohort): array =>
            report::matrix($course, $start, $end, $groupid, $cohort)['metrics'][$book->cmid]['chapters'];

        $week = $chapters($end - 7 * DAYSECS, 0, 'all');
        $this->assertSame([11], array_keys($week));
        $this->assertSame(3, $week[11]['readers']);
        $month = $chapters($end - 30 * DAYSECS, 0, 'all');
        $this->assertSame([11, 12], array_keys($month));
        $this->assertSame(1, $month[12]['readers']);

        $ingroup = $chapters($end - 7 * DAYSECS, (int) $group->id, 'all');
        $this->assertSame(2, $ingroup[11]['readers']);
        $this->assertEquals(180.0, $ingroup[11]['seconds']);

        $groupatrisk = $chapters($end - 7 * DAYSECS, (int) $group->id, 'risk');
        $this->assertEquals(['seconds' => 60.0, 'readers' => 1, 'scroll' => 40.0, 'scrollreach' => 1], $groupatrisk[11]);
        $coursehigh = $chapters($end - 7 * DAYSECS, 0, 'high');
        $this->assertEquals(['seconds' => 120.0, 'readers' => 1, 'scroll' => 80.0, 'scrollreach' => 1], $coursehigh[11]);
    }

    /**
     * Insert a pre-aggregated daily row, as {@see \local_datacurso_heatmap\local\aggregator} would
     * have merged it, for the report tests.
     *
     * @param int $courseid Course ID.
     * @param int $userid User ID.
     * @param int $cmid Module ID, or 0 for the course page.
     * @param int $clicks Click count.
     * @param int $seconds Summed seconds.
     * @param int $maxscroll Maximum scroll depth percentage.
     * @param int $day Day boundary; defaults to today (UTC).
     */
    private function insert_daily(
        int $courseid,
        int $userid,
        int $cmid,
        int $clicks,
        int $seconds,
        int $maxscroll,
        int $day = 0
    ): void {
        global $DB;
        $now = time();
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $courseid,
            'cmid' => $cmid,
            'userid' => $userid,
            'day' => $day ?: ($now - ($now % DAYSECS)),
            'clicks' => $clicks,
            'seconds' => $seconds,
            'maxscroll' => $maxscroll,
            'views' => 0,
            'rageclicks' => 0,
            'deadclicks' => 0,
            'timemodified' => $now,
        ]);
    }

    /**
     * Insert a daily row carrying only `views`, for matrix() tests.
     *
     * @param int $courseid Course ID.
     * @param int $userid User ID.
     * @param int $cmid Module ID.
     * @param int $views View count.
     */
    private function insert_daily_views(int $courseid, int $userid, int $cmid, int $views): void {
        global $DB;
        $now = time();
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $courseid,
            'cmid' => $cmid,
            'userid' => $userid,
            'day' => $now - ($now % DAYSECS),
            'clicks' => 0,
            'seconds' => 0,
            'maxscroll' => 0,
            'views' => $views,
            'rageclicks' => 0,
            'deadclicks' => 0,
            'timemodified' => $now,
        ]);
    }

    /**
     * Create a course-level grade item, for cohort-dependent matrix tests.
     *
     * @param int $courseid Course ID.
     * @return \grade_item Course grade item.
     */
    private function create_course_grade_item(int $courseid): \grade_item {
        return \grade_item::fetch_course_item($courseid);
    }

    /**
     * Set one user's final grade on a grade item.
     *
     * @param \grade_item $item Grade item.
     * @param int $userid User ID.
     * @param float $grade Final grade, in the item's 0-100 default range.
     */
    private function set_final_grade(\grade_item $item, int $userid, float $grade): void {
        $item->update_final_grade($userid, $grade, 'test');
    }

    /**
     * Recreate a plugin table from db/install.xml after a test intentionally dropped it.
     *
     * @param string $tablename Table name, without prefix.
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
