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

/**
 * A course tab's PDF told as a story: page 1 with "In short", "Point by point" and the report
 * details at its foot, then one table per page with only its title; no "Filters" page.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\export\pdf_story_page
 * @covers \local_datacurso_heatmap\local\export\pdf_writer
 * @covers \local_datacurso_heatmap\local\export\document
 */
final class pdf_story_page_test extends \advanced_testcase {
    /** @var string[] Temp files to clean up. */
    private array $tempfiles = [];

    protected function tearDown(): void {
        foreach ($this->tempfiles as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        parent::tearDown();
    }

    /**
     * The report details of a course download.
     *
     * @return array
     */
    private function headerlines(): array {
        $label = fn(string $key): string => get_string('export:filter:' . $key, 'local_datacurso_heatmap');
        return [
            ['label' => $label('course'), 'value' => 'Demo course'],
            ['label' => $label('tab'), 'value' => 'Course map'],
            ['label' => $label('period'), 'value' => '2026-10-01 → 2026-10-31'],
            ['label' => $label('group'), 'value' => 'Everyone'],
            ['label' => $label('generated'), 'value' => '2026-11-25 10:00'],
        ];
    }

    /**
     * A small table section.
     *
     * @param string $key Section key.
     * @param string $title Section title.
     * @return section
     */
    private function table(string $key, string $title): section {
        return new section($key, $title, [
            ['label' => 'Activity', 'width' => 20.0, 'weight' => 1.0],
            ['label' => 'Value', 'width' => 20.0, 'weight' => 1.0],
        ], [[cell::text('Forum'), cell::text('80%')]]);
    }

    /**
     * A story with one overview sentence and the given details.
     *
     * @param story_point[] $details Point-by-point sentences.
     * @return story
     */
    private function story(array $details = []): story {
        return new story('Course map', [new story_point('activities have data in this period.', '3 of 5')], $details);
    }

    /**
     * Write a document with the test palette and return the PDF bytes.
     *
     * @param document $document Document.
     * @return string
     */
    private function write(document $document): string {
        $path = sys_get_temp_dir() . '/dchm_story_' . uniqid() . '.pdf';
        $this->tempfiles[] = $path;
        pdf_writer::write($document, $path, new theme_palette('#980000', 'brandcolor'));
        return file_get_contents($path);
    }

    /**
     * How a text appears in the uncompressed PDF: the Unicode font draws UTF-16BE code units.
     *
     * @param string $text Plain text.
     * @return string
     */
    private function pdf_text(string $text): string {
        return \core_text::convert($text, 'utf-8', 'utf-16be');
    }

    /**
     * Pages of a PDF.
     *
     * @param string $bytes PDF bytes.
     * @return int
     */
    private function pages(string $bytes): int {
        return preg_match_all('/\/Type\s*\/Page(?!s)/', $bytes);
    }

    public function test_story_page_comes_first_then_one_table_per_page_without_filters(): void {
        $sections = [$this->table('map', 'Map'), $this->table('filtros', 'Filters')];
        $document = new document('Export', $this->headerlines(), $sections, '', '', false, $this->story());

        $bytes = $this->write($document);

        $this->assertSame(2, $this->pages($bytes), 'the story page, then the map table');
        $sentence = strpos($bytes, $this->pdf_text('activities have data in this period.'));
        $title = strpos($bytes, $this->pdf_text('Map'));
        $this->assertNotFalse($sentence);
        $this->assertNotFalse($title);
        $this->assertLessThan($title, $sentence, 'the story comes before the first table');
        $this->assertStringNotContainsString($this->pdf_text('Filters'), $bytes, 'no filters page');
        $this->assertStringContainsString($this->pdf_text('3 of 5'), $bytes);
    }

    public function test_story_page_has_its_headings_and_the_report_details_once(): void {
        $details = [new story_point('Unit 1: 2 of 3 activities with data.')];
        $sections = [$this->table('map', 'Map'), $this->table('filtros', 'Filters')];
        $document = new document('Export', $this->headerlines(), $sections, '', '', false, $this->story($details));

        $bytes = $this->write($document);

        foreach (['export:story:overview', 'export:story:details', 'export:reportdata'] as $key) {
            $heading = get_string($key, 'local_datacurso_heatmap');
            $this->assertStringContainsString($this->pdf_text($heading), $bytes, $key);
        }
        $group = get_string('export:filter:group', 'local_datacurso_heatmap') . ': Everyone';
        $this->assertSame(1, substr_count($bytes, $this->pdf_text($group)), 'the report details appear once');
        $this->assertStringContainsString($this->pdf_text('Demo course · 2026-10-01 → 2026-10-31 · Everyone'), $bytes);
        $titlecolour = 'q ' . sprintf('%.6F %.6F %.6F rg', 0x98 / 255, 0, 0) . ' BT';
        $this->assertStringContainsString($titlecolour, $bytes, 'titles in the theme colour');
    }

    public function test_story_without_details_has_no_point_by_point_heading(): void {
        $document = new document('Export', $this->headerlines(), [$this->table('map', 'Map')], '', '', false, $this->story());

        $bytes = $this->write($document);

        $heading = get_string('export:story:details', 'local_datacurso_heatmap');
        $this->assertStringNotContainsString($this->pdf_text($heading), $bytes);
    }

    public function test_compare_summary_table_is_left_to_the_story(): void {
        $sections = [$this->table('comparekpi', 'Summary'), $this->table('compare', 'Before-after')];
        $document = new document('Export', $this->headerlines(), $sections, '', 'compare', false, $this->story());

        $bytes = $this->write($document);

        $this->assertSame(2, $this->pages($bytes));
        $this->assertStringNotContainsString($this->pdf_text('Summary'), $bytes);
        $this->assertStringContainsString($this->pdf_text('Before-after'), $bytes);
    }

    public function test_full_calendar_grid_still_fits_on_one_page_after_the_story(): void {
        $columns = [['label' => 'Date', 'width' => 12.0, 'weight' => 25.0]];
        for ($hour = 0; $hour < 24; $hour++) {
            $columns[] = ['label' => sprintf('%02d', $hour), 'width' => 4.0, 'weight' => 10.5];
        }
        $rows = [];
        for ($day = 1; $day <= 31; $day++) {
            $rows[] = array_merge([cell::text('Day ' . $day)], array_fill(0, 24, cell::heat('3', 3.0, 2)));
        }
        $legend = [['level' => 1, 'text' => '0'], ['level' => 0, 'text' => '— No data']];
        $calendar = new section('calendar', 'Calendar', $columns, $rows, 1, [1, 1], null, false, $legend, 4.6, 'students');
        $document = new document('Export', $this->headerlines(), [$calendar], '', '', false, $this->story());

        $bytes = $this->write($document);

        $this->assertSame(2, $this->pages($bytes), 'the 31x24 grid starts on page 2 and is not split');
    }

    /**
     * A plain one-line table of the given number of rows, like the daily trend.
     *
     * @param int $count Rows.
     * @return section
     */
    private function long_table(int $count): section {
        $rows = [];
        for ($day = 1; $day <= $count; $day++) {
            $rows[] = [cell::text('Day ' . $day), cell::text((string) $day)];
        }
        return new section('trend', 'Trend', [
            ['label' => 'Date', 'width' => 20.0, 'weight' => 1.0],
            ['label' => 'Students', 'width' => 20.0, 'weight' => 1.0],
        ], $rows);
    }

    public function test_month_long_trend_table_stays_on_one_page_without_orphan_rows(): void {
        $document = new document('Export', $this->headerlines(), [$this->long_table(31)], '', '', false, $this->story());

        $bytes = $this->write($document);

        $this->assertSame(2, $this->pages($bytes), 'the 31 rows are compacted onto the table page');
        $this->assertStringContainsString($this->pdf_text('Day 31'), $bytes);
    }

    public function test_table_too_long_to_compact_still_breaks_and_repeats_its_header(): void {
        $document = new document('Export', $this->headerlines(), [$this->long_table(60)], '', '', false, $this->story());

        $bytes = $this->write($document);

        $this->assertSame(3, $this->pages($bytes));
        $this->assertSame(2, substr_count($bytes, $this->pdf_text('Students')), 'header row on both table pages');
        $this->assertStringContainsString($this->pdf_text('Day 60'), $bytes);
    }

    public function test_empty_state_story_prints_only_its_sentence_page(): void {
        $story = story::empty_state('Course map', 'There is no data in the selected period.');
        $sections = [$this->table('map', 'Map'), $this->long_table(3)];
        $document = new document('Export', $this->headerlines(), $sections, '', '', false, $story);

        $bytes = $this->write($document);

        $this->assertSame(1, $this->pages($bytes), 'no table pages after an empty state');
        $this->assertStringContainsString($this->pdf_text('There is no data in the selected period.'), $bytes);
        $this->assertStringNotContainsString($this->pdf_text('Trend'), $bytes);
    }

    public function test_many_details_flow_onto_the_next_page_and_keep_the_report_details(): void {
        $details = [];
        for ($i = 1; $i <= 40; $i++) {
            $details[] = new story_point('Unit ' . $i . ': one sentence about this section of the course.');
        }
        $sections = [$this->table('map', 'Map')];
        $document = new document('Export', $this->headerlines(), $sections, '', '', false, $this->story($details));

        $bytes = $this->write($document);

        $this->assertGreaterThanOrEqual(3, $this->pages($bytes));
        $this->assertStringContainsString($this->pdf_text('Unit 40: one sentence'), $bytes);
        $reportdata = get_string('export:reportdata', 'local_datacurso_heatmap');
        $this->assertLessThan(
            strpos($bytes, $this->pdf_text('Map')),
            strpos($bytes, $this->pdf_text($reportdata)),
            'the report details close the story, before the tables'
        );
    }

    public function test_compare_subtitle_uses_period_a(): void {
        $lines = $this->headerlines();
        $lines[2]['label'] = get_string('export:compare:perioda', 'local_datacurso_heatmap');
        $document = new document('Export', $lines, [$this->table('compare', 'Before-after')], '', '', false, $this->story());

        $bytes = $this->write($document);

        $this->assertStringContainsString($this->pdf_text('Demo course · 2026-10-01 → 2026-10-31 · Everyone'), $bytes);
    }

    public function test_document_without_story_keeps_its_story_null(): void {
        $document = new document('Export', [], []);
        $this->assertNull($document->story);
        $this->assertSame('Demo course', (new document('Export', $this->headerlines(), []))->header_value('export:filter:course'));
        $this->assertSame('', (new document('Export', [], []))->header_value('export:filter:course'));
    }
}
