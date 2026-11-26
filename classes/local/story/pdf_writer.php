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

use local_datacurso_heatmap\local\export\heatmap_pdf;
use local_datacurso_heatmap\local\export\pdf_cell_colors;
use local_datacurso_heatmap\local\export\theme_palette;

/**
 * The course story as a PDF, A4 portrait, read from the general to the detail: a cover, then one
 * block per chapter of {@see narrative::CHAPTERS} with its title, a visual (big numbers, daily
 * bars, section bars, activity cards, the colour legend) and its sentences.
 *
 * Accents (titles, rules, big numbers, daily bars) use the theme's primary colour
 * ({@see theme_palette}); the reach colours keep the fixed heat scale of the map, and every
 * colour is written next to its level word. Only `Cell`/`MultiCell` and shapes are used, never
 * HTML. The visuals live in {@see pdf_visuals} and {@see pdf_cards}, drawn with the shared
 * {@see pdf_blocks} on a portrait {@see pdf_canvas}.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class pdf_writer {
    /**
     * Write the story to a PDF file.
     *
     * @param array $story {@see builder::build()}.
     * @param array $chapters {@see narrative::chapters()} of the same story.
     * @param string $path Destination file.
     * @param theme_palette|null $palette Accent colours; null reads the current theme.
     * @return void
     */
    public static function write(array $story, array $chapters, string $path, ?theme_palette $palette = null): void {
        global $CFG;
        require_once($CFG->libdir . '/pdflib.php');
        $palette ??= theme_palette::current();
        $canvas = pdf_canvas::portrait();
        $generated = userdate(time());
        $pdf = new heatmap_pdf((string) $story['coursename'], $generated, $canvas->orientation(), 'mm', 'A4', true, 'UTF-8');
        // Compression off, as the other downloads: the sentences stay readable in the file.
        $pdf->SetCompression(false);
        $pdf->SetCreator('Moodle');
        $pdf->SetAuthor('local_datacurso_heatmap');
        $pdf->SetTitle(get_string('story:title', 'local_datacurso_heatmap'));
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(true);
        $canvas->apply($pdf);
        $pdf->setRTL(right_to_left());
        $pdf->AddPage();
        self::cover($pdf, $canvas, $story, $chapters['cover'], $palette);
        foreach (narrative::printed_chapters($story) as $key) {
            self::chapter($pdf, $canvas, $story, $key, $chapters[$key], $palette);
        }
        $pdf->Output($path, 'F');
    }

    /**
     * The cover: title, course, period, group, data age and who generated it.
     *
     * @param \pdf $pdf Document.
     * @param pdf_canvas $canvas Canvas.
     * @param array $story Story.
     * @param string[] $sentences Cover sentences (course, period, group).
     * @param theme_palette $palette Accent colours.
     * @return void
     */
    private static function cover(\pdf $pdf, pdf_canvas $canvas, array $story, array $sentences, theme_palette $palette): void {
        global $USER;
        $pdf->SetFillColor(...$palette->primary_rgb());
        $pdf->Rect($canvas->margin, $pdf->GetY(), $canvas->width, 2, 'F');
        $pdf->Ln(6);
        $pdf->SetTextColor(...$palette->title_rgb());
        $pdf->SetFont('freesans', 'B', 24);
        $pdf->MultiCell($canvas->width, 11, narrative::title('cover'), 0, 'L');
        $pdf->SetTextColor(...pdf_cell_colors::TEXT);
        $pdf->SetFont('freesans', 'B', 15);
        $pdf->MultiCell($canvas->width, 8, (string) array_shift($sentences), 0, 'L');
        $pdf->SetFont('freesans', '', 11);
        $pdf->MultiCell($canvas->width, 6, implode(' · ', $sentences), 0, 'L');
        $pdf->SetTextColor(...pdf_cell_colors::MUTED);
        $pdf->SetFont('freesans', '', 8);
        $byline = get_string('export:filter:generatedby', 'local_datacurso_heatmap') . ': ' . fullname($USER);
        $pdf->MultiCell($canvas->width, 4.5, trim($story['freshness'] . ' · ' . $byline, ' ·'), 0, 'L');
        $pdf->Ln(4);
    }

    /**
     * One chapter: title, visual and sentences.
     *
     * @param \pdf $pdf Document.
     * @param pdf_canvas $canvas Canvas.
     * @param array $story Story.
     * @param string $key Chapter key.
     * @param string[] $sentences Chapter sentences.
     * @param theme_palette $palette Accent colours.
     * @return void
     */
    private static function chapter(
        \pdf $pdf,
        pdf_canvas $canvas,
        array $story,
        string $key,
        array $sentences,
        theme_palette $palette
    ): void {
        pdf_blocks::chapter_title($pdf, $canvas, $palette, narrative::title($key));
        if ($story['suppressed'] || $story['emptyreason'] !== '' || !self::has_visual($story, $key)) {
            pdf_blocks::sentences($pdf, $canvas, $palette, $sentences);
            return;
        }
        $population = (int) $story['population'];
        $visuals = [
            'summary' => fn() => pdf_visuals::big_numbers($pdf, $canvas, $story, $palette),
            'movement' => fn() => pdf_visuals::change($pdf, $canvas, $story, $palette),
            'when' => fn() => pdf_visuals::daily_bars($pdf, $canvas, $story['trend']['days'], $palette),
            'sections' => fn() => pdf_visuals::section_bars($pdf, $canvas, $story['sections'], $population, $palette),
            'stars' => fn() => pdf_cards::cards($pdf, $canvas, $story['stars'], $population, $palette),
            'nudges' => fn() => pdf_cards::cards($pdf, $canvas, $story['nudges'], $population, $palette),
            'howto' => fn() => pdf_visuals::legend($pdf, $canvas),
        ];
        // Cards and section bars already show every item: only the introduction of the cards is
        // written, before them; every other chapter writes its sentences below its visual.
        $before = [];
        $after = $sentences;
        if (in_array($key, ['stars', 'nudges'], true)) {
            $before = array_slice($sentences, 0, 1);
            $after = [];
        } else if ($key === 'sections') {
            $after = [];
        }
        pdf_blocks::sentences($pdf, $canvas, $palette, $before);
        $visuals[$key]();
        pdf_blocks::sentences($pdf, $canvas, $palette, $after);
    }

    /**
     * Whether a chapter of a story with figures has a visual to draw.
     *
     * @param array $story Story.
     * @param string $key Chapter key.
     * @return bool
     */
    private static function has_visual(array $story, string $key): bool {
        $available = [
            'summary' => (int) $story['movement']['views'] > 0 || (int) $story['movement']['active'] > 0,
            'movement' => $story['previous']['change'] !== null,
            'when' => $story['trend']['busiest'] !== null,
            'sections' => (bool) $story['sections'],
            'stars' => (bool) $story['stars'],
            'nudges' => (bool) $story['nudges'],
            'actions' => false,
            'howto' => true,
        ];
        return $available[$key];
    }
}
