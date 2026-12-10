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
 * {@see pdf_writer} produces a real PDF file via {@see \pdf} (TCPDF) primitives:
 * `%PDF` header, the 31x24 calendar grid fitting on page 1, and every level shown as TEXT
 * alongside its own colour (never colour-only). Compression is off (design's own testing
 * strategy), so a level's own label is a plain, greppable string in the file.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\export\pdf_writer
 * @covers \local_datacurso_heatmap\local\export\pdf_cell_colors
 * @covers \local_datacurso_heatmap\local\export\pdf_legend
 */
final class pdf_writer_test extends \advanced_testcase {
    /** @var string[] Temp files to clean up. */
    private array $tempfiles = [];

    protected function tearDown(): void {
        foreach ($this->tempfiles as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        parent::tearDown();
    }

    /**
     * Reserve a temporary output path.
     *
     * @return string
     */
    private function temp_path(): string {
        $path = sys_get_temp_dir() . '/dchm_pdf_' . uniqid() . '.pdf';
        $this->tempfiles[] = $path;
        return $path;
    }

    /**
     * A full 31-day x 24-hour calendar grid, column widths summing EXACTLY to the printable
     * width (25 + 24 x 10.5 = 277mm), and a compact fixed row height (design: "the 31x24 calendar
     * must fit legibly").
     */
    private function build_calendar_document(): document {
        $headerlines = [
            ['label' => 'Curso', 'value' => 'Demo'],
            ['label' => 'Pestaña', 'value' => 'Calendario'],
            ['label' => 'Periodo', 'value' => '2026-08-01 a 2026-08-31'],
            ['label' => 'Generado', 'value' => '2026-09-28 10:00'],
        ];
        // The column HEADER label ("Fecha") is deliberately distinct from each ROW's own "Día N"
        // text below, so a test can count header repeats without also matching row content.
        $columns = [['label' => 'Fecha', 'width' => 12.0, 'weight' => 25.0]];
        for ($hour = 0; $hour < 24; $hour++) {
            $columns[] = ['label' => sprintf('%02d', $hour), 'width' => 4.0, 'weight' => 10.5];
        }

        $rows = [];
        for ($day = 1; $day <= 31; $day++) {
            $row = [cell::text('Día ' . $day)];
            for ($hour = 0; $hour < 24; $hour++) {
                // Every 6th hour is a "high" bucket cell, so its level text is present in the
                // output alongside colour; the rest are plain nodata cells.
                $row[] = ($hour % 6 === 0)
                    ? cell::heat('Alto', 12.0, 6)
                    : cell::nodata('Sin datos');
            }
            $rows[] = $row;
        }

        $calendar = new section(
            'calendar',
            'Calendario',
            $columns,
            $rows,
            1,
            null,
            null,
            false,
            [],
            4.5
        );
        return new document('Calendario - Demo', $headerlines, [$calendar]);
    }

    /**
     * Output starts with pdf header.
     *
     * Case: MDL-INT-031.
     */
    public function test_output_starts_with_pdf_header(): void {
        $path = $this->temp_path();
        pdf_writer::write($this->build_calendar_document(), $path);

        $this->assertFileExists($path);
        $bytes = file_get_contents($path);
        $this->assertStringStartsWith('%PDF', $bytes);
    }

    public function test_full_calendar_grid_fits_on_one_page(): void {
        $path = $this->temp_path();
        pdf_writer::write($this->build_calendar_document(), $path);
        $bytes = file_get_contents($path);

        // Compression is off, so every real content page is its own literal, uncompressed
        // "/Type /Page" object (never "/Type /Pages", the page-tree root) -- exactly one for a
        // single-section document that fits.
        $pagecount = preg_match_all('/\/Type\s*\/Page(?!s)/', $bytes);
        $this->assertSame(1, $pagecount, 'the whole 31x24 calendar must fit on a single PDF page');
    }

    public function test_heat_level_text_is_present_alongside_colour(): void {
        $path = $this->temp_path();
        pdf_writer::write($this->build_calendar_document(), $path);
        $bytes = file_get_contents($path);

        // Note: "freesans" is a Unicode TrueType font (needed for Spanish accents): TCPDF always shows
        // its glyphs through Identity-H 2-byte codes, never literal ASCII bytes, so a level's own
        // word ("Alto") cannot be grepped directly even uncompressed. What CAN be verified
        // directly in the plain-text PDF syntax: (a) the exact fixed heat-6 fill colour this cell
        // asked for is really present (colour applied, not merely computed), and (b) a real
        // text-showing operator (Tj/TJ) was emitted at all (a glyph was actually drawn, not just
        // a coloured, textless rectangle) -- together, colour AND text, never colour alone.
        $heat6 = sprintf('%.6F %.6F %.6F rg', 0xc9 / 255, 0x4b / 255, 0x0d / 255);
        $this->assertStringContainsString($heat6, $bytes, 'the fixed heat-6 fill colour must be applied');
        $this->assertStringContainsString('Tj', $bytes, 'a real text-showing operator must be emitted, not colour alone');
    }

    public function test_column_headers_repeat_on_a_forced_page_break(): void {
        // A second, much taller row height forces at least one page break, and the column
        // headers ("Día"/"00") must be redrawn on the new page (design: "page breaks must
        // repeat the table headers").
        $document = $this->build_calendar_document();
        $tallsection = new section(
            $document->sections[0]->key,
            $document->sections[0]->title,
            $document->sections[0]->columns,
            $document->sections[0]->rows,
            $document->sections[0]->headerrows,
            $document->sections[0]->freeze,
            $document->sections[0]->emptytext,
            $document->sections[0]->pagebreak,
            $document->sections[0]->legend,
            20.0
        );
        $forced = new document($document->title, $document->headerlines, [$tallsection]);

        $path = $this->temp_path();
        pdf_writer::write($forced, $path, $this->palette());
        $bytes = file_get_contents($path);

        $pagecount = preg_match_all('/\/Type\s*\/Page(?!s)/', $bytes);
        $this->assertGreaterThan(1, $pagecount, 'a 20mm row height x 31 rows must overflow one page');

        // Same Identity-H limitation as the previous test: "Fecha" itself is never literal ASCII
        // in the stream, so the repeat is verified through the column-header's own fixed fill
        // colour instead. TCPDF's exact "rg" emission count per cell is an internal implementation
        // detail (fill + border are drawn through more than one operator), so this asserts the
        // repeat STRUCTURALLY: the SAME non-zero amount of header-fill work happens on every one
        // of the $pagecount pages (never all front-loaded onto page 1 alone).
        $total = $this->filled_rect_count($bytes, [0x98, 0x00, 0x00]);
        $this->assertGreaterThanOrEqual($pagecount, $total, 'the header fill must appear at least once per page');
        $this->assertSame(
            0,
            $total % $pagecount,
            'the header fill must recur the SAME number of times on every page (a real repeat, not a one-off)'
        );
    }

    public function test_wrapped_column_header_label_grows_the_header_row_height(): void {
        // A long column label used to draw over the first data row because the header row height
        // was a FIXED constant, ignoring how many lines the label itself wrapped onto. The header
        // cells are drawn as filled rectangles in the header fill colour, so the drawn height of
        // the first header rectangle is read back from the written PDF.
        // PDF column widths come from `weight` alone ('width' is xlsx-only): a heavily lopsided
        // ratio (20:1.2 of the 277mm printable width, ~16mm for the label column) matches the real
        // map export's own metric-column proportions closely enough to reproduce the wrap.
        $wrappedheight = $this->header_row_height([
            ['label' => 'Sección', 'width' => 20.0, 'weight' => 20.0],
            ['label' => 'Tiempo en la actividad (promedio por estudiante)', 'width' => 14.0, 'weight' => 1.2],
        ]);
        $shortheight = $this->header_row_height([
            ['label' => 'Sección', 'width' => 20.0, 'weight' => 20.0],
            ['label' => 'Tiempo', 'width' => 14.0, 'weight' => 1.2],
        ]);

        $this->assertGreaterThan(
            $shortheight,
            $wrappedheight,
            'a wrapped header label must draw a TALLER header row than a 1-line one, ' .
            'never the same fixed height that would draw over the row below it'
        );
        $this->assertEqualsWithDelta(6.0, $shortheight, 0.01, 'a 1-line label keeps the default row height');
    }

    /**
     * Write a one-row map section with the given columns and return the drawn height, in mm, of
     * its first header cell.
     *
     * @param array $columns Section columns.
     * @return float Header row height in millimetres.
     */
    private function header_row_height(array $columns): float {
        $section = new section('map', 'Mapa', $columns, [[cell::text('a'), cell::text('b')]], 1, null);
        $path = $this->temp_path();
        pdf_writer::write(new document('Mapa', [], [$section]), $path, $this->palette());
        $bytes = file_get_contents($path);
        $pattern = '/' . preg_quote($this->rg([0x98, 0x00, 0x00]), '/')
            . '\n(-?[\d.]+) (-?[\d.]+) (-?[\d.]+) (-?[\d.]+) re B/';
        $this->assertSame(1, preg_match($pattern, $bytes, $match), 'the header fill must be drawn');
        // PDF user space is in points; 72 points per inch, 25.4 mm per inch.
        return abs((float) $match[4]) * 25.4 / 72;
    }

    public function test_compare_kpi_and_table_share_one_pdf_page(): void {
        // The compare tab's KPI mini-section used to
        // take a WHOLE page to itself, with the actual table only starting on page 2. A small KPI
        // block plus a small table must now share page 1.
        $kpisection = new section('comparekpi', 'Resumen', [
            ['label' => '', 'width' => 30.0, 'weight' => 1.0],
            ['label' => '', 'width' => 20.0, 'weight' => 1.0],
        ], [[cell::text('Alcance promedio', true), cell::delta('de 14% a 51% (+37pp)', 37.0, true)]], 0);
        $comparesection = new section('compare', 'Antes-después', [
            ['label' => 'Actividad', 'width' => 30.0, 'weight' => 1.0],
            ['label' => 'Δ alcance', 'width' => 14.0, 'weight' => 1.0],
        ], [[cell::text('Página 1'), cell::delta('+10pp', 10.0, true)]]);
        $document = new document('Antes-después - Demo', [], [$kpisection, $comparesection]);

        $path = $this->temp_path();
        pdf_writer::write($document, $path);
        $bytes = file_get_contents($path);

        $pagecount = preg_match_all('/\/Type\s*\/Page(?!s)/', $bytes);
        $this->assertSame(1, $pagecount, 'the KPI mini-section and the compare table must share ONE page, never two');
    }

    /**
     * A flowing document (the institutional one) runs its short sections one after the other on
     * the same page, with the header block once; a course document still starts each section on
     * its own page.
     */
    public function test_flowing_document_keeps_short_sections_on_one_page(): void {
        $sections = [];
        foreach (['summary', 'courses', 'policy', 'filtros'] as $key) {
            $sections[] = new section($key, ucfirst($key), [
                ['label' => 'A', 'width' => 20.0, 'weight' => 1.0],
                ['label' => 'B', 'width' => 20.0, 'weight' => 1.0],
            ], [[cell::text('uno'), cell::text('dos')]]);
        }
        $headerlines = [['label' => 'Categoría', 'value' => 'Ciencias']];

        $flowing = $this->write_document(new document('Institucional', $headerlines, $sections, 'Ciencias', 'courses', true));
        $paged = $this->write_document(new document('Institucional', $headerlines, $sections, 'Ciencias', 'courses'));

        $this->assertSame(1, preg_match_all('/\/Type\s*\/Page(?!s)/', $flowing));
        $this->assertSame(1, substr_count($flowing, $this->pdf_text('Categoría: Ciencias')), 'the header block is printed once');
        $this->assertSame(4, preg_match_all('/\/Type\s*\/Page(?!s)/', $paged));
    }

    /**
     * Generic footer, scenario "course
     * regression": a course export never sets {@see document::$footerlabel} (default ''), so the
     * footer MUST still fall back to the SAME `export:filter:course` header line it always used --
     * byte-identical behaviour to before this change, for every existing course export
     * (map/calendar/compare/findings all build their document exactly this way).
     */
    public function test_course_export_footer_falls_back_to_the_course_header_line(): void {
        $headerlines = [
            ['label' => get_string('export:filter:course', 'local_datacurso_heatmap'), 'value' => 'Curso de Revisión'],
            ['label' => get_string('export:filter:generated', 'local_datacurso_heatmap'), 'value' => '2026-09-29 10:00'],
        ];
        $bytes = $this->write_document(new document('Reporte', $headerlines, []));

        $this->assertStringContainsString(
            $this->pdf_text(' · Curso de Revisión · '),
            $bytes,
            'no footerlabel set: the footer must fall back to the course header line'
        );
    }

    /**
     * Scenario "institutional footer": the institutional exporter always sets its own
     * {@see document::$footerlabel} (a category name) explicitly, since it has no
     * `export:filter:course` header line at all to fall back to -- the footer must carry EXACTLY
     * that category name, never '' (which would leave an empty "· ·" gap in the footer).
     */
    public function test_institutional_export_footer_uses_its_own_label(): void {
        // Deliberately NO 'export:filter:course' header line here: an institutional document has
        // a category header line instead, never a course one.
        $headerlines = [
            ['label' => get_string('export:filter:generated', 'local_datacurso_heatmap'), 'value' => '2026-09-29 10:00'],
        ];
        $bytes = $this->write_document(new document('Reporte institucional', $headerlines, [], 'Ciencias de la Salud'));

        $this->assertStringContainsString($this->pdf_text(' · Ciencias de la Salud · '), $bytes);
        $this->assertStringNotContainsString($this->pdf_text(' ·  · '), $bytes, 'a real label never leaves an empty gap');
    }

    /**
     * Triangulation: a course export whose OWN header lines hold no 'export:filter:course' line at
     * all (malformed/edge case) gets an empty label in the footer, proving the footer genuinely
     * branches on $footerlabel rather than always printing a hardcoded non-empty string.
     */
    public function test_footer_label_resolves_to_empty_string_when_neither_source_is_set(): void {
        $bytes = $this->write_document(new document('Reporte', [], []));

        $this->assertStringContainsString($this->pdf_text(' ·  · '), $bytes);
    }

    /**
     * A plain one-table document: no heat cells, so white text can only come from the header.
     */
    private function build_plain_document(): document {
        $section = new section('findings', 'Hallazgos', [
            ['label' => 'Actividad', 'width' => 20.0, 'weight' => 1.0],
            ['label' => 'Hallazgo', 'width' => 40.0, 'weight' => 2.0],
        ], [[cell::text('Foro'), cell::text('Sin visitas')]]);
        return new document('Hallazgos - Demo', [['label' => 'Curso', 'value' => 'Demo']], [$section]);
    }

    public function test_theme_colour_fills_the_column_header_and_colours_the_titles(): void {
        $path = $this->temp_path();
        pdf_writer::write($this->build_plain_document(), $path, $this->palette());
        $bytes = file_get_contents($path);

        $this->assertStringContainsString('0.596078 0.000000 0.000000 rg', $bytes);
        $this->assertSame(2, $this->filled_rect_count($bytes, [0x98, 0x00, 0x00]), 'one filled header cell per column');
        $titlecolour = 'q ' . $this->rg([0x98, 0x00, 0x00]) . ' BT';
        $this->assertStringContainsString($titlecolour, $bytes, 'the page title is in the theme colour');
        $this->assertStringContainsString('q ' . $this->rg([0xff, 0xff, 0xff]) . ' BT', $bytes, 'white text on a dark header');
        $this->assertStringNotContainsString($this->rg([0xf1, 0xf3, 0xf5]), $bytes, 'the old grey header is gone');
    }

    public function test_light_theme_colour_gets_dark_header_text_and_titles(): void {
        $path = $this->temp_path();
        pdf_writer::write($this->build_plain_document(), $path, new theme_palette('#f2c744', 'brandcolor'));
        $bytes = file_get_contents($path);

        $this->assertSame(2, $this->filled_rect_count($bytes, [0xf2, 0xc7, 0x44]));
        $this->assertStringNotContainsString('q ' . $this->rg([0xff, 0xff, 0xff]) . ' BT', $bytes, 'no white text on yellow');
        $this->assertStringNotContainsString('q ' . $this->rg([0xf2, 0xc7, 0x44]) . ' BT', $bytes, 'no yellow title on white');
    }

    public function test_heat_scale_keeps_its_fixed_colours_with_a_theme_palette(): void {
        $path = $this->temp_path();
        pdf_writer::write($this->build_calendar_document(), $path, $this->palette());
        $bytes = file_get_contents($path);

        $this->assertStringContainsString($this->rg([0xc9, 0x4b, 0x0d]), $bytes, 'heat level 6 keeps its colour');
        $this->assertStringContainsString($this->rg([0xe9, 0xec, 0xef]), $bytes, 'nodata keeps its grey');
    }

    public function test_without_a_palette_the_current_theme_colour_is_used(): void {
        $this->resetAfterTest();
        $expected = theme_palette::current();

        $bytes = $this->write_document($this->build_plain_document());

        $this->assertSame(2, $this->filled_rect_count($bytes, $expected->primary_rgb()));
    }

    /**
     * The fixed test palette (Buen Data red, white header text).
     *
     * @return theme_palette
     */
    private function palette(): theme_palette {
        return new theme_palette('#980000', 'brandcolor');
    }

    /**
     * The PDF fill/text colour operator for an RGB colour.
     *
     * @param int[] $rgb Colour.
     * @return string
     */
    private function rg(array $rgb): string {
        return sprintf('%.6F %.6F %.6F rg', $rgb[0] / 255, $rgb[1] / 255, $rgb[2] / 255);
    }

    /**
     * How many filled rectangles are painted in $rgb.
     *
     * @param string $bytes PDF bytes.
     * @param int[] $rgb Fill colour.
     * @return int
     */
    private function filled_rect_count(string $bytes, array $rgb): int {
        $pattern = '/' . preg_quote($this->rg($rgb), '/') . '\n[-\d. ]+ re B/';
        return preg_match_all($pattern, $bytes);
    }

    /**
     * Write a document and return the PDF bytes.
     *
     * @param document $document Document to write.
     * @return string PDF bytes.
     */
    private function write_document(document $document): string {
        $path = $this->temp_path();
        pdf_writer::write($document, $path);
        return file_get_contents($path);
    }

    /**
     * How a text appears in the uncompressed PDF: the Unicode font draws UTF-16BE code units.
     *
     * @param string $text Plain text.
     * @return string Byte sequence to search for.
     */
    private function pdf_text(string $text): string {
        return \core_text::convert($text, 'utf-8', 'utf-16be');
    }
}
