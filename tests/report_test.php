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

use local_datacurso_heatmap\local\report;
use local_datacurso_heatmap\local\population;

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
     * Date filters use an exclusive end and reject invalid input.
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
     */
    public function test_reversed_date_filters(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->expectException(\moodle_exception::class);
        report::date_filters('2026-09-02', '2026-09-01');
    }

    /**
     * Groups from another course can never be used as a filter.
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
     * Pre-upgrade fallback: without the daily table, the
     * report must still work by reading raw logs directly, uncached, exactly as it did before the daily table existed.
     */
    public function test_falls_back_to_raw_logs_without_daily_schema(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);

        $dbman = $DB->get_manager();
        $table = new \xmldb_table('local_datacurso_heatmap_daily');
        $this->assertTrue($dbman->table_exists($table));
        $dbman->drop_table($table);

        try {
            // Population.php's own SQL does not touch this plugin's schema, so an unenrolled
            // user's raw events are still counted here: the fallback path never filters by
            // population, matching this method's pre-aggregation behaviour exactly (see the docblock).
            $DB->insert_record('local_datacurso_heatmap_logs', (object) [
                'courseid' => $course->id,
                'userid' => $user->id,
                'cmid' => $activity->cmid,
                'event_type' => 'time',
                'element_selector' => '#module-' . $activity->cmid,
                'value' => 12,
                'timecreated' => time(),
                'eventid' => bin2hex(random_bytes(16)),
            ]);

            $data = report::get_data($course, time() - 60, time() + 60);
            $this->assertCount(1, $data['modules']);
            $this->assertSame(12.0, $data['modules'][0]['seconds']);
        } finally {
            // MySQL/MariaDB DDL implicitly commits, so PHPUnit's per-test transaction rollback
            // cannot undo drop_table(): restore it so later tests in this process are unaffected.
            $this->restore_table_from_install_xml('local_datacurso_heatmap_daily');
        }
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
     */
    public function test_matrix_rejects_invalid_cohort(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $this->expectException(\moodle_exception::class);
        report::matrix($course, time() - 60, time() + 60, 0, 'bogus');
    }

    /**
     * matrix() also falls back to raw logs before the daily table exists, matching get_data()'s own fallback pattern.
     */
    public function test_matrix_falls_back_to_raw_logs_without_daily_schema(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $course->id, 'student');
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');

        $dbman = $DB->get_manager();
        $table = new \xmldb_table('local_datacurso_heatmap_daily');
        $dbman->drop_table($table);
        try {
            $DB->insert_record('local_datacurso_heatmap_logs', (object) [
                'courseid' => $course->id,
                'userid' => $user->id,
                'cmid' => $activity->cmid,
                'event_type' => 'click',
                'element_selector' => '#module-' . $activity->cmid,
                'value' => 1,
                'timecreated' => time(),
                'eventid' => bin2hex(random_bytes(16)),
            ]);
            $matrix = report::matrix($course, time() - 60, time() + 60);
            $this->assertSame(1, $matrix['metrics'][$activity->cmid]['clicks']);
            $this->assertSame(0, $matrix['metrics'][$activity->cmid]['views'], 'no logstore-derived views pre-schema');
        } finally {
            $this->restore_table_from_install_xml('local_datacurso_heatmap_daily');
        }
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
     * Same collapse-bug shape as
     * {@see self::test_matrix_daily_path_keeps_every_student_on_same_activity()}, through the
     * raw-log fallback path ({@see report::compute_matrix_from_raw_logs()}), which had the
     * identical `get_records_sql()`-keyed-by-cmid bug over its own (cmid, userid) grouped query.
     */
    public function test_matrix_raw_log_fallback_keeps_every_student_on_same_activity(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $clickcounts = [1, 2, 3];
        $students = [];
        foreach ($clickcounts as $clicks) {
            $student = $this->getDataGenerator()->create_user();
            $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
            $students[] = [$student, $clicks];
        }
        set_config('mincohortsize', 3, 'local_datacurso_heatmap');

        $dbman = $DB->get_manager();
        $table = new \xmldb_table('local_datacurso_heatmap_daily');
        $dbman->drop_table($table);
        try {
            $records = [];
            $index = 0;
            foreach ($students as [$student, $clicks]) {
                for ($i = 0; $i < $clicks; $i++) {
                    $records[] = (object) [
                        'courseid' => $course->id,
                        'userid' => $student->id,
                        'cmid' => $activity->cmid,
                        'event_type' => 'click',
                        'element_selector' => '#module-' . $activity->cmid,
                        'value' => 1,
                        'timecreated' => time(),
                        'eventid' => sprintf('00000000-0000-4000-8000-%012d', $index++),
                    ];
                }
            }
            $DB->insert_records('local_datacurso_heatmap_logs', $records);

            $matrix = report::matrix($course, time() - 60, time() + 60);

            $this->assertFalse($matrix['suppressed']);
            $this->assertSame(
                3,
                $matrix['metrics'][$activity->cmid]['reach'],
                'All three students must be counted, not just one surviving a first-column key collision.'
            );
            $this->assertSame(
                array_sum($clickcounts),
                $matrix['metrics'][$activity->cmid]['clicks'],
                'Clicks must be the SUM across all three students (1 + 2 + 3), not one student\'s value.'
            );
        } finally {
            $this->restore_table_from_install_xml('local_datacurso_heatmap_daily');
        }
    }

    /**
     * Scale bug: {@see report::compute_matrix_from_raw_logs()} used to bind the whole trackable
     * population in one `userid IN (...)` clause, breaking MSSQL's ~2100-parameter limit and
     * Oracle's 1000-item IN limit on a large course. Enrolling more than 1000 trackable students
     * (only a few of whom have any logged activity) proves the now-chunked query still folds
     * every chunk's contribution into the same accumulator instead of losing the later chunks.
     */
    public function test_matrix_raw_log_fallback_chunks_more_than_a_thousand_trackable_users(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        set_config('mincohortsize', 3, 'local_datacurso_heatmap');

        $dbman = $DB->get_manager();
        $dbman->drop_table(new \xmldb_table('local_datacurso_heatmap_daily'));
        try {
            // Enrol students across three groups of ~350 so trackable population exceeds 1000 and
            // spans multiple 1000-id chunks, but give only the LAST student in the list activity
            // (the chunk most likely to be silently dropped by an off-by-one chunking bug).
            $last = null;
            for ($i = 0; $i < 1001; $i++) {
                $student = $this->getDataGenerator()->create_user();
                $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
                $last = $student;
            }
            $DB->insert_record('local_datacurso_heatmap_logs', (object) [
                'courseid' => $course->id,
                'userid' => $last->id,
                'cmid' => $activity->cmid,
                'event_type' => 'click',
                'element_selector' => '#module-' . $activity->cmid,
                'value' => 1,
                'timecreated' => time(),
                'eventid' => sprintf('00000000-0000-4000-8000-%012d', 1),
            ]);

            $matrix = report::matrix($course, time() - 60, time() + 60);

            $this->assertFalse($matrix['suppressed']);
            $this->assertSame(1001, $matrix['population']);
            $this->assertSame(
                1,
                $matrix['metrics'][$activity->cmid]['clicks'],
                'The last-created student\'s click must survive, regardless of which 1000-id chunk they fall in.'
            );
        } finally {
            $this->restore_table_from_install_xml('local_datacurso_heatmap_daily');
        }
    }

    /**
     * Scale bug: {@see report::compute_matrix_multi_from_raw_logs()} used to bind the union of
     * every active cohort's userids in one `userid IN (...)` clause, same MSSQL/Oracle parameter
     * limits as the single-cohort raw-log path above. Exercised through {@see report::matrix_bundle()}
     * (its only caller) with more than 1000 trackable students.
     */
    public function test_matrix_bundle_raw_log_fallback_chunks_more_than_a_thousand_trackable_users(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        set_config('mincohortsize', 3, 'local_datacurso_heatmap');

        $dbman = $DB->get_manager();
        $dbman->drop_table(new \xmldb_table('local_datacurso_heatmap_daily'));
        try {
            $last = null;
            for ($i = 0; $i < 1001; $i++) {
                $student = $this->getDataGenerator()->create_user();
                $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
                $last = $student;
            }
            $DB->insert_record('local_datacurso_heatmap_logs', (object) [
                'courseid' => $course->id,
                'userid' => $last->id,
                'cmid' => $activity->cmid,
                'event_type' => 'click',
                'element_selector' => '#module-' . $activity->cmid,
                'value' => 1,
                'timecreated' => time(),
                'eventid' => sprintf('00000000-0000-4000-8000-%012d', 2),
            ]);

            $bundle = report::matrix_bundle($course, time() - 60, time() + 60);

            $this->assertSame(1001, $bundle['all']['population']);
            $this->assertSame(
                1,
                $bundle['all']['metrics'][$activity->cmid]['clicks'],
                'The last-created student\'s click must survive the chunked union query.'
            );
        } finally {
            $this->restore_table_from_install_xml('local_datacurso_heatmap_daily');
        }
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
