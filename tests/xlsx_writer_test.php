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

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * {@see xlsx_writer} produces a real xlsx file: reload it through PhpSpreadsheet itself (never
 * trust our own writer's belief about what it wrote) and assert sheet order, per-level fill/font
 * colours, the freeze pane, and that a formula-looking string is stored as TEXT, never a formula
 * (design's own binding "write() is FORBIDDEN" constraint / formula injection).
 *
 * @package local_datcursoheatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datcursoheatmap\local\export\xlsx_writer
 * @covers \local_datcursoheatmap\local\export\workbook
 * @covers \local_datcursoheatmap\local\export\worksheet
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

    private function temp_path(): string {
        $path = sys_get_temp_dir() . '/dchm_xlsx_' . uniqid() . '.xlsx';
        $this->tempfiles[] = $path;
        return $path;
    }

    /**
     * A 2-sheet document ("Mapa" then "Filtros") with one heat cell (level 3), one nodata cell,
     * and one formula-looking activity name.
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
            [cell::text(''), cell::text('Foro', false, 1), cell::heat('42%', 42.0, 3)],
            [cell::text(''), cell::text('=HYPERLINK("http://evil.example")'), cell::nodata('—')],
        ];
        $map = new section('map', 'Mapa', $columns, $rows, 1, [1, 2], null, false, [
            ['level' => 3, 'text' => '20-40%'],
            ['level' => 0, 'text' => '— Sin datos'],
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

    public function test_sheet_order_is_content_then_filtros(): void {
        $path = $this->temp_path();
        xlsx_writer::write($this->build_document(), $path);

        $this->assertFileExists($path);
        $reloaded = IOFactory::load($path);
        $this->assertSame(['Mapa', 'Filtros'], $reloaded->getSheetNames());
    }

    public function test_heat_cell_carries_fixed_fill_and_font_colour(): void {
        $path = $this->temp_path();
        xlsx_writer::write($this->build_document(), $path);
        $reloaded = IOFactory::load($path);
        $sheet = $reloaded->getSheetByName('Mapa');

        // Rows: 4 header lines (0-3) + 1 blank (4) + legend (item 4, now BEFORE the table: caption
        // row 5, swatch row 6, label row 7) + 1 column-header row (8) + data rows (9, 10, 11).
        // Column 3 (Alcance, 1-indexed) holds the heat cell on the second data row (spreadsheet row 11).
        $style = $sheet->getStyle('C11');
        $this->assertSame('7BD9A0', strtoupper($style->getFill()->getStartColor()->getRGB()));
        $this->assertSame('1A1A1A', strtoupper($style->getFont()->getColor()->getRGB()));
        $this->assertTrue($style->getFont()->getBold());
        $this->assertSame(42.0, $sheet->getCell('C11')->getValue());
    }

    public function test_nodata_cell_has_muted_fill_and_italic(): void {
        $path = $this->temp_path();
        xlsx_writer::write($this->build_document(), $path);
        $reloaded = IOFactory::load($path);
        $sheet = $reloaded->getSheetByName('Mapa');

        // Third data row (spreadsheet row 12), column C.
        $style = $sheet->getStyle('C12');
        $this->assertSame('E9ECEF', strtoupper($style->getFill()->getStartColor()->getRGB()));
        $this->assertTrue($style->getFont()->getItalic());
        $this->assertSame('—', $sheet->getCell('C12')->getValue());
    }

    public function test_freeze_panes_applied(): void {
        $path = $this->temp_path();
        xlsx_writer::write($this->build_document(), $path);
        $reloaded = IOFactory::load($path);
        $sheet = $reloaded->getSheetByName('Mapa');

        // freeze=[1,2] -> column-header row now sits AFTER the legend (item 4: rows 0-3 header
        // lines, 4 blank, 5-7 legend caption+swatches+labels, 8 column header), so the pane
        // splits at column C, spreadsheet row 10.
        $this->assertSame('C10', $sheet->getFreezePane());
    }

    public function test_formula_looking_text_is_stored_as_string_not_formula(): void {
        $path = $this->temp_path();
        xlsx_writer::write($this->build_document(), $path);
        $reloaded = IOFactory::load($path);
        $sheet = $reloaded->getSheetByName('Mapa');

        // Third data row (spreadsheet row 12), column B holds the formula-looking activity name.
        // core\dataformat::escape_spreadsheet_formula() (called by write_string() itself) prefixes
        // a leading apostrophe -- Excel's own "force text" marker -- on top of the TYPE_STRING
        // data type; the point is that no spreadsheet application ever evaluates this as a formula.
        $cell = $sheet->getCell('B12');
        $this->assertSame(DataType::TYPE_STRING, $cell->getDataType());
        $this->assertStringContainsString('=HYPERLINK', (string) $cell->getValue());
        $this->assertStringStartsWith("'", (string) $cell->getValue());
    }

    public function test_legend_renders_before_the_table_with_caption_and_nodata_swatch(): void {
        // Item 4 (coordinator visual review): the legend is a compact row ABOVE the table (never a
        // vertical list below it that could spill onto its own page), with a unit caption and the
        // nodata swatch using the SAME grey as a real nodata cell.
        $path = $this->temp_path();
        xlsx_writer::write($this->build_document(), $path);
        $reloaded = IOFactory::load($path);
        $sheet = $reloaded->getSheetByName('Mapa');

        $this->assertStringContainsString('% de estudiantes alcanzados', (string) $sheet->getCell('A6')->getValue());
        $this->assertSame('7BD9A0', strtoupper($sheet->getStyle('A7')->getFill()->getStartColor()->getRGB()));
        $this->assertSame('E9ECEF', strtoupper($sheet->getStyle('B7')->getFill()->getStartColor()->getRGB()));
        $this->assertSame('— Sin datos', $sheet->getCell('B8')->getValue());
    }

    public function test_section_row_is_bold(): void {
        $path = $this->temp_path();
        xlsx_writer::write($this->build_document(), $path);
        $reloaded = IOFactory::load($path);
        $sheet = $reloaded->getSheetByName('Mapa');

        // First data row (spreadsheet row 10), column A: the section header row.
        $this->assertTrue($sheet->getStyle('A10')->getFont()->getBold());
        $this->assertSame('Semana 1', $sheet->getCell('A10')->getValue());
    }
}
