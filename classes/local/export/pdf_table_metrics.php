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
 * Sizes of a PDF table: column widths, the column header's and each row's wrap-aware height, and
 * the compact row height that keeps a table of one-line rows from leaving a few orphan rows on an
 * almost empty extra page.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class pdf_table_metrics {
    /** @var float A4 landscape printable width in mm (297 - 2 x 10mm margin). */
    public const PAGE_WIDTH_MM = 277.0;

    /** @var float Default row height in mm, when a section sets no explicit {@see section::$rowheightmm}. */
    public const DEFAULT_ROW_HEIGHT_MM = 6.0;

    /** @var float Smallest row height a compacted table may use, still readable at 9 pt. */
    public const MIN_ROW_HEIGHT_MM = 4.8;

    /** @var float Height of one wrapped line of a cell, in mm. */
    private const LINE_MM = 4.5;

    /**
     * Proportional column widths (mm) from each column's own `weight`, scaled to fill the full
     * printable width. A caller that passes literal mm values summing to {@see self::PAGE_WIDTH_MM}
     * (e.g. the calendar's own 25 + 24 x 10.5) gets those EXACT widths back unchanged.
     *
     * @param array $columns Section columns.
     *      Shape: array<int, array{label: string, width: float, weight: float}>.
     * @return float[] Width in mm, keyed by column index.
     */
    public static function column_widths(array $columns): array {
        $weights = array_map(fn(array $coldef): float => (float) ($coldef['weight'] ?? 1.0), $columns);
        $total = array_sum($weights);
        if ($total <= 0.0) {
            $total = count($columns);
        }
        return array_map(fn(float $weight): float => self::PAGE_WIDTH_MM * ($weight / $total), $weights);
    }

    /**
     * The column-header row's own height: the tallest column label's wrapped line count, so a
     * long label never draws over the first data row.
     *
     * @param \pdf $pdf Target document.
     * @param section $section Owning section.
     * @param float[] $widths Column widths in mm.
     * @return float Header row height in mm.
     */
    public static function column_header_height(\pdf $pdf, section $section, array $widths): float {
        $pdf->SetFont('freesans', 'B', 9);
        $maxlines = 1;
        foreach ($section->columns as $col => $coldef) {
            $width = $widths[$col] ?? 20.0;
            $label = $coldef['label'] !== '' ? $coldef['label'] : ' ';
            $maxlines = max($maxlines, $pdf->getNumLines($label, $width));
        }
        return max(self::DEFAULT_ROW_HEIGHT_MM, $maxlines * self::LINE_MM);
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
    public static function row_height(\pdf $pdf, section $section, array $row, array $widths): float {
        if ($section->rowheightmm > 0.0) {
            return $section->rowheightmm;
        }
        $maxlines = 1;
        foreach ($row as $col => $cell) {
            $width = $widths[$col] ?? 20.0;
            $text = $cell->text !== '' ? $cell->text : ' ';
            $maxlines = max($maxlines, $pdf->getNumLines($text, $width));
        }
        return max(self::DEFAULT_ROW_HEIGHT_MM, $maxlines * self::LINE_MM);
    }

    /**
     * Every row's height, in order.
     *
     * @param \pdf $pdf Target document.
     * @param section $section Owning section.
     * @param float[] $widths Column widths in mm.
     * @return float[]
     */
    public static function row_heights(\pdf $pdf, section $section, array $widths): array {
        return array_map(fn(array $row): float => self::row_height($pdf, $section, $row, $widths), $section->rows);
    }

    /**
     * The height of each of $count one-line rows: the default height, or a smaller one (never
     * below {@see self::MIN_ROW_HEIGHT_MM}) when that saves a page, spread evenly so the last page
     * is never left with a few orphan rows.
     *
     * @param int $count Number of rows.
     * @param float $room Room for rows on a page, in mm (the smallest one, the table's first page).
     * @return float Row height in mm.
     */
    public static function fitted_row_height(int $count, float $room): float {
        $natural = self::DEFAULT_ROW_HEIGHT_MM;
        if ($count < 1 || $room < $natural) {
            return $natural;
        }
        $naturalpages = self::pages($count, $natural, $room);
        $compactpages = self::pages($count, self::MIN_ROW_HEIGHT_MM, $room);
        if ($compactpages >= $naturalpages) {
            return $natural;
        }
        $perpage = (int) ceil($count / $compactpages);
        $height = floor(($room / $perpage) * 100) / 100;
        return max(self::MIN_ROW_HEIGHT_MM, min($natural, $height));
    }

    /**
     * Pages $count rows of $height need, $room mm of rows per page.
     *
     * @param int $count Number of rows.
     * @param float $height Row height in mm.
     * @param float $room Room for rows on a page, in mm.
     * @return int
     */
    private static function pages(int $count, float $height, float $room): int {
        $perpage = max(1, (int) floor($room / $height));
        return (int) ceil($count / $perpage);
    }
}
