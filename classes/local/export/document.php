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
 * The neutral, format-agnostic export result (design: Interfaces): produced once by
 * {@see exporter::build()}, then rendered unchanged by either {@see xlsx_writer} or
 * {@see pdf_writer} -- neither writer ever re-derives content, only layout.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class document {
    /**
     * Constructor.
     *
     * @param string $title Document title (PDF header block / xlsx core property).
     * @param array $headerlines The header block: course,
     *      tab, period, compare range, cohort, group, metric, sort, freshness, generated-at, tz,
     *      privacy floor -- in display order.
     *      Shape: array<int, array{label: string, value: string}>.
     * @param section[] $sections Content sections/sheets, in render order. The design's own
     *      "Filtros" sheet is always the LAST entry; every other section renders first.
     * @param string $footerlabel The PDF footer's own identifying label: a course
     *      export leaves this '' (the default) and {@see pdf_writer} falls back to the
     *      `export:filter:course` header line, exactly as before; the institutional exporter
     *      passes the category name here instead, since it has no single course to fall back to.
     * @param string $mainkey Key of the main table, placed first in the single Excel sheet
     *      ({@see flat_sheet_layout}); '' (the default) means the first section that is not 'filtros'.
     * @param bool $flow PDF only: whether the sections run one after the other on the same page,
     *      with the header block once (a story from the general to the detail), instead of one
     *      page per section. A section only moves to a new page when its title, column header and
     *      first row do not fit.
     * @param ?story $story PDF only: the tab's story. When set, page 1 tells it, the report details
     *      go only at its foot and each table follows on its own page with just its title.
     * @param string[] $storyskip PDF only: keys of the sections a story-told PDF leaves out because
     *      the story already tells them (the institutional summary and policy); the Excel keeps them.
     */
    public function __construct(
        /** @var string Document title (PDF header block / xlsx core property). */
        public readonly string $title,
        /** @var array<int, array{label: string, value: string}> The header block, in display order. */
        public readonly array $headerlines,
        /** @var section[] Content sections/sheets, in render order. */
        public readonly array $sections,
        /** @var string The PDF footer's own identifying label ('' falls back to the course line). */
        public readonly string $footerlabel = '',
        /** @var string Key of the main table ('' = the first section that is not 'filtros'). */
        public readonly string $mainkey = '',
        /** @var bool PDF only: whether sections share pages instead of one page per section. */
        public readonly bool $flow = false,
        /** @var ?story PDF only: the tab's story, told on page 1 before the tables. */
        public readonly ?story $story = null,
        /** @var string[] PDF only: sections a story-told PDF leaves out. */
        public readonly array $storyskip = [],
    ) {
    }

    /**
     * One header line's value, found by the language string key of its label.
     *
     * @param string $labelkey Language string key used as that line's label.
     * @return string The line's value, or '' when the document has no such line.
     */
    public function header_value(string $labelkey): string {
        $label = get_string($labelkey, 'local_datacurso_heatmap');
        foreach ($this->headerlines as $line) {
            if ($line['label'] === $label) {
                return (string) $line['value'];
            }
        }
        return '';
    }
}
