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

use local_datacurso_heatmap\local\empty_state as cause;
use local_datacurso_heatmap\local\institutional\rollup;
use local_datacurso_heatmap\local\population;
use local_datacurso_heatmap\local\report;
use local_datacurso_heatmap\local\state;

/**
 * Where the report and the institutional view hand the welcome of {@see empty_state} to their templates:
 * the course map, the three server-rendered tabs and the institutional page. A tab with data, a tab that is
 * still calculating and a tab the viewer has no group for never get one.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\output\report_page
 * @covers \local_datacurso_heatmap\output\institutional_page
 */
final class report_page_empty_state_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        population::reset_cache();
        report::reset_request_cache();
        set_config('mincohortsize', 5, 'local_datacurso_heatmap');
        state::set('lastrun', time() - HOURSECS);
    }

    /**
     * Renderer of the plugin.
     */
    private function renderer(): \renderer_base {
        global $PAGE;
        return $PAGE->get_renderer('local_datacurso_heatmap');
    }

    /**
     * The extra values view.php hands the page, with the cause each tab was loaded with.
     *
     * @param array $more Values to add or replace.
     * @return array
     */
    private function extra(array $more = []): array {
        return $more + [
            'start' => time() - 6 * DAYSECS, 'end' => time() + DAYSECS, 'from' => '2026-01-01', 'to' => '2026-01-07',
            'rawfindings' => [], 'rawtrendfindings' => [], 'rawcalendar' => null, 'rawcalendartrend' => null,
            'rawcompare' => null, 'pendingsince' => time(),
            'mapfilters' => ['prefix' => 'map'], 'cmpfilters' => ['prefix' => 'cmp'], 'fndfilters' => ['prefix' => 'fnd'],
        ];
    }

    /**
     * A course with the given students and a page.
     *
     * @param int $students Students.
     * @return \stdClass
     */
    private function course(int $students): \stdClass {
        $course = $this->getDataGenerator()->create_course(['timecreated' => time() - 10 * DAYSECS]);
        $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        for ($i = 0; $i < $students; $i++) {
            $this->getDataGenerator()->create_and_enrol($course, 'student');
        }
        return $course;
    }

    /**
     * Render one template.
     *
     * @param string $template Template name without the component.
     * @param array $context Context.
     * @return string
     */
    private function html(string $template, array $context): string {
        return $this->renderer()->render_from_template('local_datacurso_heatmap/' . $template, $context);
    }

    /**
     * The map of a course without students hands over the welcome with its cause, and the template shows it
     * instead of the loose sentence.
     */
    public function test_map_without_students(): void {
        $course = $this->course(0);
        $map = (new report_page($course, 'alcance', 'all', 0, $this->extra()))->map_context($this->renderer());

        $this->assertSame(cause::NOSTUDENTS, $map['mapemptystate']['cause']);
        $this->assertSame('map', $map['mapemptystate']['tab']);
        // The sentences the downloads read stay in the context.
        $this->assertSame(get_string('story:empty:nostudents', 'local_datacurso_heatmap'), $map['nostudentstext']);

        $html = $this->html('course_map', $map);
        $this->assertStringContainsString('data-region="empty-state"', $html);
        $this->assertStringContainsString('data-cause="nostudents"', $html);
        $this->assertStringNotContainsString('data-region="map-nostudents"', $html);
    }

    /**
     * Three students with a minimum of five: the cause is the group size, not the absence of students.
     */
    public function test_map_with_fewer_students_than_the_minimum(): void {
        $course = $this->course(3);
        $map = (new report_page($course, 'alcance', 'all', 0, $this->extra()))->map_context($this->renderer());
        $this->assertSame(cause::FEWSTUDENTS, $map['mapemptystate']['cause']);
        $html = $this->html('course_map', $map);
        $this->assertStringContainsString('data-cause="fewstudents"', $html);
        $this->assertStringContainsString('5', $map['mapemptystate']['points'][1]['text']);
    }

    /**
     * Enough students and nobody active in a short period.
     */
    public function test_map_with_a_period_without_activity(): void {
        $course = $this->course(6);
        $map = (new report_page($course, 'alcance', 'all', 0, $this->extra()))->map_context($this->renderer());
        $this->assertSame(cause::NOACTIVITY, $map['mapemptystate']['cause']);
    }

    /**
     * Before the first aggregation the cause is that the data is not calculated yet.
     */
    public function test_map_before_the_first_aggregation(): void {
        state::set('lastrun', 0);
        $course = $this->course(6);
        $map = (new report_page($course, 'alcance', 'all', 0, $this->extra()))->map_context($this->renderer());
        $this->assertSame(cause::NOTCOMPUTED, $map['mapemptystate']['cause']);
    }

    /**
     * A map with data has no welcome, and neither has a map the viewer has no group for.
     */
    public function test_map_with_data_or_without_access(): void {
        global $DB;
        $course = $this->course(6);
        $cmid = (int) $DB->get_field('course_modules', 'id', ['course' => $course->id]);
        $student = $DB->get_record_sql(
            "SELECT u.id FROM {user} u JOIN {user_enrolments} ue ON ue.userid = u.id
               JOIN {enrol} e ON e.id = ue.enrolid WHERE e.courseid = :c",
            ['c' => $course->id],
            IGNORE_MULTIPLE
        );
        $now = time();
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $course->id, 'cmid' => $cmid, 'userid' => $student->id, 'day' => $now - ($now % DAYSECS),
            'clicks' => 1, 'seconds' => 30, 'maxscroll' => 50, 'views' => 1, 'rageclicks' => 0, 'deadclicks' => 0,
            'timemodified' => $now,
        ]);
        $withdata = (new report_page($course, 'alcance', 'all', 0, $this->extra()))->map_context($this->renderer());
        $this->assertNull($withdata['mapemptystate']);
        $this->assertStringNotContainsString('data-region="empty-state"', $this->html('course_map', $withdata));

        $empty = $this->course(0);
        $noaccess = (new report_page($empty, 'alcance', 'all', 0, $this->extra(['mapnoaccess' => true])))
            ->map_context($this->renderer());
        $this->assertNull($noaccess['mapemptystate']);
    }

    /**
     * The calendar, the comparison and the findings take the cause their tab was loaded with.
     */
    public function test_server_rendered_tabs_take_their_loaded_cause(): void {
        $course = $this->course(6);
        $page = new report_page($course, 'alcance', 'all', 0, $this->extra([
            'calemptycause' => cause::NOACTIVITY, 'cmpemptycause' => cause::NOSTUDENTS, 'fndemptycause' => cause::FEWSTUDENTS,
        ]));
        $calendar = $page->calendar_context(null, null);
        $compare = $page->compare_context($this->empty_compare());
        $findings = $page->findings_context([], [], get_fast_modinfo($course));

        $this->assertSame(cause::NOACTIVITY, $calendar['emptystate']['cause']);
        $this->assertSame('calendar', $calendar['emptystate']['tab']);
        $this->assertSame(cause::NOSTUDENTS, $compare['emptystate']['cause']);
        $this->assertSame('compare', $compare['emptystate']['tab']);
        $this->assertSame(cause::FEWSTUDENTS, $findings['fndemptystate']['cause']);
        $this->assertSame('findings', $findings['fndemptystate']['tab']);
        $this->assertFalse($findings['nowarnings'], 'an empty state is not a clean bill of health');

        $rendered = ['calendar' => $calendar, 'compare' => ['hascompare' => true, 'compare' => $compare], 'findings' => $findings];
        foreach ($rendered as $name => $ctx) {
            $this->assertStringContainsString(
                'data-region="empty-state"',
                $this->html($name, $ctx),
                $name
            );
        }
    }

    /**
     * Without a cause the tabs are as they were: no welcome in any of them.
     */
    public function test_tabs_without_a_cause_have_no_welcome(): void {
        $course = $this->course(6);
        $page = new report_page($course, 'alcance', 'all', 0, $this->extra());
        $this->assertNull($page->calendar_context(null, null)['emptystate']);
        $this->assertNull($page->compare_context($this->empty_compare())['emptystate']);
        $this->assertNull($page->findings_context([], [], get_fast_modinfo($course))['fndemptystate']);
    }

    /**
     * Findings with data but no warnings: a green check, never a welcome.
     */
    public function test_findings_without_warnings_is_a_green_check(): void {
        $course = $this->course(6);
        $page = new report_page($course, 'alcance', 'all', 0, $this->extra());
        $findings = $page->findings_context([], [], get_fast_modinfo($course));
        $this->assertTrue($findings['nowarnings']);

        $html = $this->html('findings', $findings);
        $this->assertStringContainsString('data-region="findings-nowarnings"', $html);
        $this->assertStringContainsString('fa-circle-check', $html);
        $this->assertStringContainsString(get_string('finding:nowarnings', 'local_datacurso_heatmap'), $html);
        $this->assertStringNotContainsString('data-region="empty-state"', $html);

        // A viewer without a group sees neither.
        $noaccess = (new report_page($course, 'alcance', 'all', 0, $this->extra(['fndnoaccess' => true])))
            ->findings_context([], [], get_fast_modinfo($course));
        $this->assertFalse($noaccess['nowarnings']);
    }

    /**
     * A comparison in which a period has no data, without rows.
     *
     * @return array
     */
    private function empty_compare(): array {
        $side = ['population' => 6, 'suppressed' => false, 'metrics' => []];
        return ['before' => $side, 'after' => $side, 'rows' => [], 'beforeempty' => true, 'afterempty' => false];
    }

    /**
     * A comparison with data in one period only.
     *
     * @param bool $emptybefore Whether the earlier period is the empty one.
     * @param int $cmid Activity with data in the other period.
     * @return array
     */
    private function one_sided_compare(bool $emptybefore, int $cmid): array {
        $empty = ['population' => 6, 'suppressed' => false, 'metrics' => []];
        $full = ['population' => 6, 'suppressed' => false, 'metrics' => [$cmid => ['reach' => 3]]];
        $figures = ['reach' => 3, 'views' => 7, 'seconds' => 120, 'timereach' => 2];
        $row = $emptybefore
            ? ['before' => null, 'after' => $figures, 'deltaviews' => 7, 'deltaseconds' => 120.0, 'deltareachpp' => 50.0]
            : ['before' => $figures, 'after' => null, 'deltaviews' => -7, 'deltaseconds' => -120.0, 'deltareachpp' => -50.0];
        return [
            'before' => $emptybefore ? $empty : $full, 'after' => $emptybefore ? $full : $empty,
            'rows' => [$cmid => $row], 'beforeempty' => $emptybefore, 'afterempty' => !$emptybefore,
            'ranges' => [
                'before' => ['start' => gmmktime(0, 0, 0, 10, 17, 2026), 'end' => gmmktime(0, 0, 0, 11, 16, 2026)],
                'after' => ['start' => gmmktime(0, 0, 0, 11, 16, 2026), 'end' => gmmktime(0, 0, 0, 12, 16, 2026)],
            ],
        ];
    }

    /**
     * Only the earlier period is empty: the table keeps the figures of the later one, the empty side
     * reads "No data", no change is computed, and a notice names the period with its dates.
     */
    public function test_an_empty_earlier_period_keeps_the_later_figures_without_change(): void {
        $this->setTimezone('UTC');
        $course = $this->course(6);
        $cmid = (int) get_fast_modinfo($course)->get_cms()[array_key_first(get_fast_modinfo($course)->get_cms())]->id;
        $page = new report_page($course, 'alcance', 'all', 0, $this->extra());

        $compare = $page->compare_context($this->one_sided_compare(true, $cmid));

        $this->assertNull($compare['emptystate'], 'no welcome screen while one period has data');
        $this->assertTrue($compare['hastable']);
        $this->assertCount(1, $compare['partialrows']);
        $this->assertSame([], $compare['rows'], 'downloads keep their own rule');
        $this->assertNull($compare['kpi'], 'no KPI change from an empty period');
        $row = $compare['partialrows'][0];
        $this->assertNull($row['beforereachpct']);
        $this->assertNull($row['beforeviews']);
        $this->assertFalse($row['beforetimeknown']);
        $this->assertSame(50, $row['afterreachpct']);
        $this->assertSame(7, $row['afterviews']);
        $this->assertNull($row['deltareachpp']);
        $this->assertSame('nodata', $row['changestatus']);
        $this->assertSame(get_string('nodata', 'local_datacurso_heatmap'), $row['changebadge']);
        $this->assertFalse($row['changeup']);
        $this->assertFalse($row['changedown']);
        $this->assertSame(
            'The earlier period (17 Oct – 15 Nov) has no activity. Choose other dates to compare.',
            $compare['emptynotice']
        );

        $compare['tablehtml'] = '<div data-test="the-table"></div>';
        $html = $this->html('compare', ['hascompare' => true, 'compare' => $compare]);
        $this->assertStringContainsString('data-region="compare-empty-note"', $html);
        $this->assertStringContainsString('Choose other dates to compare.', $html);
        $this->assertStringContainsString('data-test="the-table"', $html);
        $this->assertStringNotContainsString('data-region="empty-state"', $html);
        $this->assertStringNotContainsString('data-region="compare-kpis"', $html);
    }

    /**
     * The mirror image: only the later period is empty.
     */
    public function test_an_empty_later_period_keeps_the_earlier_figures_without_change(): void {
        $this->setTimezone('UTC');
        $course = $this->course(6);
        $cmid = (int) get_fast_modinfo($course)->get_cms()[array_key_first(get_fast_modinfo($course)->get_cms())]->id;
        $page = new report_page($course, 'alcance', 'all', 0, $this->extra());

        $compare = $page->compare_context($this->one_sided_compare(false, $cmid));

        $this->assertTrue($compare['hastable']);
        $row = $compare['partialrows'][0];
        $this->assertSame(50, $row['beforereachpct']);
        $this->assertNull($row['afterreachpct']);
        $this->assertNull($row['afterviews']);
        $this->assertNull($row['deltareachpp']);
        $this->assertSame('nodata', $row['changestatus']);
        $this->assertSame(
            'The later period (16 Nov – 15 Dec) has no activity. Choose other dates to compare.',
            $compare['emptynotice']
        );
    }

    /**
     * Both periods empty: the cause reaches the template and the welcome replaces everything; no notice
     * and no table.
     */
    public function test_both_periods_empty_show_only_the_welcome(): void {
        $course = $this->course(6);
        $page = new report_page($course, 'alcance', 'all', 0, $this->extra(['cmpemptycause' => cause::NOACTIVITY]));
        $side = ['population' => 6, 'suppressed' => false, 'metrics' => []];
        $compare = $page->compare_context(
            ['before' => $side, 'after' => $side, 'rows' => [], 'beforeempty' => true, 'afterempty' => true]
        );
        $this->assertFalse($compare['hastable']);
        $this->assertSame('', $compare['emptynotice']);
        $html = $this->html('compare', ['hascompare' => true, 'compare' => $compare]);
        $this->assertStringContainsString('data-region="empty-state"', $html);
        $this->assertStringNotContainsString('compare-empty-note', $html);
    }

    /**
     * The institutional view with too little data gets the welcome with the cause read off its courses.
     */
    public function test_institutional_view_with_too_little_data(): void {
        $category = $this->getDataGenerator()->create_category();
        $this->getDataGenerator()->create_course(['category' => $category->id]);
        rollup::fold_category((int) $category->id, \core_date::get_server_timezone_object());

        $page = new institutional_page(\core_course_category::get((int) $category->id), 2);
        $data = $page->export_for_template($this->renderer());
        $this->assertTrue($data['fewdata']);
        $this->assertSame('institutional', $data['emptystate']['tab']);
        $this->assertContains($data['emptystate']['cause'], cause::CAUSES);

        $html = $this->html('institutional', $data);
        $this->assertStringContainsString('data-region="empty-state"', $html);
        $this->assertStringContainsString('data-tab="institutional"', $html);
        $this->assertStringNotContainsString('data-region="institutional-fewdata"', $html);
        $this->assertStringNotContainsString('data-region="institutional-kpis"', $html);
    }
}
