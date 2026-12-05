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

namespace local_datacurso_heatmap\local\story;

use local_datacurso_heatmap\local\export\story_bar;
use local_datacurso_heatmap\local\export\story_figure;
use local_datacurso_heatmap\local\export\theme_palette;

/**
 * The shared drawing blocks of the story PDFs: the same block fits a portrait and a landscape
 * page, from the left margin to the right one and never beyond.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\story\pdf_blocks
 * @covers \local_datacurso_heatmap\local\story\pdf_canvas
 * @covers \local_datacurso_heatmap\local\story\pdf_cards
 */
final class pdf_blocks_test extends \advanced_testcase {
    /** @var float Points per millimetre, the unit of the PDF content stream. */
    private const PT_PER_MM = 72 / 25.4;

    /**
     * A new uncompressed PDF laid out on a canvas, with its first page.
     *
     * @param pdf_canvas $canvas Canvas.
     * @return \pdf
     */
    private function pdf(pdf_canvas $canvas): \pdf {
        global $CFG;
        require_once($CFG->libdir . '/pdflib.php');
        $pdf = new \pdf($canvas->orientation(), 'mm', 'A4', true, 'UTF-8');
        $pdf->SetCompression(false);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $canvas->apply($pdf);
        $pdf->AddPage();
        return $pdf;
    }

    /**
     * Draw every block once.
     *
     * @param \pdf $pdf Document.
     * @param pdf_canvas $canvas Canvas.
     * @return void
     */
    private function draw_every_block(\pdf $pdf, pdf_canvas $canvas): void {
        $palette = new theme_palette('#980000', 'brandcolor');
        pdf_blocks::chapter_title($pdf, $canvas, $palette, 'A chapter');
        pdf_blocks::bridge($pdf, $canvas, $palette, 'Now let us look at where they went.');
        pdf_blocks::sentences($pdf, $canvas, $palette, ['One sentence.', str_repeat('A long sentence. ', 40)]);
        foreach (range(1, 4) as $count) {
            $figures = array_fill(0, $count, new story_figure('40 / 40', 'Students who came in', story_figure::GOOD));
            pdf_blocks::figures($pdf, $canvas, $palette, $figures);
        }
        pdf_blocks::bars($pdf, $canvas, $palette, [
            new story_bar('Unit 1', 95, 6, '38/40 (95%) · Almost everyone'),
            new story_bar('An extremely long section name that goes on and on and on', 60, 5, '24/40 (60%)'),
            new story_bar('This period', 100, 0, '819 visits'),
        ]);
        $labels = array_map(fn(int $day): string => sprintf('%02d', $day), range(1, 31));
        $values = array_map(fn(int $day): int => $day > 23 ? 0 : $day % 9, range(1, 31));
        pdf_blocks::columns($pdf, $canvas, $palette, $labels, $values, ['start' => 23, 'length' => 8,
            'label' => 'Nobody came in'], ['Oct']);
        pdf_blocks::closing($pdf, $canvas, $palette, [
            new story_figure('The good', 'Almost everyone opened Unit 1 reading.', story_figure::GOOD),
            new story_figure('What worries', 'Fewer students reach the last section.', story_figure::WORRY),
            new story_figure('The first step', 'Remind students of Unit 2 slides.', story_figure::NEUTRAL),
        ]);
        $activity = ['cmid' => 1, 'name' => 'Reading', 'type' => 'notamodule', 'reachcount' => 3, 'reachpct' => 21,
            'avgtimeseconds' => 60, 'scrollpct' => null, 'level' => 3, 'finding' => 'coldactivity'];
        pdf_cards::cards($pdf, $canvas, [$activity], 14, $palette);
        pdf_cards::action_cards($pdf, $canvas, [
            ['type' => 'notamodule', 'name' => 'Reading', 'why' => 'Very few visits.', 'todo' => 'Remind students.'],
            ['type' => '', 'name' => '', 'why' => '', 'todo' => 'Split long readings.'],
        ], $palette);
    }

    /**
     * The rightmost x, in points, of every path and rectangle of the content stream.
     *
     * @param string $bytes PDF bytes.
     * @return float
     */
    private function rightmost(string $bytes): float {
        preg_match_all('/^((?:-?[\d.]+ )+)(m|l|c|re)$/m', $bytes, $operations, PREG_SET_ORDER);
        $this->assertNotEmpty($operations);
        $right = 0.0;
        foreach ($operations as [, $numbers, $operator]) {
            $values = array_map('floatval', explode(' ', trim($numbers)));
            $xs = $operator === 're' ? [$values[0] + $values[2]] : array_values(array_filter(
                $values,
                fn(int $index): bool => $index % 2 === 0,
                ARRAY_FILTER_USE_KEY
            ));
            $right = max($right, ...$xs);
        }
        return $right;
    }

    /**
     * The two fixed canvases and their measures.
     *
     * @return array[]
     */
    public static function canvas_provider(): array {
        return [
            'portrait' => ['portrait', 'P', 15.0, 180.0],
            'landscape' => ['landscape', 'L', 10.0, 277.0],
        ];
    }

    /**
     * Each canvas keeps its own margin and width.
     *
     * @dataProvider canvas_provider
     * @param string $factory Canvas factory.
     * @param string $orientation Page orientation.
     * @param float $margin Margin in mm.
     * @param float $width Printable width in mm.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('canvas_provider')]
    public function test_each_canvas_has_its_measures(string $factory, string $orientation, float $margin, float $width): void {
        $canvas = pdf_canvas::$factory();

        $this->assertSame($orientation, $canvas->orientation());
        $this->assertSame($margin, $canvas->margin);
        $this->assertSame($width, $canvas->width);
        $this->assertSame($margin + $width, $canvas->right());
    }

    /**
     * Every block stays inside the printable width and reaches its right edge.
     *
     * @dataProvider canvas_provider
     * @param string $factory Canvas factory.
     * @param string $orientation Page orientation.
     * @param float $margin Margin in mm.
     * @param float $width Printable width in mm.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('canvas_provider')]
    public function test_every_block_fits_the_width_of_its_canvas(
        string $factory,
        string $orientation,
        float $margin,
        float $width
    ): void {
        $this->resetAfterTest();
        $canvas = pdf_canvas::$factory();
        $pdf = $this->pdf($canvas);

        $this->draw_every_block($pdf, $canvas);

        // Read the cursor before the output: TCPDF clears its state once the document is written.
        $this->assertLessThanOrEqual($margin + $width, $pdf->GetX());
        $right = $this->rightmost($pdf->Output('', 'S'));
        $this->assertLessThanOrEqual(($margin + $width) * self::PT_PER_MM + 0.05, $right, 'nothing goes past the margin');
        $this->assertGreaterThan(($margin + $width - 2) * self::PT_PER_MM, $right, 'the blocks use the whole width');
    }

    public function test_a_block_too_tall_for_the_room_left_starts_a_new_page(): void {
        $this->resetAfterTest();
        $canvas = pdf_canvas::portrait();
        $pdf = $this->pdf($canvas);
        $pdf->SetY($pdf->getPageHeight() - $canvas->bottom - 10);

        $canvas->ensure_room($pdf, 20);

        $this->assertSame(2, $pdf->getNumPages());
        $canvas->ensure_room($pdf, 20);
        $this->assertSame(2, $pdf->getNumPages(), 'enough room on the new page');
    }

    public function test_a_long_figure_value_shrinks_to_fit_its_box(): void {
        $this->resetAfterTest();
        $canvas = pdf_canvas::landscape();
        $pdf = $this->pdf($canvas);
        $width = ($canvas->width - 8) / 3;

        $this->assertSame(18.0, pdf_blocks::figure_font_size($pdf, '41 % → 49 %', $width), 'a value that fits keeps its size');
        $long = '6 minutos 36 segundos → 8 minutos 21 segundos';
        $size = pdf_blocks::figure_font_size($pdf, $long, $width);
        $this->assertLessThan(18.0, $size);
        $pdf->SetFont('freesans', 'B', $size);
        $this->assertLessThanOrEqual($width - 4, $pdf->GetStringWidth($long), 'the value fits inside its box');
        $this->assertGreaterThanOrEqual(10.0, pdf_blocks::figure_font_size($pdf, str_repeat('very long ', 20), $width));
    }

    public function test_the_figures_and_closing_cards_print_their_texts(): void {
        $this->resetAfterTest();
        $canvas = pdf_canvas::landscape();
        $pdf = $this->pdf($canvas);

        $this->draw_every_block($pdf, $canvas);

        $bytes = $pdf->Output('', 'S');
        foreach (
            ['Students who came in', 'The good', 'What worries', 'The first step', 'Nobody came in', 'Remind students.',
                'Split long readings.', 'Now let us look at where they went.'] as $text
        ) {
            $this->assertStringContainsString(\core_text::convert($text, 'utf-8', 'utf-16be'), $bytes, $text);
        }
    }
}
