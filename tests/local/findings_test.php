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
 * Deterministic finding rule tests.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\findings
 */
final class findings_test extends \advanced_testcase {
    /**
     * {@see population::$cache} is a process-lifetime static cache with no per-test invalidation
     * (see the matching note in population_test::setUp()); findings::low_scroll() calls
     * population::trackable_userids() directly, outside any aggregator::run() cycle that would
     * otherwise clear it, so a stale entry from an earlier test can leak in here whenever Moodle's
     * PHPUnit id-reset makes two tests' courses share the same numeric id.
     */
    protected function setUp(): void {
        parent::setUp();
        population::reset_cache();
        report::reset_request_cache();
    }

    /**
     * {@see findings::low_scroll()} ran its own per-(cmid, userid) query directly
     * against the daily table, with the exact same `get_records_sql()`-keyed-by-first-column bug
     * as {@see report::compute_matrix()} (`cmid` is not unique across a resultset grouped by cmid
     * AND userid). On any reading activity (mod_page/mod_book) with more than one trackable
     * student, this silently kept only one student's row, corrupting the median maxscroll depth
     * this finding is based on. The fix switched to `get_recordset_sql()` + `->close()`.
     *
     * Also locks in the accompanying get_string() fix: the lang string's placeholder is a bare
     * `{$a}` (a scalar), and the call site must pass `round($median)` directly, not an object with
     * a `->pct` property — passing an object there would literally print "{$a->pct}%" instead of
     * a number, since Moodle's get_string() does not resolve object property access inside `{$a}`.
     *
     * Case: MDL-INT-026.
     */
    public function test_low_scroll_uses_every_students_maxscroll_for_the_median(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        // Sorted [10, 20, 90]: median is the middle value, 20 -- but ONLY if all three rows
        // survive the query. A first-column key collision would keep just one of these three
        // (cmid is shared across a whole resultset with 3 rows for the SAME cmid), producing a
        // wrong median (whichever single value happened to survive) or, just as tellingly,
        // dropping the eligible-student count below min_cohort_size and suppressing the finding
        // entirely.
        foreach ([10, 20, 90] as $maxscroll) {
            $student = $this->getDataGenerator()->create_user();
            $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
            $this->insert_daily_scroll($course->id, $student->id, $activity->cmid, $maxscroll);
        }
        set_config('mincohortsize', 3, 'local_datacurso_heatmap');

        $findings = findings::compute($course, time() - 60, time() + 60);

        $shallow = array_values(array_filter(
            $findings,
            fn(array $finding): bool => $finding['type'] === findings::TYPE_SHALLOW_READ
        ));
        $this->assertCount(1, $shallow, 'The median (20%) is below the 40% threshold: exactly one finding.');
        $this->assertSame(20.0, $shallow[0]['value'], 'The median must be computed over all three students, not one.');
        $this->assertStringContainsString('20%', $shallow[0]['text']);
        $this->assertStringNotContainsString(
            '{$a',
            $shallow[0]['text'],
            'The rendered text must never leak a literal unresolved placeholder like "{$a->pct}%".'
        );
    }

    /**
     * H31/R38: every rule maps "how far past its own threshold" to the same tiers (info just past,
     * warn at 1.5x, high at 2x). A trend that just reaches 20pp is info, not high.
     *
     * Case: MDL-UNIT-032.
     * Case: MDL-INT-026.
     *
     * @dataProvider trend_severity_provider
     * @param int $reachedafter Students (of 10) who reached the activity in the second range.
     * @param string $expected Expected severity.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('trend_severity_provider')]
    public function test_trend_severity_follows_the_shared_rule(int $reachedafter, string $expected): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('mincohortsize', 2, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $today = intdiv(time(), DAYSECS) * DAYSECS;
        for ($i = 0; $i < 10; $i++) {
            $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
            $days = $i < $reachedafter ? [$today - 10 * DAYSECS, $today] : [$today - 10 * DAYSECS];
            foreach ($days as $day) {
                $DB->insert_record('local_datacurso_heatmap_daily', (object) [
                    'courseid' => $course->id, 'cmid' => $activity->cmid, 'userid' => $student->id,
                    'day' => $day, 'views' => 1, 'timemodified' => time(),
                ]);
            }
        }

        $trend = findings::trend(
            $course,
            ['start' => $today - 11 * DAYSECS, 'end' => $today - 9 * DAYSECS],
            ['start' => $today, 'end' => $today + DAYSECS]
        );

        $this->assertCount(1, $trend);
        $this->assertSame($expected, $trend[0]['severity']);
    }

    /**
     * H08: a trend finding names the two ranges it compares, so it never contradicts a detail panel
     * that shows another period.
     *
     * Case: MDL-UNIT-031.
     * Case: MDL-INT-026.
     */
    public function test_trend_text_names_both_ranges(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('mincohortsize', 2, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $today = intdiv(time(), DAYSECS) * DAYSECS;
        for ($i = 0; $i < 10; $i++) {
            $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
            foreach ($i < 4 ? [$today - 10 * DAYSECS, $today] : [$today - 10 * DAYSECS] as $day) {
                $DB->insert_record('local_datacurso_heatmap_daily', (object) [
                    'courseid' => $course->id, 'cmid' => $activity->cmid, 'userid' => $student->id,
                    'day' => $day, 'views' => 1, 'timemodified' => time(),
                ]);
            }
        }
        $before = ['start' => $today - 11 * DAYSECS, 'end' => $today - 9 * DAYSECS];
        $after = ['start' => $today, 'end' => $today + DAYSECS];

        $trend = findings::trend($course, $before, $after);

        $format = get_string('strftimedateshort', 'langconfig');
        $this->assertStringContainsString(userdate($before['start'], $format), $trend[0]['text']);
        $this->assertStringContainsString(userdate($after['start'], $format), $trend[0]['text']);
        $this->assertStringNotContainsString('two selected ranges', $trend[0]['text']);
    }

    /**
     * Trend severity cases: 100% before, so the drop is 100 - 10 * reached points.
     *
     * @return array
     */
    public static function trend_severity_provider(): array {
        return [
            'just past the 20pp threshold' => [8, 'info'],
            'a 1.5x drop (30pp)' => [7, 'warn'],
            'a 2x drop or more (40pp)' => [6, 'high'],
        ];
    }

    /**
     * The before/after tab counts an activity missing from one period as zero reach, but the trend
     * finding needs at least the minimum group size of students reaching the activity in EACH
     * period: a rise from 1 (or 0) reached students to 7 shows a large delta in the tab and still
     * raises no trend finding, while a rise from 5 to 10 does.
     *
     * Case: MDL-INT-026.
     */
    public function test_trend_needs_the_minimum_group_reached_in_both_periods(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('mincohortsize', 5, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course();
        $fewbefore = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $nonebefore = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $enoughboth = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $today = intdiv(time(), DAYSECS) * DAYSECS;
        $earlier = $today - 10 * DAYSECS;
        for ($i = 0; $i < 10; $i++) {
            $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
            $visits = [];
            if ($i < 1) {
                $visits[] = [$fewbefore->cmid, $earlier];
            }
            if ($i < 7) {
                $visits[] = [$fewbefore->cmid, $today];
                $visits[] = [$nonebefore->cmid, $today];
            }
            if ($i < 5) {
                $visits[] = [$enoughboth->cmid, $earlier];
            }
            $visits[] = [$enoughboth->cmid, $today];
            foreach ($visits as [$cmid, $day]) {
                $DB->insert_record('local_datacurso_heatmap_daily', (object) [
                    'courseid' => $course->id, 'cmid' => $cmid, 'userid' => $student->id,
                    'day' => $day, 'views' => 1, 'timemodified' => time(),
                ]);
            }
        }
        $before = ['start' => $today - 11 * DAYSECS, 'end' => $today - 9 * DAYSECS];
        $after = ['start' => $today, 'end' => $today + DAYSECS];

        $compare = report::compare($course, $before, $after);
        $trend = findings::trend($course, $before, $after);

        $this->assertEqualsWithDelta(60.0, $compare['rows'][$fewbefore->cmid]['deltareachpp'], 0.01);
        $this->assertEqualsWithDelta(70.0, $compare['rows'][$nonebefore->cmid]['deltareachpp'], 0.01);
        $this->assertEqualsWithDelta(50.0, $compare['rows'][$enoughboth->cmid]['deltareachpp'], 0.01);
        $this->assertSame([(int) $enoughboth->cmid], array_map(fn(array $finding): int => (int) $finding['cmid'], $trend));
    }

    /**
     * A high per-student median scroll depth never fires the finding, whether or not the query
     * correctly keeps every student's row -- this is the companion "should stay quiet" case for
     * the collapse-bug regression above.
     *
     * Case: MDL-INT-026.
     */
    public function test_low_scroll_silent_when_median_meets_threshold(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        foreach ([60, 70, 80] as $maxscroll) {
            $student = $this->getDataGenerator()->create_user();
            $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
            $this->insert_daily_scroll($course->id, $student->id, $activity->cmid, $maxscroll);
        }
        set_config('mincohortsize', 3, 'local_datacurso_heatmap');

        $findings = findings::compute($course, time() - 60, time() + 60);

        $shallow = array_filter($findings, fn(array $finding): bool => $finding['type'] === findings::TYPE_SHALLOW_READ);
        $this->assertSame([], array_values($shallow));
    }

    /**
     * amd/src/tracker.js's sample() only ever enqueues a 'scroll' event when
     * `peakdepth > sentdepth` (which starts at 0), so a stored `maxscroll` of exactly 0 can NEVER
     * be a genuine recorded scroll depth -- it is always daily_merge::apply()'s own "no scroll event this
     * day" SQL default. Before the fix, {@see findings::low_scroll()} treated that default as a
     * real 0% reading, so any activity with daily rows from clicks/views but NO actual scroll
     * tracking (the common case for most activity types, or a page browsed too briefly to ever
     * cross the depth>0 threshold) fired a false, often "high"-severity low-scroll finding. This
     * must instead be skipped entirely: no scroll data means the criterion does not apply.
     */
    public function test_low_scroll_skips_activity_with_zero_recorded_scroll_rows(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        foreach (range(1, 3) as $i) {
            $student = $this->getDataGenerator()->create_user();
            $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
            // Every student is active on the activity (a real daily row exists), but none of them
            // ever produced a scroll sample: maxscroll is the aggregator's own "no data" default.
            $this->insert_daily_scroll($course->id, $student->id, $activity->cmid, 0);
        }
        set_config('mincohortsize', 3, 'local_datacurso_heatmap');

        $findings = findings::compute($course, time() - 60, time() + 60);

        $shallow = array_filter($findings, fn(array $finding): bool => $finding['type'] === findings::TYPE_SHALLOW_READ);
        $this->assertSame(
            [],
            array_values($shallow),
            'Zero scroll ROWS (no tracking signal at all) must never be read as a genuine 0% median.'
        );
    }

    /**
     * Companion to {@see self::test_low_scroll_skips_activity_with_zero_recorded_scroll_rows()}:
     * students with no real scroll sample must not count toward the k-anonymity floor either, and
     * must never be folded into the median once enough OTHER students do have real data.
     *
     * Case: MDL-INT-026.
     */
    public function test_low_scroll_ignores_no_data_students_for_both_k_anonymity_and_median(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        set_config('mincohortsize', 3, 'local_datacurso_heatmap');

        // Only 2 students have a real scroll sample -- below the k=3 floor -- even though 3 more
        // students also have daily rows for this cm (with no scroll signal at all). The bug would
        // have counted all 5 rows toward k-anonymity and dragged the median down toward 0.
        foreach ([10, 15] as $maxscroll) {
            $student = $this->getDataGenerator()->create_user();
            $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
            $this->insert_daily_scroll($course->id, $student->id, $activity->cmid, $maxscroll);
        }
        foreach (range(1, 3) as $i) {
            $student = $this->getDataGenerator()->create_user();
            $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
            $this->insert_daily_scroll($course->id, $student->id, $activity->cmid, 0);
        }

        $findings = findings::compute($course, time() - 60, time() + 60);
        $shallow = array_values(array_filter(
            $findings,
            fn(array $finding): bool => $finding['type'] === findings::TYPE_SHALLOW_READ
        ));
        $this->assertSame(
            [],
            $shallow,
            'Only 2 students have real scroll data, below the k=3 floor: no finding, even though 5 daily rows exist.'
        );
    }

    /**
     * Once enough students WITH real data meet k-anonymity, the no-data placeholders from other
     * students on the same cm must be excluded from the median, not just from the k-anonymity
     * count.
     */
    public function test_low_scroll_median_uses_only_students_with_real_scroll_data(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        set_config('mincohortsize', 3, 'local_datacurso_heatmap');

        // 3 students with real, low scroll data (median 20) meet k=3 on their own; 2 more students
        // have a daily row for this cm but no scroll signal at all (maxscroll 0, no-data default).
        foreach ([10, 20, 90] as $maxscroll) {
            $student = $this->getDataGenerator()->create_user();
            $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
            $this->insert_daily_scroll($course->id, $student->id, $activity->cmid, $maxscroll);
        }
        foreach (range(1, 2) as $i) {
            $student = $this->getDataGenerator()->create_user();
            $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
            $this->insert_daily_scroll($course->id, $student->id, $activity->cmid, 0);
        }

        $findings = findings::compute($course, time() - 60, time() + 60);
        $shallow = array_values(array_filter(
            $findings,
            fn(array $finding): bool => $finding['type'] === findings::TYPE_SHALLOW_READ
        ));
        $this->assertCount(1, $shallow);
        $this->assertSame(
            20.0,
            $shallow[0]['value'],
            'The median must be computed over the 3 real data points only (10, 20, 90 -> 20), ' .
            'never dragged down by the 2 no-data placeholders.'
        );
    }

    /**
     * {@see findings::cohort_gap()} used to format `riskavg`/`highavg` with the bare core
     * `format_time()`, which returns the string "now" for a duration of 0 seconds (it is meant for
     * an elapsed-since-an-instant lag, not a genuine zero-length duration) -- so a cohort whose
     * average time-on-task genuinely rounds to zero produced nonsensical wording like "…versus now
     * for at-risk students". This seeds a real cohort gap (5 high-grade students averaging 300s, 5
     * at-risk students averaging exactly 0s -- present via a click so they still count toward
     * reach, per the same reach/frustrationreach distinction fixed elsewhere) and
     * asserts the rendered message uses `local_datacurso_heatmap\local\report::format_duration()`'s
     * explicit zero-duration string, never the word "now".
     *
     * Case: MDL-INT-026.
     */
    public function test_cohort_gap_zero_second_average_never_reads_as_now(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        set_config('mincohortsize', 5, 'local_datacurso_heatmap');

        $courseitem = \grade_item::fetch_course_item($course->id);
        foreach (range(1, 5) as $i) {
            $student = $this->getDataGenerator()->create_user();
            $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
            $courseitem->update_final_grade($student->id, 95, 'test');
            $this->insert_daily_seconds($course->id, $student->id, $activity->cmid, 300);
        }
        foreach (range(1, 5) as $i) {
            $student = $this->getDataGenerator()->create_user();
            $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
            $courseitem->update_final_grade($student->id, 10, 'test');
            $this->insert_daily_seconds($course->id, $student->id, $activity->cmid, 0);
        }

        $findings = findings::compute($course, time() - 3600, time() + 3600);
        $gaps = array_values(array_filter(
            $findings,
            fn(array $finding): bool => $finding['type'] === findings::TYPE_COHORT_GAP
        ));
        $this->assertCount(1, $gaps);
        $this->assertSame($activity->cmid, $gaps[0]['cmid']);
        $this->assertStringNotContainsString(
            'now',
            $gaps[0]['text'],
            'A zero-second average must render as an explicit zero duration, never as "now".'
        );
        $this->assertStringContainsString(get_string('duration:zero', 'local_datacurso_heatmap'), $gaps[0]['text']);
    }

    /**
     * Tech debt fix: {@see findings::section_drop()} must include a real `sectionid` in its
     * struct (never resolved downstream by regex-matching the localized `text`), and its `cmid`
     * must be 0 (the plugin's own "not tied to a single activity" convention,
     * db/install.xml's local_datacurso_heatmap_interventions.cmid), never null -- a section-level
     * finding is not "no target", it just has no SINGLE-cm target.
     *
     * One activity in section 1: the student reached it in the prior (yesterday) window but not
     * at all in the current (today) window, a 100pp drop, well past SECTION_DROP_PP (40).
     *
     * Case: MDL-INT-026.
     * Case: MDL-UNIT-031.
     */
    public function test_section_drop_carries_sectionid_and_cmid_zero(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['format' => 'topics', 'numsections' => 2]);
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'section' => 1]);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');

        $now = time();
        $today = $now - ($now % DAYSECS);
        // Prior period (yesterday): the student reached the section's only activity (reach 100%).
        $this->insert_daily_row($course->id, $student->id, $activity->cmid, $today - DAYSECS, 1);
        // Current period (today): a real row exists but with zero reach (0%), not simply absent --
        // {@see findings::section_reach_pct()} treats "no row at all" as null/unavailable rather
        // than a genuine 0%, so the drop must be expressed this way to actually fire.
        $this->insert_daily_row($course->id, $student->id, $activity->cmid, $today, 0);

        $findings = findings::compute($course, $today, $today + DAYSECS);
        $drops = array_values(array_filter(
            $findings,
            fn(array $finding): bool => $finding['type'] === findings::TYPE_SECTION_DROP
        ));

        $this->assertCount(1, $drops);
        $this->assertSame(
            0,
            $drops[0]['cmid'],
            'A section-level finding is not tied to a single activity: cmid must be 0, never null.'
        );
        // Fix (this test was RED): course_map::build()'s own `sections` list includes section 0
        // (the "General"/topic-0 section), so with the activity in section NUMBER 1, its section
        // is at array index 1, not 0 -- asserting against index 0 compared the wrong section's id.
        // Look the section up by which one actually contains the activity, rather than assume an
        // index.
        $sections = course_map::build($course)['sections'];
        $targetsection = null;
        foreach ($sections as $section) {
            foreach ($section['children'] as $child) {
                if (($child['cmid'] ?? null) === (int) $activity->cmid) {
                    $targetsection = $section;
                    break 2;
                }
            }
        }
        $this->assertNotNull($targetsection, 'The activity must belong to one of the exported sections.');
        $this->assertSame((int) $targetsection['id'], $drops[0]['sectionid']);
    }

    /**
     * Insert a daily row for {@see self::test_section_drop_carries_sectionid_and_cmid_zero()}: a
     * `$views` of 1 gives the row a real reach (views > 0), 0 gives it zero reach without the row
     * being absent entirely.
     *
     * @param int $courseid Course id.
     * @param int $userid User id.
     * @param int $cmid Course module id.
     * @param int $day Midnight UTC of the day.
     * @param int $views View count.
     */
    private function insert_daily_row(int $courseid, int $userid, int $cmid, int $day, int $views): void {
        global $DB;
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $courseid,
            'cmid' => $cmid,
            'userid' => $userid,
            'day' => $day,
            'clicks' => 0,
            'seconds' => 0,
            'maxscroll' => 0,
            'views' => $views,
            'rageclicks' => 0,
            'deadclicks' => 0,
            'timemodified' => time(),
        ]);
    }

    /**
     * Insert a daily row carrying `seconds` and a real click (so the student still counts toward
     * `reach` even when seconds is exactly 0), for {@see findings::cohort_gap()} tests.
     *
     * @param int $courseid Course ID.
     * @param int $userid User ID.
     * @param int $cmid Module ID.
     * @param int $seconds Total active-time seconds for this student on this cm.
     */
    private function insert_daily_seconds(int $courseid, int $userid, int $cmid, int $seconds): void {
        global $DB;
        $now = time();
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $courseid,
            'cmid' => $cmid,
            'userid' => $userid,
            'day' => $now - ($now % DAYSECS),
            'clicks' => 1,
            'seconds' => $seconds,
            'maxscroll' => 0,
            'views' => 0,
            'rageclicks' => 0,
            'deadclicks' => 0,
            'timemodified' => $now,
        ]);
    }

    /**
     * Insert a daily row carrying only `maxscroll`, for {@see findings::low_scroll()} tests.
     *
     * @param int $courseid Course ID.
     * @param int $userid User ID.
     * @param int $cmid Module ID.
     * @param int $maxscroll Maximum scroll depth percentage for this student on this cm.
     */
    private function insert_daily_scroll(int $courseid, int $userid, int $cmid, int $maxscroll): void {
        global $DB;
        $now = time();
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $courseid,
            'cmid' => $cmid,
            'userid' => $userid,
            'day' => $now - ($now % DAYSECS),
            'clicks' => 0,
            'seconds' => 0,
            'maxscroll' => $maxscroll,
            'views' => 0,
            'rageclicks' => 0,
            'deadclicks' => 0,
            'timemodified' => $now,
        ]);
    }

    /**
     * The High Frustration rule has existed, dormant -- it reads
     * `metrics[cmid]['frustration']`, which folds `daily.rageclicks + daily.deadclicks`
     * ({@see report::fold_matrix_rows()}), but those two columns were always merged as a hardcoded
     * 0 by {@see daily_merge::apply()}, so the rule could never fire on
     * real data. This end-to-end test seeds RAW rageclick events (not the daily table directly,
     * unlike {@see self::insert_daily_scroll()}) and runs the real aggregator, proving the whole
     * chain now works: raw log -> aggregator::stage_raw() -> daily.rageclicks -> this finding.
     *
     * Case: MDL-INT-026.
     */
    public function test_high_frustration_fires_once_aggregated_from_raw_events(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        set_config('mincohortsize', 5, 'local_datacurso_heatmap');

        $old = time() - 400;
        foreach (range(1, 5) as $i) {
            $student = $this->getDataGenerator()->create_user();
            $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
            // A real click so this student counts toward "reach" (fold_matrix_rows() only counts
            // views/seconds/clicks, never rage/dead alone, toward reach) plus 3 rage-clicks: 5
            // students x 3 = 15 total rage events over reach=5 -> average exactly 3.0, meeting
            // findings::HIGH_FRUSTRATION_AVG's "at least" threshold.
            $this->insert_raw_logs($course->id, $student->id, $activity->cmid, 'time', 1, [$old]);
            $this->insert_raw_logs($course->id, $student->id, $activity->cmid, 'rageclick', 5, [$old, $old, $old]);
        }

        $this->assertTrue(\local_datacurso_heatmap\local\aggregator::run(time() + 5));

        $findings = findings::compute($course, time() - 3600, time() + 3600);
        $high = array_values(array_filter(
            $findings,
            fn(array $finding): bool => $finding['type'] === findings::TYPE_HIGH_FRUSTRATION
        ));
        $this->assertCount(1, $high, 'Now that daily.rageclicks is really populated, the rule must fire.');
        $this->assertSame($activity->cmid, $high[0]['cmid']);
        $this->assertSame(3.0, $high[0]['value']);
    }

    /**
     * Regression:
     * {@see report::fold_matrix_rows()}'s `reach` counter only counts views/seconds/clicks, never
     * rage/dead-click alone, so a student whose ONLY signal on an activity is frustration was
     * silently dropped from the denominator — understating "contributing students" and skewing
     * the average up. Six students rage-click 3 times each here (18 total events); five of them
     * also register one ordinary click, but the sixth does NOT. The correct "contributing
     * students" count is 6 ( — High Frustration: "per active student" /
     * "contributing students" — a frustration-only student still contributed), giving an average
     * of exactly 18/6 = 3.0. The pre-fix code divided by the old `reach` (only the 5 clicking
     * students), giving 18/5 = 3.6 instead — both cross HIGH_FRUSTRATION_AVG's threshold, so this
     * assertion is on the exact averaged value, not merely whether the finding fires, to catch the
     * regression precisely.
     *
     * Case: MDL-INT-026.
     */
    public function test_high_frustration_denominator_counts_frustration_only_students(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        set_config('mincohortsize', 5, 'local_datacurso_heatmap');

        $old = time() - 400;
        foreach (range(1, 5) as $i) {
            $student = $this->getDataGenerator()->create_user();
            $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
            $this->insert_raw_logs($course->id, $student->id, $activity->cmid, 'time', 1, [$old]);
            $this->insert_raw_logs($course->id, $student->id, $activity->cmid, 'rageclick', 5, [$old, $old, $old]);
        }
        // Sixth student: frustration-only, no click/view/seconds signal at all.
        $frustrationonly = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($frustrationonly->id, $course->id, 'student');
        $this->insert_raw_logs($course->id, $frustrationonly->id, $activity->cmid, 'rageclick', 5, [$old, $old, $old]);

        $this->assertTrue(\local_datacurso_heatmap\local\aggregator::run(time() + 5));

        $findings = findings::compute($course, time() - 3600, time() + 3600);
        $high = array_values(array_filter(
            $findings,
            fn(array $finding): bool => $finding['type'] === findings::TYPE_HIGH_FRUSTRATION
        ));
        $this->assertCount(1, $high);
        $this->assertSame($activity->cmid, $high[0]['cmid']);
        $this->assertSame(
            3.0,
            $high[0]['value'],
            'Denominator must be 6 contributing students (18/6=3.0), not 5 clicking-only students (18/5=3.6).'
        );
    }

    /**
     * Raw log rows for {@see self::test_high_frustration_fires_once_aggregated_from_raw_events()}.
     *
     * @param int $courseid Course id.
     * @param int $userid User id.
     * @param int $cmid Course module id.
     * @param string $eventtype Raw event type.
     * @param float $value Event value.
     * @param array $timestamps Event timestamps, one row each.
     */
    private function insert_raw_logs(
        int $courseid,
        int $userid,
        int $cmid,
        string $eventtype,
        float $value,
        array $timestamps
    ): void {
        global $DB;
        static $sequence = 0;
        $records = [];
        foreach ($timestamps as $timestamp) {
            $sequence++;
            $records[] = (object) [
                'courseid' => $courseid,
                'userid' => $userid,
                'cmid' => $cmid,
                'visitid' => sprintf('00000000-0000-4000-8000-%012d', $sequence),
                'lastseq' => 1,
                'seconds' => $eventtype === 'time' ? $value : 0,
                'maxscroll' => $eventtype === 'scroll' ? (int) $value : 0,
                'rageclicks' => $eventtype === 'rageclick' ? 1 : 0,
                'deadclicks' => $eventtype === 'deadclick' ? 1 : 0,
                'timecreated' => $timestamp,
                'timemodified' => $timestamp,
            ];
        }
        $DB->insert_records('local_datacurso_heatmap_logs', $records);
    }
}
