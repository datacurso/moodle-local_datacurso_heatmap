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
 * One horizontal bar of a story PDF: a label, how full the bar is, its heat level (which sets its
 * colour) and the caption written after it.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class story_bar {
    /**
     * Constructor.
     *
     * @param string $label Name before the bar (a section, a period...).
     * @param float $pct How full the bar is, 0 to 100 (clamped).
     * @param int $level Heat level 1 to 6 for the heat colour; 0 draws the bar in the theme colour.
     * @param string $caption Text after the bar ("38/40 (95 %) · Almost everyone"), '' for none.
     */
    public function __construct(
        /** @var string Name before the bar. */
        public readonly string $label,
        /** @var float How full the bar is, 0 to 100. */
        public readonly float $pct,
        /** @var int Heat level, 0 for the theme colour. */
        public readonly int $level = 0,
        /** @var string Text after the bar. */
        public readonly string $caption = '',
    ) {
    }
}
