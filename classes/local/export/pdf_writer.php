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
 * Renders a neutral {@see document} into a real PDF file using {@see \pdf} (TCPDF) primitives:
 * Cell/MultiCell only, never writeHTML. A4 landscape, a repeated column-header row on
 * every page break, and every coloured cell also carries its level as TEXT (spec: colour is never
 * the only cue). Titles and column headers take the theme's primary colour ({@see theme_palette});
 * the data keeps its fixed colours ({@see pdf_cell_colors}).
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

    /** @var string[] Sections a story-told document leaves out of its PDF. */
    private const STORY_SKIPPED_KEYS = ['filtros', 'comparekpi'];

    /**
     * Write $document to a real PDF file at $path.
     *
     * @param document $document Neutral export result.
     * @param string $path Destination file path.
     * @param theme_palette|null $palette Colours of titles and column headers; null reads the
     *      current page's theme.
     * @return void
     */
    public static function write(document $document, string $path, ?theme_palette $palette = null): void {
        // Note: \pdf (TCPDF wrapper) is a legacy global core never autoloads; pull it in explicitly,
        // same convention as {@see workbook::require_core_library()}.
        global $CFG;
        require_once($CFG->libdir . '/pdflib.php');
        $palette ??= theme_palette::current();

        $footerlabel = self::resolve_footer_label($document);
        $generated = $document->header_value('export:filter:generated');
        $pdf = new heatmap_pdf($footerlabel, $generated, 'L', 'mm', 'A4', true, 'UTF-8');
        // Testing strategy (design): compression off, so a level's own text label is a plain,
        // greppable string in the produced file rather than deflated inside a content stream.
        $pdf->SetCompression(false);
        $pdf->SetCreator('Moodle');
        $pdf->SetAuthor('local_datacurso_heatmap');
        $pdf->SetTitle($document->title);
        $pdf->setPrintHeader(false);
        // A custom Footer() (page X of Y, course shortname, generated date) replaces
        // TCPDF's own default "Powered by TCPDF" footer entirely.
        $pdf->setPrintFooter(true);
        $pdf->SetMargins(10, 10, 10);
        $pdf->SetAutoPageBreak(false, self::BOTTOM_MARGIN_MM);
        $pdf->setRTL(right_to_left());
        $pdf->SetFont('freesans', '', 9);

        if ($document->story !== null) {
            self::write_story($pdf, $document, $document->story, $palette);
        } else {
            self::write_sections($pdf, $document, $palette);
        }

        $pdf->Output($path, 'F');
    }

    /**
     * A document without a story: each section on its own page under the full header block, or
     * flowing on the same page for a flowing document.
     *
     * @param \pdf $pdf Target document.
     * @param document $document Document.
     * @param theme_palette $palette Theme colours.
     * @return void
     */
    private static function write_sections(\pdf $pdf, document $document, theme_palette $palette): void {
        // The compare tab's KPI mini-section is short enough to share its OWN table's page
        // (never a whole page to itself, followed by the table on page 2). A flowing document
        // (the institutional one) keeps every section on the current page while its start fits;
        // every other section of a course document still gets its own new page.
        $previouskey = null;
        foreach ($document->sections as $section) {
            $samepage = ($previouskey === 'comparekpi' && $section->key === 'compare')
                || ($document->flow && $previouskey !== null && self::fits_start($pdf, $section));
            if (!$samepage) {
                $pdf->AddPage();
                self::render_header_block($pdf, $document, $section, $palette);
            } else {
                $pdf->Ln(3);
                self::render_section_title($pdf, $section, $palette);
            }
            self::render_section($pdf, $section, $palette);
            $previouskey = $section->key;
        }
    }

    /**
     * A course tab told as a story: the story page first, then one table per page with only its
     * title. The "Filters" table is left out (its lines are the report details of page 1) and so is
     * the before / after summary table (its figures are in the story).
     *
     * @param \pdf $pdf Target document.
     * @param document $document Document.
     * @param story $story The tab's story.
     * @param theme_palette $palette Theme colours.
     * @return void
     */
    private static function write_story(\pdf $pdf, document $document, story $story, theme_palette $palette): void {
        pdf_story_page::render($pdf, $document, $story, $palette);
        $tables = array_filter(
            $document->sections,
            fn(section $section): bool => !in_array($section->key, self::STORY_SKIPPED_KEYS, true)
        );
        foreach ($tables as $section) {
            $pdf->AddPage();
            self::render_section_title($pdf, $section, $palette);
            self::render_section($pdf, $section, $palette);
        }
    }

    /**
     * Whether a section's title, column header and first row still fit on the current page.
     *
     * @param \pdf $pdf Target document.
     * @param section $section Section about to be rendered.
     * @return bool
     */
    private static function fits_start(\pdf $pdf, section $section): bool {
        $needed = 3 + 7 + 1 + ($section->legend ? 20 : 0);
        if ($section->columns) {
            $widths = self::column_widths($section->columns);
            $needed += $section->headerrows > 0 ? self::column_header_height($pdf, $section, $widths) : 0;
            $needed += $section->rows ? self::row_height($pdf, $section, $section->rows[0], $widths) : self::DEFAULT_ROW_HEIGHT_MM;
        }
        return $pdf->GetY() + $needed <= $pdf->getPageHeight() - self::BOTTOM_MARGIN_MM;
    }

    /**
     * The footer's own identifying label: $document's own {@see document::$footerlabel}
     * wins outright; a course export leaves it '' (the default) and falls back to the SAME course
     * header line the footer always showed before this change (regression: byte-identical footer
     * for every existing course export). The institutional exporter always sets $footerlabel
     * explicitly (a category has no `export:filter:course` header line to fall back to).
     *
     * @param document $document Owning document.
     * @return string
     */
    private static function resolve_footer_label(document $document): string {
        return $document->footerlabel !== '' ? $document->footerlabel : $document->header_value('export:filter:course');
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
     * @param theme_palette $palette Theme colours.
     * @return void
     */
    private static function render_header_block(\pdf $pdf, document $document, section $section, theme_palette $palette): void {
        $pdf->SetFont('freesans', 'B', 14);
        $pdf->SetTextColor(...$palette->title_rgb());
        $pdf->Cell(0, 8, $section->title, 0, 1, 'L');
        $pdf->SetTextColor(...pdf_cell_colors::TEXT);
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
     * @param theme_palette $palette Theme colours.
     * @return void
     */
    private static function render_section_title(\pdf $pdf, section $section, theme_palette $palette): void {
        $pdf->SetFont('freesans', 'B', 12);
        $pdf->SetTextColor(...$palette->title_rgb());
        $pdf->Cell(0, 6, $section->title, 0, 1, 'L');
        $pdf->SetTextColor(...pdf_cell_colors::TEXT);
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
     * @param theme_palette $palette Theme colours.
     * @return void
     */
    private static function render_section(\pdf $pdf, section $section, theme_palette $palette): void {
        if ($section->legend) {
            pdf_legend::render($pdf, $section, self::PAGE_WIDTH_MM);
        }
        if (!$section->columns) {
            return;
        }
        $widths = self::column_widths($section->columns);
        $headerheight = self::column_header_height($pdf, $section, $widths);
        if ($section->headerrows > 0) {
            self::render_column_header($pdf, $section, $widths, $headerheight, $palette);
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
                        // The SAME wrap-aware height every time the header row repeats
                        // after a page break, never the old fixed height it used to draw over the
                        // first data row whenever a label wrapped onto more than one line.
                        self::render_column_header($pdf, $section, $widths, $headerheight, $palette);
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
     * @param array $columns Section columns.
     *      Shape: array<int, array{label: string, width: float, weight: float}>.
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
     * Draw the repeated column-header row (bold, theme-colour fill, text white or near-black by
     * contrast), left-aligned at the page's own left margin, and leave the cursor at its own left
     * margin on the next line.
     *
     * @param \pdf $pdf Target document.
     * @param section $section Section whose columns to draw.
     * @param float[] $widths Column widths in mm.
     * @param float $height Row height in mm ({@see self::column_header_height()}).
     * @param theme_palette $palette Theme colours.
     * @return void
     */
    private static function render_column_header(
        \pdf $pdf,
        section $section,
        array $widths,
        float $height,
        theme_palette $palette
    ): void {
        $margins = $pdf->getMargins();
        $left = $margins['left'];
        $y = $pdf->GetY();
        $x = $left;
        $pdf->SetFont('freesans', 'B', 9);
        $pdf->SetFillColor(...$palette->primary_rgb());
        $pdf->SetTextColor(...$palette->on_primary_rgb());
        foreach ($section->columns as $col => $coldef) {
            $width = $widths[$col] ?? 20.0;
            $pdf->SetXY($x, $y);
            $pdf->MultiCell($width, $height, $coldef['label'], 1, 'C', true, 0, null, null, true, 0, false, true, $height, 'M');
            $x += $width;
        }
        $pdf->SetTextColor(...pdf_cell_colors::TEXT);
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
            [$fill, $textcolor, $dofill] = pdf_cell_colors::for_cell($cell);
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
}
