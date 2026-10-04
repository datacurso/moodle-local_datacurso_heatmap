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

defined('MOODLE_INTERNAL') || die();

/**
 * The neutral export value objects (design: Interfaces) -- {@see cell}, {@see section},
 * {@see document} -- are pure, dependency-free factories; no DB, no Moodle bootstrap needed beyond
 * the plugin's own autoloading.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\export\cell
 * @covers \local_datacurso_heatmap\local\export\section
 * @covers \local_datacurso_heatmap\local\export\document
 */
final class export_test extends \basic_testcase {
    public function test_cell_text_factory(): void {
        $cell = cell::text('Sección 1', true, 1);
        $this->assertSame('Sección 1', $cell->text);
        $this->assertNull($cell->number);
        $this->assertSame(0, $cell->level);
        $this->assertFalse($cell->nodata);
        $this->assertFalse($cell->suppressed);
        $this->assertTrue($cell->bold);
        $this->assertSame(1, $cell->indent);
    }

    public function test_cell_heat_factory_clamps_level(): void {
        $cell = cell::heat('42%', 42.0, 9);
        $this->assertSame('42%', $cell->text);
        $this->assertSame(42.0, $cell->number);
        $this->assertSame(6, $cell->level, 'level must clamp to the 1-6 range');
        $this->assertFalse($cell->nodata);
        $this->assertFalse($cell->suppressed);

        $clampedlow = cell::heat('0%', 0.0, 0);
        $this->assertSame(1, $clampedlow->level);
    }

    public function test_cell_number_factory_carries_no_heat_level(): void {
        $cell = cell::number('12', 12.0);
        $this->assertSame(0, $cell->level);
        $this->assertSame(12.0, $cell->number);
    }

    public function test_cell_nodata_factory(): void {
        $cell = cell::nodata('—');
        $this->assertTrue($cell->nodata);
        $this->assertFalse($cell->suppressed);
        $this->assertNull($cell->number);
    }

    public function test_cell_suppressed_factory(): void {
        $cell = cell::suppressed('Oculto');
        $this->assertTrue($cell->suppressed);
        $this->assertFalse($cell->nodata);
    }

    public function test_section_holds_columns_and_rows(): void {
        $columns = [['label' => 'Actividad', 'width' => 30.0, 'weight' => 2.0]];
        $rows = [[cell::text('Foro')]];
        $section = new section('map', 'Mapa', $columns, $rows, 1, [1, 1], null, false, [
            ['level' => 1, 'text' => '0%'],
        ]);

        $this->assertSame('map', $section->key);
        $this->assertSame('Mapa', $section->title);
        $this->assertSame($columns, $section->columns);
        $this->assertSame($rows, $section->rows);
        $this->assertSame(1, $section->headerrows);
        $this->assertSame([1, 1], $section->freeze);
        $this->assertNull($section->emptytext);
        $this->assertFalse($section->pagebreak);
        $this->assertCount(1, $section->legend);
    }

    public function test_section_defaults(): void {
        $section = new section('filtros', 'Filtros', [], []);
        $this->assertSame(1, $section->headerrows);
        $this->assertNull($section->freeze);
        $this->assertNull($section->emptytext);
        $this->assertFalse($section->pagebreak);
        $this->assertSame([], $section->legend);
    }

    public function test_document_holds_title_headerlines_and_sections(): void {
        $sections = [new section('filtros', 'Filtros', [], [])];
        $headerlines = [['label' => 'Curso', 'value' => 'Demo']];
        $doc = new document('Mapa - Demo', $headerlines, $sections);

        $this->assertSame('Mapa - Demo', $doc->title);
        $this->assertSame($headerlines, $doc->headerlines);
        $this->assertSame($sections, $doc->sections);
    }
}
