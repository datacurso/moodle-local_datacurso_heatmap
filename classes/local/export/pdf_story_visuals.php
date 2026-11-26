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

use local_datacurso_heatmap\local\story\pdf_blocks;
use local_datacurso_heatmap\local\story\pdf_canvas;
use local_datacurso_heatmap\local\story\pdf_cards;

/**
 * The visuals of a course tab's story page, each led by its transition sentence: the chart (bars
 * or columns), the activity cards in two columns and the closing. Only lays out the shared story
 * blocks ({@see pdf_blocks}, {@see pdf_cards}); it draws nothing of its own.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class pdf_story_visuals {
    /** @var string Component. */
    private const COMPONENT = 'local_datacurso_heatmap';

    /** @var float Gap between the two card columns, in mm. */
    private const GAP_MM = 4.0;

    /** @var float Room one row of cards needs, in mm. */
    private const CARD_ROW_MM = 28.0;

    /** @var float Room the chart needs below its transition sentence, in mm. */
    private const CHART_ROOM_MM = 30.0;

    /** @var float Room the closing's title and transition sentence take above its cards, in mm. */
    private const CLOSING_HEAD_MM = 22.0;

    /**
     * The chart: the bars with their title, or the columns with their caption, then the daily
     * columns with theirs.
     *
     * @param \pdf $pdf Document.
     * @param pdf_canvas $canvas Page measures.
     * @param story $story Story.
     * @param theme_palette $palette Accent colours.
     * @return void
     */
    public static function chart(\pdf $pdf, pdf_canvas $canvas, story $story, theme_palette $palette): void {
        if (!$story->bars && $story->columns === null && $story->daily === null) {
            return;
        }
        $canvas->ensure_room($pdf, self::CHART_ROOM_MM);
        $bridge = get_string('tabstory:bridge:chart', self::COMPONENT);
        pdf_blocks::bridge($pdf, $canvas, $palette, $bridge);
        if ($story->bars) {
            self::bars($pdf, $canvas, $story, $palette);
        }
        if ($story->columns !== null) {
            self::columns($pdf, $canvas, $story->columns, $palette);
        }
        if ($story->daily !== null) {
            self::columns($pdf, $canvas, $story->daily, $palette);
        }
    }

    /**
     * The activity cards in two columns: the first half on the left, the rest on the right.
     *
     * @param \pdf $pdf Document.
     * @param pdf_canvas $canvas Page measures.
     * @param array[] $cards Cards, each {type, name, why, todo}.
     * @param theme_palette $palette Accent colours.
     * @return void
     */
    public static function cards(\pdf $pdf, pdf_canvas $canvas, array $cards, theme_palette $palette): void {
        if (!$cards) {
            return;
        }
        $rows = (int) ceil(count($cards) / 2);
        $canvas->ensure_room($pdf, self::CARD_ROW_MM * $rows + 8);
        $bridge = get_string('tabstory:bridge:cards', self::COMPONENT);
        pdf_blocks::bridge($pdf, $canvas, $palette, $bridge);
        [$left, $right] = self::halves($canvas);
        $chunks = array_chunk($cards, $rows);
        $top = $pdf->GetY();
        $page = $pdf->getPage();
        pdf_cards::action_cards($pdf, $left, $chunks[0], $palette);
        $second = $chunks[1] ?? [];
        if (!$second) {
            return;
        }
        $leftbottom = $pdf->GetY();
        $leftpage = $pdf->getPage();
        // A page break inside the left column draws the right one below it.
        if ($leftpage === $page) {
            $pdf->SetY($top);
        }
        pdf_cards::action_cards($pdf, $right, $second, $palette);
        $bottom = $pdf->GetY();
        if ($pdf->getPage() === $leftpage) {
            $bottom = max($bottom, $leftbottom);
        }
        $pdf->SetXY($canvas->margin, $bottom);
    }

    /**
     * The closing: its title, its transition sentence and the three closing cards, all on one
     * page together with what must follow them there ($tail: the report details), so that never
     * stands alone on a page of its own.
     *
     * @param \pdf $pdf Document.
     * @param pdf_canvas $canvas Page measures.
     * @param story_figure[] $closing Closing cards.
     * @param theme_palette $palette Accent colours.
     * @param float $tail Room what follows the closing needs on the same page, in mm.
     * @return void
     */
    public static function closing(
        \pdf $pdf,
        pdf_canvas $canvas,
        array $closing,
        theme_palette $palette,
        float $tail = 0.0
    ): void {
        if (!$closing) {
            return;
        }
        $room = self::CLOSING_HEAD_MM + pdf_blocks::closing_height($pdf, $canvas, $closing) + 4 + $tail;
        $title = get_string('tabstory:closing:title', self::COMPONENT);
        pdf_blocks::chapter_title($pdf, $canvas, $palette, $title, $room);
        $bridge = get_string('tabstory:bridge:closing', self::COMPONENT);
        pdf_blocks::bridge($pdf, $canvas, $palette, $bridge);
        pdf_blocks::closing($pdf, $canvas, $palette, $closing);
    }

    /**
     * The bars, after their title when they have one.
     *
     * @param \pdf $pdf Document.
     * @param pdf_canvas $canvas Page measures.
     * @param story $story Story.
     * @param theme_palette $palette Accent colours.
     * @return void
     */
    private static function bars(\pdf $pdf, pdf_canvas $canvas, story $story, theme_palette $palette): void {
        if ($story->barstitle !== '') {
            pdf_blocks::sentences($pdf, $canvas, $palette, [$story->barstitle]);
        }
        pdf_blocks::bars($pdf, $canvas, $palette, $story->bars);
    }

    /**
     * The columns, then their caption when they have one.
     *
     * @param \pdf $pdf Document.
     * @param pdf_canvas $canvas Page measures.
     * @param array $columns {labels, values, quiet, caption} and optionally sublabels.
     * @param theme_palette $palette Accent colours.
     * @return void
     */
    private static function columns(\pdf $pdf, pdf_canvas $canvas, array $columns, theme_palette $palette): void {
        $labels = $columns['labels'] ?? [];
        $values = $columns['values'] ?? [];
        $quiet = $columns['quiet'] ?? null;
        $caption = $columns['caption'] ?? '';
        $sublabels = $columns['sublabels'] ?? [];
        pdf_blocks::columns($pdf, $canvas, $palette, $labels, $values, $quiet, $sublabels);
        if ((string) $caption !== '') {
            pdf_blocks::sentences($pdf, $canvas, $palette, [(string) $caption]);
        }
    }

    /**
     * The left and right halves of the canvas, with a gap between them.
     *
     * @param pdf_canvas $canvas Page measures.
     * @return pdf_canvas[] [left, right].
     */
    private static function halves(pdf_canvas $canvas): array {
        $width = ($canvas->width - self::GAP_MM) / 2;
        $left = new pdf_canvas($canvas->margin, $width, $canvas->bottom, $canvas->line, $canvas->orientation());
        $rightmargin = $canvas->margin + $width + self::GAP_MM;
        $right = new pdf_canvas($rightmargin, $width, $canvas->bottom, $canvas->line, $canvas->orientation());
        return [$left, $right];
    }
}
