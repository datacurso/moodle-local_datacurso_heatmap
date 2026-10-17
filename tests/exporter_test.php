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
 */
final class exporter_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        snapshot::reset_request_state();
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

    public function test_map_document_has_map_then_filtros_sections(): void {
        [$course, $renderer] = $this->course_and_renderer();
        $state = view_state::from_array($course, []);
        $reportpage = $this->report_page_for($course, $state, 'map');

        $document = exporter::build($state, 'map', $reportpage, $renderer);

        $this->assertSame(['map', 'filtros'], array_map(fn($s) => $s->key, $document->sections));
        $this->assertNotEmpty($document->headerlines);
        $this->assertSame(get_string('export:title', 'local_datacurso_heatmap'), $document->title);
    }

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

    public function test_compare_document_has_compare_then_filtros_sections(): void {
        [$course, $renderer] = $this->course_and_renderer();
        $state = view_state::from_array($course, []);
        $reportpage = $this->report_page_for($course, $state, 'compare');

        $document = exporter::build($state, 'compare', $reportpage, $renderer);

        $this->assertSame(['compare', 'filtros'], array_map(fn($s) => $s->key, $document->sections));
    }

    public function test_findings_document_has_findings_then_filtros_sections(): void {
        [$course, $renderer] = $this->course_and_renderer();
        $state = view_state::from_array($course, []);
        $reportpage = $this->report_page_for($course, $state, 'findings');

        $document = exporter::build($state, 'findings', $reportpage, $renderer);

        $this->assertSame(['findings', 'filtros'], array_map(fn($s) => $s->key, $document->sections));
    }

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
}
