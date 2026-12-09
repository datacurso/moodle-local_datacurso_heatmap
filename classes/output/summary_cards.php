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
 * The cards of the Summary tab (templates/summary.mustache): five figures with their change and a
 * small trend, the quick read, and four charts (active students, participation by type, most and
 * least visited, active students by month), each with the figures for the chart code (JSON in a data
 * attribute) and its accessible table.
 *
 * Everything is at course or group level. A figure from fewer students than the minimum group size
 * is null in the JSON and reads "No data" in the table; when the whole selection is under the
 * minimum, the context holds only a message, never a number.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class summary_cards {
    /** @var string Component of every string. */
    private const COMPONENT = 'local_datacurso_heatmap';

    /** @var int Types of activity with a colour of their own in the ring; the rest are grouped. */
    private const TYPES_SHOWN = 3;

    /** @var int Width of the trend of a tile. */
    private const SPARK_WIDTH = 100;

    /** @var int Height of the trend of a tile. */
    private const SPARK_HEIGHT = 16;

    /** @var int Margin around the trend of a tile, so the stroke is never cut at the edge. */
    private const SPARK_PAD = 2;

    /**
     * The block of a view that is still being prepared, as templates/snapshot_pending.mustache reads it.
     *
     * @param string[] $keys Pending view keys.
     * @param int $groupid Group id.
     * @param int $since Moment the page was requested.
     * @return array{groupid: int, since: int, keys: string}
     */
    public static function pending_context(array $keys, int $groupid, int $since): array {
        return ['groupid' => $groupid, 'since' => $since, 'keys' => implode(',', $keys)];
    }

    /**
     * The context of the Summary tab.
     *
     * @param array $summary {@see \local_datacurso_heatmap\local\charts\summary::build()} result.
     * @return array For templates/summary.mustache.
     */
    public static function context(array $summary): array {
        $figures = $summary['figures'];
        if ($figures === null) {
            return ['hasfigures' => false, 'message' => get_string(
                'summary:suppressed',
                self::COMPONENT,
                \local_datacurso_heatmap\local\config::min_cohort_size()
            )];
        }
        return [
            'hasfigures' => true,
            'kpis' => self::tiles($figures, $summary['sparklines']),
            'quickread' => self::quick_read($summary, $figures),
            'active' => self::active_card($summary['activeseries']),
            'types' => self::types_card($summary['types']),
            'ranking' => self::ranking_card($summary['ranking']),
            'monthly' => self::monthly_card($summary['monthly']),
        ];
    }

    /**
     * The five tiles.
     *
     * @param array $figures Figures of the period, with `previous`.
     * @param array $sparklines Trend per tile, one value per week.
     * @return array[]
     */
    private static function tiles(array $figures, array $sparklines): array {
        $before = $figures['previous'];
        $diff = fn(string $key): ?int => $before === null ? null : (int) $figures[$key] - (int) $before[$key];
        $pts = fn(?int $value): ?string => $value === null
            ? null
            : get_string('summary:pts', self::COMPONENT, self::signed($value));
        $reach = $diff('reach');
        $tiles = [
            self::tile('active', (string) $figures['active'], $diff('active'), true, $sparklines['active']),
            self::tile('visited', $figures['visited'] . '/' . $figures['total'], $diff('visited'), true, $sparklines['visited']),
            self::tile('reach', $figures['reach'] . ' %', $reach, true, $sparklines['reach'], $pts($reach)),
            self::tile('unvisited', (string) $figures['unvisited'], $diff('unvisited'), false, $sparklines['unvisited']),
        ];
        $change = self::tile(
            'change',
            $before === null ? get_string('summary:nochange', self::COMPONENT) : (string) $pts($reach),
            $reach,
            true,
            $sparklines['reach']
        );
        $change['hasdelta'] = false;
        $change['isnumber'] = $before !== null;
        $tiles[] = $change;
        return $tiles;
    }

    /**
     * One tile.
     *
     * @param string $name Tile name: the suffix of its label.
     * @param string $value Figure as written.
     * @param ?int $change Change against the previous period; null without one.
     * @param bool $risinggood Whether a higher figure is good news.
     * @param array $trend Trend values, null = hidden.
     * @param ?string $deltatext The change as written when it is not a plain number.
     * @return array
     */
    private static function tile(
        string $name,
        string $value,
        ?int $change,
        bool $risinggood,
        array $trend,
        ?string $deltatext = null
    ): array {
        $direction = $change === null || $change === 0 ? 'same' : ($change > 0 ? 'up' : 'down');
        $tone = $direction === 'same' ? 'neutral' : (($change > 0) === $risinggood ? 'good' : 'bad');
        $paths = chart_data::sparkline($trend, self::SPARK_WIDTH, self::SPARK_HEIGHT, self::SPARK_PAD);
        return [
            'name' => $name,
            'label' => get_string('summary:kpi:' . $name, self::COMPONENT),
            'value' => $value,
            'isnumber' => true,
            'hasdelta' => $change !== null,
            'delta' => $change === 0
                ? get_string('summary:delta:same', self::COMPONENT)
                : ($deltatext ?? self::signed((int) $change)),
            'direction' => $direction,
            'up' => $direction === 'up',
            'down' => $direction === 'down',
            'tone' => $tone,
            'hasspark' => (bool) $paths,
            'spark' => array_map(fn(string $path): array => ['path' => $path], $paths),
            'sparkwidth' => self::SPARK_WIDTH,
            'sparkheight' => self::SPARK_HEIGHT,
        ];
    }

    /**
     * A change with its sign.
     *
     * @param int $value Change.
     * @return string
     */
    private static function signed(int $value): string {
        return ($value > 0 ? '+' : '') . $value;
    }

    /**
     * The quick read: the period, the figures and the most visited activity, in one sentence.
     *
     * @param array $summary Summary.
     * @param array $figures Figures of the period.
     * @return string
     */
    private static function quick_read(array $summary, array $figures): string {
        $text = get_string('summary:quickread', self::COMPONENT, (object) [
            'from' => userdate(strtotime($summary['from'] . ' UTC'), get_string('strftimedatefullshort', 'core_langconfig'), 'UTC'),
            'to' => userdate(strtotime($summary['to'] . ' UTC'), get_string('strftimedatefullshort', 'core_langconfig'), 'UTC'),
            'active' => $figures['active'],
            'visited' => $figures['visited'],
            'total' => $figures['total'],
            'unvisited' => $figures['unvisited'],
        ]);
        if ($summary['top'] !== null) {
            $text .= ' ' . get_string('summary:quickread:top', self::COMPONENT, $summary['top']);
        }
        return $text;
    }

    /**
     * The active students chart, per day or per week, with the previous period.
     *
     * @param array $series `day` and `week` results of {@see chart_data::active_series()}.
     * @return array
     */
    private static function active_card(array $series): array {
        $nodata = get_string('nodata', self::COMPONENT);
        $names = [
            'current' => get_string('summary:series:current', self::COMPONENT),
            'previous' => get_string('summary:series:previous', self::COMPONENT),
        ];
        $modes = [];
        $tables = [];
        $hidden = 0;
        foreach (['day', 'week'] as $mode) {
            $data = $series[$mode];
            $labels = array_map(fn(string $label): string => self::date_label($label), $data['labels']);
            $modes[$mode] = ['labels' => $labels, 'current' => $data['current'], 'previous' => $data['previous']];
            $hidden += $mode === 'day' ? (int) $data['hidden'] : 0;
            $tables[] = [
                'mode' => $mode,
                'hidden' => $mode !== 'day',
                'columns' => [['label' => $names['current']], ['label' => $names['previous']]],
                'rows' => array_map(fn(int $index): array => [
                    'label' => $labels[$index],
                    'cells' => [
                        ['text' => self::text($data['current'][$index], $nodata)],
                        ['text' => self::text($data['previous'][$index], $nodata)],
                    ],
                ], array_keys($labels)),
            ];
        }
        $card = self::card('active', get_string('summary:chart:active', self::COMPONENT), [
            'kind' => 'line', 'mode' => 'day', 'hiddenlabel' => $nodata, 'names' => $names, 'modes' => $modes,
        ], $hidden, $tables);
        $card['hasmodes'] = true;
        $card['modes'] = array_map(fn(string $mode): array => [
            'mode' => $mode, 'label' => get_string('summary:mode:' . $mode, self::COMPONENT), 'pressed' => $mode === 'day',
        ], ['day', 'week']);
        $card['cornerlabel'] = get_string('summary:column:date', self::COMPONENT);
        return $card;
    }

    /**
     * Participation by type of activity: the biggest types and the rest grouped as "Other".
     *
     * @param array[] $types {@see chart_data::by_type()} result.
     * @return array
     */
    private static function types_card(array $types): array {
        $nodata = get_string('nodata', self::COMPONENT);
        $items = [];
        foreach (array_slice($types, 0, self::TYPES_SHOWN) as $type) {
            $items[] = ['name' => self::type_name($type['type']), 'value' => $type['value']];
        }
        $rest = array_slice($types, self::TYPES_SHOWN);
        if ($rest) {
            $known = array_filter(array_column($rest, 'value'), fn($value): bool => $value !== null);
            $items[] = ['name' => get_string('summary:othertypes', self::COMPONENT), 'value' => $known ? array_sum($known) : null];
        }
        $hidden = count(array_filter($items, fn(array $item): bool => $item['value'] === null));
        $name = get_string('summary:column:views', self::COMPONENT);
        $card = self::card('types', get_string('summary:chart:types', self::COMPONENT), [
            'kind' => 'donut', 'hiddenlabel' => $nodata, 'items' => $items,
        ], $hidden, [[
            'mode' => '', 'hidden' => false, 'columns' => [['label' => $name]],
            'rows' => array_map(fn(array $item): array => [
                'label' => $item['name'], 'cells' => [['text' => self::text($item['value'], $nodata)]],
            ], $items),
        ]]);
        $card['cornerlabel'] = get_string('summary:column:type', self::COMPONENT);
        return $card;
    }

    /**
     * Most and least visited activities.
     *
     * @param array $ranking {@see chart_data::ranking()} result.
     * @return array
     */
    private static function ranking_card(array $ranking): array {
        $nodata = get_string('nodata', self::COMPONENT);
        $items = [];
        foreach (['most' => 'high', 'least' => 'low'] as $list => $tone) {
            foreach ($ranking[$list] as $activity) {
                $items[] = ['name' => $activity['name'], 'value' => $activity['value'], 'tone' => $tone];
            }
        }
        $names = [
            'high' => get_string('summary:ranking:most', self::COMPONENT),
            'low' => get_string('summary:ranking:least', self::COMPONENT),
        ];
        $card = self::card('ranking', get_string('summary:chart:ranking', self::COMPONENT), [
            'kind' => 'hbar', 'hiddenlabel' => $nodata, 'unit' => '%', 'names' => $names, 'items' => $items,
        ], (int) $ranking['hidden'], [[
            'mode' => '', 'hidden' => false,
            'columns' => [
                ['label' => get_string('summary:column:reach', self::COMPONENT)],
                ['label' => get_string('summary:column:group', self::COMPONENT)],
            ],
            'rows' => array_map(fn(array $item): array => [
                'label' => $item['name'],
                'cells' => [['text' => self::text($item['value'], $nodata)], ['text' => $names[$item['tone']]]],
            ], $items),
        ]]);
        $card['cornerlabel'] = get_string('summary:column:activity', self::COMPONENT);
        return $card;
    }

    /**
     * Active students by month. Only they are drawn; the visits of each month are in the table.
     *
     * @param array $monthly {@see chart_data::monthly()} result.
     * @return array
     */
    private static function monthly_card(array $monthly): array {
        $nodata = get_string('nodata', self::COMPONENT);
        $labels = array_map(
            fn(string $label): string => userdate((int) strtotime($label . '-01 UTC'), '%b %Y', 'UTC'),
            $monthly['labels']
        );
        $name = get_string('summary:series:students', self::COMPONENT);
        $card = self::card('monthly', get_string('summary:chart:monthly', self::COMPONENT), [
            'kind' => 'bar', 'name' => $name, 'hiddenlabel' => $nodata, 'labels' => $labels,
            'values' => $monthly['active'], 'labelinterval' => 0,
        ], (int) $monthly['hidden'], [[
            'mode' => '', 'hidden' => false,
            'columns' => [['label' => $name], ['label' => get_string('summary:column:visits', self::COMPONENT)]],
            'rows' => array_map(fn(int $index): array => [
                'label' => $labels[$index],
                'cells' => [
                    ['text' => self::text($monthly['active'][$index], $nodata)],
                    ['text' => self::text($monthly['visits'][$index], $nodata)],
                ],
            ], array_keys($labels)),
        ]]);
        $card['cornerlabel'] = get_string('summary:column:month', self::COMPONENT);
        return $card;
    }

    /**
     * The common part of every card.
     *
     * @param string $id Card name, the suffix of its heading id.
     * @param string $title Heading.
     * @param array $config Figures for the chart code.
     * @param int $hidden Figures hidden for privacy.
     * @param array[] $tables Accessible tables: mode, hidden, columns, rows.
     * @return array
     */
    private static function card(string $id, string $title, array $config, int $hidden, array $tables): array {
        return [
            'id' => 'dchm-sum-' . $id,
            'title' => $title,
            'config' => json_encode($config, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
            'hasnote' => $hidden > 0,
            'note' => $hidden > 0 ? get_string('hourcharts:hiddennote', self::COMPONENT, $hidden) : '',
            'showlabel' => get_string('hourcharts:viewtable', self::COMPONENT),
            'hidelabel' => get_string('hourcharts:viewchart', self::COMPONENT),
            'hasmodes' => false,
            'tables' => $tables,
        ];
    }

    /**
     * A date label of a series as the viewer reads it.
     *
     * @param string $label Y-m-d.
     * @return string
     */
    private static function date_label(string $label): string {
        return userdate((int) strtotime($label . ' UTC'), '%d %b', 'UTC');
    }

    /**
     * The name of a type of activity.
     *
     * @param string $type Module name.
     * @return string
     */
    private static function type_name(string $type): string {
        $manager = get_string_manager();
        return $manager->string_exists('modulename', 'mod_' . $type) ? get_string('modulename', 'mod_' . $type) : $type;
    }

    /**
     * The text of a figure in an accessible table.
     *
     * @param int|float|null $value Figure; null = hidden.
     * @param string $nodata The no-data text.
     * @return string
     */
    private static function text(int|float|null $value, string $nodata): string {
        return $value === null ? $nodata : (string) $value;
    }
}
