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
 * Page 1 of a course tab's PDF: the tab's story from the general to the detail ("In short", then
 * "Point by point"), and the report details at its foot, the only place they appear. Titles take
 * the theme colour; each key figure is in bold right before its sentence.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class pdf_story_page {
    /** @var float Printable width in mm (A4 landscape minus margins). */
    private const WIDTH_MM = 277.0;

    /** @var float Bottom margin kept clear for the footer, in mm. */
    private const BOTTOM_MM = 15.0;

    /** @var float Line height of a sentence, in mm. */
    private const LINE_MM = 5.5;

    /** @var float Line height of a report detail, in mm. */
    private const DETAIL_LINE_MM = 4.0;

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
        $pdf->AddPage();
        self::heading($pdf, $document, $story, $palette);
        self::block($pdf, get_string('export:story:overview', 'local_datacurso_heatmap'), $story->overview, $palette);
        if ($story->details) {
            self::block($pdf, get_string('export:story:details', 'local_datacurso_heatmap'), $story->details, $palette);
        }
        self::report_details($pdf, $document, $palette);
    }

    /**
     * The tab's name in the theme colour and, in grey, the course, the period and the group.
     *
     * @param \pdf $pdf Target document.
     * @param document $document Owning document.
     * @param story $story The tab's story.
     * @param theme_palette $palette Theme colours.
     * @return void
     */
    private static function heading(\pdf $pdf, document $document, story $story, theme_palette $palette): void {
        $pdf->SetFont('freesans', 'B', 16);
        $pdf->SetTextColor(...$palette->title_rgb());
        $pdf->Cell(0, 9, $story->heading, 0, 1, 'L');
        $pdf->SetFont('freesans', '', 10);
        $pdf->SetTextColor(...self::MUTED);
        $pdf->MultiCell(self::WIDTH_MM, self::LINE_MM, self::subtitle($document), 0, 'L');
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
     * @param string $title Block title.
     * @param story_point[] $points Sentences.
     * @param theme_palette $palette Theme colours.
     * @return void
     */
    private static function block(\pdf $pdf, string $title, array $points, theme_palette $palette): void {
        self::ensure_room($pdf, 20.0);
        self::title($pdf, $title, $palette);
        foreach ($points as $point) {
            self::ensure_room($pdf, self::LINE_MM * 2);
            self::sentence($pdf, $point);
        }
        $pdf->Ln(3);
    }

    /**
     * A block title in the theme colour, underlined.
     *
     * @param \pdf $pdf Target document.
     * @param string $title Title.
     * @param theme_palette $palette Theme colours.
     * @return void
     */
    private static function title(\pdf $pdf, string $title, theme_palette $palette): void {
        $pdf->SetFont('freesans', 'B', 12);
        $pdf->SetTextColor(...$palette->title_rgb());
        $pdf->Cell(0, 7, $title, 0, 1, 'L');
        $pdf->SetDrawColor(...$palette->title_rgb());
        $y = $pdf->GetY();
        $left = $pdf->getMargins()['left'];
        $pdf->Line($left, $y, $left + self::WIDTH_MM, $y);
        $pdf->SetDrawColor(0, 0, 0);
        $pdf->Ln(2);
    }

    /**
     * One sentence: a bullet, its figure in bold (when it has one), then its text.
     *
     * @param \pdf $pdf Target document.
     * @param story_point $point Sentence.
     * @return void
     */
    private static function sentence(\pdf $pdf, story_point $point): void {
        $pdf->SetTextColor(...pdf_cell_colors::TEXT);
        $pdf->SetFont('freesans', '', 10);
        $pdf->Write(self::LINE_MM, '•  ');
        if ($point->figure !== '') {
            $pdf->SetFont('freesans', 'B', 10);
            $pdf->Write(self::LINE_MM, $point->figure . ' ');
            $pdf->SetFont('freesans', '', 10);
        }
        $pdf->Write(self::LINE_MM, $point->text);
        $pdf->Ln(self::LINE_MM + 1);
    }

    /**
     * The report details at the foot of the page, or on the next page when they do not fit.
     *
     * @param \pdf $pdf Target document.
     * @param document $document Owning document.
     * @param theme_palette $palette Theme colours.
     * @return void
     */
    private static function report_details(\pdf $pdf, document $document, theme_palette $palette): void {
        $lines = array_map(fn(array $line): string => $line['label'] . ': ' . $line['value'], $document->headerlines);
        $pdf->SetFont('freesans', '', 8);
        $needed = 10.0 + self::lines_height($pdf, $lines);
        self::ensure_room($pdf, $needed);
        $bottom = $pdf->getPageHeight() - self::BOTTOM_MM;
        $pdf->SetY(max($pdf->GetY(), $bottom - $needed));
        $pdf->SetFont('freesans', 'B', 10);
        $pdf->SetTextColor(...$palette->title_rgb());
        $pdf->Cell(0, 6, get_string('export:reportdata', 'local_datacurso_heatmap'), 0, 1, 'L');
        $pdf->SetFont('freesans', '', 8);
        $pdf->SetTextColor(...self::MUTED);
        foreach ($lines as $line) {
            $pdf->MultiCell(self::WIDTH_MM, self::DETAIL_LINE_MM, $line, 0, 'L');
        }
        $pdf->SetTextColor(...pdf_cell_colors::TEXT);
    }

    /**
     * Height of the report details, each line wrapped to the page width.
     *
     * @param \pdf $pdf Target document, with the details font set.
     * @param string[] $lines Lines.
     * @return float
     */
    private static function lines_height(\pdf $pdf, array $lines): float {
        $height = 0.0;
        foreach ($lines as $line) {
            $height += $pdf->getNumLines($line, self::WIDTH_MM) * self::DETAIL_LINE_MM;
        }
        return $height;
    }

    /**
     * Start a new page when the room left above the footer is less than needed.
     *
     * @param \pdf $pdf Target document.
     * @param float $needed Room needed, in mm.
     * @return void
     */
    private static function ensure_room(\pdf $pdf, float $needed): void {
        if ($pdf->GetY() + $needed > $pdf->getPageHeight() - self::BOTTOM_MM) {
            $pdf->AddPage();
        }
    }
}
