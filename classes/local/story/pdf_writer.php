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
    /** @var string[] Chapters short enough to start with less room left on the page. */
    private const SHORT_CHAPTERS = ['closing', 'howto'];

    /** @var float Room the short chapters need below their title, in mm. */
    private const SHORT_ROOM_MM = 25.0;

    /** @var float Font size of the reading guide, in points. */
    private const GUIDE_PT = 8.0;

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
     * One chapter: title, the sentence that leads into it, its visual and its sentences.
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
        $room = in_array($key, self::SHORT_CHAPTERS, true) ? self::SHORT_ROOM_MM : pdf_blocks::CHAPTER_ROOM_MM;
        pdf_blocks::chapter_title($pdf, $canvas, $palette, narrative::title($key), $room);
        $figures = !$story['suppressed'] && $story['emptyreason'] === '';
        if ($figures) {
            pdf_blocks::bridge($pdf, $canvas, $palette, narrative::bridge($key));
        }
        if (!$figures || !self::has_visual($story, $key)) {
            pdf_blocks::sentences($pdf, $canvas, $palette, $sentences);
            return;
        }
        [$before, $after] = self::split($story, $key, $sentences);
        pdf_blocks::sentences($pdf, $canvas, $palette, $before);
        self::visual($pdf, $canvas, $story, $key, $palette);
        if ($key === 'howto') {
            self::two_columns($pdf, $canvas, $after);
            return;
        }
        pdf_blocks::sentences($pdf, $canvas, $palette, $after);
    }

    /**
     * The sentences a chapter writes before and after its visual. Cards, bars and the closing
     * already show every item: only their introduction is written, before them; every other
     * chapter writes its sentences below its visual.
     *
     * @param array $story Story.
     * @param string $key Chapter key.
     * @param string[] $sentences Chapter sentences.
     * @return array{0: string[], 1: string[]} Sentences before and after.
     */
    private static function split(array $story, string $key, array $sentences): array {
        if (in_array($key, ['stars', 'nudges', 'actions'], true)) {
            return [array_slice($sentences, 0, 1), []];
        }
        if ($key === 'sections') {
            // Only the path sentence: the per-section sentences are the bars.
            return [array_filter([narrative::sections_trend($story['sections'])]), []];
        }
        if ($key === 'closing') {
            return [[], []];
        }
        return [[], $sentences];
    }

    /**
     * Draw the visual of one chapter.
     *
     * @param \pdf $pdf Document.
     * @param pdf_canvas $canvas Canvas.
     * @param array $story Story.
     * @param string $key Chapter key.
     * @param theme_palette $palette Accent colours.
     * @return void
     */
    private static function visual(\pdf $pdf, pdf_canvas $canvas, array $story, string $key, theme_palette $palette): void {
        $population = (int) $story['population'];
        match ($key) {
            'summary' => pdf_visuals::big_numbers($pdf, $canvas, $story, $palette),
            'movement' => pdf_visuals::change($pdf, $canvas, $story, $palette),
            'when' => pdf_visuals::daily_bars($pdf, $canvas, $story['trend']['days'], $palette, narrative::quiet_band($story)),
            'sections' => pdf_visuals::section_bars($pdf, $canvas, $story['sections'], $population, $palette),
            'stars' => pdf_cards::cards($pdf, $canvas, $story['stars'], $population, $palette),
            'nudges' => pdf_cards::cards($pdf, $canvas, $story['nudges'], $population, $palette),
            'actions' => pdf_cards::action_cards($pdf, $canvas, narrative::action_cards($story), $palette),
            'closing' => pdf_blocks::closing($pdf, $canvas, $palette, narrative::closing($story)),
            'howto' => pdf_visuals::legend($pdf, $canvas),
        };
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
            'actions' => (bool) $story['suggestions'],
            'closing' => true,
            'howto' => true,
        ];
        return $available[$key];
    }

    /**
     * The reading guide's sentences in two columns of small print, so the guide fits under the
     * closing instead of opening a page of its own.
     *
     * @param \pdf $pdf Document.
     * @param pdf_canvas $canvas Canvas.
     * @param string[] $sentences Sentences.
     * @return void
     */
    private static function two_columns(\pdf $pdf, pdf_canvas $canvas, array $sentences): void {
        $gap = 6.0;
        $width = ($canvas->width - $gap) / 2;
        $half = (int) ceil(count($sentences) / 2);
        $columns = [array_slice($sentences, 0, $half), array_slice($sentences, $half)];
        $pdf->SetFont('freesans', '', self::GUIDE_PT);
        $pdf->SetTextColor(...pdf_cell_colors::TEXT);
        $heights = array_map(fn(array $column): float => array_sum(array_map(
            fn(string $sentence): float => $pdf->getStringHeight($width, $sentence) + 1,
            $column
        )), $columns);
        $canvas->ensure_room($pdf, max($heights));
        $top = $pdf->GetY();
        foreach ($columns as $index => $column) {
            $x = $canvas->margin + $index * ($width + $gap);
            $pdf->SetY($top);
            foreach ($column as $sentence) {
                $pdf->MultiCell($width, 3.5, $sentence, 0, 'L', false, 1, $x);
                $pdf->Ln(1);
            }
        }
        $pdf->SetXY($canvas->margin, $top + max($heights));
    }
}
