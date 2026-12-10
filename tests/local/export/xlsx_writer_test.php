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

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * {@see xlsx_writer} produces a real xlsx file: reload it through PhpSpreadsheet itself (never
 * trust our own writer's belief about what it wrote) and assert the single-sheet layout (main
 * table from row 1, other tables below, report details last, no merged cells), per-level
 * fill/font colours, the freeze pane, and that a formula-looking string is stored as TEXT, never
 * a formula (design's own binding "write() is FORBIDDEN" constraint / formula injection).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\export\xlsx_writer
 * @covers \local_datacurso_heatmap\local\export\workbook
 * @covers \local_datacurso_heatmap\local\export\worksheet
 * @covers \local_datacurso_heatmap\local\export\xlsx_cells
 * @covers \local_datacurso_heatmap\local\export\cell
 */
final class xlsx_writer_test extends \basic_testcase {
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
        $path = sys_get_temp_dir() . '/dchm_xlsx_' . uniqid() . '.xlsx';
        $this->tempfiles[] = $path;
        return $path;
    }

    /**
     * A map document ("Mapa" plus the auxiliary "Filtros") with one heat cell (level 3), one
     * nodata cell, and one formula-looking activity name.
     */
    private function build_document(): document {
        $headerlines = [
            ['label' => 'Curso', 'value' => 'Demo'],
            ['label' => 'Pestaña', 'value' => 'Mapa'],
            ['label' => 'Periodo', 'value' => '2026-08-01 a 2026-08-31'],
            ['label' => 'Generado', 'value' => '2026-09-28 10:00'],
        ];
        $columns = [
            ['label' => 'Sección', 'width' => 20.0, 'weight' => 2.0],
            ['label' => 'Actividad', 'width' => 30.0, 'weight' => 3.0],
            ['label' => 'Alcance', 'width' => 14.0, 'weight' => 1.5],
        ];
        $rows = [
            [cell::text('Semana 1', true, 0), cell::text('', true, 0), cell::text('', true, 0)],
            [cell::text(''), cell::text('Foro', false, 1), cell::heat('42%', 0.42, 3, '0%')],
            [cell::text(''), cell::text('=HYPERLINK("http://evil.example")'), cell::nodata('Sin datos')],
        ];
        $map = new section('map', 'Mapa', $columns, $rows, 1, [1, 2], null, false, [
            ['level' => 3, 'text' => '20-40%'],
            ['level' => 0, 'text' => 'Sin datos'],
        ], 0.0, '% de estudiantes alcanzados');
        $filtros = new section('filtros', 'Filtros', [
            ['label' => 'Campo', 'width' => 20.0, 'weight' => 1.0],
            ['label' => 'Valor', 'width' => 30.0, 'weight' => 1.0],
        ], array_map(
            fn(array $line): array => [cell::text($line['label']), cell::text($line['value'])],
            $headerlines
        ));
        return new document('Mapa - Demo', $headerlines, [$map, $filtros]);
    }

    /**
     * A compare document: the KPI summary comes first in the document but the compare table is
     * the main one, so it must lead the sheet.
     */
    private function build_compare_document(): document {
        $kpi = new section('comparekpi', 'Resumen', [
            ['label' => '', 'width' => 40.0, 'weight' => 1.0],
            ['label' => '', 'width' => 20.0, 'weight' => 1.0],
        ], [[cell::text('Alcance promedio', true), cell::delta('de 14% a 51% (+37pp)', 37.0, true)]], 0);
        $compare = new section('compare', 'Antes-después', [
            ['label' => 'Actividad', 'width' => 30.0, 'weight' => 1.0],
            ['label' => 'Δ alcance', 'width' => 14.0, 'weight' => 1.0],
            ['label' => 'Antes', 'width' => 10.0, 'weight' => 1.0],
            ['label' => 'Después', 'width' => 10.0, 'weight' => 1.0],
        ], [[cell::text('Página 1'), cell::delta('+10pp', 10.0, true), cell::text('1'), cell::text('2')]], 1, [1, 3]);
        $headerlines = [['label' => 'Curso', 'value' => 'Demo']];
        return new document('Antes-después - Demo', $headerlines, [$kpi, $compare], '', 'compare');
    }

    /**
     * Write $document and reload its only sheet.
     *
     * @param document $document Document to write.
     * @return \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet
     */
    private function write_and_load(document $document): \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet {
        $path = $this->temp_path();
        xlsx_writer::write($document, $path);
        $reloaded = IOFactory::load($path);
        return $reloaded->getSheet(0);
    }

    /**
     * A column header has the theme colour of the PDF headers, with its readable text colour.
     *
     * @param \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet Sheet.
     * @param string $address Cell address.
     */
    private function assert_theme_header(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, string $address): void {
        $palette = theme_palette::current();
        $hex = fn(array $rgb): string => strtoupper(vsprintf('%02x%02x%02x', $rgb));
        $style = $sheet->getStyle($address);
        $this->assertSame($hex($palette->primary_rgb()), strtoupper($style->getFill()->getStartColor()->getRGB()));
        $this->assertSame($hex($palette->on_primary_rgb()), strtoupper($style->getFont()->getColor()->getRGB()));
    }

    /**
     * One sheet named after the main table; the Filtros sheet no longer exists.
     *
     * Case: MDL-INT-031.
     */
    public function test_workbook_has_one_sheet_named_after_the_main_table(): void {
        $path = $this->temp_path();
        xlsx_writer::write($this->build_document(), $path);

        $this->assertFileExists($path);
        $reloaded = IOFactory::load($path);
        $this->assertSame(['Mapa'], $reloaded->getSheetNames());
    }

    public function test_row_one_is_the_main_table_header_and_stays_frozen(): void {
        $sheet = $this->write_and_load($this->build_document());

        $this->assertSame('Sección', $sheet->getCell('A1')->getValue());
        $this->assertSame('Alcance', $sheet->getCell('C1')->getValue());
        $this->assertTrue($sheet->getStyle('A1')->getFont()->getBold());
        $this->assert_theme_header($sheet, 'A1');
        // Freeze [1, 2]: the header row and the two label columns stay visible.
        $this->assertSame('C2', $sheet->getFreezePane());
    }

    public function test_heat_cell_carries_fixed_fill_and_font_colour(): void {
        $sheet = $this->write_and_load($this->build_document());

        // Row 1 header, rows 2-4 data: the heat cell is on the second data row.
        $style = $sheet->getStyle('C3');
        $this->assertSame('7BD9A0', strtoupper($style->getFill()->getStartColor()->getRGB()));
        $this->assertSame('1A1A1A', strtoupper($style->getFont()->getColor()->getRGB()));
        $this->assertTrue($style->getFont()->getBold());
        $this->assertSame(0.42, $sheet->getCell('C3')->getValue());
    }

    public function test_heat_cell_numformat_is_applied_after_write_number(): void {
        // Note: write_number() itself sets FORMAT_GENERAL -- the real '0%' format
        // must still win, applied AFTER it via worksheet::set_number_format().
        $sheet = $this->write_and_load($this->build_document());

        $this->assertSame('0%', $sheet->getStyle('C3')->getNumberFormat()->getFormatCode());
    }

    public function test_nodata_cell_has_muted_fill_and_italic(): void {
        $sheet = $this->write_and_load($this->build_document());

        $style = $sheet->getStyle('C4');
        $this->assertSame('E9ECEF', strtoupper($style->getFill()->getStartColor()->getRGB()));
        $this->assertTrue($style->getFont()->getItalic());
        $this->assertSame('Sin datos', $sheet->getCell('C4')->getValue());
    }

    public function test_formula_looking_text_is_stored_as_string_not_formula(): void {
        $sheet = $this->write_and_load($this->build_document());

        // The core escape_spreadsheet_formula() of \core\dataformat (called by write_string()) prefixes
        // a leading apostrophe -- Excel's own "force text" marker -- on top of the TYPE_STRING
        // data type; the point is that no spreadsheet application ever evaluates this as a formula.
        $cell = $sheet->getCell('B4');
        $this->assertSame(DataType::TYPE_STRING, $cell->getDataType());
        $this->assertStringContainsString('=HYPERLINK', (string) $cell->getValue());
        $this->assertStringStartsWith("'", (string) $cell->getValue());
    }

    public function test_section_row_is_bold(): void {
        $sheet = $this->write_and_load($this->build_document());

        $this->assertTrue($sheet->getStyle('A2')->getFont()->getBold());
        $this->assertSame('Semana 1', $sheet->getCell('A2')->getValue());
    }

    public function test_legend_renders_below_the_table_with_caption_and_nodata_swatch(): void {
        $sheet = $this->write_and_load($this->build_document());

        // Rows 1-4 table, row 5 blank, row 6 caption, row 7 swatches, row 8 labels.
        $this->assertNull($sheet->getCell('A5')->getValue());
        $this->assertStringContainsString('% de estudiantes alcanzados', (string) $sheet->getCell('A6')->getValue());
        $this->assertSame('7BD9A0', strtoupper($sheet->getStyle('A7')->getFill()->getStartColor()->getRGB()));
        $this->assertSame('E9ECEF', strtoupper($sheet->getStyle('B7')->getFill()->getStartColor()->getRGB()));
        $this->assertSame('20-40%', $sheet->getCell('A8')->getValue());
        $this->assertSame('Sin datos', $sheet->getCell('B8')->getValue());
    }

    public function test_report_details_follow_the_last_table_one_row_per_line(): void {
        $sheet = $this->write_and_load($this->build_document());

        // Row 9 blank, row 10 the block title, rows 11-14 one header line each.
        $this->assertSame(get_string('export:reportdata', 'local_datacurso_heatmap'), $sheet->getCell('A10')->getValue());
        $this->assertTrue($sheet->getStyle('A10')->getFont()->getBold());
        $this->assertSame('Curso', $sheet->getCell('A11')->getValue());
        $this->assertTrue($sheet->getStyle('A11')->getFont()->getBold());
        $this->assertSame('Demo', $sheet->getCell('B11')->getValue());
        $this->assertSame('Periodo', $sheet->getCell('A13')->getValue());
        $this->assertSame('2026-08-01 a 2026-08-31', $sheet->getCell('B13')->getValue());
        $this->assertSame('Generado', $sheet->getCell('A14')->getValue());
        $this->assertSame('2026-09-28 10:00', $sheet->getCell('B14')->getValue());
        $this->assertSame(14, $sheet->getHighestRow(), 'nothing is written after the report details');
    }

    public function test_header_lines_are_not_repeated_above_the_table(): void {
        $sheet = $this->write_and_load($this->build_document());

        $values = [];
        foreach ($sheet->getRowIterator(1, 9) as $row) {
            $values[] = (string) $sheet->getCell('A' . $row->getRowIndex())->getValue();
        }
        $this->assertNotContains('Curso: Demo', $values);
        $this->assertNotContains('Curso', $values);
    }

    public function test_sheet_has_no_merged_cells(): void {
        $sheet = $this->write_and_load($this->build_document());

        $this->assertSame([], $sheet->getMergeCells());
    }

    public function test_compare_table_leads_and_the_summary_goes_below_with_its_title(): void {
        $path = $this->temp_path();
        xlsx_writer::write($this->build_compare_document(), $path);
        $reloaded = IOFactory::load($path);
        $sheet = $reloaded->getSheet(0);

        $this->assertSame(['Antes-después'], $reloaded->getSheetNames());
        $this->assertSame('Actividad', $sheet->getCell('A1')->getValue());
        $this->assertSame('Página 1', $sheet->getCell('A2')->getValue());
        $this->assertSame('D2', $sheet->getFreezePane());
        // Row 3 blank, row 4 the summary title, row 5 its only row (it has no header row).
        $this->assertNull($sheet->getCell('A3')->getValue());
        $this->assertSame('Resumen', $sheet->getCell('A4')->getValue());
        $this->assertTrue($sheet->getStyle('A4')->getFont()->getBold());
        $this->assertSame('Alcance promedio', $sheet->getCell('A5')->getValue());
        $this->assertSame('0F6B3A', strtoupper($sheet->getStyle('B5')->getFont()->getColor()->getRGB()));
        $this->assertSame(get_string('export:reportdata', 'local_datacurso_heatmap'), $sheet->getCell('A7')->getValue());
    }

    public function test_secondary_table_header_row_is_written_under_its_title(): void {
        $trend = new section('trend', 'Tendencia', [
            ['label' => 'Fecha', 'width' => 12.0, 'weight' => 1.0],
            ['label' => 'Alcance', 'width' => 12.0, 'weight' => 1.0],
        ], [[cell::text('2026-08-01'), cell::text('10%')]]);
        $daycolumns = [['label' => 'Día', 'width' => 12.0, 'weight' => 1.0]];
        $calendar = new section('calendar', 'Calendario', $daycolumns, [[cell::text('Lunes')]], 1, [1, 1]);
        $sheet = $this->write_and_load(new document('C', [], [$calendar, $trend]));

        // Rows 1-2 calendar, row 3 blank, row 4 title, row 5 header, row 6 data.
        $this->assertSame('Tendencia', $sheet->getCell('A4')->getValue());
        $this->assertSame('Fecha', $sheet->getCell('A5')->getValue());
        $this->assert_theme_header($sheet, 'B5');
        $this->assertSame('2026-08-01', $sheet->getCell('A6')->getValue());
        $this->assertSame('B2', $sheet->getFreezePane());
    }

    public function test_column_width_is_the_widest_any_table_asks_for(): void {
        $sheet = $this->write_and_load($this->build_compare_document());

        // Compare asks 30 for column A, its summary 40: the column takes 40.
        $this->assertEqualsWithDelta(40.0, $sheet->getColumnDimension('A')->getWidth(), 0.01);
        $this->assertEqualsWithDelta(20.0, $sheet->getColumnDimension('B')->getWidth(), 0.01);
    }

    public function test_empty_main_table_shows_its_empty_text_in_italic(): void {
        $columns = [['label' => 'Actividad', 'width' => 20.0, 'weight' => 1.0]];
        $section = new section('findings', 'Hallazgos', $columns, [], 1, null, 'Sin datos');
        $sheet = $this->write_and_load(new document('H', [], [$section]));

        $this->assertSame('Sin datos', $sheet->getCell('A2')->getValue());
        $this->assertTrue($sheet->getStyle('A2')->getFont()->getItalic());
        $this->assertSame('A2', $sheet->getFreezePane(), 'the header row freezes even without a column freeze');
    }

    /**
     * A view with nothing to tell (empty period, too few students) writes the same sentence as
     * the PDF instead of a table full of dashes, then the report details.
     */
    public function test_empty_story_writes_its_sentence_instead_of_the_tables(): void {
        $base = $this->build_document();
        $story = story::empty_state('Mapa', 'No hay datos de actividad en este periodo.');
        $document = new document($base->title, $base->headerlines, $base->sections, '', '', false, $story);

        $sheet = $this->write_and_load($document);

        $this->assertSame('No hay datos de actividad en este periodo.', $sheet->getCell('A1')->getValue());
        $values = array_merge(...$sheet->rangeToArray('A1:C' . $sheet->getHighestRow(), null, false, false));
        $this->assertNotContains('Sin datos', $values, 'no table of no-data cells');
        $this->assertNotContains('Foro', $values, 'no activity rows');
        $this->assertContains(get_string('export:reportdata', 'local_datacurso_heatmap'), $values);
        $this->assertContains('Demo', $values, 'the report details still follow');
    }

    public function test_document_without_tables_still_writes_the_report_details(): void {
        $headerlines = [['label' => 'Curso', 'value' => 'Demo']];
        $path = $this->temp_path();
        xlsx_writer::write(new document('Vacío', $headerlines, []), $path);
        $reloaded = IOFactory::load($path);
        $sheet = $reloaded->getSheet(0);

        $title = get_string('export:reportdata', 'local_datacurso_heatmap');
        $this->assertSame([$title], $reloaded->getSheetNames());
        $this->assertSame($title, $sheet->getCell('A1')->getValue());
        $this->assertSame('Demo', $sheet->getCell('B2')->getValue());
    }

    public function test_column_wrap_flag_enables_word_wrap_on_data_cells(): void {
        // Every column wraps its data cells and its header (final QA: long headers such as
        // "Average time per student (after)" in a 14-character column), verified on real
        // written cells, never assumed from the column-level style alone.
        $columns = [
            ['label' => 'Actividad', 'width' => 20.0, 'weight' => 1.0],
            ['label' => 'Hallazgo', 'width' => 60.0, 'weight' => 1.0, 'wrap' => true],
        ];
        $rows = [[cell::text('Foro'), cell::text('Un hallazgo bastante largo que debería envolver.')]];
        $section = new section('findings', 'Hallazgos', $columns, $rows);
        $sheet = $this->write_and_load(new document('Hallazgos - Demo', [], [$section]));

        // Row 1 = header, row 2 = the data row written above.
        $this->assertTrue($sheet->getStyle('B2')->getAlignment()->getWrapText());
        $this->assertTrue($sheet->getStyle('A2')->getAlignment()->getWrapText(), 'every text column wraps');
        $this->assertTrue($sheet->getStyle('A1')->getAlignment()->getWrapText(), 'long headers wrap');
        $this->assertTrue($sheet->getStyle('B1')->getAlignment()->getWrapText(), 'long headers wrap');
    }

    /**
     * A nested activity is indented with Excel's own cell indent, never with leading spaces that
     * break sorting and filtering.
     */
    public function test_indent_is_a_cell_indent_not_spaces(): void {
        $sheet = $this->write_and_load($this->build_document());

        $this->assertSame('Foro', $sheet->getCell('B3')->getValue());
        $this->assertSame(1, $sheet->getStyle('B3')->getAlignment()->getIndent());
    }

    /**
     * Read one raw part of a written xlsx file (never trust the reader alone for the filter tag).
     *
     * @param string $path Xlsx path.
     * @param string $part Part name inside the zip.
     * @return string
     */
    private function xlsx_part(string $path, string $part): string {
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path) === true);
        $xml = (string) $zip->getFromName($part);
        $zip->close();
        return $xml;
    }

    /**
     * The main table carries Excel's filter over its header and data rows (3225): 3 columns,
     * 3 data rows, so A1:C4.
     */
    public function test_main_table_has_autofilter_on_header_and_data_rows(): void {
        $path = $this->temp_path();
        xlsx_writer::write($this->build_document(), $path);

        $xml = $this->xlsx_part($path, 'xl/worksheets/sheet1.xml');
        $this->assertStringContainsString('<autoFilter ref="A1:C4"', $xml);
        $sheet = IOFactory::load($path)->getSheet(0);
        $this->assertSame('A1:C4', $sheet->getAutoFilter()->getRange());
    }

    /**
     * The filter ends at the last data row: the legend and the tables below stay out of it.
     */
    public function test_autofilter_excludes_legend_and_secondary_tables(): void {
        $sheet = $this->write_and_load($this->build_compare_document());

        // Compare: 4 columns, 1 data row; the summary table below (row 4 on) is not filtered.
        $this->assertSame('A1:D2', $sheet->getAutoFilter()->getRange());

        $mapsheet = $this->write_and_load($this->build_document());
        // Legend caption sits on row 6, after the filtered range A1:C4.
        $this->assertSame('A1:C4', $mapsheet->getAutoFilter()->getRange());
    }

    public function test_no_autofilter_when_main_table_is_empty(): void {
        $columns = [['label' => 'Actividad', 'width' => 20.0, 'weight' => 1.0]];
        $section = new section('findings', 'Hallazgos', $columns, [], 1, null, 'Sin datos');
        $sheet = $this->write_and_load(new document('H', [], [$section]));

        $this->assertSame('', $sheet->getAutoFilter()->getRange());
    }

    public function test_no_autofilter_when_main_table_has_no_header_row(): void {
        $columns = [
            ['label' => '', 'width' => 20.0, 'weight' => 1.0],
            ['label' => '', 'width' => 20.0, 'weight' => 1.0],
        ];
        $section = new section('summary', 'Resumen', $columns, [[cell::text('Cursos'), cell::text('3')]], 0);
        $sheet = $this->write_and_load(new document('R', [], [$section]));

        $this->assertSame('', $sheet->getAutoFilter()->getRange());
    }

    /**
     * A day is stored as a real Excel date (3225): numeric, with a date format, and the
     * cell keeps its text for the PDF.
     */
    public function test_date_cell_is_a_numeric_excel_date(): void {
        $datecell = cell::date('Mié 28 oct.', '2026-10-28');
        $this->assertSame('Mié 28 oct.', $datecell->text, 'the PDF keeps the page text');
        $this->assertSame(get_string('export:xlsx:dateformat', 'local_datacurso_heatmap'), $datecell->numformat);

        $columns = [['label' => 'Día', 'width' => 16.0, 'weight' => 1.0]];
        $section = new section('calendar', 'Calendario', $columns, [[$datecell]], 1, [1, 1]);
        $sheet = $this->write_and_load(new document('C', [], [$section]));

        $cell = $sheet->getCell('A2');
        $this->assertSame(DataType::TYPE_NUMERIC, $cell->getDataType());
        $this->assertTrue(\PhpOffice\PhpSpreadsheet\Shared\Date::isDateTime($cell));
        $expected = (float) \PhpOffice\PhpSpreadsheet\Shared\Date::formattedPHPToExcel(2026, 10, 28);
        $this->assertEquals($expected, $cell->getValue());
    }

    public function test_workbook_properties_are_set(): void {
        // Real Title/Subject document properties instead of "Untitled Spreadsheet".
        $path = $this->temp_path();
        xlsx_writer::write($this->build_compare_document(), $path);
        $reloaded = IOFactory::load($path);

        $this->assertSame('Antes-después - Demo', $reloaded->getProperties()->getTitle());
        $this->assertStringContainsString(': Antes-después', $reloaded->getProperties()->getSubject());
    }
}
