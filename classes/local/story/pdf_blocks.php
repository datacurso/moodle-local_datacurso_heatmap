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

use local_datacurso_heatmap\local\export\pdf_cell_colors;
use local_datacurso_heatmap\local\export\story_bar;
use local_datacurso_heatmap\local\export\story_figure;
use local_datacurso_heatmap\local\export\theme_palette;

/**
 * The drawing blocks every story PDF is made of: chapter titles, transition sentences, sentences,
 * big figures, horizontal bars, columns and the three closing cards. No business logic: each
 * block draws what it is given on any {@see pdf_canvas}, starting at the current Y and leaving
 * the cursor at the left margin below itself.
 *
 * Accents come from the theme ({@see theme_palette}); a tone ({@see story_figure}) turns a box
 * green or orange; heat levels keep the fixed colours of the map. Only `Cell`/`MultiCell` and
 * shapes are used, never HTML.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class pdf_blocks {
    /** @var int[] Green of a good figure. */
    public const GOOD_RGB = [0x0f, 0x6b, 0x3a];

    /** @var int[] Orange of a worrying figure. */
    public const WORRY_RGB = [0xc9, 0x4b, 0x0d];

    /** @var int[] Light grey of empty bar tracks and quiet stretches. */
    public const TRACK_RGB = [0xe9, 0xec, 0xef];

    /** @var int[] Border of a card. */
    public const BORDER_RGB = [0xde, 0xe2, 0xe6];

    /** @var float Room a chapter needs below its title before it starts on a new page. */
    public const CHAPTER_ROOM_MM = 45.0;

    /** @var float Height of a big figure box, in mm. */
    private const BOX_MM = 24.0;

    /** @var float Gap between boxes and cards, in mm. */
    private const GAP_MM = 4.0;

    /** @var float Height of the columns chart, in mm. */
    private const CHART_MM = 38.0;

    /** @var float Height of one bar row, in mm. */
    private const BAR_ROW_MM = 7.0;

    /** @var float Font size of a big figure's value, in points. */
    private const FIGURE_PT = 18.0;

    /** @var float Smallest font size a long value shrinks to before it wraps, in points. */
    private const FIGURE_MIN_PT = 10.0;

    /** @var float Diameter of a closing card badge, in mm. */
    private const BADGE_MM = 9.0;

    /** @var string[] Glyph of each tone in the closing cards' badges (regular FreeSans has all). */
    private const TONE_GLYPH = [story_figure::GOOD => '+', story_figure::WORRY => '!', story_figure::NEUTRAL => '→'];

    /**
     * A chapter title in the theme colour with a rule below; a new page when the chapter would
     * start with less than $room left.
     *
     * @param \pdf $pdf Document.
     * @param pdf_canvas $c Canvas.
     * @param theme_palette $p Accent colours.
     * @param string $title Title.
     * @param float $room Room the chapter needs below its title, in mm.
     * @return void
     */
    public static function chapter_title(
        \pdf $pdf,
        pdf_canvas $c,
        theme_palette $p,
        string $title,
        float $room = self::CHAPTER_ROOM_MM
    ): void {
        $c->ensure_room($pdf, $room);
        $pdf->Ln(3);
        $pdf->SetTextColor(...$p->title_rgb());
        $pdf->SetFont('freesans', 'B', 14);
        $pdf->MultiCell($c->width, 8, $title, 0, 'L', false, 1, $c->margin);
        $pdf->SetDrawColor(...$p->primary_rgb());
        $pdf->SetLineWidth(0.4);
        $y = $pdf->GetY();
        $pdf->Line($c->margin, $y, $c->right(), $y);
        $pdf->SetLineWidth(0.2);
        $pdf->Ln(2);
    }

    /**
     * The sentence that leads from one chapter to the next, in grey italics.
     *
     * @param \pdf $pdf Document.
     * @param pdf_canvas $c Canvas.
     * @param theme_palette $p Accent colours.
     * @param string $text Sentence ('' draws nothing).
     * @return void
     */
    public static function bridge(\pdf $pdf, pdf_canvas $c, theme_palette $p, string $text): void {
        if ($text === '') {
            return;
        }
        $pdf->SetTextColor(...pdf_cell_colors::MUTED);
        $pdf->SetFont('freesans', 'I', 10);
        $pdf->MultiCell($c->width, $c->line, $text, 0, 'L', false, 1, $c->margin);
        $pdf->Ln(1);
    }

    /**
     * Sentences, one paragraph each.
     *
     * @param \pdf $pdf Document.
     * @param pdf_canvas $c Canvas.
     * @param theme_palette $p Accent colours.
     * @param string[] $lines Sentences.
     * @param float $size Font size, in points.
     * @return void
     */
    public static function sentences(\pdf $pdf, pdf_canvas $c, theme_palette $p, array $lines, float $size = 10): void {
        $pdf->SetTextColor(...pdf_cell_colors::TEXT);
        $pdf->SetFont('freesans', '', $size);
        $height = $c->line * $size / 10;
        foreach ($lines as $line) {
            $pdf->MultiCell($c->width, $height, $line, 0, 'L', false, 1, $c->margin);
            $pdf->Ln(1);
        }
    }

    /**
     * One to four big figures side by side; up to three take a third of the width each, four a
     * quarter. The tone sets the colour of the value and of the border.
     *
     * @param \pdf $pdf Document.
     * @param pdf_canvas $c Canvas.
     * @param theme_palette $p Accent colours.
     * @param story_figure[] $figures Figures.
     * @return void
     */
    public static function figures(\pdf $pdf, pdf_canvas $c, theme_palette $p, array $figures): void {
        if (!$figures) {
            return;
        }
        $c->ensure_room($pdf, self::BOX_MM + 4);
        $slots = max(3, count($figures));
        $width = ($c->width - self::GAP_MM * ($slots - 1)) / $slots;
        $y = $pdf->GetY() + 1;
        $x = $c->margin;
        foreach ($figures as $figure) {
            [$valuergb, $borderrgb] = self::tone_colours($figure->tone, $p);
            $pdf->SetDrawColor(...$borderrgb);
            $pdf->RoundedRect($x, $y, $width, self::BOX_MM, 2, '1111', 'D');
            $pdf->SetTextColor(...$valuergb);
            self::figure_value($pdf, $figure->value, $x, $y, $width);
            $pdf->SetTextColor(...pdf_cell_colors::MUTED);
            $pdf->SetFont('freesans', '', 8);
            $pdf->SetXY($x + 2, $y + 14);
            $pdf->MultiCell($width - 4, 4, $figure->caption, 0, 'C');
            $x += $width + self::GAP_MM;
        }
        $pdf->SetXY($c->margin, $y + self::BOX_MM + 3);
    }

    /**
     * The font size that fits a big figure's value on one line inside its box: 18 pt, or smaller
     * down to 10 pt for a long value ("6 minutes 36 seconds → 8 minutes 21 seconds").
     *
     * @param \pdf $pdf Document.
     * @param string $value Value.
     * @param float $width Width of the box, in mm.
     * @return float Points.
     */
    public static function figure_font_size(\pdf $pdf, string $value, float $width): float {
        $style = self::figure_style($value);
        $room = $width - 4;
        $size = self::FIGURE_PT;
        while ($size > self::FIGURE_MIN_PT && $pdf->GetStringWidth($value, 'freesans', $style, $size) > $room) {
            $size -= 1.0;
        }
        return $size;
    }

    /**
     * The font style of a figure's value: bold, except for a value with ▲ / ▼, which the bold
     * FreeSans lacks (it prints a box with a question mark).
     *
     * @param string $value Value.
     * @return string
     */
    private static function figure_style(string $value): string {
        return preg_match('/[▲▼]/u', $value) ? '' : 'B';
    }

    /**
     * The value of a big figure in its tone colour (already set), centred in its box: on one line
     * at the size that fits, or wrapped at the smallest size when even that is too wide.
     *
     * @param \pdf $pdf Document.
     * @param string $value Value.
     * @param float $x Left of the box.
     * @param float $y Top of the box.
     * @param float $width Width of the box.
     * @return void
     */
    private static function figure_value(\pdf $pdf, string $value, float $x, float $y, float $width): void {
        $style = self::figure_style($value);
        $size = self::figure_font_size($pdf, $value, $width);
        $pdf->SetFont('freesans', $style, $size);
        if ($pdf->GetStringWidth($value) <= $width - 4) {
            $pdf->SetXY($x, $y + 3);
            $pdf->Cell($width, 10, $value, 0, 0, 'C');
            return;
        }
        $pdf->MultiCell($width - 4, 5, $value, 0, 'C', false, 1, $x + 2, $y + 2, true, 0, false, true, 11, 'M', true);
    }

    /**
     * Horizontal bars, one row each: the label, the bar on a grey track and its caption. A bar
     * of level 1 to 6 takes the heat colour of the map; level 0 the theme colour.
     *
     * @param \pdf $pdf Document.
     * @param pdf_canvas $c Canvas.
     * @param theme_palette $p Accent colours.
     * @param story_bar[] $bars Bars.
     * @return void
     */
    public static function bars(\pdf $pdf, pdf_canvas $c, theme_palette $p, array $bars): void {
        $labelwidth = round($c->width * 0.345, 1);
        $trackx = $c->margin + $labelwidth + 1;
        $track = round($c->width * 0.39, 1);
        $captionx = $trackx + $track + 2;
        foreach ($bars as $bar) {
            $c->ensure_room($pdf, self::BAR_ROW_MM);
            $y = $pdf->GetY();
            $pdf->SetTextColor(...pdf_cell_colors::TEXT);
            $pdf->SetFont('freesans', '', 9);
            $pdf->SetXY($c->margin, $y);
            $pdf->Cell($labelwidth, self::BAR_ROW_MM, shorten_text($bar->label, (int) round($labelwidth / 1.55)), 0, 0, 'L');
            $pdf->SetFillColor(...self::TRACK_RGB);
            $pdf->Rect($trackx, $y + 1.5, $track, 4, 'F');
            $fill = $bar->level > 0 ? pdf_cell_colors::for_level($bar->level)['fg'] : $p->primary_rgb();
            $pdf->SetFillColor(...$fill);
            $pct = max(0.0, min(100.0, $bar->pct));
            if ($pct > 0) {
                $pdf->Rect($trackx, $y + 1.5, $track * $pct / 100, 4, 'F');
            }
            $pdf->SetXY($captionx, $y);
            $pdf->Cell($c->right() - $captionx, self::BAR_ROW_MM, $bar->caption, 0, 1, 'L');
        }
        $pdf->SetX($c->margin);
        $pdf->Ln(2);
    }

    /**
     * Vertical columns in the theme colour, each with its value above and its label below, and
     * optionally a second line of labels (a month under the day it starts) and a grey band over a
     * stretch without movement.
     *
     * @param \pdf $pdf Document.
     * @param pdf_canvas $c Canvas.
     * @param theme_palette $p Accent colours.
     * @param string[] $labels One label per column.
     * @param int[] $values One value per column.
     * @param array|null $quiet {start: int, length: int, label: string}: columns covered by the band.
     * @param string[] $sublabels Second line of labels, keyed by column index.
     * @return void
     */
    public static function columns(
        \pdf $pdf,
        pdf_canvas $c,
        theme_palette $p,
        array $labels,
        array $values,
        ?array $quiet = null,
        array $sublabels = []
    ): void {
        $values = array_values(array_map('intval', $values));
        $labels = array_values($labels);
        if (!$values) {
            return;
        }
        $c->ensure_room($pdf, self::CHART_MM + 15);
        $max = max(1, max($values));
        $slot = $c->width / count($values);
        $top = $pdf->GetY() + 4;
        $base = $top + self::CHART_MM;
        if ($quiet !== null) {
            self::quiet_band($pdf, $c, $quiet, $slot, $top, $base);
        }
        $pdf->SetFont('freesans', '', 6);
        foreach ($values as $index => $value) {
            $x = $c->margin + $index * $slot;
            self::column($pdf, $p, $value, (string) ($labels[$index] ?? ''), $x, $slot, $base, $max);
            if (isset($sublabels[$index])) {
                // Centred under its column, as wide as three columns but never past the margins.
                $centre = $x + $slot / 2;
                $width = min($slot * 3, 2 * ($centre - $c->margin), 2 * ($c->right() - $centre));
                $pdf->SetXY($centre - $width / 2, $base + 3.5);
                $pdf->Cell($width, 3, $sublabels[$index], 0, 0, 'C', false, '', 0);
            }
        }
        $pdf->SetXY($c->margin, $base + 9);
    }

    /**
     * The three closing cards ("In short"): each with a badge of its tone, its heading and its
     * sentence, side by side.
     *
     * @param \pdf $pdf Document.
     * @param pdf_canvas $c Canvas.
     * @param theme_palette $p Accent colours.
     * @param story_figure[] $three Cards: the value is the heading, the caption the sentence.
     * @return void
     */
    public static function closing(\pdf $pdf, pdf_canvas $c, theme_palette $p, array $three): void {
        if (!$three) {
            return;
        }
        $count = count($three);
        $width = ($c->width - self::GAP_MM * ($count - 1)) / $count;
        $height = self::closing_height($pdf, $c, $three);
        $c->ensure_room($pdf, $height + 3);
        $y = $pdf->GetY() + 1;
        $x = $c->margin;
        foreach ($three as $card) {
            self::closing_card($pdf, $p, $card, $x, $y, $width, $height);
            $x += $width + self::GAP_MM;
        }
        $pdf->SetXY($c->margin, $y + $height + 3);
    }

    /**
     * Height of the closing cards (all as tall as the tallest), without the space around them.
     *
     * @param \pdf $pdf Document.
     * @param pdf_canvas $c Canvas.
     * @param story_figure[] $three Cards.
     * @return float mm; 0 without cards.
     */
    public static function closing_height(\pdf $pdf, pdf_canvas $c, array $three): float {
        if (!$three) {
            return 0.0;
        }
        $count = count($three);
        $width = ($c->width - self::GAP_MM * ($count - 1)) / $count;
        $pdf->SetFont('freesans', '', 9);
        $height = 0.0;
        foreach ($three as $card) {
            $height = max($height, $pdf->getStringHeight($width - 6, $card->caption));
        }
        return $height + self::BADGE_MM + 10;
    }

    /**
     * A round badge with a glyph in it.
     *
     * @param \pdf $pdf Document.
     * @param string $glyph Text in the badge.
     * @param float $x Left.
     * @param float $y Top.
     * @param float $size Diameter.
     * @param int[] $fill Badge colour.
     * @param int[] $text Glyph colour.
     * @return void
     */
    public static function badge(\pdf $pdf, string $glyph, float $x, float $y, float $size, array $fill, array $text): void {
        $radius = $size / 2;
        $pdf->SetFillColor(...$fill);
        $pdf->Circle($x + $radius, $y + $radius, $radius, 0, 360, 'F');
        $pdf->SetTextColor(...$text);
        $pdf->SetFont('freesans', '', $size * 1.3);
        $pdf->SetXY($x, $y);
        $pdf->Cell($size, $size, $glyph, 0, 0, 'C', false, '', 0, false, 'T', 'M');
    }

    /**
     * Value and border colours of a tone: green, orange, or the theme's title and primary.
     *
     * @param string $tone Tone.
     * @param theme_palette $p Accent colours.
     * @return int[][] [value RGB, border RGB].
     */
    public static function tone_colours(string $tone, theme_palette $p): array {
        if ($tone === story_figure::GOOD) {
            return [self::GOOD_RGB, self::GOOD_RGB];
        }
        if ($tone === story_figure::WORRY) {
            return [self::WORRY_RGB, self::WORRY_RGB];
        }
        return [$p->title_rgb(), $p->primary_rgb()];
    }

    /**
     * One column: its bar, its value above and its label below.
     *
     * @param \pdf $pdf Document.
     * @param theme_palette $p Accent colours.
     * @param int $value Value.
     * @param string $label Label under the column.
     * @param float $x Left of the slot.
     * @param float $slot Width of the slot.
     * @param float $base Baseline of the bars.
     * @param int $max Highest value.
     * @return void
     */
    private static function column(
        \pdf $pdf,
        theme_palette $p,
        int $value,
        string $label,
        float $x,
        float $slot,
        float $base,
        int $max
    ): void {
        $height = self::CHART_MM * $value / $max;
        $pdf->SetFillColor(...$p->primary_rgb());
        if ($height > 0) {
            $pdf->Rect($x + $slot * 0.15, $base - $height, $slot * 0.7, $height, 'F');
        }
        $pdf->SetTextColor(...pdf_cell_colors::MUTED);
        if ($value > 0) {
            $pdf->SetXY($x, $base - $height - 3.5);
            $pdf->Cell($slot, 3, (string) $value, 0, 0, 'C');
        }
        $pdf->SetXY($x, $base + 0.5);
        $pdf->Cell($slot, 3, $label, 0, 0, 'C');
    }

    /**
     * The grey band behind the columns of a stretch without movement, with its label inside.
     *
     * @param \pdf $pdf Document.
     * @param pdf_canvas $c Canvas.
     * @param array $quiet {start, length, label}.
     * @param float $slot Width of a column.
     * @param float $top Top of the chart.
     * @param float $base Baseline of the bars.
     * @return void
     */
    private static function quiet_band(\pdf $pdf, pdf_canvas $c, array $quiet, float $slot, float $top, float $base): void {
        $x = $c->margin + (int) $quiet['start'] * $slot;
        $width = min((int) $quiet['length'] * $slot, $c->right() - $x);
        if ($width <= 0) {
            return;
        }
        $pdf->SetFillColor(...self::TRACK_RGB);
        $pdf->Rect($x, $top, $width, $base - $top, 'F');
        $label = (string) ($quiet['label'] ?? '');
        if ($label !== '') {
            $pdf->SetTextColor(...pdf_cell_colors::MUTED);
            $pdf->SetFont('freesans', 'I', 7);
            $pdf->MultiCell($width - 2, 3.5, $label, 0, 'C', false, 1, $x + 1, $top + 4);
        }
    }

    /**
     * One closing card.
     *
     * @param \pdf $pdf Document.
     * @param theme_palette $p Accent colours.
     * @param story_figure $card Card.
     * @param float $x Left.
     * @param float $y Top.
     * @param float $width Width.
     * @param float $height Height.
     * @return void
     */
    private static function closing_card(
        \pdf $pdf,
        theme_palette $p,
        story_figure $card,
        float $x,
        float $y,
        float $width,
        float $height
    ): void {
        [$accent, $border] = self::tone_colours($card->tone, $p);
        $pdf->SetDrawColor(...$border);
        $pdf->RoundedRect($x, $y, $width, $height, 2, '1111', 'D');
        $fill = $card->tone === story_figure::NEUTRAL ? $p->primary_rgb() : $accent;
        $glyphrgb = $card->tone === story_figure::NEUTRAL ? $p->on_primary_rgb() : [0xff, 0xff, 0xff];
        $glyph = $card->glyph !== '' ? $card->glyph : self::TONE_GLYPH[$card->tone];
        self::badge($pdf, $glyph, $x + 3, $y + 3, self::BADGE_MM, $fill, $glyphrgb);
        $pdf->SetTextColor(...$accent);
        $pdf->SetFont('freesans', 'B', 11);
        $pdf->SetXY($x + self::BADGE_MM + 5, $y + 3);
        $pdf->Cell($width - self::BADGE_MM - 8, self::BADGE_MM, $card->value, 0, 0, 'L', false, '', 1);
        $pdf->SetTextColor(...pdf_cell_colors::TEXT);
        $pdf->SetFont('freesans', '', 9);
        $pdf->MultiCell($width - 6, 4.5, $card->caption, 0, 'L', false, 1, $x + 3, $y + self::BADGE_MM + 6);
    }
}
