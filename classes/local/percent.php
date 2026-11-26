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

namespace local_datacurso_heatmap\local;

/**
 * The one way the report writes a percentage, on screen, in the PDF and in the Excel: the number
 * with the decimal separator of the user's language and the percent sign as that language writes
 * it (the `percent` string: "95 %" in Spanish, "95%" in English).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class percent {
    /** @var string Component of the strings. */
    private const COMPONENT = 'local_datacurso_heatmap';

    /** @var string Minus sign of a negative change. */
    private const MINUS = '−';

    /**
     * A percentage: "95 %", "100,0 %".
     *
     * @param float $value Percentage, 0-100 (or more for a change).
     * @param int $decimals Decimals shown.
     * @return string
     */
    public static function format(float $value, int $decimals = 0): string {
        return get_string('percent', self::COMPONENT, format_float($value, $decimals));
    }

    /**
     * A change with its sign: "+125 %", "−20 %", "0 %".
     *
     * @param float $value Change in percent.
     * @param int $decimals Decimals shown.
     * @return string
     */
    public static function signed(float $value, int $decimals = 0): string {
        $text = self::format(abs($value), $decimals);
        if (round($value, $decimals) > 0) {
            return '+' . $text;
        }
        if (round($value, $decimals) < 0) {
            return self::MINUS . $text;
        }
        return $text;
    }

    /**
     * The Excel number format of a 0-1 ratio that displays like {@see self::format()}: the same
     * decimals and the same space before the sign. Excel shows the reader's decimal separator.
     *
     * @param int $decimals Decimals shown.
     * @return string
     */
    public static function excel_format(int $decimals = 0): string {
        $number = $decimals > 0 ? '0.' . str_repeat('0', $decimals) : '0';
        return get_string('percent', self::COMPONENT, $number);
    }
}
