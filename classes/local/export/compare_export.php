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
use local_datacurso_heatmap\local\duration;
use local_datacurso_heatmap\local\percent;

/**
 * The before / after tab's download: the comparison table in the teacher's sort order, and the
 * summary of the screen's cards below it (in Excel; the PDF tells it in the story).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class compare_export {
    /** @var string Component. */
    private const COMPONENT = 'local_datacurso_heatmap';

    /** @var array<string, bool> Colour of a change direction: true green, false red. */
    private const DIRECTIONS = ['up' => true, 'down' => false];

    /**
     * Build the document.
     *
     * @param view_state $state Validated view state.
     * @param report_page $reportpage Report page renderable.
     * @return document
     * @throws snapshot_pending When a range cannot be served yet.
     */
    public static function build(view_state $state, report_page $reportpage): document {
        ['raw' => $raw, 'pending' => $pending, 'noaccess' => $noaccess] = tab_data::load($state, 'compare', time());
        if ($pending !== null) {
            throw new snapshot_pending((array) ($pending['keys'] ?? ['compare']));
        }
        // After the data is read, so the data age names the prepared views this download used.
        $headerlines = export_header::lines($state, 'compare');
        $rawcompare = $raw['compare'] ?? null;
        $ctx = null;
        if ($rawcompare !== null) {
            $ctx = $reportpage->compare_context($rawcompare);
        }
        $rows = self::rows($ctx, $noaccess, $state->cmpsort());

        $sections = [];
        // The screen's summary cards, as a small table next to the results table.
        if ($rows) {
            $sections[] = self::kpi_section($ctx['kpi'] ?? []);
        }
        $title = get_string('export:sheet:compare', self::COMPONENT);
        $sections[] = new section('compare', $title, self::columns(), $rows, 1, [1, 3], self::empty_text($ctx, $noaccess, $rows));
        $sections[] = export_header::filtros_section($headerlines);
        $story = tab_story::compare($ctx, $noaccess);
        // The compare table leads the single Excel sheet; its summary goes below it.
        return new document(get_string('export:title', self::COMPONENT), $headerlines, $sections, '', 'compare', false, $story);
    }

    /**
     * The summary of the screen's cards: average reach before and after with its change in
     * words, average time, and the activities with a big drop.
     *
     * @param array $kpi compare_context()'s `kpi`.
     * @return section
     */
    public static function kpi_section(array $kpi): section {
        $columns = [
            ['label' => '', 'width' => 30.0, 'weight' => 1.0],
            ['label' => '', 'width' => 20.0, 'weight' => 1.0],
        ];
        $change = $kpi['avgreachchange'] ?? [];
        $direction = (string) ($change['deltadirection'] ?? 'none');
        $positive = self::DIRECTIONS[$direction] ?? null;
        $time = get_string('export:story:fromto', self::COMPONENT, (object) [
            'before' => (string) ($kpi['avgtimebefore'] ?? ''),
            'after' => (string) ($kpi['avgtimeafter'] ?? ''),
        ]);
        $drops = (int) ($kpi['bigdropcount'] ?? 0);
        $rows = [
            [
                cell::text(get_string('compare:kpi:avgreach', self::COMPONENT), true),
                cell::signed_text((string) ($change['deltadisplay'] ?? ''), $positive),
            ],
            [cell::text(get_string('compare:kpi:avgtime', self::COMPONENT), true), cell::text($time)],
            [cell::text(get_string('compare:kpi:bigdrops', self::COMPONENT), true), cell::number((string) $drops, (float) $drops)],
        ];
        return new section('comparekpi', get_string('export:sheet:comparekpi', self::COMPONENT), $columns, $rows, 0);
    }

    /**
     * Section and activity first (wrapping, for long names), then reach, views and time before
     * and after, and the change.
     *
     * @return array
     */
    private static function columns(): array {
        $column = fn(string $key, float $width, float $weight): array => [
            'label' => get_string('export:col:' . $key, self::COMPONENT),
            'width' => $width,
            'weight' => $weight,
        ];
        return [
            ['wrap' => true] + $column('section', 25.0, 2.0),
            ['wrap' => true] + $column('activity', 40.0, 2.6),
            $column('reachbefore', 14.0, 1.2),
            $column('reachafter', 14.0, 1.2),
            $column('viewsbefore', 12.0, 1.2),
            $column('viewsafter', 12.0, 1.2),
            $column('timebefore', 14.0, 1.4),
            $column('timeafter', 14.0, 1.4),
            $column('delta', 30.0, 2.4),
        ];
    }

    /**
     * The table rows, in the teacher's sort order; none without access, data or privacy.
     *
     * @param ?array $ctx Compare context, or null.
     * @param bool $noaccess Whether the viewer may see no group data.
     * @param string $cmpsort '', 'asc' or 'desc'.
     * @return cell[][]
     */
    private static function rows(?array $ctx, bool $noaccess, string $cmpsort): array {
        if ($noaccess || $ctx === null || !empty($ctx['suppressed'])) {
            return [];
        }
        $sorted = self::apply_cmpsort($ctx['rows'] ?? [], $cmpsort);
        return array_map([self::class, 'row_cells'], $sorted);
    }

    /**
     * An average time as an Excel duration, or no data when nobody's time was measured.
     *
     * @param bool $known Whether any student's time was measured.
     * @param string $text compare_context() text.
     * @param float $seconds Average seconds.
     * @return cell
     */
    private static function time_cell(bool $known, string $text, float $seconds): cell {
        if (!$known) {
            return cell::nodata(export_header::nodata_text());
        }
        return cell::number($text, $seconds / 86400.0, duration::excel_format());
    }

    /**
     * One activity: reach as a real Excel percentage, time as a real Excel duration (the average
     * per student, as on screen), and the change coloured by its sign, never the heat scale.
     *
     * @param array $row compare_context() row.
     * @return cell[]
     */
    public static function row_cells(array $row): array {
        $beforereach = (int) ($row['beforereachpct'] ?? 0);
        $afterreach = (int) ($row['afterreachpct'] ?? 0);
        $beforeseconds = (float) ($row['beforeavgseconds'] ?? 0);
        $afterseconds = (float) ($row['afteravgseconds'] ?? 0);
        $direction = (string) ($row['deltadirection'] ?? 'none');
        $positive = self::DIRECTIONS[$direction] ?? null;
        $delta = (float) ($row['deltareachpp'] ?? 0);
        return [
            cell::text((string) ($row['sectionname'] ?? '')),
            cell::text((string) ($row['name'] ?? '')),
            cell::number(percent::format($beforereach), $beforereach / 100.0, percent::excel_format()),
            cell::number(percent::format($afterreach), $afterreach / 100.0, percent::excel_format()),
            cell::number((string) ($row['beforeviews'] ?? 0), (float) ($row['beforeviews'] ?? 0)),
            cell::number((string) ($row['afterviews'] ?? 0), (float) ($row['afterviews'] ?? 0)),
            self::time_cell(!empty($row['beforetimeknown']), (string) ($row['beforetime'] ?? ''), $beforeseconds),
            self::time_cell(!empty($row['aftertimeknown']), (string) ($row['aftertime'] ?? ''), $afterseconds),
            cell::delta((string) ($row['deltadisplay'] ?? ''), $delta, $positive),
        ];
    }

    /**
     * The empty-table text: "no data", the privacy notice, or null when there are rows.
     *
     * @param ?array $ctx Compare context, or null.
     * @param bool $noaccess Whether the viewer may see no group data.
     * @param array $rows Table rows.
     * @return ?string
     */
    private static function empty_text(?array $ctx, bool $noaccess, array $rows): ?string {
        if ($rows) {
            return null;
        }
        if (!$noaccess && $ctx !== null && !empty($ctx['suppressed'])) {
            return get_string('suppressedcohort', self::COMPONENT, config::min_cohort_size());
        }
        if (!$noaccess && $ctx !== null && !empty($ctx['emptynote'])) {
            return (string) $ctx['emptynote'];
        }
        return get_string('nodata', self::COMPONENT);
    }

    /**
     * Ascending order of two rows by their reach change.
     *
     * @param array $a Row.
     * @param array $b Row.
     * @return int
     */
    private static function delta_order(array $a, array $b): int {
        $first = (float) ($a['deltareachpp'] ?? 0);
        $second = (float) ($b['deltareachpp'] ?? 0);
        return $first <=> $second;
    }

    /**
     * Apply the delta sort server-side (a downloaded file has no script to do it).
     *
     * @param array $rows compare_context() rows.
     * @param string $cmpsort '', 'asc' or 'desc'.
     * @return array Sorted rows (unchanged order when $cmpsort is '').
     */
    private static function apply_cmpsort(array $rows, string $cmpsort): array {
        if ($cmpsort === '') {
            return $rows;
        }
        $sign = 1;
        if ($cmpsort !== 'asc') {
            $sign = -1;
        }
        usort($rows, fn(array $a, array $b): int => $sign * self::delta_order($a, $b));
        return $rows;
    }
}
