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
use local_datacurso_heatmap\local\snapshot_pending;
use local_datacurso_heatmap\local\tab_data;
use local_datacurso_heatmap\local\view_state;
use local_datacurso_heatmap\output\report_page;

/**
 * The activity-by-hour tab's download: the day × hour grid shaped by the page's own
 * calendar_context(), and the daily trend built straight from its raw days.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class calendar_export {
    /**
     * Build the document.
     *
     * @param view_state $state Validated view state.
     * @param report_page $reportpage Report page renderable.
     * @return document
     * @throws snapshot_pending When the grid cannot be served yet.
     */
    public static function build(view_state $state, report_page $reportpage): document {
        ['raw' => $raw, 'pending' => $pending, 'noaccess' => $noaccess] = tab_data::load($state, 'calendar', time());
        if ($pending !== null) {
            throw new snapshot_pending((array) ($pending['keys'] ?? ['calgrid']));
        }
        // After the data is read, so the data age names the prepared views this download used.
        $headerlines = export_header::lines($state, 'calendar');
        $rawgrid = $raw['grid'] ?? null;
        $rawtrend = $raw['trend'] ?? null;
        $ctx = $reportpage->calendar_context($rawgrid, $rawtrend, '');
        $hidden = $noaccess || !empty($ctx['suppressed']) || empty($ctx['available']);

        $calendarsection = new section(
            'calendar',
            get_string('export:sheet:calendar', 'local_datacurso_heatmap'),
            self::columns($ctx['hours'] ?? []),
            self::rows($ctx, $hidden),
            1,
            [1, 1],
            self::empty_text($ctx, $hidden),
            false,
            export_header::legend_with_nodata($ctx['legendswatches'] ?? []),
            4.6,
            (string) ($ctx['legendunit'] ?? get_string('unitlabel:calendar:date', 'local_datacurso_heatmap'))
        );
        $sections = [$calendarsection];
        $dates = $state->tab('calendar')['dates'];
        if ((int) $dates['end'] - (int) $dates['start'] > DAYSECS) {
            // A single day has no trend: its one figure is the busiest day the story already tells.
            $sections[] = self::trend_section($rawtrend);
        }
        $sections[] = export_header::filtros_section($headerlines);
        $story = tab_story::calendar($ctx, $rawgrid, $rawtrend, $noaccess);
        $title = get_string('export:title', 'local_datacurso_heatmap');
        return new document($title, $headerlines, $sections, '', '', false, $story);
    }

    /**
     * The day column, then one column per hour.
     *
     * @param array $hours Context hours, each {hour}.
     * @return array
     */
    private static function columns(array $hours): array {
        $columns = [['label' => get_string('export:col:day', 'local_datacurso_heatmap'), 'width' => 16.0, 'weight' => 25.0]];
        foreach ($hours as $hour) {
            $columns[] = ['label' => (string) $hour['hour'], 'width' => 5.0, 'weight' => 10.5];
        }
        return $columns;
    }

    /**
     * One row per date: its label, then one heat or "no data" cell per hour.
     *
     * @param array $ctx Calendar context.
     * @param bool $hidden Whether the grid is hidden (no access, privacy or unavailable).
     * @return cell[][]
     */
    private static function rows(array $ctx, bool $hidden): array {
        if ($hidden) {
            return [];
        }
        $rows = [];
        foreach (($ctx['rows'] ?? []) as $daterow) {
            $cells = array_map([self::class, 'hour_cell'], $daterow['cells']);
            $rows[] = array_merge([self::day_cell($daterow)], $cells);
        }
        return $rows;
    }

    /**
     * The day of a grid row: a real Excel date with the page's own label as its text, or the
     * label alone when the row carries no date.
     *
     * @param array $daterow Context row {dayname, date, cells}.
     * @return cell
     */
    private static function day_cell(array $daterow): cell {
        $label = (string) $daterow['dayname'];
        if (empty($daterow['date'])) {
            return cell::text($label);
        }
        return cell::date($label, (string) $daterow['date']);
    }

    /**
     * One hour cell.
     *
     * @param array $cellinfo Context cell {display, bucket, nodata}.
     * @return cell
     */
    private static function hour_cell(array $cellinfo): cell {
        if (!empty($cellinfo['nodata'])) {
            return cell::nodata(export_header::NODATA_SYMBOL);
        }
        $digits = preg_replace('/\D+/', '', (string) $cellinfo['display']);
        $count = (float) $digits;
        return cell::heat((string) $cellinfo['display'], $count, (int) $cellinfo['bucket']);
    }

    /**
     * The empty-grid text: the privacy notice or "unavailable"; null when the grid shows.
     *
     * @param array $ctx Calendar context.
     * @param bool $hidden Whether the grid is hidden.
     * @return ?string
     */
    private static function empty_text(array $ctx, bool $hidden): ?string {
        if (!$hidden) {
            return null;
        }
        if (!empty($ctx['suppressed'])) {
            return get_string('calendar:suppressed', 'local_datacurso_heatmap', config::min_cohort_size());
        }
        return get_string('calendar:unavailable', 'local_datacurso_heatmap');
    }

    /**
     * One day of the trend: its date and its active students.
     *
     * @param array $day Raw trend day {date, count}.
     * @return cell[]
     */
    private static function trend_row(array $day): array {
        $count = (float) $day['count'];
        $date = (string) $day['date'];
        return [cell::date($date, $date), cell::number((string) $day['count'], $count)];
    }

    /**
     * The "Trend" section, built straight from calendar::daily_trend()'s raw days.
     *
     * @param ?array $rawtrend Raw trend result, or null when not computed at all.
     * @return section
     */
    private static function trend_section(?array $rawtrend): section {
        $columns = [
            ['label' => get_string('export:col:date', 'local_datacurso_heatmap'), 'width' => 14.0, 'weight' => 1.0],
            ['label' => get_string('export:col:activestudents', 'local_datacurso_heatmap'), 'width' => 16.0, 'weight' => 1.0],
        ];
        $title = get_string('export:sheet:trend', 'local_datacurso_heatmap');
        if ($rawtrend === null || empty($rawtrend['available'])) {
            return new section('trend', $title, $columns, [], 1, null, get_string('nodata', 'local_datacurso_heatmap'));
        }
        if (!empty($rawtrend['suppressed'])) {
            $text = get_string('calendar:suppressed', 'local_datacurso_heatmap', config::min_cohort_size());
            return new section('trend', $title, $columns, [], 1, null, $text);
        }
        $days = $rawtrend['days'] ?? [];
        $rows = array_map([self::class, 'trend_row'], $days);
        return new section('trend', $title, $columns, $rows);
    }
}
