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

use local_datacurso_heatmap\local\story\narrative;
use local_datacurso_heatmap\local\story\verdict;

/**
 * The visuals of the activity-by-hour tab's story: the busiest day, the busiest hour and the days
 * without activity as big figures, the 24 hours of the day as columns, one column per day with
 * the quiet stretch at its end (when the period has a daily trend), and the three closing cards.
 * The quiet stretch at the end of the period comes from {@see verdict::quiet_tail()}, as in the
 * course story.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class calendar_story_visuals {
    /**
     * The visuals, as named fields of {@see story}.
     *
     * @param array $grid Raw grid rows (with at least one active hour).
     * @param array $trenddays Usable daily trend days, each {date, count}; none without a trend.
     * @param array|null $busiestday {date, count} of the busiest day, or null when not told.
     * @param int $idle Measured days without any activity.
     * @return array {figures, columns, daily, closing}.
     */
    public static function build(array $grid, array $trenddays, ?array $busiestday, int $idle): array {
        $totals = calendar_story::hour_totals($grid);
        $peakhour = self::peak_hour($totals);
        $idletone = self::idle_tone($grid, $idle);
        $figures = self::figures($busiestday, $peakhour, $totals[$peakhour], $idle, $idletone);
        $columns = self::columns($totals);
        $closing = self::closing($peakhour, $trenddays, $idle, $idletone);
        $daily = self::daily($trenddays);
        return ['figures' => $figures, 'columns' => $columns, 'daily' => $daily, 'closing' => $closing];
    }

    /**
     * One column per day of the daily trend: the day number below, the month under the first day
     * and where a month starts, and the grey band of the quiet stretch at the end
     * ({@see verdict::quiet_tail()}), as in the course story. Null with fewer than two days.
     *
     * @param array $trenddays Trend days, each {date, count}, oldest first.
     * @return array|null {labels, values, quiet, sublabels, caption}.
     */
    private static function daily(array $trenddays): ?array {
        if (count($trenddays) < 2) {
            return null;
        }
        $labels = [];
        $sublabels = [];
        foreach ($trenddays as $index => $day) {
            $date = (string) $day['date'];
            $labels[] = substr($date, 8, 2);
            if ($index === 0 || substr($date, 8, 2) === '01') {
                $sublabels[$index] = userdate(calendar_story::timestamp($date), '%b');
            }
        }
        $quiet = null;
        $tail = verdict::quiet_tail($trenddays);
        if ($tail !== null) {
            $quiet = ['start' => $tail['start'], 'length' => $tail['days'],
                'label' => get_string('story:when:quietband', tab_story::COMPONENT)];
        }
        return [
            'labels' => $labels,
            'values' => array_map(fn(array $day): int => (int) $day['count'], $trenddays),
            'quiet' => $quiet,
            'sublabels' => $sublabels,
            'caption' => get_string('tabstory:calendar:daily', tab_story::COMPONENT),
        ];
    }

    /**
     * The sentence of the quiet stretch at the end of the daily trend, or null when it has none.
     *
     * @param array $trenddays Trend days, each {date, count}.
     * @return string|null
     */
    public static function quiet_sentence(array $trenddays): ?string {
        $tail = verdict::quiet_tail($trenddays);
        if ($tail === null) {
            return null;
        }
        $timestamp = calendar_story::timestamp($tail['from']);
        $date = narrative::date($timestamp);
        return get_string('tabstory:closing:worry:calendar', tab_story::COMPONENT, (object) [
            'date' => $date,
            'days' => $tail['days'],
        ]);
    }

    /**
     * The busiest hour adding up every day; the earliest wins a tie.
     *
     * @param int[] $totals Active students keyed by hour.
     * @return int
     */
    private static function peak_hour(array $totals): int {
        $max = max($totals);
        $hour = array_search($max, $totals, true);
        return (int) $hour;
    }

    /**
     * How the days without activity read: the share of measured days with activity, read like a
     * participation.
     *
     * @param array $grid Raw grid rows.
     * @param int $idle Measured days without activity.
     * @return string Tone.
     */
    private static function idle_tone(array $grid, int $idle): string {
        $measured = count(array_filter($grid, fn(array $row): bool => self::is_measured($row)));
        if ($measured === 0) {
            return story_figure::NEUTRAL;
        }
        return verdict::participation(($measured - $idle) / $measured * 100);
    }

    /**
     * Whether a day has at least one measured hour.
     *
     * @param array $row Raw grid row.
     * @return bool
     */
    private static function is_measured(array $row): bool {
        $cells = $row['cells'] ?? [];
        $measured = array_filter($cells, fn(array $cell): bool => empty($cell['nodata']));
        return (bool) $measured;
    }

    /**
     * The busiest day (when told), the busiest hour and the days without activity.
     *
     * @param array|null $busiestday {date, count}, or null.
     * @param int $peakhour Busiest hour.
     * @param int $peakcount Active students at that hour, adding up every day.
     * @param int $idle Days without activity.
     * @param string $idletone Tone of the days without activity.
     * @return story_figure[]
     */
    private static function figures(?array $busiestday, int $peakhour, int $peakcount, int $idle, string $idletone): array {
        $figures = [];
        if ($busiestday !== null) {
            $timestamp = calendar_story::timestamp($busiestday['date']);
            $date = narrative::date($timestamp);
            $caption = get_string('tabstory:fig:calendar:peakday', tab_story::COMPONENT, $date);
            $figures[] = new story_figure((string) $busiestday['count'], $caption);
        }
        $hour = get_string('tabstory:fig:value:hour', tab_story::COMPONENT, self::hour_range($peakhour));
        $caption = get_string('tabstory:fig:calendar:peakhour', tab_story::COMPONENT, $peakcount);
        $figures[] = new story_figure($hour, $caption);
        $caption = get_string('tabstory:fig:calendar:idle', tab_story::COMPONENT);
        $figures[] = new story_figure((string) $idle, $caption, $idletone);
        return $figures;
    }

    /**
     * {from, to} of an hour, two digits each.
     *
     * @param int $hour Hour.
     * @return \stdClass
     */
    private static function hour_range(int $hour): \stdClass {
        return (object) ['from' => sprintf('%02d', $hour), 'to' => sprintf('%02d', $hour + 1)];
    }

    /**
     * The 24 hours of the day as columns.
     *
     * @param int[] $totals Active students keyed by hour.
     * @return array {labels, values, quiet, caption}.
     */
    private static function columns(array $totals): array {
        $hours = range(0, 23);
        $labels = array_map(fn(int $hour): string => sprintf('%02d', $hour), $hours);
        $caption = get_string('tabstory:calendar:columns', tab_story::COMPONENT);
        return ['labels' => $labels, 'values' => array_values($totals), 'quiet' => null, 'caption' => $caption];
    }

    /**
     * The closing: when students study most, the quiet end of the period or the days without
     * activity when they worry, and announcements close to the busiest hour.
     *
     * @param int $peakhour Busiest hour.
     * @param array $trenddays Trend days.
     * @param int $idle Days without activity.
     * @param string $idletone Tone of the days without activity.
     * @return story_figure[]
     */
    private static function closing(int $peakhour, array $trenddays, int $idle, string $idletone): array {
        $range = self::hour_range($peakhour);
        $good = get_string('tabstory:closing:good:calendar', tab_story::COMPONENT, $range);
        $worry = self::quiet_sentence($trenddays);
        if ($worry === null && $idletone === story_figure::WORRY) {
            $worry = get_string('tabstory:closing:worry:idle:calendar', tab_story::COMPONENT, $idle);
        }
        $worryfound = $worry !== null;
        if (!$worryfound) {
            $worry = get_string('tabstory:closing:worry:none:calendar', tab_story::COMPONENT);
        }
        $step = get_string('tabstory:closing:step:calendar', tab_story::COMPONENT, $range);
        $goodcard = tab_story::closing_card('good', $good, true);
        $worrycard = tab_story::closing_card('worry', $worry, $worryfound);
        $stepcard = tab_story::closing_card('step', $step, false);
        return [$goodcard, $worrycard, $stepcard];
    }
}
