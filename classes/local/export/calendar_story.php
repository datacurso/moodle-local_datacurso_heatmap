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

use local_datacurso_heatmap\local\config;
use local_datacurso_heatmap\local\story\verdict;

/**
 * The activity-by-hour tab's story: "In short" reads the figures (how regularly students came in,
 * at what time of day they study) instead of repeating them; the details tell the busiest single
 * slot (one hour of one day, apart from the busiest hour overall of the figures), the busiest
 * hours, the quietest day of the week and the quiet end of the period.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class calendar_story {
    /** @var int Busiest hours listed point by point. */
    private const TOP_HOURS = 3;

    /** @var array<string, int> First hour of each part of the day, from the latest. */
    private const DAY_PARTS = ['evening' => 18, 'afternoon' => 12, 'morning' => 6, 'night' => 0];

    /** @var string[] Core calendar strings of the weekdays, by 'w' number (0 = Sunday). */
    private const WEEKDAYS = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];

    /**
     * Build the story.
     *
     * @param array $ctx {@see \local_datacurso_heatmap\output\report_page::calendar_context()} result.
     * @param ?array $rawgrid {@see \local_datacurso_heatmap\local\calendar::build()} result, or null.
     * @param ?array $rawtrend {@see \local_datacurso_heatmap\local\calendar::daily_trend()} result, or null.
     * @param bool $noaccess Whether the viewer may see no group data at all.
     * @return story
     */
    public static function build(array $ctx, ?array $rawgrid, ?array $rawtrend, bool $noaccess): story {
        $heading = tab_story::heading('calendar');
        if (!empty($ctx['suppressed'])) {
            $sentence = get_string('calendar:suppressed', tab_story::COMPONENT, config::min_cohort_size());
            return story::empty_state($heading, $sentence);
        }
        if ($noaccess || empty($ctx['available']) || $rawgrid === null) {
            return story::empty_state($heading, get_string('calendar:unavailable', tab_story::COMPONENT));
        }
        $grid = $rawgrid['grid'] ?? [];
        $peak = self::peak_cell($grid);
        if ($peak === null) {
            return story::empty_state($heading, get_string('export:story:calendar:none', tab_story::COMPONENT));
        }
        $daynames = array_column($ctx['rows'] ?? [], 'dayname');
        $singleday = count($grid) === 1;
        $trenddays = self::trend_days($rawtrend);
        $busiestday = self::busiest_trend_day($trenddays);
        // A one-day period has no "busiest day": the busiest slot already names it.
        if ($singleday) {
            $busiestday = null;
        }
        $idle = self::idle_days($grid);
        $overview = self::overview($grid, $idle);
        $details = [self::peak_sentence($peak, (string) ($daynames[$peak['row']] ?? ''))];
        array_push($details, ...self::hour_sentences($grid, $singleday));
        $quiet = self::quietest_weekday($grid);
        if ($quiet !== null) {
            $details[] = new story_point(get_string(self::plural('quietday', $quiet['count']), tab_story::COMPONENT, (object) [
                'day' => get_string(self::WEEKDAYS[$quiet['dow']], 'calendar'),
                'count' => $quiet['count'],
            ]));
        }
        $tail = calendar_story_visuals::quiet_sentence($trenddays);
        if ($tail !== null) {
            $details[] = new story_point($tail);
        }
        $visuals = calendar_story_visuals::build($grid, $trenddays, $busiestday, $idle);
        return new story($heading, $overview, $details, false, ...$visuals);
    }

    /**
     * The general sentences: how regularly students came in (with two measured days or more) and
     * the part of the day they study in. No figure of the big boxes.
     *
     * @param array $grid Raw grid rows (with at least one active hour).
     * @param int $idle Measured days without activity.
     * @return story_point[]
     */
    private static function overview(array $grid, int $idle): array {
        $points = [];
        $measured = count(array_filter($grid, fn(array $row): bool => self::is_measured_day($row['cells'] ?? [])));
        if ($measured > 1) {
            $tone = verdict::participation(($measured - $idle) / $measured * 100);
            $points[] = new story_point(get_string('tabstory:summary:calendar:days:' . $tone, tab_story::COMPONENT));
        }
        $totals = self::hour_totals($grid);
        $hour = (int) array_search(max($totals), $totals, true);
        $points[] = new story_point(get_string('tabstory:summary:calendar:time:' . self::day_part($hour), tab_story::COMPONENT));
        return $points;
    }

    /**
     * The part of the day an hour belongs to.
     *
     * @param int $hour Hour, 0 to 23.
     * @return string 'night', 'morning', 'afternoon' or 'evening'.
     */
    private static function day_part(int $hour): string {
        foreach (self::DAY_PARTS as $part => $from) {
            if ($hour >= $from) {
                return $part;
            }
        }
        return 'night';
    }

    /**
     * Whether a day has at least one measured hour.
     *
     * @param array $cells Raw cells of one day.
     * @return bool
     */
    private static function is_measured_day(array $cells): bool {
        return (bool) array_filter($cells, fn(array $cell): bool => empty($cell['nodata']));
    }

    /**
     * The cell with the most active students; the first in date and hour order wins a tie.
     *
     * @param array $grid Raw grid rows.
     * @return ?array{row: int, hour: int, count: int} Null when no cell has any activity.
     */
    private static function peak_cell(array $grid): ?array {
        $peak = null;
        foreach ($grid as $index => $row) {
            $best = self::row_peak($row['cells'] ?? []);
            if ($best !== null && ($peak === null || $best['count'] > $peak['count'])) {
                $peak = ['row' => $index] + $best;
            }
        }
        return $peak;
    }

    /**
     * The busiest hour of one day; the earliest wins a tie.
     *
     * @param array $cells Raw cells of one day.
     * @return ?array{hour: int, count: int} Null when the day had no activity.
     */
    private static function row_peak(array $cells): ?array {
        $best = null;
        foreach ($cells as $cell) {
            $count = (int) ($cell['count'] ?? 0);
            if ($count > 0 && ($best === null || $count > $best['count'])) {
                $best = ['hour' => (int) $cell['hour'], 'count' => $count];
            }
        }
        return $best;
    }

    /**
     * The busiest-slot sentence: one hour of one day, unlike the busiest hour of the figures,
     * which adds up every day.
     *
     * @param array $peak {row, hour, count}.
     * @param string $dayname The day's label, as on screen.
     * @return story_point
     */
    private static function peak_sentence(array $peak, string $dayname): story_point {
        $text = get_string(self::plural('peak', $peak['count']), tab_story::COMPONENT, (object) [
            'day' => $dayname,
            'from' => sprintf('%02d', $peak['hour']),
            'to' => sprintf('%02d', $peak['hour'] + 1),
        ]);
        return new story_point($text, (string) $peak['count']);
    }

    /**
     * The days of a usable daily trend, oldest first; none without a trend, when it is not
     * available or below the privacy floor.
     *
     * @param ?array $rawtrend Raw daily trend, or null.
     * @return array List of {date, count}.
     */
    private static function trend_days(?array $rawtrend): array {
        if ($rawtrend === null || empty($rawtrend['available']) || !empty($rawtrend['suppressed'])) {
            return [];
        }
        $days = $rawtrend['days'] ?? [];
        return array_values($days);
    }

    /**
     * The day of the daily trend with the most active students; the earliest wins a tie.
     *
     * @param array $days Trend days, each {date, count}.
     * @return ?array{date: string, count: int} Null without any activity.
     */
    private static function busiest_trend_day(array $days): ?array {
        $best = null;
        foreach ($days as $day) {
            $count = (int) $day['count'];
            if ($count > 0 && ($best === null || $count > $best['count'])) {
                $best = ['date' => (string) $day['date'], 'count' => $count];
            }
        }
        return $best;
    }

    /**
     * Measured days of the grid without any activity; a day without data (not measured yet) is
     * not an idle day.
     *
     * @param array $grid Raw grid rows.
     * @return int
     */
    private static function idle_days(array $grid): int {
        $idle = array_filter($grid, fn(array $row): bool => self::is_idle_day($row['cells'] ?? []));
        return count($idle);
    }

    /**
     * Whether a day was measured and had no activity.
     *
     * @param array $cells Raw cells of one day.
     * @return bool
     */
    private static function is_idle_day(array $cells): bool {
        return self::is_measured_day($cells) && self::row_peak($cells) === null;
    }

    /**
     * The string key of a calendar sentence, in the singular when the count is one.
     *
     * @param string $name Sentence name.
     * @param int $count Count the sentence gives.
     * @return string
     */
    private static function plural(string $name, int $count): string {
        $key = 'export:story:calendar:' . $name;
        if ($count === 1) {
            $key .= 'one';
        }
        return $key;
    }

    /**
     * Active students per hour of the day, adding up every day.
     *
     * @param array $grid Raw grid rows.
     * @return int[] Keyed by hour.
     */
    public static function hour_totals(array $grid): array {
        $totals = array_fill(0, 24, 0);
        foreach ($grid as $row) {
            $totals = self::add_cells($totals, $row['cells'] ?? []);
        }
        return $totals;
    }

    /**
     * Add one day's cells to the hour totals.
     *
     * @param int[] $totals Totals keyed by hour.
     * @param array $cells Raw cells of one day.
     * @return int[]
     */
    private static function add_cells(array $totals, array $cells): array {
        foreach ($cells as $cell) {
            $hour = (int) $cell['hour'];
            $totals[$hour] = ($totals[$hour] ?? 0) + (int) ($cell['count'] ?? 0);
        }
        return $totals;
    }

    /**
     * One sentence for each of the busiest hours with any activity: added up over every day, or
     * that day's own count when the period is a single day.
     *
     * @param array $grid Raw grid rows.
     * @param bool $singleday Whether the period is a single day.
     * @return story_point[]
     */
    private static function hour_sentences(array $grid, bool $singleday): array {
        $totals = array_filter(self::hour_totals($grid), fn(int $count): bool => $count > 0);
        // Hours start in order and the sort is stable, so the earlier hour stays first on a tie.
        arsort($totals);
        $top = array_slice($totals, 0, self::TOP_HOURS, true);
        $name = 'hour';
        if ($singleday) {
            $name = 'hourday';
        }
        $points = [];
        foreach ($top as $hour => $count) {
            $points[] = new story_point(get_string(self::plural($name, $count), tab_story::COMPONENT, (object) [
                'from' => sprintf('%02d', $hour),
                'to' => sprintf('%02d', $hour + 1),
                'count' => $count,
            ]));
        }
        return $points;
    }

    /**
     * The weekday with the fewest active students among the weekdays the period covers.
     *
     * @param array $grid Raw grid rows.
     * @return ?array{dow: int, count: int}
     */
    private static function quietest_weekday(array $grid): ?array {
        $byday = [];
        foreach ($grid as $row) {
            $dow = (int) $row['dow'];
            $byday[$dow] = ($byday[$dow] ?? 0) + self::day_total($row['cells'] ?? []);
        }
        if (count($byday) < 2) {
            return null;
        }
        ksort($byday);
        $lowest = min($byday);
        $dow = array_search($lowest, $byday, true);
        return ['dow' => (int) $dow, 'count' => $lowest];
    }

    /**
     * Active students of one day, adding up its hours.
     *
     * @param array $cells Raw cells of one day.
     * @return int
     */
    private static function day_total(array $cells): int {
        $counts = array_map(fn(array $cell): int => (int) ($cell['count'] ?? 0), $cells);
        return array_sum($counts);
    }

    /**
     * Midnight of a 'Y-m-d' date in the user's time zone.
     *
     * @param string $date Date.
     * @return int
     */
    public static function timestamp(string $date): int {
        $parts = array_map('intval', explode('-', $date));
        return make_timestamp($parts[0], $parts[1], $parts[2]);
    }
}
