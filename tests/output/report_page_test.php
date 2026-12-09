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

namespace local_datacurso_heatmap\output;

use local_datacurso_heatmap\local\population;
use local_datacurso_heatmap\local\report;

/**
 * Report page export tests: finding/trend card activity names,
 * the "average time per student" tiempo metric, and hiding untrackable-empty sections.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\output\report_page
 */
final class report_page_test extends \advanced_testcase {
    /**
     * {@see population::$cache} is a process-lifetime static cache with no per-test invalidation
     * (see the matching note in population_test::setUp()); export_for_template() calls
     * report::matrix() -> population::trackable_userids() directly.
     *
     * Bugfix: {@see report::$matrixcache} is the SAME kind of process-
     * lifetime static, already reset in report_test::setUp() and findings_test::setUp() but
     * missed here. Moodle's resetAfterTest() rolls back the DB (course ids get reused across
     * tests in this same process), so a stale matrix() entry from an earlier test in this file
     * can collide on the exact same cache key (course id, start, end, groupid, cohort,
     * aggrevision) and leak its result -- e.g. a subsequent test getting back a cached
     * "no data" struct even though it just inserted a real row. See classes/local/report.php's
     * own docblock on reset_request_cache(): "call this wherever population::reset_cache() is
     * already called in tests".
     */
    protected function setUp(): void {
        parent::setUp();
        population::reset_cache();
        report::reset_request_cache();
    }

    /**
     * Minimal $extra a real view.php would supply, enough for export_for_template() not to warn.
     *
     * @param int $start Window start timestamp.
     * @param int $end Window end timestamp.
     */
    private function base_extra(int $start, int $end): array {
        return [
            'start' => $start,
            'end' => $end,
            'rawfindings' => [],
            'rawtrendfindings' => [],
            'rawcalendar' => null,
            'rawcompare' => null,
        ];
    }

    /**
     * One finding struct, matching {@see \local_datacurso_heatmap\local\findings::build()}'s shape.
     *
     * @param string $type Finding type.
     * @param int|null $cmid Course module id, null for a course-level finding.
     * @param string $text Finding text.
     * @param int|null $sectionid Section id, or null.
     */
    private function finding(string $type, ?int $cmid, string $text, ?int $sectionid = null): array {
        return [
            'type' => $type,
            'ruleversion' => 1,
            'cmid' => $cmid,
            'cohort' => null,
            'metric' => 'alcance',
            'value' => 20.0,
            'baseline' => 100.0,
            'severity' => 'warn',
            'suggestedcauses' => ['notpromoted', 'duedatefar'],
            'text' => $text,
            'sectionid' => $sectionid,
        ];
    }

    /**
     * two findings of the same type with similar values were visually
     * indistinguishable cards -- nothing in the exported context named which activity either one
     * was about. Every finding/trend card with a `cmid` must now carry its own resolved name.
     *
     * Case: MDL-UNIT-031.
     */
    public function test_findings_and_trend_findings_carry_a_resolved_activity_name(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $pagea = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'name' => 'Page A']);
        $pageb = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'name' => 'Page B']);

        $extra = $this->base_extra(time() - 60, time() + 60);
        $extra['rawfindings'] = [
            $this->finding('coldactivity', (int) $pagea->cmid, 'Low recent activity: 2 views, 20% of the course median (10.0).'),
            $this->finding('coldactivity', (int) $pageb->cmid, 'Low recent activity: 4 views, 17% of the course median (23.0).'),
        ];
        $extra['rawtrendfindings'] = [
            $this->finding(
                'trend',
                (int) $pagea->cmid,
                'Reach dropped 24 percentage points, from 60% to 36%, between the two selected ranges.',
            ),
        ];

        $page = new report_page($course, 'alcance', 'all', 0, $extra);
        $context = $page->export_for_template($this->get_renderer());

        $this->assertCount(2, $context['findings']);
        $this->assertSame('Page A', $context['findings'][0]['name']);
        $this->assertTrue($context['findings'][0]['hasname']);
        $this->assertSame('Page B', $context['findings'][1]['name']);
        $this->assertNotSame(
            $context['findings'][0]['name'],
            $context['findings'][1]['name'],
            'Two findings about different activities must never resolve to the same (or no) name.'
        );

        $this->assertCount(1, $context['trendfindings']);
        $this->assertSame('Page A', $context['trendfindings'][0]['name']);
        $this->assertTrue($context['trendfindings'][0]['hasname']);
    }

    /**
     * A finding with no `cmid` (e.g. a section-wide or course-wide finding) has no cm to resolve a
     * name from; the export must say so explicitly (`hasname` false) rather than guess.
     */
    public function test_finding_without_cmid_has_no_name(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();

        $extra = $this->base_extra(time() - 60, time() + 60);
        $extra['rawfindings'] = [$this->finding('sectiondrop', null, '"Week 1" dropped 40 percentage points of reach.')];

        $page = new report_page($course, 'alcance', 'all', 0, $extra);
        $context = $page->export_for_template($this->get_renderer());

        $this->assertFalse($context['findings'][0]['hasname']);
        $this->assertNull($context['findings'][0]['name']);
    }

    /**
     * Tech debt fix: a section-drop finding carries `cmid` => 0 (not tied to a single activity,
     * {@see \local_datacurso_heatmap\local\findings::build()}'s own convention) and its own
     * `sectionid`. The export must resolve its target from that `sectionid` directly (never a
     * regex over `text`), must NOT show the course page name (that cmid-0 name is reserved for a
     * real course-page finding), and must NOT expose it as `hascmid` (its cmid is not a real
     * per-activity target, the section is).
     *
     * Case: MDL-UNIT-031.
     */
    public function test_section_drop_finding_resolves_its_target_from_sectionid_not_cmid(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();

        $extra = $this->base_extra(time() - 60, time() + 60);
        $extra['rawfindings'] = [
            $this->finding('sectiondrop', 0, '"Week 1" dropped 40 percentage points of reach.', 42),
        ];

        $page = new report_page($course, 'alcance', 'all', 0, $extra);
        $context = $page->export_for_template($this->get_renderer());

        $finding = $context['findings'][0];
        $this->assertFalse($finding['hasname']);
        $this->assertNull($finding['name']);
        $this->assertFalse($finding['hascmid'], 'cmid 0 on a section-level finding is not a real per-activity target.');
        $this->assertNull($finding['cmid']);
        $this->assertTrue($finding['hassectionid']);
        $this->assertSame(42, $finding['sectionid']);
        $this->assertTrue($finding['hastarget']);
    }

    /**
     * the causes DATA contract the template renders from. `hascauses` must be true and
     * `causes` must be a non-empty list of resolved, localized strings (never empty, never the raw
     * cause ids) whenever the underlying finding carries `suggestedcauses`.
     *
     * Case: MDL-UNIT-031.
     */
    public function test_finding_causes_are_resolved_and_non_empty(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);

        $extra = $this->base_extra(time() - 60, time() + 60);
        $extra['rawfindings'] = [$this->finding('coldactivity', (int) $activity->cmid, 'Low recent activity.')];

        $page = new report_page($course, 'alcance', 'all', 0, $extra);
        $context = $page->export_for_template($this->get_renderer());

        $finding = $context['findings'][0];
        $this->assertTrue($finding['hascauses']);
        $this->assertNotEmpty($finding['causes'], 'The resolved causes list must not be empty.');
        $this->assertCount(2, $finding['causes']);
        foreach ($finding['causes'] as $cause) {
            $this->assertIsString($cause);
            $this->assertNotSame('', trim($cause));
        }
    }

    /**
     * `tiempo` previously displayed the raw class-wide TOTAL seconds (which grows with
     * class size and is not meaningful on its own), instead of the average per contributing
     * student. 6 students, 2 of them touching the same activity for 40s
     * and 60s: the total is 100s, but the average per student (reach=2) is 50s.
     *
     * Case: MDL-INT-020.
     */
    public function test_tiempo_metric_shows_average_seconds_per_student_not_the_total(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $studenta = $this->getDataGenerator()->create_user();
        $studentb = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($studenta->id, $course->id, 'student');
        $this->getDataGenerator()->enrol_user($studentb->id, $course->id, 'student');
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');

        $now = time();
        foreach ([[$studenta, 40], [$studentb, 60]] as [$student, $seconds]) {
            $DB->insert_record('local_datacurso_heatmap_daily', (object) [
                'courseid' => $course->id,
                'cmid' => $activity->cmid,
                'userid' => $student->id,
                'day' => $now - ($now % DAYSECS),
                'clicks' => 0,
                'seconds' => $seconds,
                'maxscroll' => 0,
                'views' => 0,
                'rageclicks' => 0,
                'deadclicks' => 0,
                'timemodified' => $now,
            ]);
        }

        $extra = $this->base_extra($now - 60, $now + 60);
        $page = new report_page($course, 'tiempo', 'all', 0, $extra);
        $context = $page->export_for_template($this->get_renderer());

        $cm = $context['sections'][0]['children'][0];
        $tiempo = array_values(array_filter($cm['metrics'], fn(array $metric): bool => $metric['name'] === 'tiempo'))[0];

        // Average = (40 + 60) / 2 students = 50s = "50 secs", never format_time(100) ("1 min").
        $this->assertSame(50.0, $tiempo['value']);
        $this->assertStringContainsString('50', $tiempo['display']);
        $this->assertStringNotContainsString('1 min', $tiempo['display']);
    }

    /**
     * an empty section (or one holding only non-trackable cms, e.g. a label with no
     * view page) rendered as a visually empty block with no signal for the teacher. It must be
     * hidden entirely; a section with a real trackable activity must still appear.
     *
     * Case: MDL-INT-055.
     */
    public function test_untrackable_empty_sections_are_hidden_from_the_map(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['format' => 'topics', 'numsections' => 3]);
        $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'section' => 1]);
        // Section 2 is deliberately left with no course modules at all.

        $extra = $this->base_extra(time() - 60, time() + 60);
        $page = new report_page($course, 'alcance', 'all', 0, $extra);
        $context = $page->export_for_template($this->get_renderer());

        $sectionnums = array_map(fn(array $section): int => $section['num'], $context['sections']);
        $this->assertContains(1, $sectionnums, 'The section with a real activity must still appear.');
        $this->assertNotContains(2, $sectionnums, 'A section with zero trackable activities must be hidden entirely.');
    }

    /**
     * A section holding only a non-trackable cm (a label has no view page) is hidden too.
     *
     * Case: MDL-INT-055.
     */
    public function test_section_with_only_a_label_is_hidden(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['format' => 'topics', 'numsections' => 2]);
        $this->getDataGenerator()->create_module('label', ['course' => $course->id, 'section' => 1]);

        $extra = $this->base_extra(time() - 60, time() + 60);
        $page = new report_page($course, 'alcance', 'all', 0, $extra);
        $context = $page->export_for_template($this->get_renderer());

        $sectionnums = array_map(fn(array $section): int => $section['num'], $context['sections']);
        $this->assertNotContains(
            1,
            $sectionnums,
            'A section with only a non-trackable cm (no view page) carries no heat signal and must be hidden.'
        );
    }

    /**
     * Unification round: every cm metric entry must carry a discrete
     * `levelbucket` (1-6, the SAME shared 6-step palette the calendar uses, bucket 1 an exact
     * zero) alongside the existing continuous `level`, and the legend must expose exactly 6
     * swatches with no gap or overlap.
     *
     * Case: MDL-UNIT-025.
     */
    public function test_metrics_carry_a_discrete_level_bucket_and_legend_has_six_swatches(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        // Fix (this test was RED): a cm with NO data at all is a `nodata` metric entry
        // ({@see \local_datacurso_heatmap\output\report_page::export_cm()}'s own early-return
        // branch), whose `levelbucket` is a deliberate 0 placeholder that templates/map_cm.mustache
        // and amd/src/map.js both explicitly skip rendering (`data-bucket` is only ever set
        // `{{^currentnodata}}`) -- 0 is correct there, never a real 1-6 bucket. This test's own
        // intent (every metric carries a discrete 1-6 bucket) only actually applies to a cm WITH
        // data, so it needs a real trackable student and a real daily row, not an empty course.
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        $now = time();
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $course->id,
            'cmid' => $activity->cmid,
            'userid' => $student->id,
            'day' => $now - ($now % DAYSECS),
            'clicks' => 0,
            'seconds' => 30,
            'maxscroll' => 40,
            'views' => 1,
            'rageclicks' => 0,
            'deadclicks' => 0,
            'timemodified' => $now,
        ]);

        $extra = $this->base_extra($now - 60, $now + 60);
        $page = new report_page($course, 'alcance', 'all', 0, $extra);
        $context = $page->export_for_template($this->get_renderer());

        $cm = $context['sections'][0]['children'][0];
        $this->assertFalse($cm['currentnodata'], 'This cm has real data; it must not be the nodata placeholder case.');
        foreach ($cm['metrics'] as $metric) {
            $this->assertArrayHasKey('levelbucket', $metric);
            $this->assertFalse($metric['nodata']);
            $this->assertGreaterThanOrEqual(1, $metric['levelbucket']);
            $this->assertLessThanOrEqual(6, $metric['levelbucket']);
        }
        $this->assertArrayHasKey('currentlevelbucket', $cm);

        $this->assertCount(6, $context['legendswatches']);
        $this->assertSame([1, 2, 3, 4, 5, 6], array_column($context['legendswatches'], 'bucket'));
        foreach ($context['legendswatches'] as $swatch) {
            $this->assertNotSame('', trim($swatch['rangelabel']));
        }
    }

    /**
     * A cm with no data at all still gets a coherent detail payload (0%
     * reach, everyone counted as "not yet opened", no average time/frustration text), and no grade
     * item means the cohort comparison is explicitly marked hidden rather than silently absent.
     *
     * Case: MDL-UNIT-028.
     * Case: MDL-INT-017.
     */
    public function test_detail_payload_for_a_cm_with_no_data_and_no_grade_item(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        // Fix (this test was RED): a single enrolled student is a real, nonzero population, but it
        // is below the DEFAULT k-anonymity floor (config::DEFAULT_MIN_COHORT_SIZE, 5) -- unlike
        // every other test in this file, this one enrols a student at all, so its whole-course
        // matrix() came back `suppressed => true` (population 0 is a DIFFERENT, unsuppressed case,
        // {@see \local_datacurso_heatmap\local\report::compute_matrix()}'s own `!$trackable` branch)
        // and `sections` was empty, making `$context['sections'][0]` a fatal null-array access.
        // Same k-floor override every other test with a real student already uses.
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');

        $extra = $this->base_extra(time() - 60, time() + 60);
        $page = new report_page($course, 'alcance', 'all', 0, $extra);
        $context = $page->export_for_template($this->get_renderer());

        $cm = $context['sections'][0]['children'][0];
        $detail = $cm['detail'];
        $this->assertStringContainsString('0%', $detail['reachtext']);
        $this->assertFalse($detail['hasavgtimetext']);
        $this->assertNull($detail['avgtimetext']);
        $this->assertTrue($detail['hasnotyettext'], 'Every trackable student has "not opened yet" when there is no data.');
        $this->assertFalse($detail['hasfrustrationtext']);
        $this->assertFalse($detail['hascohorttext']);
        $this->assertTrue(
            $detail['hascohorthiddentext'],
            'With no course grade item, the cohort comparison must say why it is missing, not just be absent.'
        );
        // Without a course total there are no levels to compare: never blame privacy.
        $this->assertSame(get_string('detail:cohortnototal', 'local_datacurso_heatmap'), $detail['cohorthiddentext']);
        $this->assertStringNotContainsString('privacy', $detail['cohorthiddentext']);
        $this->assertFalse($detail['hastrendtext'], 'No data in either period, so there must be no trend text.');
        $this->assertSame([], $detail['findings']);
        $this->assertFalse($detail['hasfindings']);
    }

    /**
     * The detail panel's trend must use the locale's decimal separator ("33,3"), like every other
     * number on the page, never a hard-coded dot ("33.3").
     *
     * Case: MDL-UNIT-028.
     */
    public function test_detail_trend_uses_the_locale_decimal_separator(): void {
        global $CFG;
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->get_mocked_string_manager()->mock_string('decsep', 'langconfig', ',');
        global $DB;
        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course();
        $cmid = (int) $this->getDataGenerator()->create_module('page', ['course' => $course->id])->cmid;
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        $students = [];
        for ($i = 0; $i < 3; $i++) {
            $students[] = $this->getDataGenerator()->create_user();
            $this->getDataGenerator()->enrol_user(end($students)->id, $course->id, 'student');
        }
        // One student of three opened the page in the map period, nobody before (the period before
        // has data on another page, so there is something to compare with): +33.3 points.
        $other = (int) $this->getDataGenerator()->create_module('page', ['course' => $course->id])->cmid;
        $utcday = (int) (floor(time() / DAYSECS) * DAYSECS);
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $course->id, 'cmid' => $cmid, 'userid' => $students[0]->id, 'day' => $utcday - 3 * DAYSECS,
            'seconds' => 0, 'maxscroll' => 0, 'views' => 1, 'rageclicks' => 0, 'deadclicks' => 0, 'timemodified' => time(),
        ]);
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $course->id, 'cmid' => $other, 'userid' => $students[1]->id, 'day' => $utcday - 13 * DAYSECS,
            'seconds' => 0, 'maxscroll' => 0, 'views' => 1, 'rageclicks' => 0, 'deadclicks' => 0, 'timemodified' => time(),
        ]);
        $today = new \DateTimeImmutable('today', \core_date::get_user_timezone_object());
        $extra = $this->base_extra($today->modify('-9 days')->getTimestamp(), $today->modify('+1 day')->getTimestamp());
        $page = new report_page($course, 'alcance', 'all', 0, $extra);
        try {
            $context = $page->export_for_template($this->get_renderer());
        } finally {
            // The mocked string manager is a process-wide singleton: restore the real one so the
            // comma separator never leaks into later tests.
            unset($CFG->config_php_settings['customstringmanager']);
            get_string_manager(true);
        }

        $detail = $context['sections'][0]['children'][0]['detail'];
        $this->assertTrue($detail['hastrendtext']);
        $this->assertStringContainsString('33,3', $detail['trendtext']);
        $this->assertStringNotContainsString('33.3', $detail['trendtext']);
    }

    /**
     * Build a course with one page, three high-grade and two at-risk students who all opened it,
     * each group with the given active seconds, and return that page's detail panel as the
     * report exports it.
     *
     * @param float $highseconds Active seconds of each high-grade student.
     * @param float $riskseconds Active seconds of each at-risk student.
     * @param int $mincohortsize Minimum group size.
     * @return array The detail payload.
     */
    private function detail_with_grade_groups(float $highseconds, float $riskseconds, int $mincohortsize = 1): array {
        global $DB;
        set_config('mincohortsize', $mincohortsize, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course();
        $cmid = (int) $this->getDataGenerator()->create_module('page', ['course' => $course->id])->cmid;
        $courseitem = \grade_item::fetch_course_item($course->id);
        $day = (int) (floor(time() / DAYSECS) * DAYSECS);
        foreach ([[3, 90.0, $highseconds], [2, 30.0, $riskseconds]] as [$count, $grade, $seconds]) {
            for ($i = 0; $i < $count; $i++) {
                $student = $this->getDataGenerator()->create_user();
                $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
                $courseitem->update_final_grade($student->id, $grade, 'test');
                $DB->insert_record('local_datacurso_heatmap_daily', (object) [
                    'courseid' => $course->id, 'cmid' => $cmid, 'userid' => $student->id, 'day' => $day,
                    'seconds' => $seconds, 'maxscroll' => 0, 'views' => 1, 'rageclicks' => 0, 'deadclicks' => 0,
                    'timemodified' => time(),
                ]);
            }
        }
        population::reset_cache();
        report::reset_request_cache();
        $page = new report_page($course, 'alcance', 'all', 0, $this->base_extra(time() - 60, time() + 60));
        $context = $page->export_for_template($this->get_renderer());
        $cms = $context['sections'][0]['children'];
        return current(array_filter($cms, fn(array $cm): bool => $cm['cmid'] === $cmid))['detail'];
    }

    /**
     * With a course total and a grade level under the minimum group size, the comparison is still
     * hidden to protect privacy.
     *
     * Case: MDL-UNIT-028.
     */
    public function test_grade_comparison_is_hidden_for_privacy_when_a_level_is_small(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $detail = $this->detail_with_grade_groups(60.0, 60.0, 3);
        $this->assertFalse($detail['hascohorttext']);
        $this->assertSame(get_string('detail:cohorthidden', 'local_datacurso_heatmap'), $detail['cohorthiddentext']);
    }

    /**
     * A grade group with no measured time must read "no data", never "0 mins", in the comparison.
     *
     * Case: MDL-UNIT-028.
     */
    public function test_grade_comparison_says_no_data_for_a_group_without_measured_time(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $oneside = $this->detail_with_grade_groups(180.0, 0.0);
        $this->assertTrue($oneside['hascohorttext']);
        $this->assertStringContainsString('3 minutes', $oneside['cohorttext']);
        $this->assertStringContainsString('no data', $oneside['cohorttext']);
        $this->assertStringNotContainsString('0 min', $oneside['cohorttext']);

        $bothsides = $this->detail_with_grade_groups(0.0, 0.0);
        $this->assertTrue($bothsides['hascohorttext']);
        $this->assertStringContainsString('No data', $bothsides['cohorttext']);
        $this->assertStringNotContainsString('0 min', $bothsides['cohorttext']);
    }

    /**
     * An activity with access restrictions does not show the count of students who have not opened
     * it: the panel asks the server for the real recipient list instead, so the button never promises
     * more students than the list holds (task 3507). Without restrictions the count stays as it is.
     */
    public function test_restricted_activity_defers_the_button_count_to_the_real_list(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course();
        $open = (int) $this->getDataGenerator()->create_module('page', ['course' => $course->id])->cmid;
        $restricted = (int) $this->getDataGenerator()->create_module('page', [
            'course' => $course->id,
            'availability' => json_encode([
                'op' => '&', 'c' => [['type' => 'date', 'd' => '>=', 't' => time() + 30 * DAYSECS]], 'showc' => [true],
            ]),
        ])->cmid;
        for ($i = 0; $i < 2; $i++) {
            $this->getDataGenerator()->enrol_user($this->getDataGenerator()->create_user()->id, $course->id, 'student');
        }
        population::reset_cache();
        report::reset_request_cache();
        $page = new report_page($course, 'alcance', 'all', 0, $this->base_extra(time() - 60, time() + 60));
        $context = $page->export_for_template($this->get_renderer());
        $details = [];
        foreach ($context['sections'][0]['children'] as $cm) {
            $details[$cm['cmid']] = $cm['detail'];
        }

        $this->assertTrue($details[$open]['showintervene']);
        $this->assertFalse($details[$open]['intervenecheck']);
        $this->assertSame('Send a message (2 students)', $details[$open]['intervenetext']);

        $this->assertTrue($details[$restricted]['showintervene']);
        $this->assertTrue($details[$restricted]['intervenecheck']);
        $this->assertSame('Send a message', $details[$restricted]['intervenetext']);
        $this->assertNull($details[$restricted]['intervenelabel']);
    }

    /**
     * One contacted student, one who came back and one still pending must read in the singular,
     * in English and in Spanish ("1 contactado", never "1 contactados").
     *
     * Case: MDL-UNIT-034.
     * Case: MDL-INT-030.
     */
    public function test_intervention_texts_use_the_singular_for_one_student(): void {
        global $CFG;
        $this->resetAfterTest();
        $this->setAdminUser();
        global $DB;
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course();
        $cmid = (int) $this->getDataGenerator()->create_module('page', ['course' => $course->id])->cmid;
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $teacher = (int) get_admin()->id;
        $DB->insert_record('local_datacurso_heatmap_interventions', (object) [
            'courseid' => $course->id, 'cmid' => $cmid, 'criterion' => 'notviewed', 'criteriondata' => '{}',
            'senderid' => $teacher, 'recipientcount' => 1, 'returnedcount' => 1,
            'timecreated' => time() - 9 * DAYSECS, 'closedat' => time() - 2 * DAYSECS,
        ]);
        $openid = $DB->insert_record('local_datacurso_heatmap_interventions', (object) [
            'courseid' => $course->id, 'cmid' => $cmid, 'criterion' => 'notviewed', 'criteriondata' => '{}',
            'senderid' => $teacher, 'recipientcount' => 3, 'returnedcount' => null,
            // Still inside its 7-day follow-up but past the wait before the next send.
            'timecreated' => time() - 2 * DAYSECS, 'closedat' => null,
        ]);
        foreach ([time(), time(), null] as $returnedat) {
            $DB->insert_record('local_datacurso_heatmap_intrecip', (object) [
                'interventionid' => $openid, 'userid' => $this->getDataGenerator()->create_user()->id,
                'returnedat' => $returnedat,
            ]);
        }
        $detail = function () use ($course, $cmid): array {
            population::reset_cache();
            report::reset_request_cache();
            $page = new report_page($course, 'alcance', 'all', 0, $this->base_extra(time() - 60, time() + 60));
            $context = $page->export_for_template($this->get_renderer());
            $cms = $context['sections'][0]['children'];
            return current(array_filter($cms, fn(array $cm): bool => $cm['cmid'] === $cmid))['detail'];
        };

        $en = $detail();
        $this->assertSame('Send a message (1 student)', $en['intervenetext']);
        $this->assertStringContainsString('the 1 student who has not', $en['intervenelabel']);
        $this->assertStringContainsString('1 contacted, 1 came back', implode("\n", $en['interventionhistory']));
        $this->assertStringContainsString('3 contacted, 2 came back', implode("\n", $en['interventionhistory']));

        $dir = $CFG->langotherroot . '/es';
        make_writable_directory($dir);
        file_put_contents($dir . '/langconfig.php', "<?php\n\$string['thislanguage'] = 'Español';\n"
            . "\$string['thislanguageint'] = 'Spanish';\n\$string['parentlanguage'] = '';\n");
        get_string_manager()->reset_caches(true);
        force_current_language('es');
        try {
            $es = $detail();
        } finally {
            force_current_language('');
        }
        $this->assertSame('Enviar mensaje (1 estudiante)', $es['intervenetext']);
        $this->assertStringContainsString('al estudiante que aún no abre', $es['intervenelabel']);
        $this->assertStringContainsString('1 contactado, 1 volvió a la actividad', implode("\n", $es['interventionhistory']));
        $this->assertStringContainsString('3 contactados, 2 volvieron a la actividad', implode("\n", $es['interventionhistory']));
    }

    /**
     * A finding naming this cm's activity must show up in that cm's own `detail.findings`
     * list (plain text, already localized -- the same string {@see self::export_findings()} shows
     * on the Hallazgos tab), so the detail panel and the findings tab never disagree.
     *
     * Case: MDL-INT-023.
     */
    public function test_detail_payload_includes_related_findings_for_its_own_cmid(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $other = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);

        $extra = $this->base_extra(time() - 60, time() + 60);
        $extra['rawfindings'] = [
            $this->finding('coldactivity', (int) $activity->cmid, 'Low recent activity on this one.'),
            $this->finding('coldactivity', (int) $other->cmid, 'Low recent activity on the OTHER one.'),
        ];

        $page = new report_page($course, 'alcance', 'all', 0, $extra);
        $context = $page->export_for_template($this->get_renderer());

        $cms = $context['sections'][0]['children'];
        $activitycm = current(array_filter($cms, fn(array $cm): bool => $cm['cmid'] === (int) $activity->cmid));

        $this->assertTrue($activitycm['detail']['hasfindings']);
        $this->assertSame(['Low recent activity on this one.'], $activitycm['detail']['findings']);
        $this->assertStringNotContainsString('OTHER', implode(' ', $activitycm['detail']['findings']));
    }

    /**
     * A real live-site symptom on course 15's "Examen parcial
     * 1" -- every enrolled student opened the activity (reach > 0) but NONE of them ever produced a
     * real scroll sample (a quiz page with no scrollable content the tracker measures). The detail
     * panel must say "no scroll data", never a fake "0%" (same reasoning already applied in
     * {@see \local_datacurso_heatmap\local\findings::shallow_read()}: the tracker can never report a
     * genuine depth of exactly 0, so a stored 0.0 here is always "no event", not a real reading).
     *
     * Case: MDL-UNIT-028.
     */
    public function test_detail_payload_has_no_scroll_data_when_reach_is_real_but_scroll_is_not(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');

        $now = time();
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $course->id,
            'cmid' => $activity->cmid,
            'userid' => $student->id,
            'day' => $now - ($now % DAYSECS),
            'clicks' => 0,
            'seconds' => 30,
            // Real reach (the student opened it), but no real scroll sample ever recorded: this
            // must NEVER be reported as a real "0%" scroll depth.
            'maxscroll' => 0,
            'views' => 1,
            'rageclicks' => 0,
            'deadclicks' => 0,
            'timemodified' => $now,
        ]);

        $extra = $this->base_extra($now - 60, $now + 60);
        $page = new report_page($course, 'alcance', 'all', 0, $extra);
        $context = $page->export_for_template($this->get_renderer());

        $cm = $context['sections'][0]['children'][0];
        $detail = $cm['detail'];
        $this->assertGreaterThan(0, $detail['reachcount'], 'The student did open the activity.');
        $this->assertFalse(
            $detail['hasscrolldata'],
            'reach > 0 alone must not be read as "has scroll data"; only a real positive scroll sample may.'
        );
        $this->assertSame(0, $detail['scrollpct']);
    }

    /**
     * A book's detail panel lists its visible chapters in book order, each with how many students
     * read it, their average time and the typical scroll depth; a chapter nobody read says so.
     * Other activities have no chapter list.
     *
     * Case: MDL-INT-041.
     * Case: MDL-INT-060.
     */
    public function test_book_detail_lists_its_chapters_with_their_own_figures(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $book = $generator->create_module('book', ['course' => $course->id]);
        $page = $generator->create_module('page', ['course' => $course->id]);
        $bookgenerator = $generator->get_plugin_generator('mod_book');
        $intro = $bookgenerator->create_chapter(['bookid' => $book->id, 'title' => 'Intro', 'pagenum' => 1]);
        $bookgenerator->create_chapter(['bookid' => $book->id, 'title' => 'Unread', 'pagenum' => 2]);
        $bookgenerator->create_chapter(['bookid' => $book->id, 'title' => 'Hidden', 'pagenum' => 3, 'hidden' => 1]);
        $student = $generator->create_and_enrol($course, 'student');
        $now = time();
        foreach ([[$book->cmid, (int) $intro->id, 90, 80], [$page->cmid, 0, 30, 50]] as [$cmid, $chapterid, $seconds, $scroll]) {
            $DB->insert_record('local_datacurso_heatmap_daily', (object) [
                'courseid' => $course->id, 'cmid' => $cmid, 'chapterid' => $chapterid, 'userid' => $student->id,
                'day' => $now - ($now % DAYSECS), 'seconds' => $seconds, 'maxscroll' => $scroll, 'views' => 1,
            ]);
        }

        $reportpage = new report_page($course, 'alcance', 'all', 0, $this->base_extra($now - 60, $now + 60));
        $context = $reportpage->export_for_template($this->get_renderer());

        $details = [];
        foreach ($context['sections'][0]['children'] as $cm) {
            $details[$cm['name']] = $cm['detail'];
        }
        $bookdetail = $details[$book->name];
        $this->assertTrue($bookdetail['haschapters']);
        $this->assertSame(['Intro', 'Unread'], array_column($bookdetail['chapters'], 'title'));
        $duration = report::format_duration(90);
        $this->assertSame(implode(' · ', [
            get_string('detail:chapterreadersone', 'local_datacurso_heatmap'),
            get_string('detail:chaptertime', 'local_datacurso_heatmap', $duration),
            get_string('detail:chapterscroll', 'local_datacurso_heatmap', \local_datacurso_heatmap\local\percent::format(80)),
        ]), $bookdetail['chapters'][0]['text']);
        $this->assertSame(get_string('detail:chapternotread', 'local_datacurso_heatmap'), $bookdetail['chapters'][1]['text']);
        $this->assertFalse($details[$page->name]['haschapters']);
        $this->assertSame([], $details[$page->name]['chapters']);
    }

    /**
     * A hidden chapter is listed in the book's detail panel once it has data, in book order.
     *
     * Case: MDL-INT-060.
     */
    public function test_book_detail_lists_a_hidden_chapter_that_has_data(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $book = $generator->create_module('book', ['course' => $course->id]);
        $bookgenerator = $generator->get_plugin_generator('mod_book');
        $bookgenerator->create_chapter(['bookid' => $book->id, 'title' => 'Intro', 'pagenum' => 1]);
        $hidden = $bookgenerator->create_chapter(['bookid' => $book->id, 'title' => 'Hidden', 'pagenum' => 2, 'hidden' => 1]);
        $bookgenerator->create_chapter(['bookid' => $book->id, 'title' => 'Closing', 'pagenum' => 3]);
        $student = $generator->create_and_enrol($course, 'student');
        $now = time();
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $course->id, 'cmid' => $book->cmid, 'chapterid' => (int) $hidden->id, 'userid' => $student->id,
            'day' => $now - ($now % DAYSECS), 'seconds' => 90, 'maxscroll' => 70, 'views' => 1,
        ]);

        $reportpage = new report_page($course, 'alcance', 'all', 0, $this->base_extra($now - 60, $now + 60));
        $context = $reportpage->export_for_template($this->get_renderer());

        $detail = $context['sections'][0]['children'][0]['detail'];
        $this->assertSame(['Intro', 'Hidden', 'Closing'], array_column($detail['chapters'], 'title'));
        $this->assertStringStartsWith(
            get_string('detail:chapterreadersone', 'local_datacurso_heatmap'),
            $detail['chapters'][1]['text']
        );
    }

    /**
     * "Same colour = same meaning regardless of the dates": the "tiempo" metric's colour bucket must depend ONLY on
     * its own fixed, absolute
     * minute thresholds -- never on the current range's own observed maximum. Two cms with the SAME
     * real average time must land in the SAME bucket, even though one of them shares the page with
     * a much busier cm that would previously have pulled the range's own maximum (and therefore
     * every OTHER cm's bucket) up.
     *
     * Case: MDL-UNIT-025.
     */
    public function test_tiempo_bucket_is_fixed_never_relative_to_the_range_maximum(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course();
        $quiet = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $busy = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $now = time();
        $day = $now - ($now % DAYSECS);

        // Note: "quiet": one student, 6 real minutes on task (falls in the "5-15 min" bucket, #3).
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $course->id, 'cmid' => $quiet->cmid, 'userid' => $student->id, 'day' => $day,
            'clicks' => 0, 'seconds' => 6 * 60, 'maxscroll' => 0, 'views' => 1,
            'rageclicks' => 0, 'deadclicks' => 0, 'timemodified' => $now,
        ]);
        // Note: "busy": same student, a much longer 200 real minutes on task -- large enough that the OLD
        // range-relative normalisation would have pulled "quiet"'s own level/bucket down.
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $course->id, 'cmid' => $busy->cmid, 'userid' => $student->id, 'day' => $day,
            'clicks' => 0, 'seconds' => 200 * 60, 'maxscroll' => 0, 'views' => 1,
            'rageclicks' => 0, 'deadclicks' => 0, 'timemodified' => $now,
        ]);

        $extra = $this->base_extra($now - 60, $now + 60);
        $page = new report_page($course, 'tiempo', 'all', 0, $extra);
        $context = $page->export_for_template($this->get_renderer());

        $cms = [];
        foreach ($context['sections'][0]['children'] as $child) {
            $cms[$child['cmid']] = $child;
        }
        // Note: currentlevelbucket reflects the currently selected metric ('tiempo' here). Under the OLD
        // range-relative normalisation, 6 minutes next to a 200-minute cm would have quantized to
        // bucket 1 (roughly 3% of the range's own observed maximum); the fixed scale instead always
        // reads 6 real minutes as the "5-15 min" bucket -- bucket #3 now that
        // bucket #1 is reserved for an exact zero and bucket #2 is "<5 min" -- regardless of what
        // else is on the page.
        $this->assertSame(3, $cms[$quiet->cmid]['currentlevelbucket'], '6 real minutes falls in the "5-15 min" bucket (#3).');
        // The much busier cm's own 200 real minutes clears the ">60 min" top bucket (#6).
        $this->assertSame(6, $cms[$busy->cmid]['currentlevelbucket']);
    }

    /**
     * "frustracion" must be a per-CONTRIBUTING-student average (matching
     * `unitlabel:frustracion`, "frustration events per active student"), never a raw class-wide
     * total that grows with class size.
     *
     * Case: MDL-INT-020.
     */
    public function test_frustracion_metric_value_is_a_per_student_average(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $studenta = $this->getDataGenerator()->create_user();
        $studentb = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($studenta->id, $course->id, 'student');
        $this->getDataGenerator()->enrol_user($studentb->id, $course->id, 'student');
        $now = time();
        $day = $now - ($now % DAYSECS);
        foreach ([$studenta, $studentb] as $student) {
            $DB->insert_record('local_datacurso_heatmap_daily', (object) [
                'courseid' => $course->id, 'cmid' => $activity->cmid, 'userid' => $student->id, 'day' => $day,
                'clicks' => 0, 'seconds' => 30, 'maxscroll' => 0, 'views' => 1,
                'rageclicks' => 2, 'deadclicks' => 0, 'timemodified' => $now,
            ]);
        }

        $extra = $this->base_extra($now - 60, $now + 60);
        $page = new report_page($course, 'frustracion', 'all', 0, $extra);
        $context = $page->export_for_template($this->get_renderer());

        $cm = $context['sections'][0]['children'][0];
        $frustracion = array_values(array_filter($cm['metrics'], fn(array $m): bool => $m['name'] === 'frustracion'))[0];
        // 2 students, 2 rageclicks each = 4 total events / 2 contributing students = 2.0 average,
        // never the raw total (4).
        $this->assertSame('2.0', $frustracion['display']);
    }

    /**
     * The map legend's own swatch labels are metric-specific fixed ranges
     * (e.g. "20–40%" for a percentage metric, "5–15 min" for tiempo), not a generic 0-100 range
     * shared by every metric.
     *
     * Case: MDL-UNIT-025.
     * Case: MDL-UNIT-026.
     */
    public function test_legend_swatches_are_metric_specific_fixed_labels(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();

        $mapcontext = (new report_page($course, 'alcance', 'all', 0, $this->base_extra(time() - 60, time() + 60)))
            ->export_for_template($this->get_renderer());
        // Unification round: bucket 1 (index 0) is now the dedicated "exact zero" swatch, shared
        // with the calendar's own zero-anchored bucket 1; the metric-specific fixed ranges this
        // test is really about start at bucket 2 (index 1).
        $this->assertSame('0%', $mapcontext['legendswatches'][0]['rangelabel']);
        $this->assertSame('1–20%', $mapcontext['legendswatches'][1]['rangelabel']);
        $this->assertSame('20–40%', $mapcontext['legendswatches'][2]['rangelabel']);

        $timecontext = (new report_page($course, 'tiempo', 'all', 0, $this->base_extra(time() - 60, time() + 60)))
            ->export_for_template($this->get_renderer());
        $this->assertSame('0 min', $timecontext['legendswatches'][0]['rangelabel']);
        $this->assertSame('< 5 min', $timecontext['legendswatches'][1]['rangelabel']);
        $this->assertSame('5–15 min', $timecontext['legendswatches'][2]['rangelabel']);

        // The map loads the swatch labels of a newly selected metric through core/str: the island
        // only says which legend scale each metric uses and how many swatches it has.
        $data = json_decode($timecontext['datajson'], true);
        $this->assertSame('minutes', $data['metriclegendtypes']['tiempo']);
        $this->assertSame('percent', $data['metriclegendtypes']['alcance']);
        $this->assertSame(count($timecontext['legendswatches']), $data['legendbuckets']);
    }

    /**
     * The page's JSON island carries data only: the texts the course map and the detail panel
     * show are loaded by their AMD modules through core/str.
     */
    public function test_data_island_carries_no_texts_for_the_javascript(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();

        $context = (new report_page($course, 'alcance', 'all', 0, $this->base_extra(time() - 60, time() + 60)))
            ->export_for_template($this->get_renderer());
        $data = json_decode($context['datajson'], true);

        foreach (['labels', 'metriclabels', 'metricunits', 'metricswatchlabels', 'detailstrings'] as $key) {
            $this->assertArrayNotHasKey($key, $data, $key);
        }
        // Frustration is offered only once there is frustration data, so only the core metrics here.
        $this->assertSame(['alcance', 'tiempo', 'scroll'], array_keys($data['metriclegendtypes']));
        $this->assertSame('percent', $data['metriclegendtypes']['scroll']);
    }

    /**
     * The "fewer than N" suppression notices must name the REAL, configurable minimum cohort size,
     * not a hardcoded 5: with mincohortsize=7 both the calendar and compare notices must say 7.
     *
     * Case: MDL-INT-021.
     * Case: MDL-E2E-006.
     */
    public function test_suppression_notices_name_the_configured_minimum_cohort_size(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('mincohortsize', 7, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course();
        $page = new report_page($course, 'alcance', 'all', 0, $this->base_extra(time() - 60, time() + 60));

        $calendar = $page->calendar_context(
            ['available' => true, 'suppressed' => true, 'population' => 3, 'timezone' => 'UTC', 'grid' => []],
            null
        );
        $this->assertTrue($calendar['suppressed']);
        $this->assertStringContainsString('7', $calendar['suppressedmessage']);
        $this->assertStringNotContainsString('5', $calendar['suppressedmessage']);

        $side = ['suppressed' => true, 'population' => 3, 'metrics' => []];
        $compare = $page->compare_context(['before' => $side, 'after' => $side, 'rows' => []]);
        $this->assertTrue($compare['suppressed']);
        $this->assertStringContainsString('7', $compare['suppressedmessage']);
        $this->assertStringNotContainsString('5', $compare['suppressedmessage']);
    }

    /**
     * Both suppression lang strings take the minimum as {$a}, in every shipped language.
     *
     * Case: MDL-INT-021.
     */
    public function test_suppression_lang_strings_take_the_minimum_as_a_parameter(): void {
        $manager = get_string_manager();
        foreach (['en', 'es'] as $lang) {
            foreach (['calendar:suppressed', 'compare:suppressed'] as $key) {
                $text = $manager->get_string($key, 'local_datacurso_heatmap', 9, $lang);
                $this->assertStringContainsString('9', $text, "$lang/$key must render the given minimum.");
                $this->assertStringNotContainsString('5', $text, "$lang/$key must not hardcode a minimum.");
            }
        }
    }

    /**
     * H18: during the wait after a send, the detail panel's button is disabled and says when the
     * next send is possible, and the history shows the open intervention with its returns so far.
     *
     * Case: MDL-UNIT-034.
     * Case: MDL-INT-023.
     * Case: MDL-E2E-007.
     */
    public function test_intervene_button_announces_the_wait_and_history_shows_open_sends(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->getDataGenerator()->create_and_enrol($course, 'student');
        $DB->insert_record('local_datacurso_heatmap_interventions', (object) [
            'courseid' => $course->id, 'cmid' => $page->cmid, 'criterion' => 'notviewed', 'criteriondata' => '{}',
            'senderid' => 2, 'recipientcount' => 2, 'returnedcount' => null, 'timecreated' => time(), 'closedat' => null,
        ]);

        $context = (new report_page($course, 'alcance', 'all', 0, $this->base_extra(time() - 60, time() + 60)))
            ->export_for_template($this->get_renderer());
        $cms = array_column(json_decode($context['datajson'], true)['cms'], null, 'cmid');
        $detail = $cms[(int) $page->cmid]['detail'];

        $this->assertTrue($detail['showintervene']);
        $this->assertTrue($detail['intervenedisabled']);
        $this->assertStringContainsString('send again', $detail['intervenetext']);
        $this->assertCount(1, $detail['interventionhistory']);
        $this->assertStringContainsString('so far', $detail['interventionhistory'][0]);
    }

    /**
     * R10: each activity travels once in the page data. The sections tree only references its
     * activities by cmid; the full entries live in `cms`.
     */
    public function test_datajson_sections_reference_cms_without_copying_them(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['numsections' => 2]);
        $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'section' => 1]);
        $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'section' => 2]);

        $context = (new report_page($course, 'alcance', 'all', 0, $this->base_extra(time() - 60, time() + 60)))
            ->export_for_template($this->get_renderer());
        $data = json_decode($context['datajson'], true);

        $cmids = array_column($data['cms'], 'cmid');
        $this->assertCount(2, $cmids);
        $referenced = [];
        $walk = function (array $sections) use (&$walk, &$referenced): void {
            foreach ($sections as $section) {
                foreach ($section['children'] as $child) {
                    if ($child['iscm']) {
                        $this->assertSame(['iscm', 'issection', 'cmid'], array_keys($child));
                        $referenced[] = $child['cmid'];
                    } else {
                        $walk([$child]);
                    }
                }
            }
        };
        $walk($data['sections']);
        sort($referenced);
        sort($cmids);
        $this->assertSame($cmids, $referenced);
    }

    /**
     * Security: `datajson` is embedded straight into a literal <script> tag by the mustache
     * template (never HTML-escaped the way a normal Mustache variable would be). An activity name
     * containing a raw "&" (a common, entirely legitimate course-content string, e.g. "Tutoriales &
     * Videos") must never reach that script block unescaped — json_encode() needs JSON_HEX_AMP.
     * Names are plain text in the page data, so the raw "&" reaches json_encode() as is.
     */
    public function test_datajson_escapes_ampersand_in_activity_name(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $name = 'Tutoriales & Videos';
        $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'name' => $name]);

        $context = (new report_page($course, 'alcance', 'all', 0, $this->base_extra(time() - 60, time() + 60)))
            ->export_for_template($this->get_renderer());

        $this->assertStringNotContainsString(
            '&',
            $context['datajson'],
            'A raw "&" inside an inline <script> payload is unnecessary risk; JSON_HEX_AMP must escape it.'
        );
        $decoded = json_decode($context['datajson'], true);
        $this->assertNotNull($decoded, 'The escaping must still produce valid, decodable JSON.');
        $names = array_column($decoded['cms'] ?? [], 'name');
        // Names reach the page data as plain text (escaped once, by whoever renders them), so the
        // round-tripped name is the original string, never a spelled-out "&amp;" entity.
        $this->assertContains(
            'Tutoriales & Videos',
            $names,
            'The escaping must be reversible: decoding must yield the formatted name back intact.'
        );
    }

    /**
     * Unification round: the calendar's own legend is a 6-bucket scale, population-
     * share bucketed (never metric-threshold bucketed like the map's own legend above) -- the two
     * legends share the same 6-step COLOUR palette but each still
     * derives its own bucket boundaries from its own domain (population share here, metric
     * thresholds for the map). The daily-trend chart is rendered via `$output->render($chart)` --
     * this test
     * feeds `export_for_template()` a hand-built `rawcalendar`/`rawcalendartrend` pair (bypassing
     * {@see \local_datacurso_heatmap\local\calendar}'s own DB queries, which are covered by
     * calendar_build_test.php instead) to check the calendar sub-context's own shape in isolation.
     *
     * Case: MDL-UNIT-030.
     * Case: MDL-INT-024.
     */
    public function test_calendar_legend_has_six_swatches_and_renders_a_trend_chart_when_available(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();

        $rawcalendar = [
            'available' => true,
            'suppressed' => false,
            'population' => 20,
            'timezone' => 'UTC',
            'mode' => 'date',
            'grid' => [
                ['date' => '2026-09-01', 'dow' => 2, 'cells' => array_fill(0, 24, ['hour' => 0, 'nodata' => true, 'count' => 0])],
            ],
        ];
        $rawcalendartrend = [
            'available' => true,
            'suppressed' => false,
            'population' => 20,
            'days' => [
                ['date' => '2026-09-01', 'count' => 5],
                ['date' => '2026-09-02', 'count' => 0],
            ],
        ];

        $extra = $this->base_extra(time() - 60, time() + 60);
        $extra['rawcalendar'] = $rawcalendar;
        $extra['rawcalendartrend'] = $rawcalendartrend;
        $page = new report_page($course, 'alcance', 'all', 0, $extra);
        $context = $page->export_for_template($this->get_renderer());

        $calendar = $context['calendar'];
        $this->assertCount(6, $calendar['legendswatches'], 'The calendar legend must have 6 buckets.');
        $this->assertSame([1, 2, 3, 4, 5, 6], array_column($calendar['legendswatches'], 'bucket'));
        $this->assertTrue($calendar['hastrend']);
        $this->assertNotSame(
            '',
            $calendar['trendchart'],
            'The trend chart must be pre-rendered HTML, not left for the template to build.',
        );
    }

    /**
     * A calendar grid and its trend for the typical-week charts: two Mondays and a Tuesday.
     *
     * @return array{0: array, 1: array}
     */
    private function week_data(): array {
        $cells = fn(array $counts): array => array_map(
            fn(int $hour): array => ['hour' => $hour, 'nodata' => false, 'outofperiod' => false, 'count' => $counts[$hour] ?? 0],
            range(0, 23)
        );
        $grid = [
            ['date' => '2026-11-02', 'dow' => 1, 'cells' => $cells([9 => 12, 10 => 3])],
            ['date' => '2026-11-03', 'dow' => 2, 'cells' => $cells([9 => 8])],
            ['date' => '2026-11-09', 'dow' => 1, 'cells' => $cells([9 => 14])],
        ];
        $raw = ['available' => true, 'suppressed' => false, 'population' => 20, 'timezone' => 'UTC', 'mode' => 'date',
            'grid' => $grid];
        $trend = ['available' => true, 'suppressed' => false, 'population' => 20, 'days' => [
            ['date' => '2026-11-02', 'count' => 14],
            ['date' => '2026-11-03', 'count' => 9],
            ['date' => '2026-11-09', 'count' => 12],
        ]];
        return [$raw, $trend];
    }

    /**
     * The activity-per-hour tab opens on the typical week: heatmap and bars come from the same grid,
     * the legend gets a continuous scale up to the largest figure, and a saved "By date" choice
     * (a user preference, like the map's change view) opens the table by date instead.
     */
    public function test_calendar_opens_on_the_typical_week_and_remembers_by_date(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        [$raw, $trend] = $this->week_data();
        $extra = $this->base_extra(time() - 60, time() + 60);
        $extra['rawcalendar'] = $raw;
        $extra['rawcalendartrend'] = $trend;

        $context = (new report_page($course, 'alcance', 'all', 0, $extra))->export_for_template($this->get_renderer());
        $this->assertSame('week', $context['calendarview']);
        $week = $context['calendar']['week'];
        $this->assertSame('heatmap', json_decode($week['heatmap']['config'], true)['kind']);
        $this->assertNotNull($week['weekday']);
        $this->assertSame('bar', json_decode($week['hour']['config'], true)['kind']);
        $this->assertSame(13, $context['calendar']['legendmaxlabel'], 'Monday 09:00 averages 12 and 14');

        set_user_preference('local_datacurso_heatmap_calendarview', 1);
        $context = (new report_page($course, 'alcance', 'all', 0, $extra))->export_for_template($this->get_renderer());
        $this->assertSame('date', $context['calendarview']);
    }

    /**
     * A small group sees no typical week either: nothing is built, so no figure can leak.
     */
    public function test_calendar_week_charts_are_not_built_for_a_suppressed_group(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $extra = $this->base_extra(time() - 60, time() + 60);
        $extra['rawcalendar'] = ['available' => true, 'suppressed' => true, 'population' => 2, 'timezone' => '', 'mode' => 'date',
            'grid' => []];
        $extra['rawcalendartrend'] = ['available' => true, 'suppressed' => true, 'population' => 2, 'days' => []];

        $context = (new report_page($course, 'alcance', 'all', 0, $extra))->export_for_template($this->get_renderer());
        $this->assertArrayNotHasKey('week', $context['calendar']);
    }

    /**
     * The Summary tab shares the map's period and group: its context is built from them, and a course
     * with too few students gets only a message, never a figure.
     */
    public function test_the_summary_is_built_for_the_map_period_and_hides_everything_under_the_minimum(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('mincohortsize', 5, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course(['startdate' => time() - 30 * DAYSECS]);
        $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'name' => 'Page A']);
        $this->getDataGenerator()->create_and_enrol($course, 'student');
        $extra = $this->base_extra(time() - 7 * DAYSECS, time());

        $context = (new report_page($course, 'alcance', 'all', 0, $extra))->export_for_template($this->get_renderer());
        $this->assertArrayHasKey('summary', $context);
        $this->assertFalse($context['summary']['hasfigures']);
        $this->assertNotSame('', $context['summary']['message']);
        $this->assertArrayNotHasKey('kpis', $context['summary']);
    }

    /**
     * With enough students the Summary has its five tiles and four charts.
     */
    public function test_the_summary_has_its_tiles_and_charts_with_enough_students(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('mincohortsize', 5, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course(['startdate' => time() - 30 * DAYSECS]);
        $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'name' => 'Page A']);
        for ($i = 0; $i < 6; $i++) {
            $this->getDataGenerator()->create_and_enrol($course, 'student');
        }
        $extra = $this->base_extra(time() - 7 * DAYSECS, time());

        $summary = (new report_page($course, 'alcance', 'all', 0, $extra))
            ->export_for_template($this->get_renderer())['summary'];
        $this->assertTrue($summary['hasfigures']);
        $this->assertCount(5, $summary['kpis']);
        foreach (['active', 'types', 'ranking', 'monthly'] as $card) {
            $this->assertNotEmpty($summary[$card]['config']);
        }
    }

    /**
     * A teacher without a group builds nothing for the Summary, like the map.
     */
    public function test_the_summary_of_a_viewer_without_group_access_fetches_nothing(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $extra = $this->base_extra(time() - 7 * DAYSECS, time());
        $extra['mapnoaccess'] = true;

        $summary = (new report_page($course, 'alcance', 'all', 0, $extra))
            ->export_for_template($this->get_renderer())['summary'];
        $this->assertFalse($summary['hasfigures']);
        $this->assertSame(get_string('groupnoaccess', 'local_datacurso_heatmap'), $summary['message']);
    }

    /**
     * A suppressed (below k-anonymity) trend never renders a chart, even with days available.
     *
     * Case: MDL-INT-021.
     */
    public function test_calendar_trend_is_hidden_when_suppressed(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();

        $rawcalendar = [
            'available' => true,
            'suppressed' => true,
            'population' => 2,
            'timezone' => '',
            'mode' => 'date',
            'grid' => [],
        ];
        $rawcalendartrend = ['available' => true, 'suppressed' => true, 'population' => 2, 'days' => []];

        $extra = $this->base_extra(time() - 60, time() + 60);
        $extra['rawcalendar'] = $rawcalendar;
        $extra['rawcalendartrend'] = $rawcalendartrend;
        $page = new report_page($course, 'alcance', 'all', 0, $extra);
        $context = $page->export_for_template($this->get_renderer());

        $this->assertTrue($context['calendar']['suppressed']);
        $this->assertFalse($context['calendar']['hastrend']);
        $this->assertSame('', $context['calendar']['trendchart']);
    }

    /**
     * Get a renderer instance.
     *
     * @return \renderer_base A renderer instance; used to render the calendar's own trend chart.
     */
    private function get_renderer(): \renderer_base {
        global $PAGE;
        return $PAGE->get_renderer('local_datacurso_heatmap');
    }

    /**
     * Insert one daily aggregate row for a student on an activity.
     *
     * @param \stdClass $course Course record.
     * @param int $cmid Course module id.
     * @param \stdClass $student Student record.
     * @param array $values Column values overriding the zero defaults.
     * @return void
     */
    private function daily_row(\stdClass $course, int $cmid, \stdClass $student, array $values): void {
        global $DB;
        $now = time();
        $DB->insert_record('local_datacurso_heatmap_daily', (object) array_merge([
            'courseid' => $course->id,
            'cmid' => $cmid,
            'userid' => $student->id,
            'day' => $now - ($now % DAYSECS),
            'clicks' => 0,
            'seconds' => 0,
            'maxscroll' => 0,
            'views' => 0,
            'rageclicks' => 0,
            'deadclicks' => 0,
            'timemodified' => $now,
        ], $values));
    }

    /**
     * Create a course with one page activity and enrolled students.
     *
     * @param int $count Number of students.
     * @return array{0: \stdClass, 1: \stdClass, 2: \stdClass[]} Course, activity, students.
     */
    private function course_with_students(int $count): array {
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $students = [];
        for ($i = 0; $i < $count; $i++) {
            $students[] = $this->getDataGenerator()->create_user();
            $this->getDataGenerator()->enrol_user(end($students)->id, $course->id, 'student');
        }
        return [$course, $activity, $students];
    }

    /**
     * Average time divides only by students whose time was measured, not by view-only students
     * (a file or link opens without ever running the tracker).
     *
     * Case: MDL-INT-020.
     * Case: MDL-INT-009.
     */
    public function test_average_time_ignores_students_without_measured_time(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        [$course, $activity, $students] = $this->course_with_students(3);
        $this->daily_row($course, (int) $activity->cmid, $students[0], ['seconds' => 40, 'views' => 1]);
        $this->daily_row($course, (int) $activity->cmid, $students[1], ['seconds' => 60, 'views' => 1]);
        $this->daily_row($course, (int) $activity->cmid, $students[2], ['views' => 1]);

        $page = new report_page($course, 'tiempo', 'all', 0, $this->base_extra(time() - 60, time() + 60));
        $context = $page->export_for_template($this->get_renderer());

        $cm = $context['sections'][0]['children'][0];
        $tiempo = array_values(array_filter($cm['metrics'], fn(array $metric): bool => $metric['name'] === 'tiempo'))[0];
        $this->assertSame(50.0, $tiempo['value']);
        $this->assertSame(3, $cm['detail']['reachcount']);
        $this->assertStringContainsString('50', $cm['detail']['avgtimeduration']);
    }

    /**
     * An activity opened only through views (no measured time) shows "no data", never a zero average.
     *
     * Case: MDL-INT-020.
     * Case: MDL-UNIT-048.
     */
    public function test_average_time_without_any_measured_student_is_no_data(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        [$course, $activity, $students] = $this->course_with_students(2);
        $this->daily_row($course, (int) $activity->cmid, $students[0], ['views' => 2]);
        $this->daily_row($course, (int) $activity->cmid, $students[1], ['views' => 1]);

        $page = new report_page($course, 'tiempo', 'all', 0, $this->base_extra(time() - 60, time() + 60));
        $context = $page->export_for_template($this->get_renderer());

        $cm = $context['sections'][0]['children'][0];
        $tiempo = array_values(array_filter($cm['metrics'], fn(array $metric): bool => $metric['name'] === 'tiempo'))[0];
        $this->assertTrue($tiempo['nodata']);
        $this->assertFalse($cm['detail']['hasavgtimetext']);
    }

    /**
     * Pick one metric entry of a map cm by name.
     *
     * @param array $cm Exported map cm.
     * @param string $name Metric name.
     * @return array
     */
    private function metric_of(array $cm, string $name): array {
        return array_values(array_filter($cm['metrics'], fn(array $metric): bool => $metric['name'] === $name))[0];
    }

    /**
     * The map shows the typical (median) scroll depth, not the deepest single student.
     *
     * Case: MDL-INT-020.
     */
    public function test_scroll_is_the_median_not_the_maximum(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        [$course, $activity, $students] = $this->course_with_students(4);
        $this->daily_row($course, (int) $activity->cmid, $students[0], ['seconds' => 10, 'maxscroll' => 20]);
        $this->daily_row($course, (int) $activity->cmid, $students[1], ['seconds' => 10, 'maxscroll' => 40]);
        $this->daily_row($course, (int) $activity->cmid, $students[2], ['seconds' => 10, 'maxscroll' => 100]);
        // A student without any scroll reading is not a zero-depth sample.
        $this->daily_row($course, (int) $activity->cmid, $students[3], ['seconds' => 10]);

        $page = new report_page($course, 'scroll', 'all', 0, $this->base_extra(time() - 60, time() + 60));
        $context = $page->export_for_template($this->get_renderer());

        $cm = $context['sections'][0]['children'][0];
        $this->assertSame(40.0, $this->metric_of($cm, 'scroll')['value']);
        $this->assertSame(40, $cm['detail']['scrollpct']);
    }

    /**
     * An activity without any scroll reading shows "no data" on the map, never "0%".
     *
     * Case: MDL-UNIT-025.
     */
    public function test_scroll_without_readings_is_no_data(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        [$course, $activity, $students] = $this->course_with_students(1);
        $this->daily_row($course, (int) $activity->cmid, $students[0], ['seconds' => 10]);

        $page = new report_page($course, 'scroll', 'all', 0, $this->base_extra(time() - 60, time() + 60));
        $context = $page->export_for_template($this->get_renderer());

        $this->assertTrue($this->metric_of($context['sections'][0]['children'][0], 'scroll')['nodata']);
    }

    /**
     * Frustration reads "no data" where the tracker never measured anyone, never "0,0".
     *
     * Case: MDL-UNIT-025.
     */
    public function test_frustration_unmeasured_is_no_data(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course();
        $measured = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $viewsonly = $this->getDataGenerator()->create_module('resource', ['course' => $course->id]);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $this->daily_row($course, (int) $measured->cmid, $student, ['seconds' => 30, 'rageclicks' => 4]);
        $this->daily_row($course, (int) $viewsonly->cmid, $student, ['views' => 1]);

        $page = new report_page($course, 'frustracion', 'all', 0, $this->base_extra(time() - 60, time() + 60));
        $context = $page->export_for_template($this->get_renderer());

        $cms = [];
        foreach ($context['sections'][0]['children'] as $cm) {
            $cms[$cm['cmid']] = $cm;
        }
        $this->assertSame(4.0, $this->metric_of($cms[$measured->cmid], 'frustracion')['value']);
        $this->assertTrue($this->metric_of($cms[$viewsonly->cmid], 'frustracion')['nodata']);
    }

    /**
     * The frustration card counts the students who showed frustration and averages over them only.
     *
     * Case: MDL-UNIT-028.
     * Case: MDL-INT-020.
     */
    public function test_frustration_card_counts_frustrated_students(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        [$course, $activity, $students] = $this->course_with_students(6);
        $this->daily_row($course, (int) $activity->cmid, $students[0], ['seconds' => 30, 'rageclicks' => 8, 'deadclicks' => 3]);
        foreach (array_slice($students, 1) as $student) {
            $this->daily_row($course, (int) $activity->cmid, $student, ['seconds' => 30]);
        }

        $page = new report_page($course, 'alcance', 'all', 0, $this->base_extra(time() - 60, time() + 60));
        $context = $page->export_for_template($this->get_renderer());

        $detail = $context['sections'][0]['children'][0]['detail'];
        $this->assertSame(6, $detail['reachcount']);
        $this->assertSame(1, $detail['frustrationcount']);
        $this->assertStringContainsString(format_float(11, 1), $detail['frustrationtext']);
    }
}
