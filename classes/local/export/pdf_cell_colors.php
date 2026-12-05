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
 * The fixed PDF colours of the data: the six heat levels, nodata grey and the signed-change
 * green/orange. These never follow the theme -- only titles and column headers do
 * ({@see theme_palette}).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class pdf_cell_colors {
    /** @var array<int, array{fg: int[], text: int[]}> The 6 fixed heat colours, as RGB triplets. */
    private const HEAT_RGB = [
        1 => ['fg' => [0x0f, 0x6b, 0x3a], 'text' => [0xff, 0xff, 0xff]],
        2 => ['fg' => [0x18, 0x83, 0x4c], 'text' => [0xff, 0xff, 0xff]],
        3 => ['fg' => [0x7b, 0xd9, 0xa0], 'text' => [0x1a, 0x1a, 0x1a]],
        4 => ['fg' => [0xf2, 0xc7, 0x44], 'text' => [0x1a, 0x1a, 0x1a]],
        5 => ['fg' => [0xef, 0x9a, 0x2e], 'text' => [0x1a, 0x1a, 0x1a]],
        6 => ['fg' => [0xc9, 0x4b, 0x0d], 'text' => [0xff, 0xff, 0xff]],
    ];

    /** @var array{fg: int[], text: int[]} The nodata grey (cells and the legend swatch). */
    private const NODATA_RGB = ['fg' => [0xe9, 0xec, 0xef], 'text' => [0x49, 0x50, 0x57]];

    /** @var int[] White. */
    private const WHITE = [0xff, 0xff, 0xff];

    /** @var int[] Default body text. */
    public const TEXT = [0x1a, 0x1a, 0x1a];

    /** @var int[] Muted text (hidden figures, legend caption). */
    public const MUTED = [0x49, 0x50, 0x57];

    /**
     * Fill and text colours of one heat level, or of nodata when $level is 0.
     *
     * @param int $level Bucket, 0 (nodata) to 6 (clamped).
     * @return array{fg: int[], text: int[]}
     */
    public static function for_level(int $level): array {
        if ($level <= 0) {
            return self::NODATA_RGB;
        }
        $level = min(6, $level);
        return self::HEAT_RGB[$level];
    }

    /**
     * One cell's own fill/text colours (colour AND text together, never colour-only).
     *
     * @param cell $cell Neutral cell.
     * @return array{0: int[], 1: int[], 2: bool} [fill RGB, text RGB, whether to fill at all].
     */
    public static function for_cell(cell $cell): array {
        if ($cell->nodata) {
            return [self::NODATA_RGB['fg'], self::NODATA_RGB['text'], true];
        }
        if ($cell->suppressed) {
            return [self::WHITE, self::MUTED, false];
        }
        // A signed delta is text-coloured only, never a heat fill.
        if ($cell->positive === true) {
            return [self::WHITE, [0x0f, 0x6b, 0x3a], false];
        }
        if ($cell->positive === false) {
            return [self::WHITE, [0xc9, 0x4b, 0x0d], false];
        }
        if ($cell->level > 0) {
            $colors = self::for_level($cell->level);
            return [$colors['fg'], $colors['text'], true];
        }
        return [self::WHITE, self::TEXT, false];
    }
}
