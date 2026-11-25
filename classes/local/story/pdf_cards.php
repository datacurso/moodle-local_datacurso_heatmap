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

use local_datacurso_heatmap\local\export\pdf_cell_colors;
use local_datacurso_heatmap\local\export\theme_palette;

/**
 * The activity cards of the story PDF: the activity's icon in a round badge, its name, its reach
 * level (heat colour and word), the evidence and, for a nudge, the reason.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class pdf_cards {
    /** @var float Height of a card, in mm. */
    private const CARD_MM = 25.0;

    /** @var float Width of the level chip, in mm. */
    private const CHIP_MM = 32.0;

    /** @var float Diameter of the icon badge, in mm. */
    private const BADGE_MM = 12.0;

    /** @var int[] Border of a card. */
    private const BORDER = [0xde, 0xe2, 0xe6];

    /**
     * One card per activity.
     *
     * @param \pdf $pdf Document.
     * @param array[] $activities Stars or nudges of the story.
     * @param int $population Students the figures count.
     * @param theme_palette $palette Accent colours.
     * @return void
     */
    public static function cards(\pdf $pdf, array $activities, int $population, theme_palette $palette): void {
        foreach ($activities as $activity) {
            self::card($pdf, $activity, $population, $palette);
        }
        $pdf->Ln(1);
    }

    /**
     * One activity card.
     *
     * @param \pdf $pdf Document.
     * @param array $activity Activity.
     * @param int $population Students the figures count.
     * @param theme_palette $palette Accent colours.
     * @return void
     */
    private static function card(\pdf $pdf, array $activity, int $population, theme_palette $palette): void {
        pdf_writer::ensure_room($pdf, self::CARD_MM + 2);
        $x = pdf_writer::MARGIN_MM;
        $y = $pdf->GetY() + 1;
        $pdf->SetDrawColor(...self::BORDER);
        $pdf->RoundedRect($x, $y, pdf_writer::WIDTH_MM, self::CARD_MM, 2, '1111', 'D');
        pdf_icon::draw($pdf, (string) $activity['type'], $x + 4, $y + 4, self::BADGE_MM, $palette);
        self::chip($pdf, (int) $activity['level'], $x + pdf_writer::WIDTH_MM - self::CHIP_MM - 3, $y + 3);
        $textx = $x + 4 + self::BADGE_MM + 4;
        $textwidth = pdf_writer::WIDTH_MM - self::BADGE_MM - self::CHIP_MM - 18;
        $pdf->SetTextColor(...pdf_cell_colors::TEXT);
        $pdf->SetFont('freesans', 'B', 11);
        $pdf->SetXY($textx, $y + 3);
        $name = shorten_text((string) $activity['name'], 70);
        $pdf->Cell($textwidth, 6, $name, 0, 2, 'L');
        $pdf->SetFont('freesans', '', 9);
        $evidence = activity_sentences::evidence($activity, $population);
        $pdf->MultiCell($textwidth + self::CHIP_MM, 4.5, $evidence, 0, 'L', false, 1, $textx);
        $reason = activity_sentences::reason($activity);
        if ($reason !== '') {
            $pdf->SetFont('freesans', 'I', 9);
            $pdf->SetTextColor(...pdf_cell_colors::MUTED);
            $pdf->MultiCell($textwidth + self::CHIP_MM, 4.5, $reason, 0, 'L', false, 1, $textx);
        }
        $pdf->SetXY($x, $y + self::CARD_MM + 2);
    }

    /**
     * The level chip: the heat colour with the level word on it.
     *
     * @param \pdf $pdf Document.
     * @param int $level Heat level.
     * @param float $x Left.
     * @param float $y Top.
     * @return void
     */
    private static function chip(\pdf $pdf, int $level, float $x, float $y): void {
        $colours = pdf_cell_colors::for_level($level);
        $pdf->SetFillColor(...$colours['fg']);
        $pdf->SetTextColor(...$colours['text']);
        $pdf->SetFont('freesans', 'B', 8);
        $pdf->SetXY($x, $y);
        $pdf->Cell(self::CHIP_MM, 6, narrative::level_word($level), 0, 0, 'C', true);
    }
}
