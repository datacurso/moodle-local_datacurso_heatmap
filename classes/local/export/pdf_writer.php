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
    /** @var float Bottom margin kept clear for the page-break check / footer. */
    private const BOTTOM_MARGIN_MM = 15.0;

    /** @var int Fewest rows of a flowing table left alone at the top or the foot of a page. */
    private const MIN_FLOW_ROWS = 3;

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
     * A document told as a story: the story page first, then the tables with only their title.
     * The "Filters" table is left out (its lines are the report details of page 1), and so are the
     * before / after summary table and the document's own {@see document::$storyskip} sections
     * (their figures are in the story).
     *
     * A course tab puts each table on its own page, and a story with nothing to tell (no data, no
     * students, below the privacy floor) is its one sentence alone: no empty tables. A flowing
     * document (the institutional one) has its own story page ({@see pdf_institutional_page})
     * and its tables run one after the other, since the course statuses are worth reading even
     * when the totals are under the privacy floor.
     *
     * @param \pdf $pdf Target document.
     * @param document $document Document.
     * @param story $story The document's story.
     * @param theme_palette $palette Theme colours.
     * @return void
     */
    private static function write_story(\pdf $pdf, document $document, story $story, theme_palette $palette): void {
        if ($document->flow) {
            pdf_institutional_page::render($pdf, $document, $story, $palette);
        } else {
            pdf_story_page::render($pdf, $document, $story, $palette);
            if ($story->is_empty_state()) {
                return;
            }
        }
        $skipped = array_merge(self::STORY_SKIPPED_KEYS, $document->storyskip);
        $tables = array_filter(
            $document->sections,
            fn(section $section): bool => !in_array($section->key, $skipped, true)
        );
        $first = true;
        foreach ($tables as $section) {
            if ($first || !$document->flow || !self::starts_here($pdf, $section)) {
                $pdf->AddPage();
            } else {
                $pdf->Ln(3);
            }
            $first = false;
            self::render_section_title($pdf, $section, $palette);
            self::render_section($pdf, $section, $palette, $document->flow);
        }
    }

    /**
     * Whether a flowing table starts on the current page: when it fits there whole, or, when it
     * would not fit on a page of its own either, when at least {@see self::MIN_FLOW_ROWS} of its
     * rows fit there. A short table never leaves a few rows alone on the next page.
     *
     * @param \pdf $pdf Target document.
     * @param section $section Section about to be rendered.
     * @return bool
     */
    private static function starts_here(\pdf $pdf, section $section): bool {
        if (!self::fits_start($pdf, $section)) {
            return false;
        }
        if (!$section->columns || !$section->rows) {
            return true;
        }
        $widths = pdf_table_metrics::column_widths($section->columns);
        $top = 3 + 7 + ($section->legend ? 20 : 0);
        $top += $section->headerrows > 0 ? pdf_table_metrics::column_header_height($pdf, $section, $widths) : 0;
        $heights = array_values(pdf_table_metrics::row_heights($pdf, $section, $widths));
        $bottom = $pdf->getPageHeight() - self::BOTTOM_MARGIN_MM;
        $room = $bottom - $pdf->GetY() - $top;
        $whole = array_sum($heights);
        if ($whole <= $room) {
            return true;
        }
        $margins = $pdf->getMargins();
        if ($whole <= $bottom - $margins['top'] - $top) {
            return false;
        }
        $fit = 0;
        $used = 0.0;
        foreach ($heights as $height) {
            if ($used + $height > $room) {
                break;
            }
            $used += $height;
            $fit++;
        }
        return $fit >= self::MIN_FLOW_ROWS;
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
            $widths = pdf_table_metrics::column_widths($section->columns);
            $needed += $section->headerrows > 0 ? pdf_table_metrics::column_header_height($pdf, $section, $widths) : 0;
            $firstrow = pdf_table_metrics::DEFAULT_ROW_HEIGHT_MM;
            if ($section->rows) {
                $firstrow = pdf_table_metrics::row_height($pdf, $section, $section->rows[0], $widths);
            }
            $needed += $firstrow;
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
     * A flowing table (the institutional one) repeats its title as "(continued)" above the column
     * header on every page it runs onto, and moves its last rows together so that no page keeps
     * fewer than {@see self::MIN_FLOW_ROWS} of them alone.
     *
     * @param \pdf $pdf Target document.
     * @param section $section Section to render.
     * @param theme_palette $palette Theme colours.
     * @param bool $flow Whether the table belongs to a flowing document.
     * @return void
     */
    private static function render_section(\pdf $pdf, section $section, theme_palette $palette, bool $flow = false): void {
        if ($section->legend) {
            pdf_legend::render($pdf, $section, pdf_table_metrics::PAGE_WIDTH_MM);
        }
        if (!$section->columns) {
            return;
        }
        $widths = pdf_table_metrics::column_widths($section->columns);
        $headerheight = pdf_table_metrics::column_header_height($pdf, $section, $widths);
        if ($section->headerrows > 0) {
            self::render_column_header($pdf, $section, $widths, $headerheight, $palette);
        }

        if (!$section->rows && $section->emptytext !== null) {
            $pdf->SetFont('freesans', 'I', 9);
            $pdf->MultiCell(0, pdf_table_metrics::DEFAULT_ROW_HEIGHT_MM, $section->emptytext, 0, 'L');
        } else {
            $heights = self::fitted_heights($pdf, $section, $widths);
            $onpage = 0;
            foreach ($section->rows as $index => $row) {
                $height = $heights[$index];
                $bottom = $pdf->getPageHeight() - self::BOTTOM_MARGIN_MM;
                $tail = $flow && $onpage > 0 && self::tail_breaks($pdf, $heights, $index, $bottom);
                if ($tail || $pdf->GetY() + $height > $bottom) {
                    $pdf->AddPage();
                    $onpage = 0;
                    if ($flow) {
                        $continued = get_string('inststory:continued', 'local_datacurso_heatmap', $section->title);
                        self::render_section_title($pdf, new section($section->key, $continued, [], []), $palette);
                    }
                    if ($section->headerrows > 0) {
                        // The SAME wrap-aware height every time the header row repeats
                        // after a page break, never the old fixed height it used to draw over the
                        // first data row whenever a label wrapped onto more than one line.
                        self::render_column_header($pdf, $section, $widths, $headerheight, $palette);
                    }
                }
                self::render_row($pdf, $row, $widths, $height);
                $onpage++;
            }
        }
    }

    /**
     * Whether the last {@see self::MIN_FLOW_ROWS} rows of a table start at $index and do not all
     * fit on the current page: they then move to the next page together, so the table never
     * ends with one or two rows alone.
     *
     * @param \pdf $pdf Target document.
     * @param float[] $heights Row heights, keyed like the rows.
     * @param int|string $index Key of the row about to be drawn.
     * @param float $bottom Lowest Y a row may reach, in mm.
     * @return bool
     */
    private static function tail_breaks(\pdf $pdf, array $heights, $index, float $bottom): bool {
        $keys = array_keys($heights);
        $position = array_search($index, $keys, true);
        if ($position === false || count($keys) - $position !== self::MIN_FLOW_ROWS) {
            return false;
        }
        $tail = array_sum(array_slice($heights, $position));
        return $pdf->GetY() + $tail > $bottom;
    }

    /**
     * Each row's height. A table of one-line rows that would leave a few orphan rows on an extra
     * page is compacted so it ends on fewer pages ({@see pdf_table_metrics::fitted_row_height()}).
     *
     * @param \pdf $pdf Target document, its cursor right below the column header.
     * @param section $section Owning section.
     * @param float[] $widths Column widths in mm.
     * @return float[] Keyed like the section's rows.
     */
    private static function fitted_heights(\pdf $pdf, section $section, array $widths): array {
        $heights = pdf_table_metrics::row_heights($pdf, $section, $widths);
        $wrapped = array_filter($heights, fn(float $height): bool => $height > pdf_table_metrics::DEFAULT_ROW_HEIGHT_MM);
        if ($section->rowheightmm > 0.0 || $wrapped) {
            return $heights;
        }
        $room = $pdf->getPageHeight() - self::BOTTOM_MARGIN_MM - $pdf->GetY();
        $height = pdf_table_metrics::fitted_row_height(count($heights), $room);
        return array_fill_keys(array_keys($heights), $height);
    }

    /**
     * Draw the repeated column-header row (bold, theme-colour fill, text white or near-black by
     * contrast), left-aligned at the page's own left margin, and leave the cursor at its own left
     * margin on the next line.
     *
     * @param \pdf $pdf Target document.
     * @param section $section Section whose columns to draw.
     * @param float[] $widths Column widths in mm.
     * @param float $height Row height in mm ({@see pdf_table_metrics::column_header_height()}).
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
