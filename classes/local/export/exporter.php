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
use local_datacurso_heatmap\local\names;
use local_datacurso_heatmap\local\report;
use local_datacurso_heatmap\local\snapshot_pending;
use local_datacurso_heatmap\local\tab_data;
use local_datacurso_heatmap\local\view_state;
use local_datacurso_heatmap\output\report_page;

/**
 * Turns the SAME state/data/shaping the page already uses into a neutral {@see document} (design:
 * "one parser, one loader, one shaper"). Reads {@see tab_data::load()} itself for calendar/compare/
 * findings (map stays inside {@see report_page::map_context()}) and feeds the raw result into
 * $reportpage's own public context method -- the exact SAME shaping the page's own template uses,
 * so a heat bucket/sort order/suppression rule can never drift between screen and file.
 *
 * NOTE (batch coordination): this class is coded against the design's own Interfaces section for
 * {@see view_state}/{@see tab_data}/{@see report_page}'s new public context methods, landed by a
 * parallel batch. Field names read from their returned arrays mirror {@see report_page}'s CURRENT
 * (pre-split) private helpers as closely as the design allows; a genuine shape mismatch surfaces as
 * an integration failure once that batch lands, not a silent wrong export.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class exporter {
    /** @var string Compact "no data" cell glyph (item 3): the full localized string is spelled out
     *  once in the legend instead, {@see self::legend_with_nodata()}. */
    private const NODATA_SYMBOL = '—';

    /**
     * Append a "— Sin datos" (localized) entry to a set of heat-level legend swatches, so the
     * compact {@see self::NODATA_SYMBOL} cell glyph is explained once per table (item 3/4).
     *
     * @param array $swatches Raw legend_swatches()-shaped entries.
     *      Shape: array{bucket: int, rangelabel: string}[].
     * @return array<int, array{level: int, text: string}>
     */
    private static function legend_with_nodata(array $swatches): array {
        $legend = array_map(
            fn(array $swatch): array => ['level' => (int) $swatch['bucket'], 'text' => (string) $swatch['rangelabel']],
            $swatches
        );
        if ($legend) {
            $legend[] = ['level' => 0, 'text' => self::NODATA_SYMBOL . ' ' . get_string('nodata', 'local_datacurso_heatmap')];
        }
        return $legend;
    }

    /**
     * The SAME raw metric value the page already computes, rescaled into
     * whatever unit Excel's own number format for that metric expects -- a percentage format
     * ('0%') multiplies the stored number by 100 for DISPLAY, so the cell itself must hold a
     * 0.0-1.0 FRACTION, never the already-0-100 percentage the page/PDF display text uses; a
     * duration format ('[h]:mm:ss') is Excel's own "fraction of a 24h day" convention, so raw
     * SECONDS must be divided by 86400. Every other metric (frustracion) keeps its own raw value
     * unchanged. PDF never reads {@see cell::$number} at all, so this only ever affects xlsx.
     *
     * @param string $metricname Metric name.
     * @param float $rawvalue The SAME raw value report_page::export_cm()/export_compare() computed.
     * @return float
     */
    private static function metric_excel_value(string $metricname, float $rawvalue): float {
        return match ($metricname) {
            'alcance', 'scroll' => $rawvalue / 100.0,
            'tiempo' => $rawvalue / 86400.0,
            default => $rawvalue,
        };
    }

    /**
     * The Excel number format code matching {@see self::metric_excel_value()}'s
     * own rescaling for that metric -- null leaves the writer's default (General) format, used for
     * a metric with no more specific unit (frustracion is already a small decimal average, one
     * decimal place is enough to read without a special format).
     *
     * @param string $metricname Metric name.
     * @return ?string
     */
    private static function metric_numformat(string $metricname): ?string {
        return match ($metricname) {
            'alcance', 'scroll' => '0%',
            'tiempo' => '[h]:mm:ss',
            'frustracion' => '0.0',
            default => null,
        };
    }

    /**
     * Build the neutral export document for one tab.
     *
     * @param view_state $state Parsed, normalized request state.
     * @param string $tab One of view_state::TABS.
     * @param report_page $reportpage The SAME report_page instance the page itself would build.
     * @param \renderer_base $output Renderer (map's chart-free context still takes one).
     * @return document
     * @throws snapshot_pending When the tab's data cannot be served yet (an adhoc build was queued).
     */
    public static function build(view_state $state, string $tab, report_page $reportpage, \renderer_base $output): document {
        return match ($tab) {
            'map' => self::build_map($state, $reportpage, $output),
            'calendar' => self::build_calendar($state, $reportpage),
            'compare' => self::build_compare($state, $reportpage),
            'findings' => self::build_findings($state, $reportpage),
            default => throw new \coding_exception('local_datacurso_heatmap: unknown export tab "' . $tab . '"'),
        };
    }

    /**
     * The shared header block (design: course, tab, period, compare, cohort, group, metric, sort,
     * freshness, generated, privacy floor).
     *
     * @param view_state $state Parsed request state.
     * @param string $tab Tab key.
     * @return array<int, array{label: string, value: string}>
     */
    private static function header_lines(view_state $state, string $tab): array {
        $course = $state->course();
        $tabinfo = $state->tab($tab);
        $dates = $tabinfo['dates'] ?? ['from' => '', 'to' => '', 'clamped' => false, 'maxdays' => 0];

        $lines = [
            ['label' => get_string('export:filter:course', 'local_datacurso_heatmap'), 'value' => names::course($course)],
            [
                'label' => get_string('export:filter:tab', 'local_datacurso_heatmap'),
                'value' => get_string('tab:' . $tab, 'local_datacurso_heatmap'),
            ],
        ];

        $period = ($dates['from'] ?? '') . ' → ' . ($dates['to'] ?? '');
        if (!empty($dates['clamped'])) {
            $period .= ' (' . get_string('period:rangeclamped', 'local_datacurso_heatmap', $dates['maxdays'] ?? 0) . ')';
        }
        // Item 6d: on the compare tab, a bare "Período" next to a bare "Comparado con" reads as
        // ambiguous ("compared with which one?") -- label each range explicitly as "Período A"
        // (the CURRENT range, $dates) / "Período B" (the compare-with range, $state->compare()),
        // the same A/B language the page's own compare KPI cards use.
        if ($tab === 'compare') {
            $lines[] = ['label' => get_string('export:compare:perioda', 'local_datacurso_heatmap'), 'value' => $period];
        } else {
            $lines[] = ['label' => get_string('export:filter:period', 'local_datacurso_heatmap'), 'value' => $period];
        }

        if ($tab === 'compare') {
            $compare = $state->compare();
            if (!empty($compare['submitted'])) {
                $comparerange = ($compare['from'] ?? '') . ' → ' . ($compare['to'] ?? '');
                $lines[] = ['label' => get_string('export:compare:periodb', 'local_datacurso_heatmap'), 'value' => $comparerange];
            }
        }

        if (!empty($tabinfo['cohort'])) {
            $lines[] = [
                'label' => get_string('export:filter:cohort', 'local_datacurso_heatmap'),
                'value' => get_string('cohort:' . $tabinfo['cohort'], 'local_datacurso_heatmap'),
            ];
        }

        $group = $tabinfo['group'] ?? ['groupid' => 0, 'groups' => []];
        $groupid = (int) ($group['groupid'] ?? 0);
        $groupname = ($groupid > 0 && isset($group['groups'][$groupid]))
            ? $group['groups'][$groupid]->name
            : get_string('cohort:all', 'local_datacurso_heatmap');
        $lines[] = ['label' => get_string('export:filter:group', 'local_datacurso_heatmap'), 'value' => $groupname];

        if ($tab === 'map') {
            $lines[] = [
                'label' => get_string('export:filter:metric', 'local_datacurso_heatmap'),
                'value' => get_string('metric:' . $state->metric(), 'local_datacurso_heatmap'),
            ];
        }
        if ($tab === 'compare' && $state->cmpsort() !== '') {
            $lines[] = [
                'label' => get_string('export:filter:sort', 'local_datacurso_heatmap'),
                'value' => get_string('export:sort:' . $state->cmpsort(), 'local_datacurso_heatmap'),
            ];
        }

        $lines[] = [
            'label' => get_string('export:filter:freshness', 'local_datacurso_heatmap'),
            'value' => report_page::freshness_text(),
        ];
        global $USER;
        $lines[] = [
            'label' => get_string('export:filter:generatedby', 'local_datacurso_heatmap'),
            'value' => fullname($USER),
        ];
        $lines[] = [
            'label' => get_string('export:filter:generated', 'local_datacurso_heatmap'),
            'value' => userdate(time()) . ' (' . \core_date::get_user_timezone_object()->getName() . ')',
        ];
        $lines[] = [
            'label' => get_string('export:filter:privacy', 'local_datacurso_heatmap'),
            'value' => (string) config::min_cohort_size(),
        ];

        // Student-consent change: the SAME teacher-facing exclusion note that
        // renders on screen, folded into the Filtros sheet -- null (nothing added) when the switch
        // is off or nobody is excluded, exactly like report_page::privacy_note()'s own callers.
        $consentnote = report_page::privacy_note($course->id, $groupid);
        if ($consentnote !== null) {
            $lines[] = ['label' => get_string('export:filter:consent', 'local_datacurso_heatmap'), 'value' => $consentnote['text']];
        }

        return $lines;
    }

    /**
     * Build a "Filtros" section from the document's own header lines.
     *
     * @param array $headerlines Header lines.
     *      Shape: array<int, array{label: string, value: string}>.
     * @return section
     */
    private static function filtros_section(array $headerlines): section {
        // No column-header row: this is a plain label/value list, not a table with headers (and
        // the design's own col:* string set has no "field"/"value" pair to name one with).
        $columns = [
            ['label' => '', 'width' => 22.0, 'weight' => 1.0],
            ['label' => '', 'width' => 40.0, 'weight' => 2.0],
        ];
        $rows = array_map(
            fn(array $line): array => [cell::text($line['label'], true), cell::text($line['value'])],
            $headerlines
        );
        return new section('filtros', get_string('export:sheet:filters', 'local_datacurso_heatmap'), $columns, $rows, 0);
    }

    /**
     * MAP tab: report_page::map_context() already fetches through report::matrix(), and
     * throws {@see snapshot_pending} the same way the page itself would (uncaught here).
     *
     * @param view_state $state Validated view state.
     * @param report_page $reportpage Report page renderable.
     * @param \renderer_base $output Renderer used to build the map context.
     */
    private static function build_map(view_state $state, report_page $reportpage, \renderer_base $output): document {
        $ctx = $reportpage->map_context($output, false);

        // Note: map_context() catches snapshot_pending itself (its own "Calculando..." state) and
        // returns `mappending` rather than throwing -- re-raise it here so request::handle() gets
        // the SAME "redirect to pending" contract every other tab already has.
        if (!empty($ctx['mappending'])) {
            throw new snapshot_pending(array_filter(explode(',', (string) ($ctx['mappending']['keys'] ?? ''))));
        }
        // After the data is read, so the data age names the prepared views this download used.
        $headerlines = self::header_lines($state, 'map');

        $metricoptions = array_map(
            fn($option) => is_array($option) ? $option['value'] : $option,
            $ctx['metricoptions'] ?? []
        );
        $current = $ctx['currentmetric'] ?? ($metricoptions[0] ?? 'alcance');
        $ordered = array_values(array_unique(array_merge([$current], $metricoptions)));

        $columns = [
            // Sección ~25, Actividad ~40 (was 26/32).
            ['label' => get_string('export:col:section', 'local_datacurso_heatmap'), 'width' => 25.0, 'weight' => 2.0],
            ['label' => get_string('export:col:activity', 'local_datacurso_heatmap'), 'width' => 40.0, 'weight' => 3.0],
        ];
        foreach ($ordered as $metricname) {
            $label = get_string('metric:' . $metricname, 'local_datacurso_heatmap');
            // The SELECTED metric is the only coloured column (its own column is already
            // FIRST after Actividad, {@see self::$ordered}'s own array_merge([$current], ...)) --
            // marking its header too, in words, never colour alone, means a teacher who prints the
            // page in grayscale (or a screen reader) still knows which column the single legend
            // describes.
            if ($metricname === $current) {
                $label = get_string('export:col:coloredmetric', 'local_datacurso_heatmap', $label);
            }
            $columns[] = ['label' => $label, 'width' => 14.0, 'weight' => 1.5];
        }

        $rows = [];
        $emptytext = null;
        if (!empty($ctx['suppressed'])) {
            $emptytext = get_string('suppressedcohort', 'local_datacurso_heatmap', config::min_cohort_size());
        } else {
            foreach (($ctx['sections'] ?? []) as $node) {
                array_push($rows, ...self::map_rows($node, $ordered, '', $current));
            }
            if (!empty($ctx['singlecm'])) {
                $rows[] = self::map_cm_row($ctx['singlecm'], $ordered, '', 0, $current);
            }
            if (!$rows) {
                $emptytext = get_string('nodata', 'local_datacurso_heatmap');
            }
        }

        $legend = self::legend_with_nodata($ctx['legendswatches'] ?? []);

        $mapsection = new section(
            'map',
            get_string('export:sheet:map', 'local_datacurso_heatmap'),
            $columns,
            $rows,
            1,
            [1, 2],
            $emptytext,
            false,
            $legend,
            0.0,
            (string) ($ctx['legendunit'] ?? '')
        );

        return new document(
            get_string('export:title', 'local_datacurso_heatmap'),
            $headerlines,
            [$mapsection, self::filtros_section($headerlines)]
        );
    }

    /**
     * One section (or subsection) of the map tree: a bold section-title row, followed by its own
     * cm rows and any nested subsections, recursively (design: "section rows bold indented").
     *
     * @param array $node One export_sections()-shaped node (section or cm).
     * @param string[] $metricnames Offered metric names, in column order.
     * @param string $sectionname The nearest ENCLOSING section's own name (blank at the top level).
     * @param string $currentmetric The teacher's own selected metric (item B: only this column
     *      gets a heat fill).
     * @return cell[][] Rows.
     */
    private static function map_rows(array $node, array $metricnames, string $sectionname, string $currentmetric): array {
        if (!empty($node['iscm'])) {
            return [self::map_cm_row($node, $metricnames, $sectionname, 1, $currentmetric)];
        }
        $name = (string) ($node['name'] ?? $node['sectionname'] ?? '');
        $rows = [array_merge(
            [cell::text($name, true), cell::text('', true)],
            array_fill(0, count($metricnames), cell::text(''))
        )];
        foreach (($node['children'] ?? []) as $child) {
            array_push($rows, ...self::map_rows($child, $metricnames, $name, $currentmetric));
        }
        return $rows;
    }

    /**
     * One activity row: section name, indented activity name, then one heat/nodata cell per
     * offered metric, in $metricnames order.
     *
     * @param array $cm One export_cm()-shaped cm entry (carries a `metrics` map keyed by name).
     * @param string[] $metricnames Offered metric names, in column order.
     * @param string $sectionname The nearest enclosing section's own name.
     * @param int $indent Visual indent depth for the activity name.
     * @param string $currentmetric The teacher's own selected metric (item B: only this column
     *      gets a heat fill -- the page and its single legend only ever describe ONE metric's
     *      colour scale at a time, {@see \local_datacurso_heatmap\output\report_page::legend_swatches()}).
     *      Every OTHER metric column still shows its real value/display text, just with no fill,
     *      never re-deriving or hiding the number itself.
     * @return cell[]
     */
    private static function map_cm_row(
        array $cm,
        array $metricnames,
        string $sectionname,
        int $indent,
        string $currentmetric,
    ): array {
        $row = [cell::text($sectionname), cell::text((string) ($cm['name'] ?? ''), false, $indent)];
        // Note: report_page::map_context() flattens `metrics` from an assoc map (keyed by metric name)
        // into a numeric LIST of `['name' => $name] + $entry` (server-rendered "current" triple
        // support, no-JS first paint) -- accept either shape here so a lookup by metric name never
        // silently misses regardless of which one $cm actually carries.
        $rawmetrics = $cm['metrics'] ?? [];
        $bymetric = [];
        foreach ($rawmetrics as $key => $entry) {
            $bymetric[is_string($key) ? $key : (string) ($entry['name'] ?? '')] = $entry;
        }
        foreach ($metricnames as $metricname) {
            $entry = $bymetric[$metricname] ?? null;
            if ($entry === null || !empty($entry['nodata'])) {
                // The full localized "Sin datos" string
                // truncates to an unreadable "No"/"Sin" inside a narrow heat cell -- a compact
                // "—" carries the SAME meaning (nodata=true keeps the distinct grey fill), with the
                // full word spelled out once in the legend instead ({@see self::legend_with_nodata()}).
                $row[] = cell::nodata(self::NODATA_SYMBOL);
                continue;
            }
            $display = (string) ($entry['display'] ?? $entry['value'] ?? '');
            $value = (float) ($entry['value'] ?? 0);
            // The number Excel actually stores/formats, never the raw 0-100 (or
            // seconds) value the display TEXT and heat-bucket maths already use unchanged.
            $excelvalue = self::metric_excel_value($metricname, $value);
            $numformat = self::metric_numformat($metricname);
            if ($metricname === $currentmetric) {
                $level = (int) ($entry['levelbucket'] ?? $entry['level'] ?? 1);
                $row[] = cell::heat($display, $excelvalue, $level, $numformat);
            } else {
                // Every metric column USED to get a heat fill, but the single legend only
                // ever describes the SELECTED metric's own colour scale -- a scroll-depth "80%"
                // painted the same deep orange as a reach "80%" reads as "this is bad" when it is
                // really just a raw number nobody asked to have coloured. Real value, no fill.
                $row[] = cell::number($display, $excelvalue, $numformat);
            }
        }
        return $row;
    }

    /**
     * CALENDAR tab: {@see tab_data::load()} supplies the raw grid/trend (calendar IS handled
     * by tab_data), fed into report_page::calendar_context() for the SAME shaping the page uses;
     * the Tendencia sheet is built directly from the raw trend days (never from a rendered chart).
     *
     * @param view_state $state Validated view state.
     * @param report_page $reportpage Report page renderable.
     */
    private static function build_calendar(view_state $state, report_page $reportpage): document {
        ['raw' => $raw, 'pending' => $pending, 'noaccess' => $noaccess] = tab_data::load($state, 'calendar', time());
        if ($pending !== null) {
            throw new snapshot_pending((array) ($pending['keys'] ?? ['calgrid']));
        }
        // After the data is read, so the data age names the prepared views this download used.
        $headerlines = self::header_lines($state, 'calendar');

        $rawgrid = $raw['grid'] ?? null;
        $rawtrend = $raw['trend'] ?? null;
        $ctx = $reportpage->calendar_context($rawgrid, $rawtrend, '');

        $columns = [['label' => get_string('export:col:day', 'local_datacurso_heatmap'), 'width' => 14.0, 'weight' => 25.0]];
        foreach (($ctx['hours'] ?? []) as $hour) {
            $columns[] = ['label' => (string) $hour['hour'], 'width' => 5.0, 'weight' => 10.5];
        }

        $rows = [];
        $emptytext = null;
        if ($noaccess || !empty($ctx['suppressed']) || empty($ctx['available'])) {
            $emptytext = !empty($ctx['suppressed'])
                ? get_string('calendar:suppressed', 'local_datacurso_heatmap', config::min_cohort_size())
                : get_string('calendar:unavailable', 'local_datacurso_heatmap');
        } else {
            foreach (($ctx['rows'] ?? []) as $daterow) {
                $rowcells = [cell::text((string) $daterow['dayname'])];
                foreach ($daterow['cells'] as $cellinfo) {
                    if (!empty($cellinfo['nodata'])) {
                        $rowcells[] = cell::nodata(self::NODATA_SYMBOL);
                    } else {
                        $count = (float) preg_replace('/\D+/', '', (string) $cellinfo['display']) ?: 0.0;
                        $rowcells[] = cell::heat((string) $cellinfo['display'], $count, (int) $cellinfo['bucket']);
                    }
                }
                $rows[] = $rowcells;
            }
        }

        $legend = self::legend_with_nodata($ctx['legendswatches'] ?? []);
        $calendarsection = new section(
            'calendar',
            get_string('export:sheet:calendar', 'local_datacurso_heatmap'),
            $columns,
            $rows,
            1,
            [1, 1],
            $emptytext,
            false,
            $legend,
            4.6,
            (string) ($ctx['legendunit'] ?? get_string('unitlabel:calendar:date', 'local_datacurso_heatmap'))
        );

        $trendsection = self::trend_section($rawtrend);

        return new document(
            get_string('export:title', 'local_datacurso_heatmap'),
            $headerlines,
            [$calendarsection, $trendsection, self::filtros_section($headerlines)]
        );
    }

    /**
     * The "Tendencia" section, built straight from calendar::daily_trend()'s own raw days (never
     * from a rendered chart -- there is no chart in a spreadsheet/PDF table).
     *
     * @param ?array $rawtrend Raw trend result, or null when not computed at all.
     * @return section
     */
    private static function trend_section(?array $rawtrend): section {
        $columns = [
            ['label' => get_string('export:col:date', 'local_datacurso_heatmap'), 'width' => 14.0, 'weight' => 1.0],
            ['label' => get_string('export:col:activestudents', 'local_datacurso_heatmap'), 'width' => 16.0, 'weight' => 1.0],
        ];
        if ($rawtrend === null || empty($rawtrend['available'])) {
            return new section(
                'trend',
                get_string('export:sheet:trend', 'local_datacurso_heatmap'),
                $columns,
                [],
                1,
                null,
                get_string('nodata', 'local_datacurso_heatmap')
            );
        }
        if (!empty($rawtrend['suppressed'])) {
            return new section(
                'trend',
                get_string('export:sheet:trend', 'local_datacurso_heatmap'),
                $columns,
                [],
                1,
                null,
                get_string('calendar:suppressed', 'local_datacurso_heatmap', config::min_cohort_size())
            );
        }
        $rows = array_map(
            fn(array $day): array => [
                cell::text((string) $day['date']),
                cell::number((string) $day['count'], (float) $day['count']),
            ],
            $rawtrend['days'] ?? []
        );
        return new section('trend', get_string('export:sheet:trend', 'local_datacurso_heatmap'), $columns, $rows);
    }

    /**
     * COMPARE tab: raw before/after comes from {@see tab_data::load()}, shaped by
     * report_page::compare_context() -- rows already in the SAME order view_state::cmpsort()
     * would have the client sort them in (client-only sort is applied server-side here, since a
     * downloaded file has no JS to do it).
     *
     * @param view_state $state Validated view state.
     * @param report_page $reportpage Report page renderable.
     */
    private static function build_compare(view_state $state, report_page $reportpage): document {
        ['raw' => $raw, 'pending' => $pending, 'noaccess' => $noaccess] = tab_data::load($state, 'compare', time());
        if ($pending !== null) {
            throw new snapshot_pending((array) ($pending['keys'] ?? ['compare']));
        }
        // After the data is read, so the data age names the prepared views this download used.
        $headerlines = self::header_lines($state, 'compare');

        $rawcompare = $raw['compare'] ?? null;
        $ctx = $rawcompare !== null ? $reportpage->compare_context($rawcompare) : null;

        $columns = [
            // Sección ~25, Actividad ~40; reach columns are a metric like the map's
            // own, so the same ~14 width.
            ['label' => get_string('export:col:section', 'local_datacurso_heatmap'), 'width' => 25.0, 'weight' => 2.0],
            ['label' => get_string('export:col:activity', 'local_datacurso_heatmap'), 'width' => 40.0, 'weight' => 2.6],
            ['label' => get_string('export:col:reachbefore', 'local_datacurso_heatmap'), 'width' => 14.0, 'weight' => 1.2],
            ['label' => get_string('export:col:reachafter', 'local_datacurso_heatmap'), 'width' => 14.0, 'weight' => 1.2],
            ['label' => get_string('export:col:viewsbefore', 'local_datacurso_heatmap'), 'width' => 12.0, 'weight' => 1.2],
            ['label' => get_string('export:col:viewsafter', 'local_datacurso_heatmap'), 'width' => 12.0, 'weight' => 1.2],
            ['label' => get_string('export:col:timebefore', 'local_datacurso_heatmap'), 'width' => 14.0, 'weight' => 1.4],
            ['label' => get_string('export:col:timeafter', 'local_datacurso_heatmap'), 'width' => 14.0, 'weight' => 1.4],
            ['label' => get_string('export:col:delta', 'local_datacurso_heatmap'), 'width' => 30.0, 'weight' => 2.4],
        ];

        $rows = [];
        $emptytext = null;
        if ($noaccess || $ctx === null) {
            $emptytext = get_string('nodata', 'local_datacurso_heatmap');
        } else if (!empty($ctx['suppressed'])) {
            $emptytext = get_string('suppressedcohort', 'local_datacurso_heatmap', config::min_cohort_size());
        } else {
            $sorted = self::apply_cmpsort($ctx['rows'] ?? [], $state->cmpsort());
            foreach ($sorted as $row) {
                $delta = (float) ($row['deltareachpp'] ?? 0);
                $beforereach = (int) ($row['beforereachpct'] ?? 0);
                $afterreach = (int) ($row['afterreachpct'] ?? 0);
                // Reach as a REAL Excel percentage (0.0-1.0 stored, '0%'
                // formatted) and time as a REAL Excel duration (raw seconds / 86400, '[h]:mm:ss'
                // formatted) -- the display TEXT stays the same human string either way.
                // The same average per student the page shows, never the period total.
                $beforeseconds = (float) ($row['beforeavgseconds'] ?? 0);
                $afterseconds = (float) ($row['afteravgseconds'] ?? 0);
                // Item 6b: colour is SIGNED (up/down), never the heat palette -- a 0pp delta reads
                // as neutral, never as "good" the way a heat bucket 1 (dark green) would.
                $direction = $row['deltadirection'] ?? 'none';
                $positive = $direction === 'up' ? true : ($direction === 'down' ? false : null);
                $rows[] = [
                    cell::text((string) ($row['sectionname'] ?? '')),
                    cell::text((string) ($row['name'] ?? '')),
                    cell::number($beforereach . '%', $beforereach / 100.0, '0%'),
                    cell::number($afterreach . '%', $afterreach / 100.0, '0%'),
                    cell::number((string) ($row['beforeviews'] ?? 0), (float) ($row['beforeviews'] ?? 0)),
                    cell::number((string) ($row['afterviews'] ?? 0), (float) ($row['afterviews'] ?? 0)),
                    cell::number((string) ($row['beforeseconds'] ?? ''), $beforeseconds / 86400.0, '[h]:mm:ss'),
                    cell::number((string) ($row['afterseconds'] ?? ''), $afterseconds / 86400.0, '[h]:mm:ss'),
                    cell::delta((string) ($row['deltadisplay'] ?? ''), $delta, $positive),
                ];
            }
            if (!$rows) {
                $emptytext = get_string('nodata', 'local_datacurso_heatmap');
            }
        }

        $sections = [];
        // Item 6c: the page's own KPI summary block (avg reach before/after + delta, avg time),
        // rendered as its own small section right above the results table.
        if ($ctx !== null && !$noaccess && empty($ctx['suppressed']) && $rows) {
            $sections[] = self::compare_kpi_section($ctx['kpi'] ?? []);
        }
        $sections[] = new section(
            'compare',
            get_string('export:sheet:compare', 'local_datacurso_heatmap'),
            $columns,
            $rows,
            1,
            [1, 3],
            $emptytext
        );
        $sections[] = self::filtros_section($headerlines);

        // The compare table leads the single Excel sheet; its KPI summary goes below it.
        return new document(get_string('export:title', 'local_datacurso_heatmap'), $headerlines, $sections, '', 'compare');
    }

    /**
     * The compare tab's KPI summary block (item 6c): avg reach before/after + delta, avg time --
     * the SAME numbers {@see \local_datacurso_heatmap\output\report_page::export_compare()}'s own
     * `kpi` sub-array already carries for the on-screen KPI cards (templates/compare.mustache).
     *
     * @param array $kpi export_compare()'s own `kpi` array.
     * @return section
     */
    private static function compare_kpi_section(array $kpi): section {
        $columns = [
            ['label' => '', 'width' => 30.0, 'weight' => 1.0],
            ['label' => '', 'width' => 20.0, 'weight' => 1.0],
        ];
        $change = $kpi['avgreachchange'] ?? [];
        $direction = $change['deltadirection'] ?? 'none';
        $rows = [
            [
                cell::text(get_string('compare:kpi:avgreach', 'local_datacurso_heatmap'), true),
                cell::delta(
                    (string) ($change['deltadisplay'] ?? ''),
                    (float) (($kpi['avgreachafter'] ?? 0) - ($kpi['avgreachbefore'] ?? 0)),
                    $direction === 'up' ? true : ($direction === 'down' ? false : null)
                ),
            ],
            [
                cell::text(get_string('compare:kpi:avgtime', 'local_datacurso_heatmap'), true),
                cell::text(($kpi['avgtimebefore'] ?? '') . ' → ' . ($kpi['avgtimeafter'] ?? '')),
            ],
            [
                cell::text(get_string('compare:kpi:bigdrops', 'local_datacurso_heatmap'), true),
                cell::number((string) ($kpi['bigdropcount'] ?? 0), (float) ($kpi['bigdropcount'] ?? 0)),
            ],
        ];
        return new section('comparekpi', get_string('export:sheet:comparekpi', 'local_datacurso_heatmap'), $columns, $rows, 0);
    }

    /**
     * Resolve a finding's raw internal code (severity or type) to its own localized label, falling
     * back to the raw code itself if a future rule/severity is ever added without a matching
     * string (never a fatal error, D-never-fatal-degradation).
     *
     * @param string $prefix Lang string key prefix ('finding:severity:' or 'finding:type:').
     * @param string $code Raw code (e.g. 'info', 'coldactivity').
     * @return string
     */
    private static function finding_label(string $prefix, string $code): string {
        if ($code === '') {
            return '';
        }
        $key = $prefix . $code;
        return get_string_manager()->string_exists($key, 'local_datacurso_heatmap')
            ? get_string($key, 'local_datacurso_heatmap')
            : $code;
    }

    /**
     * Capitalize the first character of a string (item D: the causes column is its OWN standalone
     * cell here, never a continuation of a "Possible causes:" lead-in the way
     * templates/findings.mustache's `<summary>` reads on-screen, so a lowercase-first-letter cause
     * phrase would read as a stray, mid-sentence fragment).
     *
     * @param string $text Text to capitalize.
     * @return string
     */
    private static function capitalize_first(string $text): string {
        return $text === '' ? '' : \core_text::strtoupper(\core_text::substr($text, 0, 1)) . \core_text::substr($text, 1);
    }

    /**
     * Apply the client-only delta sort server-side (design: a downloaded file has no JS to do it).
     *
     * @param array $rows compare_context() rows.
     * @param string $cmpsort '', 'asc' or 'desc'.
     * @return array Sorted rows (unchanged order when $cmpsort is '').
     */
    private static function apply_cmpsort(array $rows, string $cmpsort): array {
        if ($cmpsort === '') {
            return $rows;
        }
        usort($rows, function (array $a, array $b) use ($cmpsort): int {
            $delta = ((float) ($a['deltareachpp'] ?? 0)) <=> ((float) ($b['deltareachpp'] ?? 0));
            return $cmpsort === 'asc' ? $delta : -$delta;
        });
        return $rows;
    }

    /**
     * FINDINGS tab: raw findings + trend from {@see tab_data::load()} (the before/after
     * trend's own pending state surfaces HERE, since its cards render on this tab), shaped by
     * report_page::findings_context() into the SAME severity-grouped order the page shows.
     *
     * @param view_state $state Validated view state.
     * @param report_page $reportpage Report page renderable.
     */
    private static function build_findings(view_state $state, report_page $reportpage): document {
        ['raw' => $raw, 'pending' => $pending, 'noaccess' => $noaccess] = tab_data::load($state, 'findings', time());
        if ($pending !== null) {
            throw new snapshot_pending((array) ($pending['keys'] ?? ['findings']));
        }
        // After the data is read, so the data age names the prepared views this download used.
        $headerlines = self::header_lines($state, 'findings');

        $modinfo = get_fast_modinfo($state->course());
        $ctx = $reportpage->findings_context($raw['findings'] ?? [], $raw['trend'] ?? [], $modinfo);

        $columns = [
            ['label' => get_string('export:col:severity', 'local_datacurso_heatmap'), 'width' => 14.0, 'weight' => 1.2],
            ['label' => get_string('export:col:type', 'local_datacurso_heatmap'), 'width' => 18.0, 'weight' => 1.4],
            // Actividad ~40 (was 28); Hallazgo ~60 WITH wrap (was 50, no wrap --
            // a 60-char-wide column of unwrapped prose just runs off the edge of the sheet).
            ['label' => get_string('export:col:activity', 'local_datacurso_heatmap'), 'width' => 40.0, 'weight' => 2.2],
            [
                'label' => get_string('export:col:finding', 'local_datacurso_heatmap'),
                'width' => 60.0,
                'weight' => 3.5,
                'wrap' => true,
            ],
            ['label' => get_string('export:col:causes', 'local_datacurso_heatmap'), 'width' => 30.0, 'weight' => 2.2],
        ];

        $rows = [];
        $emptytext = null;
        if ($noaccess) {
            $emptytext = get_string('nodata', 'local_datacurso_heatmap');
        } else {
            $groups = $ctx['findingsgroups'] ?? [];
            foreach ($groups as $group) {
                $rows[] = [
                    cell::text((string) ($group['heading'] ?? ''), true),
                    cell::text('', true), cell::text('', true), cell::text('', true), cell::text('', true),
                ];
                foreach (($group['findings'] ?? []) as $finding) {
                    $rows[] = [
                        // The page's own localized labels (finding:severity:*, the same
                        // strings templates/findings.mustache's ishigh/iswarn/isinfo select; and a
                        // new finding:type:* set, since the page itself never shows `type` as
                        // user-facing text at all, only as a machine `data-type` attribute) --
                        // never the raw internal code ("info", "coldactivity").
                        cell::text(self::finding_label('finding:severity:', (string) ($finding['severity'] ?? ''))),
                        cell::text(self::finding_label('finding:type:', (string) ($finding['type'] ?? ''))),
                        cell::text((string) ($finding['name'] ?? '')),
                        cell::text((string) ($finding['text'] ?? '')),
                        cell::text(self::capitalize_first(implode('; ', $finding['causes'] ?? []))),
                    ];
                }
            }
            if (!$rows) {
                // The page's own empty state (`finding:empty`, templates/findings.mustache),
                // never the generic "nodata" (which is the map/calendar tab's own wording).
                $emptytext = get_string('finding:empty', 'local_datacurso_heatmap');
            }
        }

        $findingssection = new section(
            'findings',
            get_string('export:sheet:findings', 'local_datacurso_heatmap'),
            $columns,
            $rows,
            1,
            null,
            $emptytext
        );

        return new document(
            get_string('export:title', 'local_datacurso_heatmap'),
            $headerlines,
            [$findingssection, self::filtros_section($headerlines)]
        );
    }
}
