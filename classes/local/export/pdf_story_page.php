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

use local_datacurso_heatmap\local\story\pdf_blocks;
use local_datacurso_heatmap\local\story\pdf_canvas;

/**
 * Page 1 of a course tab's PDF: the tab's story from the general to the detail, on an A4
 * landscape {@see pdf_canvas}. The big figures, the overview ("In short"), the chart and the
 * activity cards, the point-by-point sentences, the closing and the report details at its foot,
 * the only place they appear. The visuals are drawn by {@see pdf_story_visuals} with the shared
 * story blocks; a story with nothing to tell is its one sentence.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class pdf_story_page {
    /** @var float Line height of a report detail, in mm. */
    private const DETAIL_LINE_MM = 4.0;

    /** @var float Gap between the two columns of report details, in mm. */
    private const DETAIL_GAP_MM = 6.0;

    /** @var float Room a block of sentences needs below its title before it starts on a new page. */
    private const BLOCK_ROOM_MM = 20.0;

    /** @var int[] Grey of the subtitle and the report details. */
    private const MUTED = [0x49, 0x50, 0x57];

    /** @var string[] Header lines that name the period, in order of preference. */
    private const PERIOD_KEYS = ['export:filter:period', 'export:compare:perioda'];

    /**
     * Render the story page on a new page.
     *
     * @param \pdf $pdf Target document.
     * @param document $document Owning document (its header lines are the report details).
     * @param story $story The tab's story.
     * @param theme_palette $palette Theme colours.
     * @return void
     */
    public static function render(\pdf $pdf, document $document, story $story, theme_palette $palette): void {
        $canvas = pdf_canvas::landscape();
        $pdf->AddPage();
        self::heading($pdf, $canvas, $document, $story, $palette);
        pdf_blocks::figures($pdf, $canvas, $palette, $story->figures);
        self::block($pdf, $canvas, get_string('export:story:overview', 'local_datacurso_heatmap'), $story->overview, $palette);
        pdf_story_visuals::chart($pdf, $canvas, $story, $palette);
        pdf_story_visuals::cards($pdf, $canvas, $story->cards, $palette);
        if ($story->details) {
            self::block($pdf, $canvas, get_string('export:story:details', 'local_datacurso_heatmap'), $story->details, $palette);
        }
        $pdf->SetFont('freesans', '', 8);
        $details = self::details_height($pdf, $canvas, $document);
        pdf_story_visuals::closing($pdf, $canvas, $story->closing, $palette, $details);
        self::report_details($pdf, $canvas, $document, $palette);
    }

    /**
     * The tab's name in the theme colour and, in grey, the course, the period and the group.
     *
     * @param \pdf $pdf Target document.
     * @param pdf_canvas $canvas Page measures.
     * @param document $document Owning document.
     * @param story $story The tab's story.
     * @param theme_palette $palette Theme colours.
     * @return void
     */
    private static function heading(\pdf $pdf, pdf_canvas $canvas, document $document, story $story, theme_palette $palette): void {
        $pdf->SetFont('freesans', 'B', 16);
        $pdf->SetTextColor(...$palette->title_rgb());
        $pdf->Cell(0, 9, $story->heading, 0, 1, 'L');
        $pdf->SetFont('freesans', '', 10);
        $pdf->SetTextColor(...self::MUTED);
        $subtitle = self::subtitle($document);
        $pdf->MultiCell($canvas->width, $canvas->line, $subtitle, 0, 'L', false, 1, $canvas->margin);
        $pdf->Ln(3);
    }

    /**
     * "Course · period · group", from the report details.
     *
     * @param document $document Owning document.
     * @return string
     */
    private static function subtitle(document $document): string {
        $parts = [$document->header_value('export:filter:course'), self::period($document)];
        $parts[] = $document->header_value('export:filter:group');
        $parts = array_filter($parts, fn(string $part): bool => $part !== '');
        return implode(' · ', $parts);
    }

    /**
     * The period of the report: the period line, or period A on the before / after tab.
     *
     * @param document $document Owning document.
     * @return string
     */
    private static function period(document $document): string {
        foreach (self::PERIOD_KEYS as $key) {
            $value = $document->header_value($key);
            if ($value !== '') {
                return $value;
            }
        }
        return '';
    }

    /**
     * A titled block of sentences.
     *
     * @param \pdf $pdf Target document.
     * @param pdf_canvas $canvas Page measures.
     * @param string $title Block title.
     * @param story_point[] $points Sentences.
     * @param theme_palette $palette Theme colours.
     * @return void
     */
    private static function block(\pdf $pdf, pdf_canvas $canvas, string $title, array $points, theme_palette $palette): void {
        pdf_blocks::chapter_title($pdf, $canvas, $palette, $title, self::BLOCK_ROOM_MM);
        foreach ($points as $point) {
            $canvas->ensure_room($pdf, $canvas->line * 2);
            self::sentence($pdf, $canvas, $point);
        }
        $pdf->Ln(1);
    }

    /**
     * One sentence: a bullet, its figure in bold (when it has one), then its text.
     *
     * @param \pdf $pdf Target document.
     * @param pdf_canvas $canvas Page measures.
     * @param story_point $point Sentence.
     * @return void
     */
    private static function sentence(\pdf $pdf, pdf_canvas $canvas, story_point $point): void {
        $pdf->SetX($canvas->margin);
        $pdf->SetTextColor(...pdf_cell_colors::TEXT);
        $pdf->SetFont('freesans', '', 10);
        $pdf->Write($canvas->line, '•  ');
        if ($point->figure !== '') {
            $pdf->SetFont('freesans', 'B', 10);
            $pdf->Write($canvas->line, $point->figure . ' ');
            $pdf->SetFont('freesans', '', 10);
        }
        $pdf->Write($canvas->line, $point->text);
        $pdf->Ln($canvas->line + 1);
    }

    /**
     * The report details at the foot of the page, in two columns, or on the next page when they do
     * not fit (the closing then went there with them, see {@see pdf_story_visuals::closing()}).
     *
     * @param \pdf $pdf Target document.
     * @param pdf_canvas $canvas Page measures.
     * @param document $document Owning document.
     * @param theme_palette $palette Theme colours.
     * @return void
     */
    private static function report_details(\pdf $pdf, pdf_canvas $canvas, document $document, theme_palette $palette): void {
        $lines = self::detail_lines($document);
        $pdf->SetFont('freesans', '', 8);
        $needed = self::details_height($pdf, $canvas, $document);
        $canvas->ensure_room($pdf, $needed);
        $bottom = $pdf->getPageHeight() - $canvas->bottom;
        $pdf->SetY(max($pdf->GetY(), $bottom - $needed));
        $pdf->SetFont('freesans', 'B', 10);
        $pdf->SetTextColor(...$palette->title_rgb());
        $pdf->Cell(0, 6, get_string('export:reportdata', 'local_datacurso_heatmap'), 0, 1, 'L');
        $pdf->SetFont('freesans', '', 8);
        $pdf->SetTextColor(...self::MUTED);
        $top = $pdf->GetY();
        $page = $pdf->getPage();
        $width = self::column_width($canvas);
        $end = $top;
        foreach (self::detail_columns($lines) as $index => $column) {
            $pdf->setPage($page);
            $pdf->SetY($top);
            $x = $canvas->margin + $index * ($width + self::DETAIL_GAP_MM);
            foreach ($column as $line) {
                $pdf->MultiCell($width, self::DETAIL_LINE_MM, $line, 0, 'L', false, 1, $x);
            }
            $end = max($end, $pdf->GetY());
        }
        $pdf->SetXY($canvas->margin, $end);
        $pdf->SetTextColor(...pdf_cell_colors::TEXT);
    }

    /**
     * The report details in two columns, the first half on the left, so they take half the height.
     *
     * @param string[] $lines Lines.
     * @return string[][]
     */
    private static function detail_columns(array $lines): array {
        if (!$lines) {
            return [];
        }
        return array_chunk($lines, (int) ceil(count($lines) / 2));
    }

    /**
     * Width of one column of report details.
     *
     * @param pdf_canvas $canvas Page measures.
     * @return float
     */
    private static function column_width(pdf_canvas $canvas): float {
        return ($canvas->width - self::DETAIL_GAP_MM) / 2;
    }

    /**
     * The report details as "label: value" lines.
     *
     * @param document $document Owning document.
     * @return string[]
     */
    private static function detail_lines(document $document): array {
        return array_map(fn(array $line): string => $line['label'] . ': ' . $line['value'], $document->headerlines);
    }

    /**
     * Room the report details take with their title, in mm.
     *
     * @param \pdf $pdf Target document, with the details font set.
     * @param pdf_canvas $canvas Page measures.
     * @param document $document Owning document.
     * @return float
     */
    private static function details_height(\pdf $pdf, pdf_canvas $canvas, document $document): float {
        return 10.0 + self::lines_height($pdf, $canvas, self::detail_lines($document));
    }

    /**
     * Height of the report details, each line wrapped to its column: the taller of the two.
     *
     * @param \pdf $pdf Target document, with the details font set.
     * @param pdf_canvas $canvas Page measures.
     * @param string[] $lines Lines.
     * @return float
     */
    private static function lines_height(\pdf $pdf, pdf_canvas $canvas, array $lines): float {
        $width = self::column_width($canvas);
        $height = 0.0;
        foreach (self::detail_columns($lines) as $column) {
            $columnheight = 0.0;
            foreach ($column as $line) {
                $columnheight += $pdf->getNumLines($line, $width) * self::DETAIL_LINE_MM;
            }
            $height = max($height, $columnheight);
        }
        return $height;
    }
}
