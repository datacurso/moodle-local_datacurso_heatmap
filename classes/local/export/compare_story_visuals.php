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

use local_datacurso_heatmap\local\duration;
use local_datacurso_heatmap\local\heat_scale;
use local_datacurso_heatmap\local\percent;
use local_datacurso_heatmap\local\story\verdict;

/**
 * The visuals of the before / after tab's story: the average reach and time before and after and
 * the big drops as big figures (the reach change read by {@see verdict::change()}), the reach
 * before and after of the activities that moved the most as bars, and the three closing cards.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class compare_story_visuals {
    /**
     * The visuals, as named fields of {@see story}.
     *
     * @param array $kpi compare_context()'s `kpi`.
     * @param array $drops Rows of the activities that went down the most, biggest drop first.
     * @param array $gains Rows of the activities that went up the most, biggest gain first.
     * @return array {figures, bars, barstitle, closing}.
     */
    public static function build(array $kpi, array $drops, array $gains): array {
        $figures = self::figures($kpi);
        $pairs = array_map(fn(array $row): array => self::pair($row), array_merge($drops, $gains));
        $bars = array_merge([], ...$pairs);
        $barstitle = '';
        if ($bars) {
            $barstitle = get_string('tabstory:compare:barstitle', tab_story::COMPONENT);
        }
        $closing = self::closing($drops, $gains);
        return ['figures' => $figures, 'bars' => $bars, 'barstitle' => $barstitle, 'closing' => $closing];
    }

    /**
     * The average reach and time, before and after, and the big drops.
     *
     * @param array $kpi compare_context()'s `kpi`.
     * @return story_figure[]
     */
    private static function figures(array $kpi): array {
        $before = $kpi['avgreachbefore'] ?? 0;
        $after = $kpi['avgreachafter'] ?? 0;
        $before = (float) $before;
        $after = (float) $after;
        $reach = self::from_to(percent::format($before), percent::format($after));
        $reachtone = verdict::change(compare_story::relative($before, $after));
        $reachcaption = get_string('tabstory:fig:compare:reach', tab_story::COMPONENT);
        $time = self::from_to(self::time($kpi, 'before'), self::time($kpi, 'after'));
        $timecaption = get_string('tabstory:fig:compare:time', tab_story::COMPONENT);
        $drops = $kpi['bigdropcount'] ?? 0;
        $drops = (int) $drops;
        $dropstone = story_figure::GOOD;
        if ($drops > 0) {
            $dropstone = story_figure::WORRY;
        }
        $dropscaption = get_string('tabstory:fig:compare:bigdrops', tab_story::COMPONENT);
        return [
            new story_figure($reach, $reachcaption, $reachtone),
            new story_figure($time, $timecaption),
            new story_figure((string) $drops, $dropscaption, $dropstone),
        ];
    }

    /**
     * "from before to after".
     *
     * @param string $before Before.
     * @param string $after After.
     * @return string
     */
    private static function from_to(string $before, string $after): string {
        return get_string('tabstory:fig:value:fromto', tab_story::COMPONENT, (object) ['before' => $before, 'after' => $after]);
    }

    /**
     * The average time of one period for a big figure: compact ("6 min 36 s") from its seconds,
     * or the screen's own text when the seconds are not given.
     *
     * @param array $kpi compare_context()'s `kpi`.
     * @param string $side 'before' or 'after'.
     * @return string
     */
    private static function time(array $kpi, string $side): string {
        $seconds = $kpi['avgtime' . $side . 'secs'] ?? null;
        if ($seconds === null) {
            return (string) ($kpi['avgtime' . $side] ?? '');
        }
        return duration::short((int) $seconds);
    }

    /**
     * The two bars of one activity: before in the theme colour, after in its heat colour.
     *
     * @param array $row compare_context() row.
     * @return story_bar[]
     */
    private static function pair(array $row): array {
        $before = (float) $row['beforereachpct'];
        $after = (float) $row['afterreachpct'];
        $beforecaption = get_string('tabstory:compare:before', tab_story::COMPONENT, percent::format($before));
        $aftercaption = get_string('tabstory:compare:after', tab_story::COMPONENT, (object) [
            'pct' => percent::format($after),
            'change' => (string) $row['deltadisplay'],
        ]);
        $level = heat_scale::bucket('alcance', $after);
        return [
            new story_bar((string) $row['name'], $before, 0, $beforecaption),
            new story_bar('', $after, $level, $aftercaption),
        ];
    }

    /**
     * The closing: the biggest gain, the biggest drop, and a look at that drop.
     *
     * @param array $drops Biggest drops first.
     * @param array $gains Biggest gains first.
     * @return story_figure[]
     */
    private static function closing(array $drops, array $gains): array {
        $good = get_string('tabstory:closing:good:none:compare', tab_story::COMPONENT);
        if ($gains) {
            $good = get_string('tabstory:closing:good:compare', tab_story::COMPONENT, self::move($gains[0]));
        }
        $worry = get_string('tabstory:closing:worry:none:compare', tab_story::COMPONENT);
        $step = get_string('tabstory:closing:step:none:compare', tab_story::COMPONENT);
        if ($drops) {
            $worry = get_string('tabstory:closing:worry:compare', tab_story::COMPONENT, self::move($drops[0]));
            $step = get_string('tabstory:closing:step:compare', tab_story::COMPONENT, (string) $drops[0]['name']);
        }
        $goodcard = tab_story::closing_card('good', $good, (bool) $gains);
        $worrycard = tab_story::closing_card('worry', $worry, (bool) $drops);
        $stepcard = tab_story::closing_card('step', $step, false);
        return [$goodcard, $worrycard, $stepcard];
    }

    /**
     * {name, change} of a row.
     *
     * @param array $row compare_context() row.
     * @return \stdClass
     */
    private static function move(array $row): \stdClass {
        return (object) ['name' => (string) $row['name'], 'change' => (string) $row['deltadisplay']];
    }
}
