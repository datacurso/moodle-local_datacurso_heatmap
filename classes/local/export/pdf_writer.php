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

namespace local_datacurso_heatmap\local\export;

defined('MOODLE_INTERNAL') || die();

/**
 * Renders a neutral {@see document} into a real PDF file using {@see \pdf} (TCPDF) primitives
 * (design D7): Cell/MultiCell only, never writeHTML. A4 landscape, a repeated column-header row on
 * every page break, and every coloured cell also carries its level as TEXT (spec: colour is never
 * the only cue).
 *
 * @package local_datacurso_heatmap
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

    /** @var array{fg: int[], text: int[]} The nodata swatch's own grey (matches cell_colors()'s nodata fill). */
    private const NODATA_RGB = ['fg' => [0xe9, 0xec, 0xef], 'text' => [0x49, 0x50, 0x57]];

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

        $footerlabel = self::resolve_footer_label($document);
        $generated = self::header_value($document, 'export:filter:generated');
        $pdf = new heatmap_pdf($footerlabel, $generated, 'L', 'mm', 'A4', true, 'UTF-8');
        // Testing strategy (design): compression off, so a level's own text label is a plain,
        // greppable string in the produced file rather than deflated inside a content stream.
        $pdf->SetCompression(false);
        $pdf->SetCreator('Moodle');
        $pdf->SetAuthor('local_datacurso_heatmap');
        $pdf->SetTitle($document->title);
        $pdf->setPrintHeader(false);
        // Item 2: a custom Footer() (page X of Y, course shortname, generated date) replaces
        // TCPDF's own default "Powered by TCPDF" footer entirely.
        $pdf->setPrintFooter(true);
        $pdf->SetMargins(10, 10, 10);
        $pdf->SetAutoPageBreak(false, self::BOTTOM_MARGIN_MM);
        $pdf->setRTL(right_to_left());
        $pdf->SetFont('freesans', '', 9);

        // Item C: the compare tab's KPI mini-section is short enough to share its OWN table's page
        // (never a whole page to itself, followed by the table on page 2) -- every OTHER section
        // still gets its own new page, exactly as before.
        $previouskey = null;
        foreach ($document->sections as $section) {
            $samepage = $previouskey === 'comparekpi' && $section->key === 'compare';
            if (!$samepage) {
                $pdf->AddPage();
                self::render_header_block($pdf, $document, $section);
            } else {
                $pdf->Ln(3);
                self::render_section_title($pdf, $section);
            }
            self::render_section($pdf, $section);
            $previouskey = $section->key;
        }

        $pdf->Output($path, 'F');
    }

    /**
     * The footer's own identifying label (design D7): $document's own {@see document::$footerlabel}
     * wins outright; a course export leaves it '' (the default) and falls back to the SAME course
     * header line the footer always showed before this change (regression: byte-identical footer
     * for every existing course export). The institutional exporter always sets $footerlabel
     * explicitly (a category has no `export:filter:course` header line to fall back to).
     *
     * @param document $document Owning document.
     * @return string
     */
    private static function resolve_footer_label(document $document): string {
        return $document->footerlabel !== '' ? $document->footerlabel : self::header_value($document, 'export:filter:course');
    }

    /**
     * Look up one {@see document::$headerlines} value by its own label string key (item 2: the
     * footer needs the course's own name, already resolved once in the header block, never
     * re-fetched from the DB).
     *
     * @param document $document Owning document.
     * @param string $labelkey Lang string key used as that line's label.
     * @return string The line's value, or '' if not present.
     */
    private static function header_value(document $document, string $labelkey): string {
        $label = get_string($labelkey, 'local_datacurso_heatmap');
        foreach ($document->headerlines as $line) {
            if ($line['label'] === $label) {
                return (string) $line['value'];
            }
        }
        return '';
    }

    /**
     * The per-sheet/per-table header block: a bold title, then EVERY document header line (item 1:
     * course, tab, period, compare, cohort, group, metric, sort, freshness, generated-by,
     * generated-at, privacy floor) -- except on the "Filtros" page, which shows ONLY its own title
     * here, since its own table below already repeats the SAME lines in full (item 1: no more
     * "list plus table" duplication on that one page).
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
        if ($section->key !== 'filtros') {
            foreach ($document->headerlines as $line) {
                $pdf->MultiCell(0, 5, $line['label'] . ': ' . $line['value'], 0, 'L', false, 1);
            }
        }
        $pdf->Ln(2);
    }

    /**
     * A compact bold title line, no metadata (item C): used instead of {@see self::render_header_block()}
     * for a section that continues on the SAME page as the one before it (currently only the
     * compare table right after its own KPI mini-section) -- the full course/tab/period/... block
     * already printed once at the top of that shared page.
     *
     * @param \pdf $pdf Target document.
     * @param section $section Section about to be rendered.
     * @return void
     */
    private static function render_section_title(\pdf $pdf, section $section): void {
        $pdf->SetFont('freesans', 'B', 12);
        $pdf->Cell(0, 6, $section->title, 0, 1, 'L');
        $pdf->SetFont('freesans', '', 9);
        $pdf->Ln(1);
    }

    /**
     * Render one section's table: an optional legend block FIRST (item 4: on the same page as its
     * own table, never after it -- a vertical legend used to spill onto its own extra page), then
     * column headers and data rows (or $emptytext).
     *
     * @param \pdf $pdf Target document.
     * @param section $section Section to render.
     * @return void
     */
    private static function render_section(\pdf $pdf, section $section): void {
        if ($section->legend) {
            self::render_legend($pdf, $section);
        }
        if (!$section->columns) {
            return;
        }
        $widths = self::column_widths($section->columns);
        $headerheight = self::column_header_height($pdf, $section, $widths);
        if ($section->headerrows > 0) {
            self::render_column_header($pdf, $section, $widths, $headerheight);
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
                        // Item A: the SAME wrap-aware height every time the header row repeats
                        // after a page break, never the old fixed height it used to draw over the
                        // first data row whenever a label wrapped onto more than one line.
                        self::render_column_header($pdf, $section, $widths, $headerheight);
                    }
                }
                self::render_row($pdf, $row, $widths, $height);
            }
        }
    }

    /**
     * The column-header row's own height (item A): the tallest column LABEL's wrapped line count,
     * the same {@see \TCPDF::getNumLines()}-based logic {@see self::row_height()} already uses for
     * data rows -- a fixed height drew the header text over the first data row whenever a label
     * (e.g. "Tiempo en la actividad (promedio por estudiante)") wrapped onto 2-3 lines.
     *
     * @param \pdf $pdf Target document.
     * @param section $section Owning section.
     * @param float[] $widths Column widths in mm.
     * @return float Header row height in mm.
     */
    private static function column_header_height(\pdf $pdf, section $section, array $widths): float {
        $pdf->SetFont('freesans', 'B', 9);
        $maxlines = 1;
        foreach ($section->columns as $col => $coldef) {
            $width = $widths[$col] ?? 20.0;
            $label = $coldef['label'] !== '' ? $coldef['label'] : ' ';
            $maxlines = max($maxlines, $pdf->getNumLines($label, $width));
        }
        return max(self::DEFAULT_ROW_HEIGHT_MM, $maxlines * 4.5);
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
     * @param float $height Row height in mm ({@see self::column_header_height()}).
     * @return void
     */
    private static function render_column_header(\pdf $pdf, section $section, array $widths, float $height): void {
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
            $pdf->MultiCell($width, $height, $coldef['label'], 1, 'C', true, 0, null, null, true, 0, false, true, $height, 'M');
            $x += $width;
        }
        $pdf->SetXY($left, $y + $height);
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
        // Item 6b: a signed delta is text-coloured only, never a heat fill.
        if ($cell->positive === true) {
            return [[0xff, 0xff, 0xff], [0x0f, 0x6b, 0x3a], false];
        }
        if ($cell->positive === false) {
            return [[0xff, 0xff, 0xff], [0xc9, 0x4b, 0x0d], false];
        }
        if ($cell->level > 0) {
            $colors = self::HEAT_RGB[max(1, min(6, $cell->level))];
            return [$colors['fg'], $colors['text'], true];
        }
        return [[0xff, 0xff, 0xff], [0x1a, 0x1a, 0x1a], false];
    }

    /**
     * Draw the section's own legend as ONE compact horizontal row of swatches (item 4: it used to
     * be a vertical list that broke across pages -- now it is short enough to always fit on the
     * same page as its own table, rendered right above it, {@see self::render_section()}), each
     * swatch's own localized range label printed directly under its colour patch, plus a unit
     * caption naming what the colours measure.
     *
     * @param \pdf $pdf Target document.
     * @param section $section Section carrying the legend.
     * @return void
     */
    private static function render_legend(\pdf $pdf, section $section): void {
        $margins = $pdf->getMargins();
        if ($section->legendunit !== null && $section->legendunit !== '') {
            $pdf->SetFont('freesans', 'I', 8);
            $pdf->SetTextColor(0x49, 0x50, 0x57);
            $pdf->Cell(0, 5, get_string('legend:caption', 'local_datacurso_heatmap') . ' ' . $section->legendunit, 0, 1, 'L');
        }
        $count = count($section->legend);
        if ($count === 0) {
            return;
        }
        $swatchwidth = min(32.0, self::PAGE_WIDTH_MM / $count);
        $y = $pdf->GetY();
        $x = $margins['left'];
        foreach ($section->legend as $entry) {
            $level = (int) $entry['level'];
            $colors = $level > 0 ? self::HEAT_RGB[max(1, min(6, $level))] : self::NODATA_RGB;
            $pdf->SetXY($x, $y);
            $pdf->SetFillColor($colors['fg'][0], $colors['fg'][1], $colors['fg'][2]);
            $pdf->Cell($swatchwidth - 1, 5, '', 1, 0, 'C', true);
            $x += $swatchwidth;
        }
        $pdf->SetTextColor(0x1a, 0x1a, 0x1a);
        $pdf->SetFont('freesans', '', 7);
        $x = $margins['left'];
        foreach ($section->legend as $entry) {
            $pdf->SetXY($x, $y + 5);
            $pdf->MultiCell($swatchwidth - 1, 4, (string) $entry['text'], 0, 'C', false, 0);
            $x += $swatchwidth;
        }
        $pdf->SetXY($margins['left'], $y + 5 + 4);
        $pdf->Ln(2);
    }
}
