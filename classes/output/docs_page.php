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

namespace local_datacurso_heatmap\output;

/**
 * The page of one shipped guide (docs.php): the guide already formatted by
 * {@see \local_datacurso_heatmap\local\docs::render()} and a button to download it as Markdown.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class docs_page implements \renderable, \templatable {
    /**
     * Constructor.
     *
     * @param string $doc Guide name, one of {@see \local_datacurso_heatmap\local\docs::ALLOWED}.
     * @param string $contenthtml The guide, already formatted with format_text().
     */
    public function __construct(
        /** @var string Guide name. */
        private readonly string $doc,
        /** @var string The guide, already formatted with format_text(). */
        private readonly string $contenthtml,
    ) {
    }

    /**
     * Template context of `local_datacurso_heatmap/docs_page`.
     *
     * @param \renderer_base $output Renderer.
     * @return array{contenthtml: string, downloadurl: string}
     * @SuppressWarnings("PHPMD.UnusedFormalParameter") // phpcs:ignore moodle.Commenting.ValidTags.Invalid -- signature imposed by \templatable::export_for_template().
     */
    public function export_for_template(\renderer_base $output): array {
        $download = new \moodle_url('/local/datacurso_heatmap/docs.php', ['doc' => $this->doc, 'download' => 1]);
        return [
            'contenthtml' => $this->contenthtml,
            'downloadurl' => $download->out(false),
        ];
    }
}
