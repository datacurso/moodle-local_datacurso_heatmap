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

use local_datacurso_heatmap\local\config;
use local_datacurso_heatmap\local\story\pdf_blocks;
use local_datacurso_heatmap\local\story\pdf_canvas;

/**
 * The story pages of the institutional PDF ({@see \local_datacurso_heatmap\local\institutional\story}),
 * from the general to the detail: a cover line, the figures and their reading, the subcategories
 * as bars, the courses and the cold activities, the closing cards, the privacy policy and the
 * report details. Each chapter after the first opens with a bridge sentence. Every drawing is a shared {@see pdf_blocks} block on a landscape
 * {@see pdf_canvas}; this class only puts them in order.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class pdf_institutional_page {
    /** @var float Room the closing needs below its title (its bridge and three cards), in mm. */
    private const CLOSING_ROOM_MM = 46.0;

    /** @var float Line height of a report detail, in mm. */
    private const DETAIL_LINE_MM = 4.0;

    /**
     * Render the story on a new page. A story without figures (too little data in the whole
     * subtree) is its sentence and the report details alone.
     *
     * @param \pdf $pdf Target document.
     * @param document $document Owning document (its header lines are the report details).
     * @param story $story The institutional story.
     * @param theme_palette $palette Theme colours.
     * @return void
     */
    public static function render(\pdf $pdf, document $document, story $story, theme_palette $palette): void {
        $canvas = pdf_canvas::landscape();
        $pdf->AddPage();
        self::cover($pdf, $canvas, $document, $story, $palette);
        if (!$story->figures) {
            // Too little data: the one sentence, without empty charts or closing cards.
            self::sentences($pdf, $canvas, $palette, self::texts($story->overview));
            self::report_details($pdf, $canvas, $document, $palette);
            return;
        }
        pdf_blocks::chapter_title($pdf, $canvas, $palette, self::str('inststory:chapter:overview'));
        pdf_blocks::figures($pdf, $canvas, $palette, $story->figures);
        self::sentences($pdf, $canvas, $palette, self::texts($story->overview));

        if ($story->bars || $story->barstitle !== '') {
            pdf_blocks::chapter_title($pdf, $canvas, $palette, self::str('inststory:chapter:subcategories'));
            pdf_blocks::bridge($pdf, $canvas, $palette, self::str('inststory:bridge:subcategories'));
            self::sentences($pdf, $canvas, $palette, array_filter([$story->barstitle]));
            pdf_blocks::bars($pdf, $canvas, $palette, $story->bars);
        }
        if ($story->details) {
            pdf_blocks::chapter_title($pdf, $canvas, $palette, self::str('inststory:chapter:courses'));
            pdf_blocks::bridge($pdf, $canvas, $palette, self::str('inststory:bridge:courses'));
            self::sentences($pdf, $canvas, $palette, self::texts($story->details));
        }
        pdf_blocks::chapter_title($pdf, $canvas, $palette, self::str('story:chapter:closing'), self::CLOSING_ROOM_MM);
        pdf_blocks::bridge($pdf, $canvas, $palette, self::str('inststory:bridge:closing'));
        pdf_blocks::closing($pdf, $canvas, $palette, $story->closing);
        self::report_details($pdf, $canvas, $document, $palette);
    }

    /**
     * The title, then in grey the category and the period the figures cover.
     *
     * @param \pdf $pdf Target document.
     * @param pdf_canvas $canvas Canvas.
     * @param document $document Owning document.
     * @param story $story Story.
     * @param theme_palette $palette Theme colours.
     * @return void
     */
    private static function cover(\pdf $pdf, pdf_canvas $canvas, document $document, story $story, theme_palette $palette): void {
        $pdf->SetFillColor(...$palette->primary_rgb());
        $pdf->Rect($canvas->margin, $pdf->GetY(), $canvas->width, 1.5, 'F');
        $pdf->Ln(4);
        $pdf->SetTextColor(...$palette->title_rgb());
        $pdf->SetFont('freesans', 'B', 20);
        $pdf->MultiCell($canvas->width, 10, $story->heading, 0, 'L', false, 1, $canvas->margin);
        $pdf->SetTextColor(...pdf_cell_colors::TEXT);
        $pdf->SetFont('freesans', 'B', 12);
        $pdf->MultiCell($canvas->width, 7, $document->footerlabel, 0, 'L', false, 1, $canvas->margin);
        $pdf->SetTextColor(...pdf_cell_colors::MUTED);
        $pdf->SetFont('freesans', '', 9);
        $pdf->MultiCell($canvas->width, 5, self::str('inststory:period'), 0, 'L', false, 1, $canvas->margin);
        $pdf->Ln(1);
    }

    /**
     * Sentences, each on a new page when it does not fit above the footer.
     *
     * @param \pdf $pdf Target document.
     * @param pdf_canvas $canvas Canvas.
     * @param theme_palette $palette Theme colours.
     * @param string[] $lines Sentences.
     * @return void
     */
    private static function sentences(\pdf $pdf, pdf_canvas $canvas, theme_palette $palette, array $lines): void {
        $pdf->SetFont('freesans', '', 10);
        foreach ($lines as $line) {
            $canvas->ensure_room($pdf, $pdf->getStringHeight($canvas->width, $line) + 1);
            pdf_blocks::sentences($pdf, $canvas, $palette, [$line]);
        }
    }

    /**
     * The plain text of story points (a key figure goes before its sentence).
     *
     * @param story_point[] $points Points.
     * @return string[]
     */
    private static function texts(array $points): array {
        return array_map(fn(story_point $point): string => trim($point->figure . ' ' . $point->text), $points);
    }

    /**
     * The privacy policy and the report details, in small grey print at the end of the story.
     *
     * @param \pdf $pdf Target document.
     * @param pdf_canvas $canvas Canvas.
     * @param document $document Owning document.
     * @param theme_palette $palette Theme colours.
     * @return void
     */
    private static function report_details(\pdf $pdf, pdf_canvas $canvas, document $document, theme_palette $palette): void {
        $lines = [self::str('inst:policy', config::min_cohort_size())];
        foreach ($document->headerlines as $line) {
            $lines[] = $line['label'] . ': ' . $line['value'];
        }
        $pdf->SetFont('freesans', '', 8);
        $height = 8.0;
        foreach ($lines as $line) {
            $height += $pdf->getNumLines($line, $canvas->width) * self::DETAIL_LINE_MM;
        }
        $canvas->ensure_room($pdf, $height);
        $pdf->Ln(2);
        $pdf->SetFont('freesans', 'B', 10);
        $pdf->SetTextColor(...$palette->title_rgb());
        $pdf->MultiCell($canvas->width, 6, self::str('export:reportdata'), 0, 'L', false, 1, $canvas->margin);
        $pdf->SetFont('freesans', '', 8);
        $pdf->SetTextColor(...pdf_cell_colors::MUTED);
        foreach ($lines as $line) {
            $pdf->MultiCell($canvas->width, self::DETAIL_LINE_MM, $line, 0, 'L', false, 1, $canvas->margin);
        }
        $pdf->SetTextColor(...pdf_cell_colors::TEXT);
    }

    /**
     * A language string of the plugin.
     *
     * @param string $key String key.
     * @param mixed $a Placeholder value.
     * @return string
     */
    private static function str(string $key, $a = null): string {
        return get_string($key, 'local_datacurso_heatmap', $a);
    }
}
