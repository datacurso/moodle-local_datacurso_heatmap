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
 * Row heights of a PDF table: a few orphan rows never get an almost empty page of their own.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\export\pdf_table_metrics
 */
final class pdf_table_metrics_test extends \basic_testcase {
    public function test_rows_that_fit_keep_the_default_height(): void {
        $this->assertSame(6.0, pdf_table_metrics::fitted_row_height(20, 172.0));
    }

    public function test_a_few_overflowing_rows_are_compacted_onto_the_page(): void {
        $height = pdf_table_metrics::fitted_row_height(31, 172.0);

        $this->assertLessThan(6.0, $height);
        $this->assertGreaterThanOrEqual(pdf_table_metrics::MIN_ROW_HEIGHT_MM, $height);
        $this->assertLessThanOrEqual(172.0, 31 * $height);
    }

    public function test_compaction_spreads_rows_evenly_over_fewer_pages(): void {
        $height = pdf_table_metrics::fitted_row_height(60, 172.0);

        $this->assertLessThanOrEqual(172.0, 30 * $height, 'half of the rows on each of two pages');
    }

    public function test_compaction_that_saves_no_page_keeps_the_default_height(): void {
        $this->assertSame(6.0, pdf_table_metrics::fitted_row_height(75, 172.0));
    }

    public function test_no_rows_or_no_room_keep_the_default_height(): void {
        $this->assertSame(6.0, pdf_table_metrics::fitted_row_height(0, 172.0));
        $this->assertSame(6.0, pdf_table_metrics::fitted_row_height(10, 3.0));
    }

    public function test_column_widths_fill_the_printable_width_by_weight(): void {
        $widths = pdf_table_metrics::column_widths([['weight' => 1.0], ['weight' => 3.0]]);

        $this->assertEqualsWithDelta(69.25, $widths[0], 0.001);
        $this->assertEqualsWithDelta(207.75, $widths[1], 0.001);
    }

    public function test_columns_without_weight_share_the_width_equally(): void {
        $widths = pdf_table_metrics::column_widths([['weight' => 0.0], ['weight' => 0.0]]);

        $this->assertSame([0.0, 0.0], $widths);
    }
}
