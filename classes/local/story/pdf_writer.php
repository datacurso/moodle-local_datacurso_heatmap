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
 * HTML. The visuals live in {@see pdf_visuals} and {@see pdf_cards}.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class pdf_writer {
    /** @var float Page margin in mm. */
    public const MARGIN_MM = 15.0;

    /** @var float Printable width in mm (A4 portrait, 210 - 2 x margin). */
    public const WIDTH_MM = 180.0;

    /** @var float Room a chapter needs below its title before it starts on a new page. */
    private const CHAPTER_ROOM_MM = 45.0;

    /** @var float Bottom margin kept clear for the footer. */
    public const BOTTOM_MM = 18.0;

    /** @var float Line height of a sentence, in mm. */
    private const LINE_MM = 5.5;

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
        $generated = userdate(time());
        $pdf = new heatmap_pdf((string) $story['coursename'], $generated, 'P', 'mm', 'A4', true, 'UTF-8');
        // Compression off, as the other downloads: the sentences stay readable in the file.
        $pdf->SetCompression(false);
        $pdf->SetCreator('Moodle');
        $pdf->SetAuthor('local_datacurso_heatmap');
        $pdf->SetTitle(get_string('story:title', 'local_datacurso_heatmap'));
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(true);
        $pdf->SetMargins(self::MARGIN_MM, self::MARGIN_MM, self::MARGIN_MM);
        $pdf->SetAutoPageBreak(true, self::BOTTOM_MM);
        $pdf->setRTL(right_to_left());
        $pdf->AddPage();
        self::cover($pdf, $story, $chapters['cover'], $palette);
        foreach (array_slice(narrative::CHAPTERS, 1) as $key) {
            self::chapter($pdf, $story, $key, $chapters[$key], $palette);
        }
        $pdf->Output($path, 'F');
    }

    /**
     * The cover: title, course, period, group, data age and who generated it.
     *
     * @param \pdf $pdf Document.
     * @param array $story Story.
     * @param string[] $sentences Cover sentences (course, period, group).
     * @param theme_palette $palette Accent colours.
     * @return void
     */
    private static function cover(\pdf $pdf, array $story, array $sentences, theme_palette $palette): void {
        global $USER;
        $pdf->SetFillColor(...$palette->primary_rgb());
        $pdf->Rect(self::MARGIN_MM, $pdf->GetY(), self::WIDTH_MM, 2, 'F');
        $pdf->Ln(6);
        $pdf->SetTextColor(...$palette->title_rgb());
        $pdf->SetFont('freesans', 'B', 24);
        $pdf->MultiCell(self::WIDTH_MM, 11, narrative::title('cover'), 0, 'L');
        $pdf->SetTextColor(...pdf_cell_colors::TEXT);
        $pdf->SetFont('freesans', 'B', 15);
        $pdf->MultiCell(self::WIDTH_MM, 8, (string) array_shift($sentences), 0, 'L');
        $pdf->SetFont('freesans', '', 11);
        $pdf->MultiCell(self::WIDTH_MM, 6, implode(' · ', $sentences), 0, 'L');
        $pdf->SetTextColor(...pdf_cell_colors::MUTED);
        $pdf->SetFont('freesans', '', 8);
        $byline = get_string('export:filter:generatedby', 'local_datacurso_heatmap') . ': ' . fullname($USER);
        $pdf->MultiCell(self::WIDTH_MM, 4.5, trim($story['freshness'] . ' · ' . $byline, ' ·'), 0, 'L');
        $pdf->Ln(4);
    }

    /**
     * One chapter: title, visual and sentences.
     *
     * @param \pdf $pdf Document.
     * @param array $story Story.
     * @param string $key Chapter key.
     * @param string[] $sentences Chapter sentences.
     * @param theme_palette $palette Accent colours.
     * @return void
     */
    private static function chapter(\pdf $pdf, array $story, string $key, array $sentences, theme_palette $palette): void {
        self::title($pdf, $key, $palette);
        if ($story['suppressed'] || $story['emptyreason'] !== '' || !self::has_visual($story, $key)) {
            self::sentences($pdf, $sentences);
            return;
        }
        $visuals = [
            'summary' => fn() => pdf_visuals::big_numbers($pdf, $story, $palette),
            'movement' => fn() => pdf_visuals::change($pdf, $story),
            'when' => fn() => pdf_visuals::daily_bars($pdf, $story['trend']['days'], $palette),
            'sections' => fn() => pdf_visuals::section_bars($pdf, $story['sections'], (int) $story['population']),
            'stars' => fn() => pdf_cards::cards($pdf, $story['stars'], (int) $story['population'], $palette),
            'nudges' => fn() => pdf_cards::cards($pdf, $story['nudges'], (int) $story['population'], $palette),
            'howto' => fn() => pdf_visuals::legend($pdf),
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
        self::sentences($pdf, $before);
        $visuals[$key]();
        self::sentences($pdf, $after);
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

    /**
     * A chapter title in the theme colour with a rule below; a new page when the chapter would
     * start too low.
     *
     * @param \pdf $pdf Document.
     * @param string $key Chapter key.
     * @param theme_palette $palette Accent colours.
     * @return void
     */
    private static function title(\pdf $pdf, string $key, theme_palette $palette): void {
        $limit = $pdf->getPageHeight() - self::BOTTOM_MM - self::CHAPTER_ROOM_MM;
        if ($pdf->GetY() > $limit) {
            $pdf->AddPage();
        }
        $pdf->Ln(3);
        $pdf->SetTextColor(...$palette->title_rgb());
        $pdf->SetFont('freesans', 'B', 14);
        $pdf->MultiCell(self::WIDTH_MM, 8, narrative::title($key), 0, 'L');
        $pdf->SetDrawColor(...$palette->primary_rgb());
        $pdf->SetLineWidth(0.4);
        $y = $pdf->GetY();
        $pdf->Line(self::MARGIN_MM, $y, self::MARGIN_MM + self::WIDTH_MM, $y);
        $pdf->SetLineWidth(0.2);
        $pdf->Ln(2);
    }

    /**
     * Sentences, one paragraph each.
     *
     * @param \pdf $pdf Document.
     * @param string[] $sentences Sentences.
     * @return void
     */
    public static function sentences(\pdf $pdf, array $sentences): void {
        $pdf->SetTextColor(...pdf_cell_colors::TEXT);
        $pdf->SetFont('freesans', '', 10);
        foreach ($sentences as $sentence) {
            $pdf->MultiCell(self::WIDTH_MM, self::LINE_MM, $sentence, 0, 'L');
            $pdf->Ln(1);
        }
    }

    /**
     * Start a new page when the room left above the footer is less than needed.
     *
     * @param \pdf $pdf Document.
     * @param float $needed Room needed, in mm.
     * @return void
     */
    public static function ensure_room(\pdf $pdf, float $needed): void {
        $bottom = $pdf->getPageHeight() - self::BOTTOM_MM;
        if ($pdf->GetY() + $needed > $bottom) {
            $pdf->AddPage();
        }
    }
}
