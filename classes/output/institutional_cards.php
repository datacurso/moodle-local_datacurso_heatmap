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

use local_datacurso_heatmap\local\heat_scale;
use local_datacurso_heatmap\local\percent;

/**
 * The four summary cards of the institutional view (participation, mean reach, courses with no
 * activity, cold activities) and the wording of their 30-day change, shared with the download.
 *
 * The change compares only the courses with figures in both periods. When those are all the
 * courses with figures now, it reads "−4.8 percentage points compared with the previous 30
 * days"; otherwise it names its base and both values: "In 2 of 12 courses with data in both
 * periods: from 100% to 7.1% (−92.9 percentage points)". The change carries no colour: going up
 * or down is not called good or bad.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class institutional_cards {
    /** @var array<string, string> Card region => Font Awesome icon. */
    private const ICONS = [
        'participation' => 'fa-users',
        'meanreach' => 'fa-bullseye',
        'noactivity' => 'fa-circle-pause',
        'cold' => 'fa-snowflake',
    ];

    /** @var array<string, string> Change direction => decorative arrow icon (the text carries the sign). */
    private const ARROWS = ['up' => 'fa-arrow-up', 'down' => 'fa-arrow-down', 'flat' => 'fa-equals', 'none' => ''];

    /** @var string[] Cards whose figure is a percentage. */
    private const PERCENT = ['participation', 'meanreach'];

    /**
     * The four cards.
     *
     * @param array $kpis {@see \local_datacurso_heatmap\local\institutional\rollup::kpis()} output.
     * @param array $last Last-window sums of the subtree (active and pop enrolments).
     * @return array[]
     */
    public static function build(array $kpis, array $last): array {
        $cards = [];
        foreach (self::ICONS as $region => $icon) {
            $change = self::change($region, $kpis);
            $card = [
                'region' => $region,
                'icon' => $icon,
                'title' => get_string('inst:kpi:' . $region, 'local_datacurso_heatmap'),
                'fewdata' => (bool) $kpis['fewdata'],
                'value' => null,
                'sub' => '',
                'change' => $change['text'],
                'direction' => $change['direction'],
                'arrow' => self::ARROWS[$change['direction']],
                'bar' => null,
            ];
            if (!$kpis['fewdata']) {
                $card['value'] = self::value($region, $kpis);
                $card['sub'] = self::sub($region, $kpis, $last);
                $card['bar'] = $region === 'meanreach' ? [
                    'pct' => max(0, min(100, (float) $kpis['meanreach'])),
                    'bucket' => heat_scale::bucket('alcance', (float) $kpis['meanreach']),
                ] : null;
            }
            $cards[] = $card;
        }
        return $cards;
    }

    /**
     * The 30-day change of one card, with its base when it differs from the card's own.
     *
     * @param string $region 'participation', 'meanreach', 'noactivity' or 'cold'.
     * @param array $kpis {@see \local_datacurso_heatmap\local\institutional\rollup::kpis()} output.
     * @return array{text: string, direction: string} Direction: 'up', 'down', 'flat' or 'none'.
     */
    public static function change(string $region, array $kpis): array {
        $trend = $kpis['trend'] ?? null;
        if ($kpis['fewdata'] || $trend === null) {
            return ['text' => get_string('inst:trend:none', 'local_datacurso_heatmap'), 'direction' => 'none'];
        }
        $difference = (float) $trend[$region];
        $percent = in_array($region, self::PERCENT, true);
        $change = $percent
            ? institutional_page::trend_points($difference)
            : institutional_page::signed((string) abs((int) $difference), $difference);
        $direction = $difference > 0 ? 'up' : ($difference < 0 ? 'down' : 'flat');
        if ((int) $trend['courses'] === (int) $kpis['aggregable']) {
            return ['text' => get_string('inst:trend:same', 'local_datacurso_heatmap', $change), 'direction' => $direction];
        }
        $format = fn($value): string => $percent ? self::percent((float) $value) : (string) (int) $value;
        $text = get_string('inst:trend:base', 'local_datacurso_heatmap', (object) [
            'courses' => (int) $trend['courses'],
            'total' => (int) $kpis['aggregable'],
            'prev' => $format($trend[$region . 'prev']),
            'last' => $format($trend[$region . 'last']),
            'change' => $change,
        ]);
        return ['text' => $text, 'direction' => $direction];
    }

    /**
     * A percentage with one decimal and the decimal separator of the user's language.
     *
     * @param float $value Percentage.
     * @return string
     */
    public static function percent(float $value): string {
        return percent::format($value, 1);
    }

    /**
     * The big figure of one card.
     *
     * @param string $region Card region.
     * @param array $kpis KPIs.
     * @return string
     */
    private static function value(string $region, array $kpis): string {
        if (in_array($region, self::PERCENT, true)) {
            return self::percent((float) $kpis[$region]);
        }
        return (string) (int) $kpis[$region];
    }

    /**
     * The line under the big figure: what it counts.
     *
     * @param string $region Card region.
     * @param array $kpis KPIs.
     * @param array $last Last-window sums (active, pop).
     * @return string
     */
    private static function sub(string $region, array $kpis, array $last): string {
        switch ($region) {
            case 'participation':
                return get_string('inst:card:participation:sub', 'local_datacurso_heatmap', (object) [
                    'active' => (int) $last['active'],
                    'pop' => (int) $last['pop'],
                ]);
            case 'noactivity':
                return get_string('inst:card:noactivity:sub', 'local_datacurso_heatmap', array_sum($kpis['counts']));
            case 'cold':
                return get_string('inst:card:cold:sub', 'local_datacurso_heatmap', (object) [
                    'cms' => (int) $kpis['cms'],
                    'pct' => $kpis['coldpct'] === null
                        ? get_string('nodata', 'local_datacurso_heatmap') : self::percent((float) $kpis['coldpct']),
                ]);
        }
        return get_string('inst:card:meanreach:sub', 'local_datacurso_heatmap');
    }
}
