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

use local_datacurso_heatmap\local\export\cell;
use local_datacurso_heatmap\local\export\document;
use local_datacurso_heatmap\local\export\export_header;
use local_datacurso_heatmap\local\export\section;
use local_datacurso_heatmap\local\export\story;
use local_datacurso_heatmap\local\report;
use local_datacurso_heatmap\local\percent;

/**
 * The course story as a neutral export document for the plain, one-sheet Excel of
 * {@see \local_datacurso_heatmap\local\export\xlsx_writer}: the table of every activity first
 * (section, activity, type, students reached, reach in the heat colour, level word, views,
 * average time, reading), then the key figures, then the report details.
 *
 * The story itself is told in the PDF; the Excel keeps the figures, without icons (Excel does
 * not take SVG images).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class document_factory {
    /** @var string Key of the activities table, the main table of the sheet. */
    public const MAIN_KEY = 'activities';

    /** @var string Language component. */
    private const COMPONENT = 'local_datacurso_heatmap';


    /**
     * The export document of a story.
     *
     * @param array $story {@see builder::build()}.
     * @return document
     */
    public static function activities_document(array $story): document {
        $sections = [self::activities_section($story)];
        if (!$story['suppressed']) {
            $sections[] = self::summary_section($story);
        }
        $title = get_string('story:title', self::COMPONENT);
        $empty = null;
        if (!$story['suppressed'] && $story['emptyreason'] !== '') {
            // Nothing to tell: the PDF's one sentence, never a table of zeros and dashes.
            $empty = story::empty_state($title, get_string('story:empty:' . $story['emptyreason'], self::COMPONENT));
        }
        return new document($title, self::header_lines($story), $sections, '', self::MAIN_KEY, false, $empty);
    }

    /**
     * The table of every activity.
     *
     * @param array $story Story.
     * @return section
     */
    private static function activities_section(array $story): section {
        $columns = [
            self::column('export:col:section', 24.0),
            self::column('export:col:activity', 36.0),
            self::column('export:col:type', 14.0),
            self::column('story:col:reach', 12.0),
            self::column('story:col:reachpct', 12.0),
            self::column('story:col:level', 16.0),
            self::column('story:col:views', 10.0),
            self::column('story:col:time', 16.0),
            self::column('story:col:scroll', 16.0),
        ];
        $rows = array_map([self::class, 'activity_row'], $story['activities']);
        $emptytext = get_string('story:sections:nodata', self::COMPONENT);
        if ($story['suppressed']) {
            $emptytext = get_string('story:suppressed', self::COMPONENT, $story['minsize']);
        }
        $title = get_string('story:sheet:activities', self::COMPONENT);
        return new section(self::MAIN_KEY, $title, $columns, $rows, 1, [1, 0], $emptytext);
    }

    /**
     * A column definition.
     *
     * @param string $key Language string of the label.
     * @param float $width Excel width in characters.
     * @return array{label: string, width: float, weight: float, wrap: bool}
     */
    private static function column(string $key, float $width): array {
        $label = get_string($key, self::COMPONENT);
        return ['label' => $label, 'width' => $width, 'weight' => 1.0, 'wrap' => true];
    }

    /**
     * One activity row.
     *
     * @param array $activity Activity of the story.
     * @return cell[]
     */
    private static function activity_row(array $activity): array {
        $level = (int) $activity['level'];
        $word = narrative::level_word($level);
        $type = self::type_name((string) $activity['type']);
        return [
            cell::text((string) $activity['section']),
            cell::text((string) $activity['name']),
            cell::text($type),
            cell::number((string) $activity['reachcount'], (float) $activity['reachcount']),
            cell::heat(
                percent::format((float) $activity['reachpct']) . ' · ' . $word,
                $activity['reachpct'] / 100,
                $level,
                percent::excel_format()
            ),
            cell::text($word),
            cell::number((string) $activity['views'], (float) $activity['views']),
            self::time_cell($activity['avgtimeseconds']),
            self::scroll_cell((string) $activity['type'], $activity['scrollpct']),
        ];
    }

    /**
     * Localised name of an activity type, or its plugin name when the type has none.
     *
     * @param string $modname Module name.
     * @return string
     */
    private static function type_name(string $modname): string {
        if (get_string_manager()->string_exists('modulename', 'mod_' . $modname)) {
            return get_string('modulename', 'mod_' . $modname);
        }
        return $modname;
    }

    /**
     * Average time as an Excel duration, or no data.
     *
     * @param int|null $seconds Average seconds.
     * @return cell
     */
    private static function time_cell(?int $seconds): cell {
        if ($seconds === null) {
            return cell::nodata(export_header::nodata_text());
        }
        $text = report::format_duration($seconds);
        return cell::number($text, $seconds / DAYSECS, '[h]:mm:ss');
    }

    /**
     * Reading depth as a percentage, or no data: only a page, a book or a file is read by
     * scrolling, the same rule as the PDF ({@see activity_sentences::reads()}).
     *
     * @param string $type Module name.
     * @param int|null $pct Median scroll depth.
     * @return cell
     */
    private static function scroll_cell(string $type, ?int $pct): cell {
        if ($pct === null || !activity_sentences::reads($type)) {
            return cell::nodata(export_header::nodata_text());
        }
        return cell::number(percent::format($pct), $pct / 100, percent::excel_format());
    }

    /**
     * The key figures of the story, below the table.
     *
     * @param array $story Story.
     * @return section
     */
    private static function summary_section(array $story): section {
        $movement = $story['movement'];
        $change = export_header::nodata_text();
        if ($story['previous']['change'] !== null) {
            $change = narrative::change_text((int) $story['previous']['change']) . ' (' . $story['previous']['views'] . ')';
        }
        $lines = [
            ['story:fig:active', $movement['active'] . ' / ' . $story['population']],
            ['story:fig:views', (string) $movement['views']],
            ['story:fig:time', report::format_duration((int) $movement['seconds'])],
            ['story:fig:change', $change],
        ];
        $rows = array_map(
            fn(array $line): array => [cell::text(get_string($line[0], self::COMPONENT), true), cell::text($line[1])],
            $lines
        );
        $columns = [['label' => '', 'width' => 24.0, 'weight' => 1.0], ['label' => '', 'width' => 36.0, 'weight' => 1.0]];
        return new section('summary', get_string('story:sheet:summary', self::COMPONENT), $columns, $rows, 0);
    }

    /**
     * The report details: course, period, group, data age, who generated it and the privacy rules.
     *
     * @param array $story Story.
     * @return array<int, array{label: string, value: string}>
     */
    private static function header_lines(array $story): array {
        global $USER;
        $group = $story['groupname'];
        if ($group === '') {
            $group = get_string('cohort:all', self::COMPONENT);
        }
        $lines = [
            ['export:filter:course', $story['coursename']],
            ['export:filter:period', $story['from'] . ' – ' . $story['to']],
            ['export:filter:group', $group],
            ['export:filter:freshness', $story['freshness']],
            ['export:filter:generatedby', fullname($USER)],
            ['export:filter:generated', userdate(time())],
            ['export:filter:privacy', (string) $story['minsize']],
        ];
        if ($story['privacynote'] !== '') {
            $lines[] = ['export:filter:consent', $story['privacynote']];
        }
        return array_map(
            fn(array $line): array => ['label' => get_string($line[0], self::COMPONENT), 'value' => (string) $line[1]],
            $lines
        );
    }
}
