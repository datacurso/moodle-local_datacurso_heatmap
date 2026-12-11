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

namespace local_datacurso_heatmap\local\export;

use local_datacurso_heatmap\local\population;
use local_datacurso_heatmap\local\report;
use local_datacurso_heatmap\local\snapshot;
use local_datacurso_heatmap\local\view_state;
use local_datacurso_heatmap\output\report_page;

/**
 * {@see exporter::build()} shapes each tab with the SAME public report_page builders the page
 * itself uses: one document per tab, "Filtros" always last.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\export\exporter
 * @covers \local_datacurso_heatmap\local\export\export_header
 * @covers \local_datacurso_heatmap\local\export\map_export
 * @covers \local_datacurso_heatmap\local\export\calendar_export
 * @covers \local_datacurso_heatmap\local\export\compare_export
 * @covers \local_datacurso_heatmap\local\export\findings_export
 */
final class exporter_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        // Plain statics survive resetAfterTest() and course ids repeat across tests: start clean.
        report::reset_request_cache();
        population::reset_cache();
    }

    /**
     * Create a course and the plugin renderer.
     *
     * @return array{0: \stdClass, 1: \renderer_base} [course, plugin renderer].
     */
    private function course_and_renderer(): array {
        global $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $renderer = $PAGE->get_renderer('local_datacurso_heatmap');
        return [$course, $renderer];
    }

    /**
     * Build the report page for one tab.
     *
     * @param \stdClass $course Course record.
     * @param view_state $state View state.
     * @param string $tab Tab name.
     * @return report_page
     */
    private function report_page_for(\stdClass $course, view_state $state, string $tab): report_page {
        $tabinfo = $state->tab($tab);
        return new report_page($course, $state->metric(), $tabinfo['cohort'] ?? 'all', (int) $tabinfo['group']['groupid'], [
            'start' => $tabinfo['dates']['start'],
            'end' => $tabinfo['dates']['end'],
            'pendingsince' => time(),
            'mapnoaccess' => false,
        ]);
    }

    /**
     * Map document has map then filtros sections.
     *
     * Case: MDL-INT-031.
     * Case: MDL-UNIT-035.
     */
    public function test_map_document_has_map_then_filtros_sections(): void {
        [$course, $renderer] = $this->course_and_renderer();
        $state = view_state::from_array($course, []);
        $reportpage = $this->report_page_for($course, $state, 'map');

        $document = exporter::build($state, 'map', $reportpage, $renderer);

        $this->assertSame(['map', 'filtros'], array_map(fn($s) => $s->key, $document->sections));
        $this->assertNotEmpty($document->headerlines);
        $this->assertSame(get_string('export:title', 'local_datacurso_heatmap'), $document->title);
    }

    /**
     * Calendar document has calendar trend then filtros sections.
     *
     * Case: MDL-INT-031.
     */
    public function test_calendar_document_has_calendar_trend_then_filtros_sections(): void {
        [$course, $renderer] = $this->course_and_renderer();
        $state = view_state::from_array($course, []);
        $reportpage = $this->report_page_for($course, $state, 'calendar');

        $document = exporter::build($state, 'calendar', $reportpage, $renderer);

        $this->assertSame(['calendar', 'trend', 'filtros'], array_map(fn($s) => $s->key, $document->sections));
        // 1 day-label column + up to 24 hour columns (calendar_context degrades to just the day
        // column when the hourly schema/data is not available at all, e.g. a brand-new course).
        $this->assertGreaterThanOrEqual(1, count($document->sections[0]->columns));
    }

    /**
     * A single day has no trend table: its one figure is already the busiest day of the story,
     * and the PDF would print it alone on a last page.
     */
    public function test_calendar_document_of_one_day_has_no_trend(): void {
        [$course, $renderer] = $this->course_and_renderer();
        $day = userdate(time(), '%Y-%m-%d', 99, false);
        $state = view_state::from_array($course, ['calfrom' => $day, 'calto' => $day]);
        $reportpage = $this->report_page_for($course, $state, 'calendar');

        $document = exporter::build($state, 'calendar', $reportpage, $renderer);

        $this->assertSame(['calendar', 'filtros'], array_map(fn($s) => $s->key, $document->sections));
    }

    /**
     * Compare document has compare then filtros sections.
     *
     * Case: MDL-INT-031.
     */
    public function test_compare_document_has_compare_then_filtros_sections(): void {
        [$course, $renderer] = $this->course_and_renderer();
        $state = view_state::from_array($course, []);
        $reportpage = $this->report_page_for($course, $state, 'compare');

        $document = exporter::build($state, 'compare', $reportpage, $renderer);

        $this->assertSame(['compare', 'filtros'], array_map(fn($s) => $s->key, $document->sections));
        $this->assertSame('compare', $document->mainkey, 'the compare table goes first in the Excel sheet');
    }

    /**
     * Every tab except compare leaves the main table to the default (its first section).
     */
    public function test_map_calendar_and_findings_documents_leave_mainkey_empty(): void {
        [$course, $renderer] = $this->course_and_renderer();
        $state = view_state::from_array($course, []);
        foreach (['map', 'calendar', 'findings'] as $tab) {
            $reportpage = $this->report_page_for($course, $state, $tab);
            $document = exporter::build($state, $tab, $reportpage, $renderer);
            $this->assertSame('', $document->mainkey, $tab);
        }
    }

    /**
     * Findings document has findings then filtros sections.
     *
     * Case: MDL-INT-031.
     */
    public function test_findings_document_has_findings_then_filtros_sections(): void {
        [$course, $renderer] = $this->course_and_renderer();
        $state = view_state::from_array($course, []);
        $reportpage = $this->report_page_for($course, $state, 'findings');

        $document = exporter::build($state, 'findings', $reportpage, $renderer);

        $this->assertSame(['findings', 'filtros'], array_map(fn($s) => $s->key, $document->sections));
    }

    /**
     * Filtros section has no header row.
     *
     * Case: MDL-INT-031.
     */
    public function test_filtros_section_has_no_header_row(): void {
        [$course, $renderer] = $this->course_and_renderer();
        $state = view_state::from_array($course, []);
        $reportpage = $this->report_page_for($course, $state, 'map');

        $document = exporter::build($state, 'map', $reportpage, $renderer);
        $sections = $document->sections;
        $filtros = end($sections);

        $this->assertSame('filtros', $filtros->key);
        $this->assertSame(0, $filtros->headerrows);
        $this->assertNotEmpty($filtros->rows);
    }

    public function test_unknown_tab_throws_coding_exception(): void {
        [$course, $renderer] = $this->course_and_renderer();
        $state = view_state::from_array($course, []);
        $reportpage = $this->report_page_for($course, $state, 'map');

        $this->expectException(\coding_exception::class);
        exporter::build($state, 'bogus', $reportpage, $renderer);
    }

    /**
     * The filters section names the course, the view, the period, the group, the grade level, the
     * metric, the minimum group size, who generated the file and when.
     *
     * Case: MDL-INT-031.
     * Case: MDL-E2E-009.
     */
    public function test_filters_section_lists_the_documented_filters(): void {
        [$course, $renderer] = $this->course_and_renderer();
        $state = view_state::from_array($course, ['metric' => 'scroll', 'mapcohort' => 'all']);

        $document = exporter::build($state, 'map', $this->report_page_for($course, $state, 'map'), $renderer);

        $labels = array_column($document->headerlines, 'label');
        foreach (['course', 'tab', 'period', 'cohort', 'group', 'metric', 'generatedby', 'generated', 'privacy'] as $key) {
            $this->assertContains(get_string('export:filter:' . $key, 'local_datacurso_heatmap'), $labels, $key);
        }
        $values = array_column($document->headerlines, 'value', 'label');
        $metric = get_string('export:filter:metric', 'local_datacurso_heatmap');
        $this->assertSame(get_string('metric:scroll', 'local_datacurso_heatmap'), $values[$metric]);
        $this->assertSame('5', $values[get_string('export:filter:privacy', 'local_datacurso_heatmap')]);
    }

    /**
     * The comparison download keeps the table's default order (the biggest drop first), so it names no
     * sort order of its own: the order chosen in the on-screen table is not part of the download.
     *
     * Case: MDL-INT-031.
     * Case: MDL-UNIT-035.
     */
    public function test_compare_filters_section_names_no_sort_order(): void {
        [$course, $renderer] = $this->course_and_renderer();
        $state = view_state::from_array($course, ['cmpsort' => 'asc']);
        $this->assertArrayNotHasKey('cmpsort', $state->to_params(), 'the old sort param is ignored');

        $document = exporter::build($state, 'compare', $this->report_page_for($course, $state, 'compare'), $renderer);

        $this->assertNotEmpty($document->headerlines);
        $this->assertStringNotContainsString('sort', implode(' ', array_column($document->headerlines, 'label')));
    }

    /**
     * The filters section of every download shows the data age with the same text as the screen.
     *
     * Case: MDL-INT-032.
     */
    public function test_filters_section_shows_the_data_age_like_the_screen(): void {
        [$course, $renderer] = $this->course_and_renderer();
        \local_datacurso_heatmap\local\state::set('lastrun', time() - 10 * MINSECS);
        $state = view_state::from_array($course, []);
        $label = get_string('export:filter:freshness', 'local_datacurso_heatmap');
        foreach (['map', 'calendar', 'compare', 'findings'] as $tab) {
            $document = exporter::build($state, $tab, $this->report_page_for($course, $state, $tab), $renderer);
            $lines = array_column($document->headerlines, 'value', 'label');
            $this->assertArrayHasKey($label, $lines, $tab);
            // The same text as the status card: the oldest prepared view served, or the last
            // aggregation when none was served.
            $this->assertSame(report_page::freshness_text(), $lines[$label], $tab);
        }

        // Without prepared views, the data age is the time since the last aggregation.
        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');
        snapshot::reset_request_state();
        $document = exporter::build($state, 'map', $this->report_page_for($course, $state, 'map'), $renderer);
        $this->assertStringStartsWith('Updated 10 mins', array_column($document->headerlines, 'value', 'label')[$label]);
    }

    /**
     * Every tab's document carries the story of its PDF, headed by the tab's name.
     */
    public function test_every_tab_document_carries_its_story(): void {
        [$course, $renderer] = $this->course_and_renderer();
        $state = view_state::from_array($course, []);
        foreach (['map', 'calendar', 'compare', 'findings'] as $tab) {
            $document = exporter::build($state, $tab, $this->report_page_for($course, $state, $tab), $renderer);
            $this->assertNotNull($document->story, $tab);
            $this->assertSame(get_string('tab:' . $tab, 'local_datacurso_heatmap'), $document->story->heading, $tab);
            $this->assertNotEmpty($document->story->overview, $tab);
        }
    }

    /**
     * A course without students tells its map as a single "no students" sentence.
     */
    public function test_map_story_of_a_course_without_data_is_the_empty_state(): void {
        [$course, $renderer] = $this->course_and_renderer();
        $state = view_state::from_array($course, []);

        $document = exporter::build($state, 'map', $this->report_page_for($course, $state, 'map'), $renderer);

        $this->assertTrue($document->story->is_empty_state());
        $this->assertSame(
            get_string('story:empty:nostudents', 'local_datacurso_heatmap'),
            $document->story->overview[0]->text
        );
    }

    /**
     * With the default range (the previous period), the comparison download still names period B.
     */
    public function test_compare_download_with_the_default_range_names_period_b(): void {
        [$course, $renderer] = $this->course_and_renderer();
        $state = view_state::from_array($course, []);
        $compare = $state->compare();
        $this->assertFalse($compare['submitted'], 'the default range is not a submitted one');

        $document = exporter::build($state, 'compare', $this->report_page_for($course, $state, 'compare'), $renderer);

        $values = array_column($document->headerlines, 'value', 'label');
        $periodb = get_string('export:compare:periodb', 'local_datacurso_heatmap');
        $this->assertArrayHasKey($periodb, $values);
        $this->assertSame($compare['from'] . ' – ' . $compare['to'], $values[$periodb]);
    }

    /**
     * The comparison summary keeps its words in Excel: "from 39% to 54% (...)", never a bare number.
     */
    public function test_compare_summary_shows_the_change_as_text(): void {
        $kpi = [
            'avgreachbefore' => 39,
            'avgreachafter' => 54,
            'avgreachchange' => ['deltadisplay' => 'from 39% to 54% (+15 points, +38%)', 'deltadirection' => 'up'],
            'avgtimebefore' => '2 mins',
            'avgtimeafter' => '3 mins',
            'bigdropcount' => 1,
        ];

        $section = compare_export::kpi_section($kpi);

        $reach = $section->rows[0][1];
        $this->assertSame('from 39% to 54% (+15 points, +38%)', $reach->text);
        $this->assertNull($reach->number, 'written as text, not as the bare number 15');
        $this->assertTrue($reach->positive, 'still coloured as a gain');
        $this->assertSame('from 2 mins to 3 mins', $section->rows[1][1]->text);
        $this->assertSame('1', $section->rows[2][1]->text);
    }

    /**
     * Long activity and section names wrap in Excel on every tab that lists activities.
     */
    public function test_activity_and_section_columns_wrap_in_excel(): void {
        [$course, $renderer] = $this->course_and_renderer();
        $state = view_state::from_array($course, []);
        $expected = ['map' => [0, 1], 'compare' => [0, 1], 'findings' => [3]];
        foreach ($expected as $tab => $columns) {
            $document = exporter::build($state, $tab, $this->report_page_for($course, $state, $tab), $renderer);
            $section = flat_sheet_layout::main_section($document);
            foreach ($columns as $col) {
                $this->assertTrue(!empty($section->columns[$col]['wrap']), $tab . ' column ' . $col);
            }
        }
    }
}
