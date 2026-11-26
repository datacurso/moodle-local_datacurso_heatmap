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
use local_datacurso_heatmap\local\export\theme_palette;
use local_datacurso_heatmap\local\report;
use local_datacurso_heatmap\local\percent;

/**
 * The drawings of the story PDF that are not activity cards: the big numbers, the change against
 * the previous period, the daily bars, the section bars and the colour legend.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class pdf_visuals {
    /** @var int[] Light grey of empty bar tracks and box borders. */
    private const TRACK = [0xe9, 0xec, 0xef];

    /** @var int[] Green of a rise. */
    private const UP = [0x0f, 0x6b, 0x3a];

    /** @var int[] Orange of a fall. */
    private const DOWN = [0xc9, 0x4b, 0x0d];

    /** @var float Height of a big number box, in mm. */
    private const BOX_MM = 24.0;

    /** @var float Height of the daily chart, in mm. */
    private const CHART_MM = 38.0;

    /** @var float Height of one section row, in mm. */
    private const SECTION_ROW_MM = 7.0;

    /**
     * Three big numbers: students who came in, visits and active time.
     *
     * @param \pdf $pdf Document.
     * @param array $story Story.
     * @param theme_palette $palette Accent colours.
     * @return void
     */
    public static function big_numbers(\pdf $pdf, array $story, theme_palette $palette): void {
        $movement = $story['movement'];
        $active = $movement['active'] . ' / ' . $story['population'];
        $time = report::format_duration((int) $movement['seconds']);
        $boxes = [
            [$active, get_string('story:fig:active', 'local_datacurso_heatmap')],
            [(string) $movement['views'], get_string('story:fig:views', 'local_datacurso_heatmap')],
            [$time, get_string('story:fig:time', 'local_datacurso_heatmap')],
        ];
        self::boxes($pdf, $boxes, $palette->title_rgb(), $palette->primary_rgb());
    }

    /**
     * The change of the visits against the previous period, green up and orange down.
     *
     * @param \pdf $pdf Document.
     * @param array $story Story.
     * @return void
     */
    public static function change(\pdf $pdf, array $story): void {
        $change = (int) $story['previous']['change'];
        $colour = pdf_cell_colors::MUTED;
        if ($change > 0) {
            $colour = self::UP;
        } else if ($change < 0) {
            $colour = self::DOWN;
        }
        $text = narrative::change_text($change);
        $boxes = [[$text, get_string('story:fig:change', 'local_datacurso_heatmap')]];
        // The bold FreeSans has no ▲ / ▼ glyph (it prints a box with a question mark); the regular one has.
        self::boxes($pdf, $boxes, $colour, $colour, '');
    }

    /**
     * Number boxes side by side: a big value and its caption.
     *
     * @param \pdf $pdf Document.
     * @param array $boxes List of [value, caption].
     * @param int[] $valuecolour RGB of the values.
     * @param int[] $bordercolour RGB of the borders.
     * @param string $valuestyle Font style of the values ('B' bold, '' regular).
     * @return void
     */
    private static function boxes(
        \pdf $pdf,
        array $boxes,
        array $valuecolour,
        array $bordercolour,
        string $valuestyle = 'B'
    ): void {
        pdf_writer::ensure_room($pdf, self::BOX_MM + 4);
        $gap = 4.0;
        $width = (pdf_writer::WIDTH_MM - $gap * 2) / 3;
        $y = $pdf->GetY() + 1;
        $x = pdf_writer::MARGIN_MM;
        foreach ($boxes as [$value, $caption]) {
            $pdf->SetDrawColor(...$bordercolour);
            $pdf->RoundedRect($x, $y, $width, self::BOX_MM, 2, '1111', 'D');
            $pdf->SetTextColor(...$valuecolour);
            $pdf->SetFont('freesans', $valuestyle, 18);
            $pdf->SetXY($x, $y + 3);
            $pdf->Cell($width, 10, $value, 0, 0, 'C');
            $pdf->SetTextColor(...pdf_cell_colors::MUTED);
            $pdf->SetFont('freesans', '', 8);
            $pdf->SetXY($x + 2, $y + 14);
            $pdf->MultiCell($width - 4, 4, $caption, 0, 'C');
            $x += $width + $gap;
        }
        $pdf->SetXY(pdf_writer::MARGIN_MM, $y + self::BOX_MM + 3);
    }

    /**
     * One bar per day with the number of active students, in the theme colour.
     *
     * @param \pdf $pdf Document.
     * @param array $days List of {date, count}.
     * @param theme_palette $palette Accent colours.
     * @return void
     */
    public static function daily_bars(\pdf $pdf, array $days, theme_palette $palette): void {
        pdf_writer::ensure_room($pdf, self::CHART_MM + 15);
        $counts = array_column($days, 'count');
        $max = max(1, (int) max($counts));
        $slot = pdf_writer::WIDTH_MM / count($days);
        $base = $pdf->GetY() + 4 + self::CHART_MM;
        $pdf->SetFont('freesans', '', 6);
        foreach (array_values($days) as $index => $day) {
            $x = pdf_writer::MARGIN_MM + $index * $slot;
            self::day_bar($pdf, $day, $x, $slot, $base, $max, $palette);
            self::month_label($pdf, (string) $day['date'], $index === 0, $x, $slot, $base);
        }
        $pdf->SetXY(pdf_writer::MARGIN_MM, $base + 9);
    }

    /**
     * One day of the daily chart: its bar, its count above and its day number below.
     *
     * @param \pdf $pdf Document.
     * @param array $day {date, count}.
     * @param float $x Left of the slot.
     * @param float $slot Width of the slot.
     * @param float $base Baseline of the bars.
     * @param int $max Highest count.
     * @param theme_palette $palette Accent colours.
     * @return void
     */
    private static function day_bar(
        \pdf $pdf,
        array $day,
        float $x,
        float $slot,
        float $base,
        int $max,
        theme_palette $palette
    ): void {
        $count = (int) $day['count'];
        $height = self::CHART_MM * $count / $max;
        $pdf->SetFillColor(...$palette->primary_rgb());
        $pdf->Rect($x + $slot * 0.15, $base - $height, $slot * 0.7, $height, 'F');
        $pdf->SetTextColor(...pdf_cell_colors::MUTED);
        if ($count > 0) {
            $pdf->SetXY($x, $base - $height - 3.5);
            $pdf->Cell($slot, 3, (string) $count, 0, 0, 'C');
        }
        $pdf->SetXY($x, $base + 0.5);
        $pdf->Cell($slot, 3, substr((string) $day['date'], 8, 2), 0, 0, 'C');
    }

    /**
     * The month under the day number, on the first day of the chart and where a month starts, so
     * the day numbers can be read across a change of month.
     *
     * @param \pdf $pdf Document.
     * @param string $date Day as 'Y-m-d'.
     * @param bool $first Whether this is the first day of the chart.
     * @param float $x Left of the slot.
     * @param float $slot Width of the slot.
     * @param float $base Baseline of the bars.
     * @return void
     */
    private static function month_label(\pdf $pdf, string $date, bool $first, float $x, float $slot, float $base): void {
        $parts = array_map('intval', explode('-', $date));
        if (!$first && $parts[2] !== 1) {
            return;
        }
        $month = userdate(make_timestamp($parts[0], $parts[1], $parts[2]), '%b');
        $pdf->SetXY($x - $slot, $base + 3.5);
        $pdf->Cell($slot * 3, 3, $month, 0, 0, 'C');
    }

    /**
     * One row per section: name, a reach bar in the heat colour and the percent with its level.
     *
     * @param \pdf $pdf Document.
     * @param array $sections Sections of the story.
     * @param int $population Students the figures count.
     * @return void
     */
    public static function section_bars(\pdf $pdf, array $sections, int $population): void {
        foreach ($sections as $section) {
            self::section_row($pdf, $section, $population);
        }
        $pdf->Ln(2);
    }

    /**
     * One section row.
     *
     * @param \pdf $pdf Document.
     * @param array $section {name, reachcount, reachpct, level}.
     * @param int $population Students the figures count.
     * @return void
     */
    private static function section_row(\pdf $pdf, array $section, int $population): void {
        pdf_writer::ensure_room($pdf, self::SECTION_ROW_MM);
        $y = $pdf->GetY();
        $left = pdf_writer::MARGIN_MM;
        $name = shorten_text((string) $section['name'], 40);
        $pdf->SetTextColor(...pdf_cell_colors::TEXT);
        $pdf->SetFont('freesans', '', 9);
        $pdf->SetXY($left, $y);
        $pdf->Cell(62, self::SECTION_ROW_MM, $name, 0, 0, 'L');
        $track = 70.0;
        $pdf->SetFillColor(...self::TRACK);
        $pdf->Rect($left + 63, $y + 1.5, $track, 4, 'F');
        $colours = pdf_cell_colors::for_level((int) $section['level']);
        $pdf->SetFillColor(...$colours['fg']);
        $pdf->Rect($left + 63, $y + 1.5, $track * (int) $section['reachpct'] / 100, 4, 'F');
        $label = $section['reachcount'] . '/' . $population . ' (' . percent::format((float) $section['reachpct']) . ') · '
            . narrative::level_word((int) $section['level']);
        $pdf->SetXY($left + 135, $y);
        $pdf->Cell(45, self::SECTION_ROW_MM, $label, 0, 1, 'L');
    }

    /**
     * The colour legend: every heat level with its colour, its word and its reach range.
     *
     * @param \pdf $pdf Document.
     * @return void
     */
    public static function legend(\pdf $pdf): void {
        pdf_writer::ensure_room($pdf, 16);
        $width = pdf_writer::WIDTH_MM / 6;
        $y = $pdf->GetY() + 1;
        foreach (range(1, 6) as $level) {
            self::legend_entry($pdf, $level, pdf_writer::MARGIN_MM + ($level - 1) * $width, $y, $width);
        }
        $pdf->SetXY(pdf_writer::MARGIN_MM, $y + 16);
    }

    /**
     * One legend entry: a swatch with the level word, the reach range below.
     *
     * @param \pdf $pdf Document.
     * @param int $level Heat level.
     * @param float $x Left.
     * @param float $y Top.
     * @param float $width Width.
     * @return void
     */
    private static function legend_entry(\pdf $pdf, int $level, float $x, float $y, float $width): void {
        $colours = pdf_cell_colors::for_level($level);
        $pdf->SetFillColor(...$colours['fg']);
        $pdf->SetTextColor(...$colours['text']);
        $pdf->SetFont('freesans', 'B', 8);
        $pdf->SetXY($x, $y);
        $pdf->Cell($width - 1, 7, narrative::level_word($level), 0, 0, 'C', true);
        $pdf->SetTextColor(...pdf_cell_colors::MUTED);
        $pdf->SetFont('freesans', '', 7);
        $pdf->SetXY($x, $y + 7.5);
        $pdf->Cell($width - 1, 4, get_string('legend:percent:' . $level, 'local_datacurso_heatmap'), 0, 0, 'C');
    }
}
