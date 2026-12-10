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
use local_datacurso_heatmap\local\view_state;
use local_datacurso_heatmap\output\report_page;

/**
 * The course map tab's download: one row per section and activity, one column per metric, only
 * the selected metric coloured; its story tells the same figures.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class map_export {
    /** @var array<string, float> Divisor that turns a metric's raw value into Excel's unit. */
    private const EXCEL_DIVISORS = ['alcance' => 100.0, 'scroll' => 100.0, 'tiempo' => 86400.0];

    /** @var array<string, string> Excel number format of each metric. */
    private const NUMFORMATS = ['alcance' => '0%', 'scroll' => '0%', 'tiempo' => '[h]:mm:ss', 'frustracion' => '0.0'];

    /**
     * Build the document. map_context() fetches through report::matrix(); its own "Calculando…"
     * state is raised again as {@see snapshot_pending}, the contract every other tab has.
     *
     * @param view_state $state Validated view state.
     * @param report_page $reportpage Report page renderable.
     * @param \renderer_base $output Renderer used to build the map context.
     * @return document
     * @throws snapshot_pending When the map cannot be served yet.
     */
    public static function build(view_state $state, report_page $reportpage, \renderer_base $output): document {
        $ctx = $reportpage->map_context($output, false);
        if (!empty($ctx['mappending'])) {
            $keys = explode(',', (string) ($ctx['mappending']['keys'] ?? ''));
            throw new snapshot_pending(array_filter($keys));
        }
        // After the data is read, so the data age names the prepared views this download used.
        $headerlines = export_header::lines($state, 'map');
        $current = self::current_metric($ctx);
        $options = $ctx['metricoptions'] ?? [];
        $metricoptions = array_map([self::class, 'option_value'], $options);
        $ordered = array_values(array_unique(array_merge([$current], $metricoptions)));

        $mapsection = new section(
            'map',
            get_string('export:sheet:map', 'local_datacurso_heatmap'),
            self::columns($ordered, $current),
            self::rows($ctx, $ordered, $current),
            1,
            [1, 2],
            self::empty_text($ctx),
            false,
            export_header::legend_with_nodata($ctx['legendswatches'] ?? []),
            0.0,
            (string) ($ctx['legendunit'] ?? '')
        );
        $sections = [$mapsection, export_header::filtros_section($headerlines)];
        $title = get_string('export:title', 'local_datacurso_heatmap');
        return new document($title, $headerlines, $sections, '', '', false, tab_story::map($ctx));
    }

    /**
     * A metric option's name, whether the option is a name or a {value, label} entry.
     *
     * @param string|array $option Metric option.
     * @return string
     */
    private static function option_value(string|array $option): string {
        if (is_array($option)) {
            return (string) $option['value'];
        }
        return $option;
    }

    /**
     * The metric the teacher selected (the first offered one when none).
     *
     * @param array $ctx Map context.
     * @return string
     */
    private static function current_metric(array $ctx): string {
        if (!empty($ctx['currentmetric'])) {
            return (string) $ctx['currentmetric'];
        }
        $first = $ctx['metricoptions'][0] ?? 'alcance';
        return self::option_value($first);
    }

    /**
     * Section and activity columns (wrapping, for long names), then one column per metric; the
     * coloured one says so in words.
     *
     * @param string[] $ordered Metric names, the selected one first.
     * @param string $current Selected metric.
     * @return array
     */
    private static function columns(array $ordered, string $current): array {
        $columns = [
            [
                'label' => get_string('export:col:section', 'local_datacurso_heatmap'),
                'width' => 25.0,
                'weight' => 2.0,
                'wrap' => true,
            ],
            [
                'label' => get_string('export:col:activity', 'local_datacurso_heatmap'),
                'width' => 40.0,
                'weight' => 3.0,
                'wrap' => true,
            ],
        ];
        foreach ($ordered as $metricname) {
            $label = get_string('metric:' . $metricname, 'local_datacurso_heatmap');
            if ($metricname === $current) {
                $label = get_string('export:col:coloredmetric', 'local_datacurso_heatmap', $label);
            }
            $columns[] = ['label' => $label, 'width' => 14.0, 'weight' => 1.5];
        }
        return $columns;
    }

    /**
     * The table rows (none when the group is below the privacy minimum).
     *
     * @param array $ctx Map context.
     * @param string[] $ordered Metric names in column order.
     * @param string $current Selected metric.
     * @return cell[][]
     */
    private static function rows(array $ctx, array $ordered, string $current): array {
        if (!empty($ctx['suppressed'])) {
            return [];
        }
        $rows = [];
        foreach (($ctx['sections'] ?? []) as $node) {
            array_push($rows, ...self::node_rows($node, $ordered, '', $current));
        }
        if (!empty($ctx['singlecm'])) {
            $rows[] = self::cm_row($ctx['singlecm'], $ordered, '', 0, $current);
        }
        return $rows;
    }

    /**
     * The empty-table text: the privacy notice, "no data", or null when there are rows.
     *
     * @param array $ctx Map context.
     * @return ?string
     */
    private static function empty_text(array $ctx): ?string {
        if (!empty($ctx['suppressed'])) {
            return get_string('suppressedcohort', 'local_datacurso_heatmap', config::min_cohort_size());
        }
        if (!empty($ctx['nostudentstext'])) {
            return (string) $ctx['nostudentstext'];
        }
        if (!empty($ctx['sections']) || !empty($ctx['singlecm'])) {
            return null;
        }
        return get_string('nodata', 'local_datacurso_heatmap');
    }

    /**
     * One section (or subsection): its activities and subsections, flat. No title row: each
     * activity names its section in column A, so the table sorts and filters by section.
     *
     * @param array $node One exported section or activity.
     * @param string[] $metricnames Metric names in column order.
     * @param string $sectionname The enclosing section's name ('' at the top level).
     * @param string $currentmetric Selected metric.
     * @return cell[][]
     */
    private static function node_rows(array $node, array $metricnames, string $sectionname, string $currentmetric): array {
        if (!empty($node['iscm'])) {
            return [self::cm_row($node, $metricnames, $sectionname, 0, $currentmetric)];
        }
        $name = (string) ($node['name'] ?? $node['sectionname'] ?? '');
        $rows = [];
        foreach (($node['children'] ?? []) as $child) {
            array_push($rows, ...self::node_rows($child, $metricnames, $name, $currentmetric));
        }
        return $rows;
    }

    /**
     * One activity row: section, name, then one cell per metric. Only the selected
     * metric gets a heat fill; the others show their real value without colour.
     *
     * @param array $cm One exported activity (its `metrics` keyed by name or a named list).
     * @param string[] $metricnames Metric names in column order.
     * @param string $sectionname The enclosing section's name.
     * @param int $indent Indent depth of the activity name.
     * @param string $currentmetric Selected metric.
     * @return cell[]
     */
    private static function cm_row(array $cm, array $metricnames, string $sectionname, int $indent, string $currentmetric): array {
        $row = [cell::text($sectionname), cell::text((string) ($cm['name'] ?? ''), false, $indent)];
        $bymetric = self::metrics_by_name($cm['metrics'] ?? []);
        foreach ($metricnames as $metricname) {
            $row[] = self::metric_cell($bymetric[$metricname] ?? null, $metricname, $metricname === $currentmetric);
        }
        return $row;
    }

    /**
     * An activity's metric entries keyed by metric name, whatever shape they came in.
     *
     * @param array $rawmetrics Metrics keyed by name, or a list of entries carrying `name`.
     * @return array<string, array>
     */
    private static function metrics_by_name(array $rawmetrics): array {
        $bymetric = [];
        foreach ($rawmetrics as $key => $entry) {
            $name = $key;
            if (!is_string($key)) {
                $name = (string) ($entry['name'] ?? '');
            }
            $bymetric[$name] = $entry;
        }
        return $bymetric;
    }

    /**
     * One metric cell: "No data" without data, a heat cell for the selected metric, a plain number
     * otherwise; Excel stores the value in its own unit (a fraction for %, days for durations).
     *
     * @param ?array $entry Metric entry, or null.
     * @param string $metricname Metric name.
     * @param bool $coloured Whether this is the selected metric.
     * @return cell
     */
    private static function metric_cell(?array $entry, string $metricname, bool $coloured): cell {
        if ($entry === null || !empty($entry['nodata'])) {
            return cell::nodata(export_header::nodata_text());
        }
        $display = (string) ($entry['display'] ?? $entry['value'] ?? '');
        $divisor = self::EXCEL_DIVISORS[$metricname] ?? 1.0;
        $value = (float) ($entry['value'] ?? 0);
        if ($metricname === 'tiempo') {
            // Whole seconds, like the page shows: never a fraction of a second in the duration.
            $value = round($value);
        }
        $excelvalue = $value / $divisor;
        $numformat = self::NUMFORMATS[$metricname] ?? null;
        if (!$coloured) {
            return cell::number($display, $excelvalue, $numformat);
        }
        $level = (int) ($entry['levelbucket'] ?? $entry['level'] ?? 1);
        return cell::heat($display, $excelvalue, $level, $numformat);
    }
}
