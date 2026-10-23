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
 * One neutral, format-agnostic table (design: Interfaces) -- one per xlsx sheet, or one per PDF
 * table block. {@see xlsx_writer} and {@see pdf_writer} both render the SAME section unchanged,
 * so a column width/legend/freeze decision made once here holds in both formats.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class section {
    /**
     * Constructor.
     *
     * @param string $key Stable machine key (e.g. 'map', 'calendar', 'trend', 'compare', 'findings').
     * @param string $title Localized sheet/table title.
     * @param array $columns One entry per
     *      column: `width` is the xlsx column width in characters, `weight` the PDF column's
     *      relative share of the printable width.
     *      Shape: array<int, array{label: string, width: float, weight: float}>.
     * @param cell[][] $rows Rows of cells, each row the same length as $columns.
     * @param int $headerrows Number of leading rows that are column headers (repeated on a PDF
     *      page break).
     * @param array|null $freeze Zero-indexed [row, col] to freeze panes at (xlsx only);
     *      null for no freeze.
     *      Shape: array{0: int, 1: int}.
     * @param ?string $emptytext Localized message shown instead of $rows when suppressed/empty.
     * @param bool $pagebreak Whether a NEW page/sheet must start before this section (pdf only;
     *      xlsx sections are always separate sheets already).
     * @param array $legend Legend lines (bucket/level plus
     *      its localized range label), rendered below the table.
     *      Shape: array<int, array{level: int, text: string}>.
     * @param float $rowheightmm PDF-only: a fixed row height in mm, overriding the writer's own
     *      wrap-based calculation. 0.0 (the default) leaves it to the writer. A dense, uniform
     *      grid (the 7x24 calendar, 31 rows x 24 hour columns) needs a smaller fixed row height to
     *      guarantee it fits on one page (spec: "the 31x24 calendar must fit legibly") -- a wrap-
     *      based height would otherwise leave no headroom for the header block above it.
     * @param ?string $legendunit The unit caption shown above the legend swatches (mirrors the
     *      page's own `legendunit`, e.g. "% de estudiantes alcanzados"); null renders no caption.
     */
    public function __construct(
        /** @var string Stable machine key. */
        public readonly string $key,
        /** @var string Localized sheet/table title. */
        public readonly string $title,
        /** @var array<int, array{label: string, width: float, weight: float}> Column definitions. */
        public readonly array $columns,
        /** @var cell[][] Rows of cells, each row the same length as $columns. */
        public readonly array $rows,
        /** @var int Number of leading rows that are column headers. */
        public readonly int $headerrows = 1,
        /** @var ?array{0: int, 1: int} Zero-indexed [row, col] to freeze panes at, or null. */
        public readonly ?array $freeze = null,
        /** @var ?string Localized message shown instead of $rows when suppressed/empty. */
        public readonly ?string $emptytext = null,
        /** @var bool Whether a new page must start before this section (PDF only). */
        public readonly bool $pagebreak = false,
        /** @var array<int, array{level: int, text: string}> Legend lines. */
        public readonly array $legend = [],
        /** @var float PDF-only fixed row height in mm; 0.0 leaves it to the writer. */
        public readonly float $rowheightmm = 0.0,
        /** @var ?string The unit caption shown above the legend swatches, or null. */
        public readonly ?string $legendunit = null,
    ) {
    }
}
