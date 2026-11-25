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
 * Draws a section's legend in the PDF as ONE compact horizontal row of swatches, each with its
 * own range label printed directly under its colour patch, plus a unit caption naming what the
 * colours measure. Short enough to always share the page with its table, right above it.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class pdf_legend {
    /** @var float Widest swatch, in mm. */
    private const MAX_SWATCH_MM = 32.0;

    /** @var float Swatch height, in mm. */
    private const SWATCH_HEIGHT_MM = 5.0;

    /** @var float Label line height, in mm. */
    private const LABEL_HEIGHT_MM = 4.0;

    /**
     * Draw the legend of $section at the current position.
     *
     * @param \pdf $pdf Target document.
     * @param section $section Section carrying the legend.
     * @param float $pagewidth Printable width in mm.
     * @return void
     */
    public static function render(\pdf $pdf, section $section, float $pagewidth): void {
        if ($section->legendunit !== null && $section->legendunit !== '') {
            $pdf->SetFont('freesans', 'I', 8);
            $pdf->SetTextColor(...pdf_cell_colors::MUTED);
            $caption = get_string('legend:caption', 'local_datacurso_heatmap') . ' ' . $section->legendunit;
            $pdf->Cell(0, 5, $caption, 0, 1, 'L');
        }
        $count = count($section->legend);
        if ($count === 0) {
            return;
        }
        $margins = $pdf->getMargins();
        $swatchwidth = min(self::MAX_SWATCH_MM, $pagewidth / $count);
        $y = $pdf->GetY();
        $pdf->SetTextColor(...pdf_cell_colors::TEXT);
        $pdf->SetFont('freesans', '', 7);
        $x = $margins['left'];
        foreach ($section->legend as $entry) {
            self::render_entry($pdf, $entry, $x, $y, $swatchwidth);
            $x += $swatchwidth;
        }
        $pdf->SetXY($margins['left'], $y + self::SWATCH_HEIGHT_MM + self::LABEL_HEIGHT_MM);
        $pdf->Ln(2);
    }

    /**
     * Draw one swatch and its label under it.
     *
     * @param \pdf $pdf Target document.
     * @param array $entry Legend entry, shape array{level: int, text: string}.
     * @param float $x Left edge in mm.
     * @param float $y Top edge in mm.
     * @param float $width Swatch slot width in mm.
     * @return void
     */
    private static function render_entry(\pdf $pdf, array $entry, float $x, float $y, float $width): void {
        $colors = pdf_cell_colors::for_level((int) $entry['level']);
        $pdf->SetXY($x, $y);
        $pdf->SetFillColor(...$colors['fg']);
        $pdf->Cell($width - 1, self::SWATCH_HEIGHT_MM, '', 1, 0, 'C', true);
        $pdf->SetXY($x, $y + self::SWATCH_HEIGHT_MM);
        $pdf->MultiCell($width - 1, self::LABEL_HEIGHT_MM, (string) $entry['text'], 0, 'C', false, 0);
    }
}
