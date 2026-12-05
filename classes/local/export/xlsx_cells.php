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
 * Cell-level xlsx formatting shared by {@see xlsx_writer}: one neutral {@see cell} (heat fill,
 * signed-change colour, nodata grey, hidden figure italic, number format) and the legend
 * swatches of a section.
 *
 * SECURITY: only {@see \MoodleExcelWorksheet::write_string()}/{@see \MoodleExcelWorksheet::write_number()}
 * are ever called -- never `write()`, which auto-detects a leading "=" as a formula (formula
 * injection).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class xlsx_cells {
    /** @var array<int, array{fg: string, text: string}> The 6 fixed heat colours (styles.css tokens). */
    private const HEAT_COLORS = [
        1 => ['fg' => '0f6b3a', 'text' => 'ffffff'],
        2 => ['fg' => '18834c', 'text' => 'ffffff'],
        3 => ['fg' => '7bd9a0', 'text' => '1a1a1a'],
        4 => ['fg' => 'f2c744', 'text' => '1a1a1a'],
        5 => ['fg' => 'ef9a2e', 'text' => '1a1a1a'],
        6 => ['fg' => 'c94b0d', 'text' => 'ffffff'],
    ];

    /** @var string The grey of a nodata cell and of the nodata legend swatch. */
    private const NODATA_FILL = '#e9ecef';

    /**
     * Column header format: bold and bordered, filled with the theme colour of the PDF headers
     * ({@see theme_palette}) and its readable text colour, so both downloads look alike.
     *
     * @return array
     */
    public static function header_format(): array {
        $palette = theme_palette::current();
        $hex = fn(array $rgb): string => vsprintf('#%02x%02x%02x', $rgb);
        return ['bold' => 1, 'bg_color' => $hex($palette->primary_rgb()), 'color' => $hex($palette->on_primary_rgb()),
            'border' => 1, 'text_wrap' => 1, 'v_align' => 'top'];
    }

    /**
     * Write one neutral {@see cell} at ($row, $col), choosing write_string vs write_number and the
     * matching format purely from the cell's own flags -- never re-deriving level/colour.
     *
     * @param worksheet $sheet Target sheet.
     * @param int $row Zero-indexed row.
     * @param int $col Zero-indexed column.
     * @param cell $cell Neutral cell.
     * @return void
     */
    public static function write_cell(worksheet $sheet, int $row, int $col, cell $cell): void {
        $text = $cell->text;
        $format = self::cell_format($cell);
        if ($cell->number === null || $cell->nodata || $cell->suppressed) {
            $sheet->write_string($row, $col, $text, $format ?: null);
            if ($cell->indent > 0) {
                // Excel's own indent: leading spaces would break sorting and filtering.
                $sheet->set_indent($row, $col, $cell->indent);
            }
            return;
        }
        $sheet->write_number($row, $col, $cell->number, $format ?: null);
        if ($cell->numformat !== null) {
            // Applied AFTER write_number(), which itself sets FORMAT_GENERAL, so this one sticks;
            // see worksheet::set_number_format() for why MoodleExcelFormat cannot express it.
            $sheet->set_number_format($row, $col, $cell->numformat);
        }
    }

    /**
     * The format of one cell from its own flags.
     *
     * @param cell $cell Neutral cell.
     * @return array
     */
    private static function cell_format(cell $cell): array {
        $format = [];
        if ($cell->bold) {
            $format['bold'] = 1;
        }
        if ($cell->nodata) {
            return $format + ['italic' => 1, 'bg_color' => self::NODATA_FILL];
        }
        if ($cell->suppressed) {
            return $format + ['italic' => 1, 'color' => '#495057'];
        }
        // A signed delta is text-coloured only, never a heat fill (a 0pp change must never read
        // as "good" the way a heat bucket 1 would).
        if ($cell->positive === true) {
            return $format + ['color' => '#0f6b3a', 'bold' => 1];
        }
        if ($cell->positive === false) {
            return $format + ['color' => '#c94b0d', 'bold' => 1];
        }
        if ($cell->level > 0) {
            return $format + self::heat_format($cell->level);
        }
        return $format;
    }

    /**
     * Write the legend of $section below its table: a blank row, the unit caption (if any), a
     * row of colour swatches and a row with each swatch's range label.
     *
     * @param worksheet $sheet Target sheet.
     * @param section $section Section carrying the legend.
     * @param int $row First free row.
     * @return int Next free row.
     */
    public static function write_legend(worksheet $sheet, section $section, int $row): int {
        if (!$section->legend) {
            return $row;
        }
        $row++;
        if ($section->legendunit) {
            $caption = get_string('legend:caption', 'local_datacurso_heatmap') . ' ' . $section->legendunit;
            $sheet->write_string($row, 0, $caption, ['italic' => 1]);
            $row++;
        }
        foreach ($section->legend as $col => $entry) {
            $swatch = self::legend_format((int) $entry['level']);
            $sheet->write_string($row, $col, '', $swatch);
            $sheet->write_string($row + 1, $col, (string) $entry['text'], ['italic' => 1]);
        }
        return $row + 2;
    }

    /**
     * The fixed fill+font format for one 1-6 heat level, AA-contrast pairs (styles.css tokens).
     *
     * @param int $level Bucket, 1-6 (clamped).
     * @return array{bg_color: string, color: string, bold: int}
     */
    private static function heat_format(int $level): array {
        $level = max(1, min(6, $level));
        $colors = self::HEAT_COLORS[$level];
        return ['bg_color' => '#' . $colors['fg'], 'color' => '#' . $colors['text'], 'bold' => 1];
    }

    /**
     * A legend swatch's own format: {@see self::heat_format()} for a real bucket (1-6), or the
     * nodata grey when $level is 0 (the "— Sin datos" legend entry).
     *
     * @param int $level Bucket, 0 (nodata) to 6.
     * @return array
     */
    private static function legend_format(int $level): array {
        if ($level <= 0) {
            return ['bg_color' => self::NODATA_FILL];
        }
        return self::heat_format($level);
    }
}
