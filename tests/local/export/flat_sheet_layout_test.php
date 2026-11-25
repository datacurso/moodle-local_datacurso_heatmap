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
 * {@see flat_sheet_layout} orders the single Excel sheet: the main table first, the other tables
 * below in document order, and the auxiliary "filtros" section left out.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\export\flat_sheet_layout
 * @covers \local_datacurso_heatmap\local\export\document
 */
final class flat_sheet_layout_test extends \basic_testcase {
    /**
     * A minimal section with the given key.
     *
     * @param string $key Section key.
     * @return section
     */
    private function section(string $key): section {
        return new section($key, ucfirst($key), [['label' => 'A', 'width' => 10.0, 'weight' => 1.0]], []);
    }

    /**
     * Keys of the given sections, in order.
     *
     * @param section[] $sections Sections.
     * @return string[]
     */
    private function keys(array $sections): array {
        return array_map(fn(section $section): string => $section->key, $sections);
    }

    public function test_document_mainkey_defaults_to_empty(): void {
        $document = new document('T', [], [$this->section('map')]);

        $this->assertSame('', $document->mainkey);
    }

    public function test_without_mainkey_the_first_section_is_main_and_filtros_is_left_out(): void {
        $document = new document('T', [], [$this->section('calendar'), $this->section('trend'), $this->section('filtros')]);

        $this->assertSame('calendar', flat_sheet_layout::main_section($document)->key);
        $this->assertSame(['calendar', 'trend'], $this->keys(flat_sheet_layout::ordered_sections($document)));
    }

    public function test_mainkey_moves_the_main_table_to_the_top(): void {
        $sections = [$this->section('comparekpi'), $this->section('compare'), $this->section('filtros')];
        $document = new document('T', [], $sections, '', 'compare');

        $this->assertSame('compare', flat_sheet_layout::main_section($document)->key);
        $this->assertSame(['compare', 'comparekpi'], $this->keys(flat_sheet_layout::ordered_sections($document)));
    }

    public function test_mainkey_keeps_the_rest_in_document_order(): void {
        $sections = [
            $this->section('summary'),
            $this->section('subcategories'),
            $this->section('courses'),
            $this->section('coldactivities'),
            $this->section('policy'),
            $this->section('filtros'),
        ];
        $document = new document('T', [], $sections, 'Cat', 'courses');

        $this->assertSame(
            ['courses', 'summary', 'subcategories', 'coldactivities', 'policy'],
            $this->keys(flat_sheet_layout::ordered_sections($document))
        );
    }

    public function test_unknown_mainkey_falls_back_to_the_first_section(): void {
        $document = new document('T', [], [$this->section('findings'), $this->section('filtros')], '', 'missing');

        $this->assertSame('findings', flat_sheet_layout::main_section($document)->key);
        $this->assertSame(['findings'], $this->keys(flat_sheet_layout::ordered_sections($document)));
    }

    public function test_filtros_is_never_the_main_section(): void {
        $document = new document('T', [], [$this->section('filtros'), $this->section('map')], '', 'filtros');

        $this->assertSame('map', flat_sheet_layout::main_section($document)->key);
    }

    public function test_document_with_only_filtros_has_no_main_section(): void {
        $document = new document('T', [], [$this->section('filtros')]);

        $this->assertNull(flat_sheet_layout::main_section($document));
        $this->assertSame([], flat_sheet_layout::ordered_sections($document));
    }

    public function test_empty_document_has_no_main_section(): void {
        $document = new document('T', [], []);

        $this->assertNull(flat_sheet_layout::main_section($document));
        $this->assertSame([], flat_sheet_layout::ordered_sections($document));
    }
}
