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
use local_datacurso_heatmap\local\report;
use local_datacurso_heatmap\local\percent;

/**
 * The visuals of the course story that are not activity cards, built from the course story's
 * figures and drawn with the shared {@see pdf_blocks}: the big numbers, the change against the
 * previous period, the daily columns, the section bars and the colour legend.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class pdf_visuals {
    /**
     * Three big numbers: students who came in, visits and active time.
     *
     * @param \pdf $pdf Document.
     * @param pdf_canvas $canvas Canvas.
     * @param array $story Story.
     * @param theme_palette $palette Accent colours.
     * @return void
     */
    public static function big_numbers(\pdf $pdf, pdf_canvas $canvas, array $story, theme_palette $palette): void {
        pdf_blocks::figures($pdf, $canvas, $palette, self::summary_figures($story));
    }

    /**
     * The big numbers of the summary: students who came in (in the tone of the participation,
     * {@see verdict::participation()}), visits and active time.
     *
     * @param array $story Story.
     * @return story_figure[]
     */
    public static function summary_figures(array $story): array {
        $movement = $story['movement'];
        $active = $movement['active'] . ' / ' . $story['population'];
        $time = report::format_duration((int) $movement['seconds']);
        return [
            new story_figure(
                $active,
                get_string('story:fig:active', 'local_datacurso_heatmap'),
                verdict::participation(narrative::participation($story))
            ),
            new story_figure((string) $movement['views'], get_string('story:fig:views', 'local_datacurso_heatmap')),
            new story_figure($time, get_string('story:fig:time', 'local_datacurso_heatmap')),
        ];
    }

    /**
     * The change of the visits against the previous period in the tone {@see verdict::change()}
     * reads (green up, orange down), then this period's and the previous period's visits as two bars.
     *
     * @param \pdf $pdf Document.
     * @param pdf_canvas $canvas Canvas.
     * @param array $story Story.
     * @param theme_palette $palette Accent colours.
     * @return void
     */
    public static function change(\pdf $pdf, pdf_canvas $canvas, array $story, theme_palette $palette): void {
        $change = (int) $story['previous']['change'];
        $figure = new story_figure(
            narrative::change_text($change),
            get_string('story:fig:change', 'local_datacurso_heatmap'),
            verdict::change($change)
        );
        pdf_blocks::figures($pdf, $canvas, $palette, [$figure]);
        $now = (int) $story['movement']['views'];
        $before = (int) $story['previous']['views'];
        $max = max(1, $now, $before);
        pdf_blocks::bars($pdf, $canvas, $palette, [
            self::visits_bar('story:movement:bar:now', $now, $max),
            self::visits_bar('story:movement:bar:before', $before, $max),
        ]);
    }

    /**
     * One bar of visits in the theme colour.
     *
     * @param string $label Language string of the label.
     * @param int $visits Visits.
     * @param int $max Largest number of visits of the chart.
     * @return story_bar
     */
    private static function visits_bar(string $label, int $visits, int $max): story_bar {
        return new story_bar(
            get_string($label, 'local_datacurso_heatmap'),
            $visits / $max * 100,
            0,
            get_string('story:movement:bar:visits', 'local_datacurso_heatmap', $visits)
        );
    }

    /**
     * One column per day with the number of active students, in the theme colour, the day number
     * below and the month under the first day and where a month starts.
     *
     * @param \pdf $pdf Document.
     * @param pdf_canvas $canvas Canvas.
     * @param array $days List of {date, count}.
     * @param theme_palette $palette Accent colours.
     * @param array|null $quiet {start, length, label}: the quiet stretch at the end, or null.
     * @return void
     */
    public static function daily_bars(
        \pdf $pdf,
        pdf_canvas $canvas,
        array $days,
        theme_palette $palette,
        ?array $quiet = null
    ): void {
        $labels = [];
        $months = [];
        foreach (array_values($days) as $index => $day) {
            $date = (string) $day['date'];
            $labels[] = substr($date, 8, 2);
            $parts = array_map('intval', explode('-', $date));
            if ($index === 0 || $parts[2] === 1) {
                $months[$index] = userdate(make_timestamp($parts[0], $parts[1], $parts[2]), '%b');
            }
        }
        $values = array_map(fn(array $day): int => (int) $day['count'], array_values($days));
        pdf_blocks::columns($pdf, $canvas, $palette, $labels, $values, $quiet, $months);
    }

    /**
     * One row per section: name, a reach bar in the heat colour and the percent with its level.
     *
     * @param \pdf $pdf Document.
     * @param pdf_canvas $canvas Canvas.
     * @param array $sections Sections of the story.
     * @param int $population Students the figures count.
     * @param theme_palette $palette Accent colours.
     * @return void
     */
    public static function section_bars(
        \pdf $pdf,
        pdf_canvas $canvas,
        array $sections,
        int $population,
        theme_palette $palette
    ): void {
        $bars = array_map(fn(array $section): story_bar => new story_bar(
            (string) $section['name'],
            (float) $section['reachpct'],
            max(1, (int) $section['level']),
            $section['reachcount'] . '/' . $population . ' (' . percent::format((float) $section['reachpct']) . ') · '
                . narrative::level_word((int) $section['level'])
        ), $sections);
        pdf_blocks::bars($pdf, $canvas, $palette, $bars);
    }

    /**
     * The colour legend: every heat level with its colour, its word and its reach range.
     *
     * @param \pdf $pdf Document.
     * @param pdf_canvas $canvas Canvas.
     * @return void
     */
    public static function legend(\pdf $pdf, pdf_canvas $canvas): void {
        $canvas->ensure_room($pdf, 16);
        $width = $canvas->width / 6;
        $y = $pdf->GetY() + 1;
        foreach (range(1, 6) as $level) {
            self::legend_entry($pdf, $level, $canvas->margin + ($level - 1) * $width, $y, $width);
        }
        $pdf->SetXY($canvas->margin, $y + 16);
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
