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

use local_datacurso_heatmap\local\heat_scale;
use local_datacurso_heatmap\local\percent;
use local_datacurso_heatmap\local\report;
use local_datacurso_heatmap\local\story\verdict;

/**
 * The visuals of the course map tab's story: how many activities have data and the highest and
 * lowest one as big figures, one bar per section with its average, the best and the weakest
 * activities as cards, and the three closing cards. Every reading comes from {@see verdict}
 * through the map's own heat levels; on Frustration a lower value reads better.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class map_story_visuals {
    /** @var int Best and weakest activities shown as cards, each. */
    private const CARDS = 3;

    /** @var string[] Metrics measured in percent: their bars fill by their own value. */
    private const PERCENT_METRICS = ['alcance', 'scroll'];

    /** @var string Metric on which a lower value is better. */
    private const WORSE_METRIC = 'frustracion';

    /**
     * The visuals, as named fields of {@see story}.
     *
     * @param array $activities Every activity, each {name, type, value, display, nodata}, in course order.
     * @param array $bysection Top-level sections, each {name, activities}.
     * @param string $metric Selected metric.
     * @return array {figures, bars, barstitle, cards, closing}.
     */
    public static function build(array $activities, array $bysection, string $metric): array {
        $measured = array_values(array_filter($activities, fn(array $activity): bool => !$activity['nodata']));
        [$best, $weak] = self::ranked($measured, $metric);
        $metricname = get_string('metric:' . $metric, tab_story::COMPONENT);
        $figures = self::figures($activities, $measured, $metric);
        $bars = self::bars($bysection, $metric);
        $barstitle = get_string('tabstory:map:barstitle', tab_story::COMPONENT, $metricname);
        $bestcards = array_map(fn(array $activity): array => self::card($activity, 'best'), $best);
        $weakcards = array_map(fn(array $activity): array => self::card($activity, 'weak'), $weak);
        $closing = self::closing($best, $weak, $metric);
        return [
            'figures' => $figures,
            'bars' => $bars,
            'barstitle' => $barstitle,
            'cards' => array_merge($bestcards, $weakcards),
            'closing' => $closing,
        ];
    }

    /**
     * How a value of the metric reads, from its heat level.
     *
     * @param string $metric Metric.
     * @param float $value Value.
     * @return string Tone.
     */
    public static function tone(string $metric, float $value): string {
        $level = heat_scale::bucket($metric, $value);
        if ($metric === self::WORSE_METRIC) {
            $level = heat_scale::BUCKETS + 1 - $level;
        }
        return verdict::level($level);
    }

    /**
     * The activities with data from the best to the weakest, cut into the best and the weakest
     * (the weakest first), as many of each so the two card columns match; a single activity is
     * only the best.
     *
     * @param array $measured Activities with data, in course order.
     * @param string $metric Metric.
     * @return array{0: array, 1: array} [best, weakest].
     */
    private static function ranked(array $measured, string $metric): array {
        $sign = 1;
        if ($metric === self::WORSE_METRIC) {
            $sign = -1;
        }
        // The sort is stable, so the course order breaks a tie.
        usort($measured, fn(array $a, array $b): int => ($b['value'] * $sign) <=> ($a['value'] * $sign));
        $count = count($measured);
        if ($count < 2) {
            return [$measured, []];
        }
        $take = min(self::CARDS, intdiv($count, 2));
        $best = array_slice($measured, 0, $take);
        $weak = array_slice($measured, -$take);
        return [$best, array_reverse($weak)];
    }

    /**
     * Activities with data out of all, then the highest and (with two or more) the lowest.
     *
     * @param array $activities Every activity.
     * @param array $measured Activities with data, in course order.
     * @param string $metric Metric.
     * @return story_figure[]
     */
    private static function figures(array $activities, array $measured, string $metric): array {
        $outof = get_string('tabstory:fig:value:outof', tab_story::COMPONENT, (object) [
            'count' => count($measured),
            'total' => count($activities),
        ]);
        $caption = get_string('tabstory:fig:map:withdata', tab_story::COMPONENT);
        $figures = [new story_figure($outof, $caption)];
        $highest = map_story::extreme($measured, 1);
        $figures[] = self::extreme_figure($highest, 'highest', $metric);
        if (count($measured) > 1) {
            $lowest = map_story::extreme($measured, -1);
            $figures[] = self::extreme_figure($lowest, 'lowest', $metric);
        }
        return $figures;
    }

    /**
     * The figure of the highest or lowest activity.
     *
     * @param array $activity Activity.
     * @param string $which 'highest' or 'lowest'.
     * @param string $metric Metric.
     * @return story_figure
     */
    private static function extreme_figure(array $activity, string $which, string $metric): story_figure {
        $caption = get_string('tabstory:fig:map:' . $which, tab_story::COMPONENT, $activity['name']);
        $tone = self::tone($metric, (float) $activity['value']);
        return new story_figure($activity['display'], $caption, $tone);
    }

    /**
     * One bar per top-level section with the average of its activities with data. A percent
     * metric fills by its own value; the others against the section with the highest average.
     *
     * @param array $bysection Sections, each {name, activities}.
     * @param string $metric Metric.
     * @return story_bar[]
     */
    private static function bars(array $bysection, string $metric): array {
        $averages = array_map(fn(array $section): ?float => self::average($section['activities']), $bysection);
        $known = array_filter($averages, fn(?float $average): bool => $average !== null);
        $max = 0.0;
        if ($known) {
            $max = max($known);
        }
        return array_map(
            fn(array $section, ?float $average): story_bar => self::bar($section, $average, $metric, $max),
            $bysection,
            $averages
        );
    }

    /**
     * The average value of the activities with data; null when none has data.
     *
     * @param array $activities Activities.
     * @return float|null
     */
    private static function average(array $activities): ?float {
        $measured = array_filter($activities, fn(array $activity): bool => !$activity['nodata']);
        if (!$measured) {
            return null;
        }
        $values = array_column($measured, 'value');
        return array_sum($values) / count($measured);
    }

    /**
     * The bar of one section.
     *
     * @param array $section {name, activities}.
     * @param float|null $average Average value, null without data.
     * @param string $metric Metric.
     * @param float $max Highest section average.
     * @return story_bar
     */
    private static function bar(array $section, ?float $average, string $metric, float $max): story_bar {
        if ($average === null) {
            return new story_bar($section['name'], 0.0, 0, get_string('tabstory:map:barempty', tab_story::COMPONENT));
        }
        $pct = $average;
        if (!in_array($metric, self::PERCENT_METRICS, true)) {
            $pct = self::relative($average, $max);
        }
        $measured = array_filter($section['activities'], fn(array $activity): bool => !$activity['nodata']);
        $caption = get_string('tabstory:map:bar', tab_story::COMPONENT, (object) [
            'value' => self::format($metric, $average),
            'count' => count($measured),
            'total' => count($section['activities']),
        ]);
        $level = heat_scale::bucket($metric, $average);
        return new story_bar($section['name'], $pct, $level, $caption);
    }

    /**
     * A value in percent of the highest one.
     *
     * @param float $value Value.
     * @param float $max Highest value.
     * @return float
     */
    private static function relative(float $value, float $max): float {
        if ($max <= 0) {
            return 0.0;
        }
        return $value / $max * 100;
    }

    /**
     * A value of the metric as the map shows it.
     *
     * @param string $metric Metric.
     * @param float $value Value.
     * @return string
     */
    private static function format(string $metric, float $value): string {
        if ($metric === 'tiempo') {
            return report::format_duration((int) round($value));
        }
        if ($metric === self::WORSE_METRIC) {
            return format_float($value, 1);
        }
        return percent::format($value);
    }

    /**
     * The card of one activity.
     *
     * @param array $activity Activity.
     * @param string $kind 'best' or 'weak'.
     * @return array {type, name, why, todo}.
     */
    private static function card(array $activity, string $kind): array {
        $why = get_string('tabstory:map:card:' . $kind, tab_story::COMPONENT, $activity['display']);
        $todo = get_string('tabstory:map:todo:' . $kind, tab_story::COMPONENT);
        return ['type' => $activity['type'], 'name' => $activity['name'], 'why' => $why, 'todo' => $todo];
    }

    /**
     * The closing: the best activity when it reads good, the weakest when it worries, and the
     * first step on that weakest one.
     *
     * @param array $best Best activities.
     * @param array $weak Weakest activities, the weakest first.
     * @param string $metric Metric.
     * @return story_figure[]
     */
    private static function closing(array $best, array $weak, string $metric): array {
        $top = $best[0] ?? null;
        $bottom = $weak[0] ?? null;
        $goodfound = $top !== null && self::tone($metric, (float) $top['value']) === story_figure::GOOD;
        $worryfound = $bottom !== null && self::tone($metric, (float) $bottom['value']) === story_figure::WORRY;
        $good = get_string('tabstory:closing:good:none:map', tab_story::COMPONENT);
        if ($goodfound) {
            $good = get_string('tabstory:closing:good:map', tab_story::COMPONENT, (object) [
                'name' => $top['name'],
                'value' => $top['display'],
            ]);
        }
        $worry = get_string('tabstory:closing:worry:none:map', tab_story::COMPONENT);
        $step = get_string('tabstory:closing:step:none:map', tab_story::COMPONENT);
        if ($worryfound) {
            $worry = get_string('tabstory:closing:worry:map', tab_story::COMPONENT, (object) [
                'name' => $bottom['name'],
                'value' => $bottom['display'],
            ]);
            $step = get_string('tabstory:closing:step:map', tab_story::COMPONENT, $bottom['name']);
        }
        $goodcard = tab_story::closing_card('good', $good, $goodfound);
        $worrycard = tab_story::closing_card('worry', $worry, $worryfound);
        $stepcard = tab_story::closing_card('step', $step, false);
        return [$goodcard, $worrycard, $stepcard];
    }
}
