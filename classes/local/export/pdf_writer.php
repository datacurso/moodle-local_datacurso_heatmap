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
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle. If not, see <http://www.gnu.org/licenses/>.

namespace local_datcursoheatmap\local\export;

defined('MOODLE_INTERNAL') || die();

/**
 * Renders a neutral {@see document} into a real PDF file using {@see \pdf} (TCPDF) primitives
 * (design D7): Cell/MultiCell only, never writeHTML. A4 landscape, a repeated column-header row on
 * every page break, and every coloured cell also carries its level as TEXT (spec: colour is never
 * the only cue).
 *
 * @package local_datcursoheatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class pdf_writer {
    /** @var float A4 landscape printable width in mm (297 - 2 x 10mm margin). */
    private const PAGE_WIDTH_MM = 277.0;

    /** @var float Default row height in mm, when a section sets no explicit {@see section::$rowheightmm}. */
    private const DEFAULT_ROW_HEIGHT_MM = 6.0;

    /** @var float Bottom margin kept clear for the page-break check / footer. */
    private const BOTTOM_MARGIN_MM = 15.0;

    /** @var array<int, array{fg: int[], text: int[]}> The 6 fixed heat colours, as RGB triplets. */
    private const HEAT_RGB = [
        1 => ['fg' => [0x0f, 0x6b, 0x3a], 'text' => [0xff, 0xff, 0xff]],
        2 => ['fg' => [0x18, 0x83, 0x4c], 'text' => [0xff, 0xff, 0xff]],
        3 => ['fg' => [0x7b, 0xd9, 0xa0], 'text' => [0x1a, 0x1a, 0x1a]],
        4 => ['fg' => [0xf2, 0xc7, 0x44], 'text' => [0x1a, 0x1a, 0x1a]],
        5 => ['fg' => [0xef, 0x9a, 0x2e], 'text' => [0x1a, 0x1a, 0x1a]],
        6 => ['fg' => [0xc9, 0x4b, 0x0d], 'text' => [0xff, 0xff, 0xff]],
    ];

    /**
     * Write $document to a real PDF file at $path.
     *
     * @param document $document Neutral export result.
     * @param string $path Destination file path.
     * @return void
     */
    public static function write(document $document, string $path): void {
        // \pdf (TCPDF wrapper) is a legacy global core never autoloads; pull it in explicitly,
        // same convention as {@see workbook::require_core_library()}.
        global $CFG;
        require_once($CFG->libdir . '/pdflib.php');

        $pdf = new \pdf('L', 'mm', 'A4', true, 'UTF-8');
        // Testing strategy (design): compression off, so a level's own text label is a plain,
        // greppable string in the produced file rather than deflated inside a content stream.
        $pdf->SetCompression(false);
        $pdf->SetCreator('Moodle');
        $pdf->SetAuthor('local_datcursoheatmap');
        $pdf->SetTitle($document->title);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(true);
        $pdf->SetMargins(10, 10, 10);
        $pdf->SetAutoPageBreak(false, self::BOTTOM_MARGIN_MM);
        $pdf->setRTL(right_to_left());
        $pdf->SetFont('freesans', '', 9);

        foreach ($document->sections as $section) {
            $pdf->AddPage();
            self::render_header_block($pdf, $document, $section);
            self::render_section($pdf, $section);
        }

        $pdf->Output($path, 'F');
    }

    /**
     * The per-sheet/per-table 4-ish-line header block: a bold title, then every document
     * header line (course, tab, period, compare, cohort, group, metric, sort, freshness,
     * generated, timezone, privacy floor).
     *
     * @param \pdf $pdf Target document.
     * @param document $document Owning document.
     * @param section $section Section about to be rendered.
     * @return void
     */
    private static function render_header_block(\pdf $pdf, document $document, section $section): void {
        $pdf->SetFont('freesans', 'B', 14);
        $pdf->Cell(0, 8, $section->title, 0, 1, 'L');
        $pdf->SetFont('freesans', '', 9);
        // Only a compact subset here (course/tab/period/generated): the FULL metadata list is
        // {@see document::$headerlines} in its entirety, meant for the xlsx "Filtros" sheet
        // (design D9) -- repeating all of it on every PDF page would leave little room for data.
        foreach (array_slice($document->headerlines, 0, 4) as $line) {
            $pdf->MultiCell(0, 5, $line['label'] . ': ' . $line['value'], 0, 'L', false, 1);
        }
        $pdf->Ln(2);
    }

    /**
     * Render one section's table: column headers, data rows (or $emptytext), and a legend block.
     *
     * @param \pdf $pdf Target document.
     * @param section $section Section to render.
     * @return void
     */
    private static function render_section(\pdf $pdf, section $section): void {
        if (!$section->columns) {
            return;
        }
        $widths = self::column_widths($section->columns);
        if ($section->headerrows > 0) {
            self::render_column_header($pdf, $section, $widths);
        }

        if (!$section->rows && $section->emptytext !== null) {
            $pdf->SetFont('freesans', 'I', 9);
            $pdf->MultiCell(0, self::DEFAULT_ROW_HEIGHT_MM, $section->emptytext, 0, 'L');
        } else {
            foreach ($section->rows as $row) {
                $height = self::row_height($pdf, $section, $row, $widths);
                if ($pdf->GetY() + $height > $pdf->getPageHeight() - self::BOTTOM_MARGIN_MM) {
                    $pdf->AddPage();
                    if ($section->headerrows > 0) {
                        self::render_column_header($pdf, $section, $widths);
                    }
                }
                self::render_row($pdf, $row, $widths, $height);
            }
        }

        if ($section->legend) {
            self::render_legend($pdf, $section);
        }
    }

    /**
     * Proportional column widths (mm) from each column's own `weight`, scaled to fill the full
     * printable width. A caller that passes literal mm values summing to {@see self::PAGE_WIDTH_MM}
     * (e.g. the calendar's own 25 + 24 x 10.5) gets those EXACT widths back unchanged.
     *
     * @param array<int, array{label: string, width: float, weight: float}> $columns Section columns.
     * @return float[] Width in mm, keyed by column index.
     */
    private static function column_widths(array $columns): array {
        $total = 0.0;
        foreach ($columns as $coldef) {
            $total += (float) ($coldef['weight'] ?? 1.0);
        }
        $total = $total > 0.0 ? $total : count($columns);
        $widths = [];
        foreach ($columns as $col => $coldef) {
            $widths[$col] = self::PAGE_WIDTH_MM * ((float) ($coldef['weight'] ?? 1.0) / $total);
        }
        return $widths;
    }

    /**
     * Draw the repeated column-header row (bold, light-grey fill), left-aligned at the page's own
     * left margin, and leave the cursor at its own left margin on the next line.
     *
     * @param \pdf $pdf Target document.
     * @param section $section Section whose columns to draw.
     * @param float[] $widths Column widths in mm.
     * @return void
     */
    private static function render_column_header(\pdf $pdf, section $section, array $widths): void {
        $margins = $pdf->getMargins();
        $left = $margins['left'];
        $y = $pdf->GetY();
        $x = $left;
        $pdf->SetFont('freesans', 'B', 9);
        $pdf->SetFillColor(0xf1, 0xf3, 0xf5);
        $pdf->SetTextColor(0x1a, 0x1a, 0x1a);
        foreach ($section->columns as $col => $coldef) {
            $width = $widths[$col] ?? 20.0;
            $pdf->SetXY($x, $y);
            $pdf->MultiCell($width, self::DEFAULT_ROW_HEIGHT_MM, $coldef['label'], 1, 'C', true, 0);
            $x += $width;
        }
        $pdf->SetXY($left, $y + self::DEFAULT_ROW_HEIGHT_MM);
    }

    /**
     * The row's own height: an explicit {@see section::$rowheightmm} wins outright (a dense,
     * uniform grid); otherwise the tallest column's own wrapped line count.
     *
     * @param \pdf $pdf Target document (for {@see \TCPDF::getNumLines()}).
     * @param section $section Owning section.
     * @param cell[] $row One row of cells.
     * @param float[] $widths Column widths in mm.
     * @return float Row height in mm.
     */
    private static function row_height(\pdf $pdf, section $section, array $row, array $widths): float {
        if ($section->rowheightmm > 0.0) {
            return $section->rowheightmm;
        }
        $maxlines = 1;
        foreach ($row as $col => $cell) {
            $width = $widths[$col] ?? 20.0;
            $text = $cell->text !== '' ? $cell->text : ' ';
            $maxlines = max($maxlines, $pdf->getNumLines($text, $width));
        }
        return max(self::DEFAULT_ROW_HEIGHT_MM, $maxlines * 4.5);
    }

    /**
     * Draw one data row at the page's own left margin, colouring each cell purely from its own
     * {@see cell} flags (never re-deriving level/colour -- the SAME source {@see xlsx_writer} reads).
     *
     * @param \pdf $pdf Target document.
     * @param cell[] $row One row of cells.
     * @param float[] $widths Column widths in mm.
     * @param float $height Row height in mm.
     * @return void
     */
    private static function render_row(\pdf $pdf, array $row, array $widths, float $height): void {
        $margins = $pdf->getMargins();
        $left = $margins['left'];
        $y = $pdf->GetY();
        $x = $left;
        foreach ($row as $col => $cell) {
            $width = $widths[$col] ?? 20.0;
            [$fill, $textcolor, $dofill] = self::cell_colors($cell);
            $pdf->SetFont('freesans', $cell->bold ? 'B' : '', 9);
            if ($dofill) {
                $pdf->SetFillColor($fill[0], $fill[1], $fill[2]);
            }
            $pdf->SetTextColor($textcolor[0], $textcolor[1], $textcolor[2]);
            $text = $cell->indent > 0 ? str_repeat('  ', $cell->indent) . $cell->text : $cell->text;
            $pdf->SetXY($x, $y);
            $pdf->MultiCell($width, $height, $text, 1, 'L', $dofill, 0, null, null, true, 0, false, true, $height, 'M');
            $x += $width;
        }
        $pdf->SetTextColor(0x1a, 0x1a, 0x1a);
        $pdf->SetXY($left, $y + $height);
    }

    /**
     * Resolve one cell's own fill/text colours (design: colour AND text together, never
     * colour-only).
     *
     * @param cell $cell Neutral cell.
     * @return array{0: int[], 1: int[], 2: bool} [fill RGB, text RGB, whether to fill at all].
     */
    private static function cell_colors(cell $cell): array {
        if ($cell->nodata) {
            return [[0xe9, 0xec, 0xef], [0x49, 0x50, 0x57], true];
        }
        if ($cell->suppressed) {
            return [[0xff, 0xff, 0xff], [0x49, 0x50, 0x57], false];
        }
        if ($cell->level > 0) {
            $colors = self::HEAT_RGB[max(1, min(6, $cell->level))];
            return [$colors['fg'], $colors['text'], true];
        }
        return [[0xff, 0xff, 0xff], [0x1a, 0x1a, 0x1a], false];
    }

    /**
     * Draw the section's own legend block below its table: one small filled swatch plus its
     * localized range label per level (design: colour is never the only cue on-screen either).
     *
     * @param \pdf $pdf Target document.
     * @param section $section Section carrying the legend.
     * @return void
     */
    private static function render_legend(\pdf $pdf, section $section): void {
        $margins = $pdf->getMargins();
        $pdf->Ln(3);
        foreach ($section->legend as $entry) {
            $level = max(1, min(6, (int) $entry['level']));
            $colors = self::HEAT_RGB[$level];
            $y = $pdf->GetY();
            $pdf->SetXY($margins['left'], $y);
            $pdf->SetFillColor($colors['fg'][0], $colors['fg'][1], $colors['fg'][2]);
            $pdf->Cell(8, 5, '', 1, 0, 'C', true);
            $pdf->SetTextColor(0x1a, 0x1a, 0x1a);
            $pdf->SetFont('freesans', '', 8);
            $pdf->SetXY($margins['left'] + 9, $y);
            $pdf->Cell(0, 5, (string) $entry['text'], 0, 1, 'L');
        }
    }
}
