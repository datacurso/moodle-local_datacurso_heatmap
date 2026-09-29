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
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle. If not, see <http://www.gnu.org/licenses/>.

namespace local_datacurso_heatmap\local\export;

defined('MOODLE_INTERNAL') || die();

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
     * @param string $title Document title (PDF header block / xlsx core property).
     * @param array<int, array{label: string, value: string}> $headerlines The header block: course,
     *      tab, period, compare range, cohort, group, metric, sort, freshness, generated-at, tz,
     *      privacy floor -- in display order.
     * @param section[] $sections Content sections/sheets, in render order. The design's own
     *      "Filtros" sheet is always the LAST entry (D9); every other section renders first.
     * @param string $footerlabel The PDF footer's own identifying label (design D7): a course
     *      export leaves this '' (the default) and {@see pdf_writer} falls back to the
     *      `export:filter:course` header line, exactly as before; the institutional exporter
     *      passes the category name here instead, since it has no single course to fall back to.
     */
    public function __construct(
        public readonly string $title,
        public readonly array $headerlines,
        public readonly array $sections,
        public readonly string $footerlabel = '',
    ) {
    }
}
