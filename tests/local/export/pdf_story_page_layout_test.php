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
 * The layout of a course tab's story page: the report details never stand alone on a page, the
 * closing cards draw the glyph of their part, and the daily chart follows the hours chart.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\export\pdf_story_page
 * @covers \local_datacurso_heatmap\local\export\pdf_story_visuals
 * @covers \local_datacurso_heatmap\local\story\pdf_blocks
 */
final class pdf_story_page_layout_test extends \advanced_testcase {
    /** @var string Component. */
    private const COMPONENT = 'local_datacurso_heatmap';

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
     * Write a story with eleven report details (as a real download has) and return the PDF bytes.
     *
     * @param story $story Story.
     * @return string
     */
    private function write(story $story): string {
        $lines = [];
        foreach (range(1, 11) as $index) {
            $lines[] = ['label' => 'Detail ' . $index, 'value' => 'Value ' . $index];
        }
        $document = new document('Export', $lines, [], '', '', false, $story);
        $path = sys_get_temp_dir() . '/dchm_tablayout_' . uniqid() . '.pdf';
        $this->tempfiles[] = $path;
        pdf_writer::write($document, $path, new theme_palette('#980000', 'brandcolor'));
        return file_get_contents($path);
    }

    /**
     * How a text appears in the uncompressed PDF.
     *
     * @param string $text Plain text.
     * @return string
     */
    private function pdf_text(string $text): string {
        return \core_text::convert($text, 'utf-8', 'utf-16be');
    }

    /**
     * The content streams of a PDF, one per page, in page order.
     *
     * @param string $bytes PDF bytes.
     * @return string[]
     */
    private function page_streams(string $bytes): array {
        preg_match_all('/stream\r?\n(.*?)endstream/s', $bytes, $matches);
        return array_values(array_filter($matches[1], fn(string $stream): bool => str_contains($stream, ' Tf')));
    }

    /**
     * A story with figures, an overview, the given number of details and a closing.
     *
     * @param int $details Point-by-point sentences.
     * @param array|null $daily Daily chart, or null.
     * @return story
     */
    private function story(int $details, ?array $daily = null): story {
        $points = [];
        for ($index = 1; $index <= $details; $index++) {
            $points[] = new story_point('Section ' . $index . ': fine.');
        }
        $columns = null;
        if ($daily !== null) {
            $columns = ['labels' => array_map(fn(int $hour): string => sprintf('%02d', $hour), range(0, 23)),
                'values' => array_fill(0, 24, 2), 'quiet' => null, 'caption' => 'Each column is one hour.'];
        }
        return new story(
            'Course map',
            [new story_point('The course reads well.')],
            $points,
            false,
            [new story_figure('3 / 5', 'Activities with data')],
            [],
            '',
            $columns,
            [],
            [
                tab_story::closing_card('good', 'Nothing stands out yet.', false),
                tab_story::closing_card('worry', 'Nothing is far behind.', false),
                tab_story::closing_card('step', 'Look again in a week.', false),
            ],
            $daily
        );
    }

    public function test_report_details_never_stand_alone_on_a_page(): void {
        $this->resetAfterTest();
        $title = $this->pdf_text(get_string('export:reportdata', self::COMPONENT));
        $closing = $this->pdf_text(get_string('tabstory:closing:title', self::COMPONENT));

        foreach (range(0, 30) as $details) {
            $pages = $this->page_streams($this->write($this->story($details)));
            $withdetails = array_values(array_filter($pages, fn(string $page): bool => str_contains($page, $title)));
            $this->assertCount(1, $withdetails, $details . ' details');
            $this->assertStringContainsString($closing, $withdetails[0], 'the closing keeps the report details company with '
                . $details . ' details');
        }
    }

    public function test_closing_cards_draw_the_glyph_of_their_part(): void {
        $this->resetAfterTest();

        // Only the page content: the embedded font's binary may hold the same byte pairs by chance.
        $content = implode('', $this->page_streams($this->write($this->story(0))));

        $this->assertSame(1, substr_count($content, $this->pdf_text('»')), 'only the first step has its mark');
        $this->assertSame(1, substr_count($content, $this->pdf_text('+')), 'the good has its "+" even when neutral');
        $this->assertSame(1, substr_count($content, $this->pdf_text('!')), 'what worries has its "!" even when neutral');
    }

    public function test_the_daily_chart_follows_the_hours_chart(): void {
        $this->resetAfterTest();
        $daily = ['labels' => ['30', '31', '01', '02', '03'], 'values' => [5, 6, 0, 0, 0],
            'quiet' => ['start' => 2, 'length' => 3, 'label' => 'No movement'], 'sublabels' => [0 => 'Oct', 2 => 'Nov'],
            'caption' => 'Each column is one day.'];

        $bytes = $this->write($this->story(0, $daily));

        $hours = strpos($bytes, $this->pdf_text('Each column is one hour.'));
        $days = strpos($bytes, $this->pdf_text('Each column is one day.'));
        $this->assertNotFalse($hours);
        $this->assertNotFalse($days);
        $this->assertLessThan($days, $hours);
        foreach (['No movement', 'Oct', 'Nov'] as $text) {
            $this->assertStringContainsString($this->pdf_text($text), $bytes, $text);
        }
    }
}
