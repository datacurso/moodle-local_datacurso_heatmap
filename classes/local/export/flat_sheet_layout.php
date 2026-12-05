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
 * Order of the single Excel sheet: the main table first, the other tables below it in document
 * order. The auxiliary 'filtros' section is left out, because the sheet ends with its own
 * report details block built from {@see document::$headerlines}.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class flat_sheet_layout {
    /** @var string Key of the auxiliary filters section. */
    public const FILTERS_KEY = 'filtros';

    /**
     * The main table: the section named by {@see document::$mainkey}, or the first section that
     * is not 'filtros'.
     *
     * @param document $document Document to lay out.
     * @return section|null Null when the document has no content section.
     */
    public static function main_section(document $document): ?section {
        $sections = self::content_sections($document);
        foreach ($sections as $section) {
            if ($section->key === $document->mainkey) {
                return $section;
            }
        }
        $first = reset($sections);
        if ($first === false) {
            return null;
        }
        return $first;
    }

    /**
     * Main section first, then the rest in document order; 'filtros' left out.
     *
     * @param document $document Document to lay out.
     * @return section[]
     */
    public static function ordered_sections(document $document): array {
        $main = self::main_section($document);
        if ($main === null) {
            return [];
        }
        $sections = self::content_sections($document);
        $rest = array_filter($sections, fn(section $section): bool => $section !== $main);
        return array_merge([$main], array_values($rest));
    }

    /**
     * Every section except 'filtros', in document order.
     *
     * @param document $document Document to lay out.
     * @return section[]
     */
    private static function content_sections(document $document): array {
        $sections = array_filter(
            $document->sections,
            fn(section $section): bool => $section->key !== self::FILTERS_KEY
        );
        return array_values($sections);
    }
}
