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

use PhpOffice\PhpSpreadsheet\Cell\CellAddress;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

/**
 * A {@see \MoodleExcelWorksheet} with freeze panes: the core wrapper has no such
 * method at all, only the underlying PhpOffice\PhpSpreadsheet\Worksheet it already holds as its
 * own PROTECTED `$worksheet` member -- stable across 4.5-5.1 (verified by reading this Moodle
 * checkout's own excellib.class.php), so this subclass reaches it directly rather than
 * re-implementing the whole wrapper.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class worksheet extends \MoodleExcelWorksheet {
    /**
     * Freeze panes so everything above row $row and left of column $col stays fixed while
     * scrolling: e.g. freeze_panes(1, 2) keeps the header row and the first two label columns
     * always visible.
     *
     * @param int $row Zero-indexed count of leading rows to freeze (0 = none).
     * @param int $col Zero-indexed count of leading columns to freeze (0 = none).
     * @return void
     */
    public function freeze_panes(int $row, int $col): void {
        if ($row <= 0 && $col <= 0) {
            return;
        }
        $address = Coordinate::stringFromColumnIndex($col + 1) . ($row + 1);
        $this->worksheet->freezePane($address);
    }

    /**
     * Turn on Excel's filter over the range from A1 to ($lastrow, $lastcol): the header row
     * gets the filter arrows, every row below up to $lastrow is sorted and filtered with it.
     *
     * @param int $lastrow Zero-indexed last row of the range.
     * @param int $lastcol Zero-indexed last column of the range.
     * @return void
     */
    public function set_autofilter(int $lastrow, int $lastcol): void {
        $last = Coordinate::stringFromColumnIndex($lastcol + 1) . ($lastrow + 1);
        $this->worksheet->setAutoFilter('A1:' . $last);
    }

    /**
     * Set the print area to fit within one printable page width (design: "31x24 calendar must fit
     * legibly" applies to the PDF; the xlsx sheet only needs a sane default print scale so a
     * printed copy is not absurdly wide).
     *
     * @return void
     */
    public function fit_to_width(): void {
        $this->worksheet->getPageSetup()->setFitToWidth(1);
        $this->worksheet->getPageSetup()->setFitToHeight(0);
        $this->worksheet->getPageSetup()->setOrientation(
            \PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::ORIENTATION_LANDSCAPE
        );
    }

    /**
     * Indent one cell's text by $level steps, with Excel's own alignment indent.
     *
     * @param int $row Zero-indexed row.
     * @param int $col Zero-indexed column.
     * @param int $level Indent steps.
     * @return void
     */
    public function set_indent(int $row, int $col, int $level): void {
        $address = CellAddress::fromColumnAndRow($col + 1, $row + 1);
        $this->worksheet->getStyle($address)->getAlignment()->setIndent($level);
    }

    /**
     * Apply an arbitrary Excel number format CODE (e.g. '0%', '[h]:mm:ss') to
     * one cell -- {@see \MoodleExcelFormat::set_num_format()} only recognises a small fixed preset
     * list (by numeric index OR one of its own exact preset strings, see its own source), so
     * neither a plain percentage nor a duration format can reach the underlying cell through it.
     * This reaches the SAME underlying PhpOffice\PhpSpreadsheet\Worksheet {@see self::$worksheet}
     * every other method here already uses directly, the one write_number() itself just set to
     * FORMAT_GENERAL -- called strictly AFTER write_number()/apply_format() so this is the format
     * that actually sticks.
     *
     * @param int $row Zero-indexed row.
     * @param int $col Zero-indexed column.
     * @param string $formatcode A raw Excel number format code.
     * @return void
     */
    public function set_number_format(int $row, int $col, string $formatcode): void {
        $address = CellAddress::fromColumnAndRow($col + 1, $row + 1);
        $this->worksheet->getStyle($address)->getNumberFormat()->setFormatCode($formatcode);
    }
}
