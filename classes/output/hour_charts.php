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

use local_datacurso_heatmap\local\charts\chart_data;

/**
 * The typical-week charts of the activity-per-hour tab (templates/hour_chart.mustache): a heatmap of
 * the average active students by weekday and hour, and two bar charts, by weekday and by hour of the
 * day. Each chart comes with the figures for the chart code (JSON in a data attribute) and its
 * accessible table. Everything is at course or group level; a figure from fewer students than the
 * minimum group size is null in both, and the table says "No data" instead.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class hour_charts {
    /** @var string Component of every string. */
    private const COMPONENT = 'local_datacurso_heatmap';

    /** @var int[] Day-of-week numbers of the rows, Monday first (0 = Sunday, as the grid says). */
    private const WEEK = [1, 2, 3, 4, 5, 6, 0];

    /**
     * The three chart cards of the typical week.
     *
     * @param array $grid Rows of {@see \local_datacurso_heatmap\local\calendar::build()}.
     * @param ?array $trend {@see \local_datacurso_heatmap\local\calendar::daily_trend()} result, or null.
     * @param int $floor Minimum group size.
     * @return array{heatmap: array, weekday: ?array, hour: array, max: int} Cards for templates/hour_chart.mustache;
     *      the weekday card is null without a daily trend.
     */
    public static function context(array $grid, ?array $trend, int $floor): array {
        $days = array_map(fn(int $dow): string => get_string('dayshort:' . $dow, self::COMPONENT), self::WEEK);
        $hours = array_map(fn(int $hour): string => sprintf('%02d', $hour), range(0, 23));
        $nodata = get_string('nodata', self::COMPONENT);

        $cells = chart_data::weekday_hour($grid, $floor);
        $heatmap = self::card('heatmap', get_string('hourcharts:heatmaptitle', self::COMPONENT), [
            'kind' => 'heatmap',
            'name' => get_string('hourcharts:series', self::COMPONENT),
            'unit' => get_string('hourcharts:unit', self::COMPONENT),
            'hiddenlabel' => $nodata,
            'xlabels' => $hours,
            'ylabels' => $days,
            'max' => $cells['max'],
            'cells' => $cells['cells'],
        ], $cells['hidden']);
        $heatmap['cornerlabel'] = get_string('hourcharts:daycolumn', self::COMPONENT);
        $heatmap['columns'] = array_map(fn(string $hour): array => ['label' => $hour], $hours);
        $heatmap['rows'] = [];
        foreach ($days as $row => $day) {
            $heatmap['rows'][] = [
                'label' => $day,
                'cells' => array_map(
                    fn(int $hour): array => ['text' => self::text($cells['cells'][$row * 24 + $hour][2], $nodata)],
                    range(0, 23)
                ),
            ];
        }

        $weekday = null;
        if ($trend !== null && !empty($trend['available']) && empty($trend['suppressed']) && !empty($trend['days'])) {
            $series = chart_data::weekday(
                array_map(fn(array $day): array => ['label' => $day['date'], 'count' => $day['count']], $trend['days']),
                $floor
            );
            $weekday = self::bars('weekday', get_string('hourcharts:weekdaytitle', self::COMPONENT), $days, $series);
        }

        $byhour = chart_data::hours($grid, $floor);
        $hour = self::bars('hour', get_string('hourcharts:hourtitle', self::COMPONENT), $hours, $byhour);
        $hour['cornerlabel'] = get_string('hourcharts:hourcolumn', self::COMPONENT);

        return ['heatmap' => $heatmap, 'weekday' => $weekday, 'hour' => $hour, 'max' => (int) $cells['max']];
    }

    /**
     * A card of one bar chart: one value per label.
     *
     * @param string $id Card name, the suffix of its heading id.
     * @param string $title Heading.
     * @param string[] $labels One label per bar.
     * @param array $series {@see chart_data::weekday()} or {@see chart_data::hours()} result.
     * @return array
     */
    private static function bars(string $id, string $title, array $labels, array $series): array {
        $nodata = get_string('nodata', self::COMPONENT);
        $name = get_string('hourcharts:series', self::COMPONENT);
        $card = self::card($id, $title, [
            'kind' => 'bar',
            'name' => $name,
            'hiddenlabel' => $nodata,
            'labels' => $labels,
            'values' => $series['values'],
        ], $series['hidden']);
        $card['cornerlabel'] = get_string('hourcharts:daycolumn', self::COMPONENT);
        $card['columns'] = [['label' => $name]];
        $card['rows'] = [];
        foreach ($labels as $index => $label) {
            $card['rows'][] = ['label' => $label, 'cells' => [['text' => self::text($series['values'][$index], $nodata)]]];
        }
        return $card;
    }

    /**
     * The common part of every card.
     *
     * @param string $id Card name.
     * @param string $title Heading.
     * @param array $config Figures for the chart code.
     * @param int $hidden Figures hidden for privacy.
     * @return array
     */
    private static function card(string $id, string $title, array $config, int $hidden): array {
        return [
            'id' => 'dchm-hour-' . $id,
            'title' => $title,
            'config' => json_encode($config, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
            'hasnote' => $hidden > 0,
            'note' => $hidden > 0 ? get_string('hourcharts:hiddennote', self::COMPONENT, $hidden) : '',
            'showlabel' => get_string('hourcharts:viewtable', self::COMPONENT),
            'hidelabel' => get_string('hourcharts:viewchart', self::COMPONENT),
        ];
    }

    /**
     * The text of a figure in an accessible table.
     *
     * @param int|float|null $value Figure; null = hidden or without data.
     * @param string $nodata The no-data text.
     * @return string
     */
    private static function text(int|float|null $value, string $nodata): string {
        return $value === null ? $nodata : (string) $value;
    }
}
