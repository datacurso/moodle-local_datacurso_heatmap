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

namespace local_datacurso_heatmap\local\story;

/**
 * The measures of the page a story PDF is drawn on: margin, printable width, bottom margin kept
 * for the footer and line height. {@see pdf_blocks} and {@see pdf_cards} draw on any canvas, so
 * the same blocks fit the A4 portrait course story and the A4 landscape tab PDFs.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class pdf_canvas {
    /**
     * Constructor.
     *
     * @param float $margin Left, right and top margin, in mm.
     * @param float $width Printable width, in mm.
     * @param float $bottom Bottom margin kept clear for the footer, in mm.
     * @param float $line Line height of a sentence, in mm.
     * @param string $orientation Page orientation, 'P' or 'L'.
     */
    public function __construct(
        /** @var float Left, right and top margin, in mm. */
        public readonly float $margin,
        /** @var float Printable width, in mm. */
        public readonly float $width,
        /** @var float Bottom margin kept clear for the footer, in mm. */
        public readonly float $bottom,
        /** @var float Line height of a sentence, in mm. */
        public readonly float $line = 5.5,
        /** @var string Page orientation, 'P' or 'L'. */
        private readonly string $orientation = 'P',
    ) {
    }

    /**
     * A4 portrait: 15 mm margins, 180 mm wide, 18 mm kept for the footer.
     *
     * @return self
     */
    public static function portrait(): self {
        return new self(15.0, 180.0, 18.0, 5.5, 'P');
    }

    /**
     * A4 landscape: 10 mm margins, 277 mm wide, 15 mm kept for the footer.
     *
     * @return self
     */
    public static function landscape(): self {
        return new self(10.0, 277.0, 15.0, 5.5, 'L');
    }

    /**
     * Page orientation for the TCPDF constructor.
     *
     * @return string 'P' or 'L'.
     */
    public function orientation(): string {
        return $this->orientation;
    }

    /**
     * Right edge of the printable area, in mm from the left of the page.
     *
     * @return float
     */
    public function right(): float {
        return $this->margin + $this->width;
    }

    /**
     * Set the document's margins and automatic page break to this canvas.
     *
     * @param \pdf $pdf Document.
     * @return void
     */
    public function apply(\pdf $pdf): void {
        $pdf->SetMargins($this->margin, $this->margin, $this->margin);
        $pdf->SetAutoPageBreak(true, $this->bottom);
    }

    /**
     * Start a new page when the room left above the footer is less than needed.
     *
     * @param \pdf $pdf Document.
     * @param float $needed Room needed, in mm.
     * @return void
     */
    public function ensure_room(\pdf $pdf, float $needed): void {
        $bottom = $pdf->getPageHeight() - $this->bottom;
        if ($pdf->GetY() + $needed > $bottom) {
            $pdf->AddPage();
        }
    }
}
