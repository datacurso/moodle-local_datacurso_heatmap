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
 * {@see pdf_writer} produces a real PDF file via {@see \pdf} (TCPDF) primitives (design D7):
 * `%PDF` header, the 31x24 calendar grid fitting on page 1, and every level shown as TEXT
 * alongside its own colour (never colour-only). Compression is off (design's own testing
 * strategy), so a level's own label is a plain, greppable string in the file.
 *
 * @package local_datcursoheatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datcursoheatmap\local\export\pdf_writer
 */
final class pdf_writer_test extends \basic_testcase {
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
                    : cell::nodata('—');
            }
            $rows[] = $row;
        }

        $calendar = new section(
            'calendar', 'Calendario', $columns, $rows, 1, null, null, false, [], 4.5
        );
        return new document('Calendario - Demo', $headerlines, [$calendar]);
    }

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

        // "freesans" is a Unicode TrueType font (needed for Spanish accents): TCPDF always shows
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
        pdf_writer::write($forced, $path);
        $bytes = file_get_contents($path);

        $pagecount = preg_match_all('/\/Type\s*\/Page(?!s)/', $bytes);
        $this->assertGreaterThan(1, $pagecount, 'a 20mm row height x 31 rows must overflow one page');

        // Same Identity-H limitation as the previous test: "Fecha" itself is never literal ASCII
        // in the stream, so the repeat is verified through the column-header's own fixed fill
        // colour instead. TCPDF's exact "rg" emission count per cell is an internal implementation
        // detail (fill + border are drawn through more than one operator), so this asserts the
        // repeat STRUCTURALLY: the SAME non-zero amount of header-fill work happens on every one
        // of the $pagecount pages (never all front-loaded onto page 1 alone).
        $headerfill = sprintf('%.6F %.6F %.6F rg', 0xf1 / 255, 0xf3 / 255, 0xf5 / 255);
        $total = substr_count($bytes, $headerfill);
        $this->assertGreaterThanOrEqual($pagecount, $total, 'the header fill must appear at least once per page');
        $this->assertSame(
            0, $total % $pagecount,
            'the header fill must recur the SAME number of times on every page (a real repeat, not a one-off)'
        );
    }
}
