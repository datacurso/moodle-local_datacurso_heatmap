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
 * Tests for the Before/After tab's new "Sección" column + KPI strip
 * ({@see report_page::export_compare()}), and the Findings tab's new severity/trend grouping
 * ({@see report_page::export_for_template()}'s `findingsgroups`).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\output\report_page
 */
final class ui5_compare_export_test extends \advanced_testcase {
    /**
     * Bugfix: {@see report::$matrixcache} is a process-lifetime static, same
     * kind as {@see population::$cache} above -- already reset in report_test::setUp() and
     * findings_test::setUp(), but missed here even though {@see report_page::export_compare()}
     * (this file's own subject) calls {@see report::matrix()} internally. Moodle's
     * resetAfterTest() rolls back the DB (course ids get reused across tests in this same
     * process), so a stale matrix() entry from an earlier test can leak into a later one that
     * reuses the same course id/range/group/cohort cache key.
     */
    protected function setUp(): void {
        parent::setUp();
        population::reset_cache();
        // Report-snapshots: the snapshot layer's per-request statics (memo, crev memo) survive
        // resetAfterTest() and course ids repeat across tests; clear them like population's.
        report::reset_request_cache();
    }

    /**
     * Minimal $extra a real view.php would supply.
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
     * Get a renderer instance.
     *
     * @return \renderer_base A renderer instance; export_for_template() never actually uses it.
     */
    private function get_renderer(): \renderer_base {
        global $PAGE;
        return $PAGE->get_renderer('local_datacurso_heatmap');
    }

    /**
     * Compare change display: largest drop first, both points and percent, and no arrow for a
     * change that rounds to zero. Alert thresholds stay in points.
     *
     * Case: MDL-UNIT-029.
     * Case: MDL-INT-025.
     * Case: MDL-E2E-008.
     */
    public function test_compare_rows_show_points_and_percent_ordered_by_largest_drop(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $gain = (int) $this->getDataGenerator()->create_module('page', ['course' => $course->id])->cmid;
        $drop = (int) $this->getDataGenerator()->create_module('page', ['course' => $course->id])->cmid;
        $flat = (int) $this->getDataGenerator()->create_module('page', ['course' => $course->id])->cmid;
        $side = ['suppressed' => false, 'population' => 20, 'metrics' => []];
        $row = fn(int $before, int $after): array => [
            'before' => ['reach' => $before, 'views' => $before, 'seconds' => 0, 'timereach' => 0],
            'after' => ['reach' => $after, 'views' => $after, 'seconds' => 0, 'timereach' => 0],
            'deltareachpp' => ($after - $before) / 20 * 100,
        ];
        $raw = ['before' => $side, 'after' => $side, 'rows' => [
            $gain => $row(10, 12), $drop => $row(15, 7), $flat => $row(10, 10),
        ]];

        $page = new report_page($course, 'alcance', 'all', 0, $this->base_extra(time() - 60, time() + 60));
        $compare = $page->compare_context($raw);

        $this->assertSame([$drop, $flat, $gain], array_column($compare['rows'], 'cmid'));
        $this->assertSame('from 75% to 35% (−40 points, −53%)', $compare['rows'][0]['deltadisplay']);
        $this->assertSame('down', $compare['rows'][0]['deltadirection']);
        $this->assertSame('none', $compare['rows'][1]['deltadirection']);
        $this->assertSame('from 50% to 50% (0 points, 0%)', $compare['rows'][1]['deltadisplay']);
        $this->assertSame('up', $compare['rows'][2]['deltadirection']);
        $this->assertSame('from 50% to 60% (+10 points, +20%)', $compare['rows'][2]['deltadisplay']);
        $this->assertSame(1, $compare['kpi']['bigdropcount']);
    }

    /**
     * The table opens in the sort the teacher chose before the page reloaded (the same sort the
     * download uses), and the sortable header says which direction is applied.
     *
     * Case: MDL-E2E-009.
     */
    public function test_compare_rows_follow_the_saved_sort(): void {
        global $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $gain = (int) $this->getDataGenerator()->create_module('page', ['course' => $course->id])->cmid;
        $drop = (int) $this->getDataGenerator()->create_module('page', ['course' => $course->id])->cmid;
        $flat = (int) $this->getDataGenerator()->create_module('page', ['course' => $course->id])->cmid;
        $side = ['suppressed' => false, 'population' => 20, 'metrics' => []];
        $row = fn(int $before, int $after): array => [
            'before' => ['reach' => $before, 'views' => $before, 'seconds' => 0, 'timereach' => 0],
            'after' => ['reach' => $after, 'views' => $after, 'seconds' => 0, 'timereach' => 0],
            'deltareachpp' => ($after - $before) / 20 * 100,
        ];
        $raw = ['before' => $side, 'after' => $side, 'rows' => [
            $gain => $row(10, 12), $drop => $row(15, 7), $flat => $row(10, 10),
        ]];
        $extra = $this->base_extra(time() - 60, time() + 60);

        $sorted = fn(string $cmpsort): ?array => (new report_page(
            $course,
            'alcance',
            'all',
            0,
            ['cmpfilters' => ['cmpsort' => $cmpsort]] + $extra
        ))->compare_context($raw);
        $descending = $sorted('desc');
        $this->assertSame([$gain, $flat, $drop], array_column($descending['rows'], 'cmid'));
        $this->assertSame('descending', $descending['sortdirection']);

        foreach (['asc', ''] as $cmpsort) {
            $ascending = $sorted($cmpsort);
            $this->assertSame([$drop, $flat, $gain], array_column($ascending['rows'], 'cmid'), $cmpsort);
            $this->assertSame('ascending', $ascending['sortdirection'], $cmpsort);
        }

        $html = $PAGE->get_renderer('core')->render_from_template('local_datacurso_heatmap/compare', [
            'hascompare' => true,
            'compare' => $descending,
        ]);
        // The direction sits on the column header that holds the sort button (task 3510).
        $this->assertMatchesRegularExpression('/aria-sort="descending"\s+data-region="compare-sort-column"/', $html);
    }

    /**
     * A real cm's section name must appear on its own compare row (a plain COLUMN, per
     * {@see report_page::export_compare()}'s own documented "column vs group headers" choice), and
     * the course page (no cm at all) must carry no section name.
     *
     * Case: MDL-UNIT-029.
     */
    public function test_compare_rows_carry_their_own_section_name(): void {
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
        foreach ([$today - (2 * DAYSECS), $today] as $day) {
            $DB->insert_record('local_datacurso_heatmap_daily', (object) [
                'courseid' => $course->id, 'cmid' => $activity->cmid, 'userid' => $student->id,
                'day' => $day, 'clicks' => 0, 'seconds' => 30, 'maxscroll' => 0, 'views' => 1,
                'rageclicks' => 0, 'deadclicks' => 0, 'timemodified' => $now,
            ]);
        }
        // Old course page rows (cmid 0) never become a compare row.
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $course->id, 'cmid' => 0, 'userid' => $student->id,
            'day' => $today, 'clicks' => 0, 'seconds' => 10, 'maxscroll' => 0, 'views' => 1,
            'rageclicks' => 0, 'deadclicks' => 0, 'timemodified' => $now,
        ]);

        $before = ['start' => $today - (3 * DAYSECS), 'end' => $today - DAYSECS];
        $after = ['start' => $today, 'end' => $today + DAYSECS];
        $rawcompare = report::compare($course, $before, $after, 0, 'all');

        $extra = $this->base_extra($today, $today + DAYSECS);
        $extra['rawcompare'] = $rawcompare;
        $page = new report_page($course, 'alcance', 'all', 0, $extra);
        $context = $page->export_for_template($this->get_renderer());

        $this->assertTrue($context['hascompare']);
        $this->assertFalse($context['compare']['suppressed']);
        $rowsbycmid = [];
        foreach ($context['compare']['rows'] as $row) {
            $rowsbycmid[$row['cmid']] = $row;
        }

        $this->assertArrayHasKey((int) $activity->cmid, $rowsbycmid);
        $activityrow = $rowsbycmid[(int) $activity->cmid];
        $this->assertTrue($activityrow['hassectionname']);
        $this->assertNotSame('', $activityrow['sectionname']);

        $this->assertArrayNotHasKey(0, $rowsbycmid);
    }

    /**
     * The KPI strip's "activities with a reach drop of 20pp or more" count is computed
     * server-side, over every row actually returned, from each row's own rounded `deltareachpp`.
     *
     * Case: MDL-INT-025.
     */
    public function test_compare_kpi_bigdropcount_counts_rows_at_or_past_the_20pp_threshold(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $dropped = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $steady = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $studenta = $this->getDataGenerator()->create_user();
        $studentb = $this->getDataGenerator()->create_user();
        foreach ([$studenta, $studentb] as $student) {
            $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        }
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');

        $now = time();
        $today = $now - ($now % DAYSECS);
        $beforeday = $today - (2 * DAYSECS);

        // Note: "dropped": both students reached it BEFORE (100% reach), neither reaches it AFTER (0%
        // reach) -- a 100pp drop, comfortably past the 20pp threshold.
        foreach ([$studenta, $studentb] as $student) {
            $DB->insert_record('local_datacurso_heatmap_daily', (object) [
                'courseid' => $course->id, 'cmid' => $dropped->cmid, 'userid' => $student->id,
                'day' => $beforeday, 'clicks' => 0, 'seconds' => 30, 'maxscroll' => 0, 'views' => 1,
                'rageclicks' => 0, 'deadclicks' => 0, 'timemodified' => $now,
            ]);
        }
        // Note: "steady": reached by both students in BOTH periods -- 0pp drop.
        foreach ([$beforeday, $today] as $day) {
            foreach ([$studenta, $studentb] as $student) {
                $DB->insert_record('local_datacurso_heatmap_daily', (object) [
                    'courseid' => $course->id, 'cmid' => $steady->cmid, 'userid' => $student->id,
                    'day' => $day, 'clicks' => 0, 'seconds' => 30, 'maxscroll' => 0, 'views' => 1,
                    'rageclicks' => 0, 'deadclicks' => 0, 'timemodified' => $now,
                ]);
            }
        }

        $before = ['start' => $beforeday - DAYSECS, 'end' => $beforeday + DAYSECS];
        $after = ['start' => $today, 'end' => $today + DAYSECS];
        $rawcompare = report::compare($course, $before, $after, 0, 'all');

        $extra = $this->base_extra($today, $today + DAYSECS);
        $extra['rawcompare'] = $rawcompare;
        $page = new report_page($course, 'alcance', 'all', 0, $extra);
        $context = $page->export_for_template($this->get_renderer());

        $this->assertSame(1, $context['compare']['kpi']['bigdropcount']);
    }

    /**
     * Findings are grouped by severity into named sections, a group with
     * zero cards is never present at all (never a heading over an empty list), and the trend
     * findings become their own fourth group.
     *
     * Case: MDL-UNIT-031.
     * Case: MDL-E2E-008.
     */
    public function test_findings_are_grouped_by_severity_and_empty_groups_are_omitted(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);

        $finding = fn(string $severity, string $text): array => [
            'type' => 'coldactivity', 'ruleversion' => 1, 'cmid' => (int) $activity->cmid, 'cohort' => null,
            'metric' => 'alcance', 'value' => 20.0, 'baseline' => 100.0, 'severity' => $severity,
            'suggestedcauses' => [], 'text' => $text, 'sectionid' => null,
        ];

        $extra = $this->base_extra(time() - 60, time() + 60);
        $extra['rawfindings'] = [
            $finding('high', 'A high-severity finding.'),
            $finding('warn', 'A warning-severity finding.'),
        ];
        // No 'info'-severity finding at all: that group must be entirely absent.

        $page = new report_page($course, 'alcance', 'all', 0, $extra);
        $context = $page->export_for_template($this->get_renderer());

        $this->assertTrue($context['hasfindingsgroups']);
        $keys = array_column($context['findingsgroups'], 'key');
        $this->assertContains('high', $keys);
        $this->assertContains('warn', $keys);
        $this->assertNotContains('info', $keys, 'A severity with zero findings must not appear as an empty group.');
        $this->assertNotContains('trend', $keys, 'No trend findings were supplied; that group must be absent too.');

        foreach ($context['findingsgroups'] as $group) {
            $this->assertSame(count($group['findings']), $group['count']);
            $this->assertNotEmpty($group['heading']);
        }
    }

    /**
     * A period with no students or no data must not make every activity "grow from 0 %": the
     * context has no rows and no deltas, flags the empty side and the story names it.
     *
     * Case: MDL-UNIT-029.
     */
    public function test_compare_context_has_no_deltas_when_a_period_is_empty(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $cmid = (int) $this->getDataGenerator()->create_module('page', ['course' => $course->id])->cmid;
        $empty = ['suppressed' => false, 'population' => 0, 'metrics' => []];
        $full = ['suppressed' => false, 'population' => 20, 'metrics' => [$cmid => ['reach' => 10]]];
        $row = [
            'before' => null,
            'after' => ['reach' => 10, 'views' => 10, 'seconds' => 0, 'timereach' => 0],
            'deltaviews' => 10,
            'deltaseconds' => 0.0,
            'deltareachpp' => 50.0,
        ];
        $page = new report_page($course, 'alcance', 'all', 0, $this->base_extra(time() - 60, time() + 60));

        $compare = $page->compare_context([
            'before' => $empty, 'after' => $full, 'rows' => [$cmid => $row], 'beforeempty' => true, 'afterempty' => false,
        ]);
        $this->assertTrue($compare['emptybefore']);
        $this->assertFalse($compare['emptyafter']);
        $this->assertFalse($compare['hasrows']);
        $this->assertSame([], $compare['rows']);
        $this->assertNull($compare['kpi']);
        $story = \local_datacurso_heatmap\local\export\compare_story::build($compare, false);
        $this->assertTrue($story->is_empty_state());
        $this->assertSame(
            get_string('export:story:compare:emptybefore', 'local_datacurso_heatmap'),
            $story->overview[0]->text
        );

        $compare = $page->compare_context([
            'before' => $full, 'after' => $empty, 'rows' => [$cmid => $row], 'beforeempty' => false, 'afterempty' => true,
        ]);
        $this->assertFalse($compare['emptybefore']);
        $this->assertTrue($compare['emptyafter']);
        $this->assertSame([], $compare['rows']);

        $both = $page->compare_context([
            'before' => $full, 'after' => $full, 'rows' => [$cmid => $row], 'beforeempty' => false, 'afterempty' => false,
        ]);
        $this->assertFalse($both['emptybefore']);
        $this->assertFalse($both['emptyafter']);
        $this->assertTrue($both['hasrows']);
        $this->assertCount(1, $both['rows']);
    }

    /**
     * {@see report::compare()} flags a side without students or without any activity figures.
     *
     * Case: MDL-UNIT-029.
     */
    public function test_report_compare_flags_the_empty_side(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['startdate' => time() - 40 * DAYSECS]);
        $cmid = (int) $this->getDataGenerator()->create_module('page', ['course' => $course->id])->cmid;
        $students = [];
        for ($i = 0; $i < 6; $i++) {
            $students[] = $this->getDataGenerator()->create_and_enrol($course, 'student');
        }
        $day = time() - (time() % DAYSECS);
        global $DB;
        foreach ($students as $student) {
            $DB->insert_record('local_datacurso_heatmap_daily', (object) [
                'courseid' => $course->id, 'cmid' => $cmid, 'userid' => $student->id, 'day' => $day - DAYSECS,
                'clicks' => 2, 'seconds' => 120, 'maxscroll' => 80, 'views' => 3, 'rageclicks' => 0,
                'deadclicks' => 0, 'timemodified' => time(),
            ]);
        }
        population::reset_cache();
        report::reset_request_cache();
        $result = report::compare(
            $course,
            ['start' => $day - 12 * DAYSECS, 'end' => $day - 6 * DAYSECS],
            ['start' => $day - 3 * DAYSECS, 'end' => $day + DAYSECS - 1]
        );
        $this->assertTrue($result['beforeempty']);
        $this->assertFalse($result['afterempty']);
    }
}
