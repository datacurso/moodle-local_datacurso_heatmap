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
 * A tiny {@see \pdf} (Moodle's TCPDF wrapper) subclass whose ONLY job is a custom {@see self::Footer()}
 * (item 2, coordinator visual review): "Página X de Y", the document's own identifying label
 * (design D7: a course's own shortname, or the institutional exporter's category name) and the
 * generated-at date, replacing TCPDF's own default "Powered by TCPDF (www.tcpdf.org)" footer --
 * TCPDF has no setter for that text, overriding Footer() is the documented way to replace it.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class heatmap_pdf extends \pdf {
    /** @var string The document's own identifying label shown in the footer (design D7): a
     *  course name/shortname, or an institutional export's category name. */
    private string $footerlabel;

    /** @var string Generated-at (date + timezone) text shown in the footer. */
    private string $footergenerated;

    /**
     * @param string $footerlabel The document's own identifying label for the footer.
     * @param string $footergenerated Generated-at text for the footer.
     * @param mixed ...$args Forwarded verbatim to {@see \pdf::__construct()}.
     */
    public function __construct(string $footerlabel, string $footergenerated, ...$args) {
        parent::__construct(...$args);
        $this->footerlabel = $footerlabel;
        $this->footergenerated = $footergenerated;
    }

    /**
     * Custom footer: "Página X de Y · {label} · {generated}", centered, replacing TCPDF's default.
     *
     * @return void
     */
    public function Footer(): void { // phpcs:ignore moodle.NamingConventions.ValidFunctionName.LowercaseMethod
        // The lang string's own placeholder is still named `course` (design D7 keeps the EXISTING
        // export:footer string unchanged -- lang files are owned by a parallel batch): it now
        // holds either a course name or a category name, never re-derived here.
        $text = get_string('export:footer', 'local_datacurso_heatmap', (object) [
            'page' => $this->getAliasNumPage(),
            'total' => $this->getAliasNbPages(),
            'course' => $this->footerlabel,
            'generated' => $this->footergenerated,
        ]);
        $this->SetY(-12);
        $this->SetFont('freesans', 'I', 7);
        $this->SetTextColor(0x49, 0x50, 0x57);
        $this->Cell(0, 8, $text, 0, 0, 'C');
    }
}
