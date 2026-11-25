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
 * One sentence of a tab's story: its plain text and, optionally, the key figure shown in bold
 * right before it.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class story_point {
    /**
     * Constructor.
     *
     * @param string $text Plain sentence, already localized.
     * @param string $figure Key figure shown in bold before the text ('' = none).
     */
    public function __construct(
        /** @var string Plain sentence, already localized. */
        public readonly string $text,
        /** @var string Key figure shown in bold before the text ('' = none). */
        public readonly string $figure = '',
    ) {
    }
}
