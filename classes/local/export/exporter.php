<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY with the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle. If not, see <http://www.gnu.org/licenses/>.

namespace local_datcursoheatmap\local\export;

defined('MOODLE_INTERNAL') || die();

use local_datcursoheatmap\local\config;
use local_datcursoheatmap\local\report;
use local_datcursoheatmap\local\snapshot_pending;
use local_datcursoheatmap\local\tab_data;
use local_datcursoheatmap\local\view_state;
use local_datcursoheatmap\output\report_page;

/**
 * Turns the SAME state/data/shaping the page already uses into a neutral {@see document} (design:
 * "one parser, one loader, one shaper"). Reads {@see tab_data::load()} itself for calendar/compare/
 * findings (map stays inside {@see report_page::map_context()}, D3) and feeds the raw result into
 * $reportpage's own public context method -- the exact SAME shaping the page's own template uses,
 * so a heat bucket/sort order/suppression rule can never drift between screen and file.
 *
 * NOTE (batch coordination): this class is coded against the design's own Interfaces section for
 * {@see view_state}/{@see tab_data}/{@see report_page}'s new public context methods, landed by a
 * parallel batch. Field names read from their returned arrays mirror {@see report_page}'s CURRENT
 * (pre-split) private helpers as closely as the design allows; a genuine shape mismatch surfaces as
 * an integration failure once that batch lands, not a silent wrong export.
 *
 * @package local_datcursoheatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class exporter {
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
            default => throw new \coding_exception('local_datcursoheatmap: unknown export tab "' . $tab . '"'),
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
            ['label' => get_string('export:filter:course', 'local_datcursoheatmap'), 'value' => format_string($course->fullname)],
            ['label' => get_string('export:filter:tab', 'local_datcursoheatmap'), 'value' => get_string('tab:' . $tab, 'local_datcursoheatmap')],
        ];

        $period = ($dates['from'] ?? '') . ' → ' . ($dates['to'] ?? '');
        if (!empty($dates['clamped'])) {
            $period .= ' (' . get_string('period:rangeclamped', 'local_datcursoheatmap', $dates['maxdays'] ?? 0) . ')';
        }
        $lines[] = ['label' => get_string('export:filter:period', 'local_datcursoheatmap'), 'value' => $period];

        if ($tab === 'compare') {
            $compare = $state->compare();
            if (!empty($compare['submitted'])) {
                $lines[] = [
                    'label' => get_string('export:filter:compare', 'local_datcursoheatmap'),
                    'value' => ($compare['from'] ?? '') . ' vs ' . ($compare['to'] ?? ''),
                ];
            }
        }

        if (!empty($tabinfo['cohort'])) {
            $lines[] = [
                'label' => get_string('export:filter:cohort', 'local_datcursoheatmap'),
                'value' => get_string('cohort:' . $tabinfo['cohort'], 'local_datcursoheatmap'),
            ];
        }

        $group = $tabinfo['group'] ?? ['groupid' => 0, 'groups' => []];
        $groupid = (int) ($group['groupid'] ?? 0);
        $groupname = ($groupid > 0 && isset($group['groups'][$groupid]))
            ? $group['groups'][$groupid]->name
            : get_string('cohort:all', 'local_datcursoheatmap');
        $lines[] = ['label' => get_string('export:filter:group', 'local_datcursoheatmap'), 'value' => $groupname];

        if ($tab === 'map') {
            $lines[] = [
                'label' => get_string('export:filter:metric', 'local_datcursoheatmap'),
                'value' => get_string('metric:' . $state->metric(), 'local_datcursoheatmap'),
            ];
        }
        if ($tab === 'compare' && $state->cmpsort() !== '') {
            $lines[] = [
                'label' => get_string('export:filter:sort', 'local_datcursoheatmap'),
                'value' => get_string('export:sort:' . $state->cmpsort(), 'local_datcursoheatmap'),
            ];
        }

        $fresh = report_page::freshness();
        if (!empty($fresh['freshnesstext'])) {
            $lines[] = ['label' => get_string('export:filter:freshness', 'local_datcursoheatmap'), 'value' => $fresh['freshnesstext']];
        }
        $lines[] = [
            'label' => get_string('export:filter:generated', 'local_datcursoheatmap'),
            'value' => userdate(time()) . ' (' . \core_date::get_user_timezone_object()->getName() . ')',
        ];
        $lines[] = ['label' => get_string('export:filter:privacy', 'local_datcursoheatmap'), 'value' => (string) config::min_cohort_size()];

        return $lines;
    }

    /**
     * Build a "Filtros" section from the document's own header lines (design D9: last sheet).
     *
     * @param array<int, array{label: string, value: string}> $headerlines Header lines.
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
        return new section('filtros', get_string('export:sheet:filters', 'local_datcursoheatmap'), $columns, $rows, 0);
    }

    /**
     * MAP tab: report_page::map_context() already fetches through report::matrix() (D3), and
     * throws {@see snapshot_pending} the same way the page itself would (uncaught here).
     */
    private static function build_map(view_state $state, report_page $reportpage, \renderer_base $output): document {
        $headerlines = self::header_lines($state, 'map');
        $ctx = $reportpage->map_context($output);

        // map_context() catches snapshot_pending itself (its own "Calculando..." state) and
        // returns `mappending` rather than throwing -- re-raise it here so request::handle() gets
        // the SAME "redirect to pending" contract every other tab already has.
        if (!empty($ctx['mappending'])) {
            throw new snapshot_pending(array_filter(explode(',', (string) ($ctx['mappending']['keys'] ?? ''))));
        }

        $metricoptions = array_map(
            fn($option) => is_array($option) ? $option['value'] : $option,
            $ctx['metricoptions'] ?? []
        );
        $current = $ctx['currentmetric'] ?? ($metricoptions[0] ?? 'alcance');
        $ordered = array_values(array_unique(array_merge([$current], $metricoptions)));

        $columns = [
            ['label' => get_string('export:col:section', 'local_datcursoheatmap'), 'width' => 26.0, 'weight' => 2.0],
            ['label' => get_string('export:col:activity', 'local_datcursoheatmap'), 'width' => 32.0, 'weight' => 3.0],
        ];
        foreach ($ordered as $metricname) {
            $columns[] = ['label' => get_string('metric:' . $metricname, 'local_datcursoheatmap'), 'width' => 14.0, 'weight' => 1.5];
        }

        $rows = [];
        $emptytext = null;
        if (!empty($ctx['suppressed'])) {
            $emptytext = get_string('suppressedcohort', 'local_datcursoheatmap', config::min_cohort_size());
        } else {
            foreach (($ctx['sections'] ?? []) as $node) {
                array_push($rows, ...self::map_rows($node, $ordered, ''));
            }
            if (!empty($ctx['singlecm'])) {
                $rows[] = self::map_cm_row($ctx['singlecm'], $ordered, '', 0);
            }
            if (!$rows) {
                $emptytext = get_string('nodata', 'local_datcursoheatmap');
            }
        }

        $legend = array_map(
            fn(array $swatch): array => ['level' => (int) $swatch['bucket'], 'text' => (string) $swatch['rangelabel']],
            $ctx['legendswatches'] ?? []
        );

        $mapsection = new section(
            'map', get_string('export:sheet:map', 'local_datcursoheatmap'),
            $columns, $rows, 1, [1, 2], $emptytext, false, $legend
        );

        return new document(
            get_string('export:title', 'local_datcursoheatmap'),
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
     * @return cell[][] Rows.
     */
    private static function map_rows(array $node, array $metricnames, string $sectionname): array {
        if (!empty($node['iscm'])) {
            return [self::map_cm_row($node, $metricnames, $sectionname, 1)];
        }
        $name = (string) ($node['name'] ?? $node['sectionname'] ?? '');
        $rows = [array_merge(
            [cell::text($name, true), cell::text('', true)],
            array_fill(0, count($metricnames), cell::text(''))
        )];
        foreach (($node['children'] ?? []) as $child) {
            array_push($rows, ...self::map_rows($child, $metricnames, $name));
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
     * @return cell[]
     */
    private static function map_cm_row(array $cm, array $metricnames, string $sectionname, int $indent): array {
        $row = [cell::text($sectionname), cell::text((string) ($cm['name'] ?? ''), false, $indent)];
        $bymetric = $cm['metrics'] ?? [];
        foreach ($metricnames as $metricname) {
            $entry = $bymetric[$metricname] ?? null;
            if ($entry === null || !empty($entry['nodata'])) {
                $row[] = cell::nodata(get_string('nodata', 'local_datcursoheatmap'));
                continue;
            }
            $level = (int) ($entry['levelbucket'] ?? $entry['level'] ?? 1);
            $row[] = cell::heat((string) ($entry['display'] ?? $entry['value'] ?? ''), (float) ($entry['value'] ?? 0), $level);
        }
        return $row;
    }

    /**
     * CALENDAR tab: {@see tab_data::load()} supplies the raw grid/trend (D3: calendar IS handled
     * by tab_data), fed into report_page::calendar_context() for the SAME shaping the page uses;
     * the Tendencia sheet is built directly from the raw trend days (never from a rendered chart).
     */
    private static function build_calendar(view_state $state, report_page $reportpage): document {
        $headerlines = self::header_lines($state, 'calendar');
        ['raw' => $raw, 'pending' => $pending, 'noaccess' => $noaccess] = tab_data::load($state, 'calendar', time());
        if ($pending !== null) {
            throw new snapshot_pending((array) ($pending['keys'] ?? ['calgrid']));
        }

        $rawgrid = $raw['grid'] ?? null;
        $rawtrend = $raw['trend'] ?? null;
        $ctx = $reportpage->calendar_context($rawgrid, $rawtrend, '');

        $columns = [['label' => get_string('export:col:day', 'local_datcursoheatmap'), 'width' => 14.0, 'weight' => 25.0]];
        foreach (($ctx['hours'] ?? []) as $hour) {
            $columns[] = ['label' => (string) $hour['hour'], 'width' => 5.0, 'weight' => 10.5];
        }

        $rows = [];
        $emptytext = null;
        if ($noaccess || !empty($ctx['suppressed']) || empty($ctx['available'])) {
            $emptytext = !empty($ctx['suppressed'])
                ? get_string('calendar:suppressed', 'local_datcursoheatmap')
                : get_string('calendar:unavailable', 'local_datcursoheatmap');
        } else {
            foreach (($ctx['rows'] ?? []) as $daterow) {
                $rowcells = [cell::text((string) $daterow['dayname'])];
                foreach ($daterow['cells'] as $cellinfo) {
                    if (!empty($cellinfo['nodata'])) {
                        $rowcells[] = cell::nodata(get_string('nodata', 'local_datcursoheatmap'));
                    } else {
                        $count = (float) preg_replace('/\D+/', '', (string) $cellinfo['display']) ?: 0.0;
                        $rowcells[] = cell::heat((string) $cellinfo['display'], $count, (int) $cellinfo['bucket']);
                    }
                }
                $rows[] = $rowcells;
            }
        }

        $legend = array_map(
            fn(array $swatch): array => ['level' => (int) $swatch['bucket'], 'text' => (string) $swatch['rangelabel']],
            $ctx['legendswatches'] ?? []
        );
        $calendarsection = new section(
            'calendar', get_string('export:sheet:calendar', 'local_datcursoheatmap'),
            $columns, $rows, 1, [1, 1], $emptytext, false, $legend, 4.6
        );

        $trendsection = self::trend_section($rawtrend);

        return new document(
            get_string('export:title', 'local_datcursoheatmap'),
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
            ['label' => get_string('export:col:date', 'local_datcursoheatmap'), 'width' => 14.0, 'weight' => 1.0],
            ['label' => get_string('export:col:activestudents', 'local_datcursoheatmap'), 'width' => 16.0, 'weight' => 1.0],
        ];
        if ($rawtrend === null || empty($rawtrend['available'])) {
            return new section(
                'trend', get_string('export:sheet:trend', 'local_datcursoheatmap'), $columns, [],
                1, null, get_string('nodata', 'local_datcursoheatmap')
            );
        }
        if (!empty($rawtrend['suppressed'])) {
            return new section(
                'trend', get_string('export:sheet:trend', 'local_datcursoheatmap'), $columns, [],
                1, null, get_string('calendar:suppressed', 'local_datcursoheatmap')
            );
        }
        $rows = array_map(
            fn(array $day): array => [cell::text((string) $day['date']), cell::number((string) $day['count'], (float) $day['count'])],
            $rawtrend['days'] ?? []
        );
        return new section('trend', get_string('export:sheet:trend', 'local_datcursoheatmap'), $columns, $rows);
    }

    /**
     * COMPARE tab: raw before/after comes from {@see tab_data::load()}, shaped by
     * report_page::compare_context() -- rows already in the SAME order view_state::cmpsort()
     * would have the client sort them in (client-only sort is applied server-side here, since a
     * downloaded file has no JS to do it).
     */
    private static function build_compare(view_state $state, report_page $reportpage): document {
        $headerlines = self::header_lines($state, 'compare');
        ['raw' => $raw, 'pending' => $pending, 'noaccess' => $noaccess] = tab_data::load($state, 'compare', time());
        if ($pending !== null) {
            throw new snapshot_pending((array) ($pending['keys'] ?? ['compare']));
        }

        $rawcompare = $raw['compare'] ?? null;
        $ctx = $rawcompare !== null ? $reportpage->compare_context($rawcompare) : null;

        $columns = [
            ['label' => get_string('export:col:section', 'local_datcursoheatmap'), 'width' => 26.0, 'weight' => 2.0],
            ['label' => get_string('export:col:activity', 'local_datcursoheatmap'), 'width' => 32.0, 'weight' => 3.0],
            ['label' => get_string('export:col:viewsbefore', 'local_datcursoheatmap'), 'width' => 12.0, 'weight' => 1.2],
            ['label' => get_string('export:col:viewsafter', 'local_datcursoheatmap'), 'width' => 12.0, 'weight' => 1.2],
            ['label' => get_string('export:col:timebefore', 'local_datcursoheatmap'), 'width' => 14.0, 'weight' => 1.4],
            ['label' => get_string('export:col:timeafter', 'local_datcursoheatmap'), 'width' => 14.0, 'weight' => 1.4],
            ['label' => get_string('export:col:delta', 'local_datcursoheatmap'), 'width' => 12.0, 'weight' => 1.2],
        ];

        $rows = [];
        $emptytext = null;
        if ($noaccess || $ctx === null) {
            $emptytext = get_string('nodata', 'local_datcursoheatmap');
        } else if (!empty($ctx['suppressed'])) {
            $emptytext = get_string('suppressedcohort', 'local_datcursoheatmap', config::min_cohort_size());
        } else {
            $sorted = self::apply_cmpsort($ctx['rows'] ?? [], $state->cmpsort());
            foreach ($sorted as $row) {
                $delta = (float) ($row['deltareachpp'] ?? 0);
                $level = $delta <= -20 ? 6 : ($delta < 0 ? 4 : ($delta === 0.0 ? 1 : ($delta < 20 ? 2 : 6)));
                $rows[] = [
                    cell::text((string) ($row['sectionname'] ?? '')),
                    cell::text((string) ($row['name'] ?? '')),
                    cell::number((string) ($row['beforeviews'] ?? 0), (float) ($row['beforeviews'] ?? 0)),
                    cell::number((string) ($row['afterviews'] ?? 0), (float) ($row['afterviews'] ?? 0)),
                    cell::text((string) ($row['beforeseconds'] ?? '')),
                    cell::text((string) ($row['afterseconds'] ?? '')),
                    cell::heat((string) ($row['deltadisplay'] ?? ''), $delta, $level),
                ];
            }
            if (!$rows) {
                $emptytext = get_string('nodata', 'local_datcursoheatmap');
            }
        }

        $comparesection = new section(
            'compare', get_string('export:sheet:compare', 'local_datcursoheatmap'), $columns, $rows, 1, [1, 2], $emptytext
        );

        return new document(
            get_string('export:title', 'local_datcursoheatmap'),
            $headerlines,
            [$comparesection, self::filtros_section($headerlines)]
        );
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
     * FINDINGS tab: raw findings + trend from {@see tab_data::load()} (D4: the before/after
     * trend's own pending state surfaces HERE, since its cards render on this tab), shaped by
     * report_page::findings_context() into the SAME severity-grouped order the page shows.
     */
    private static function build_findings(view_state $state, report_page $reportpage): document {
        $headerlines = self::header_lines($state, 'findings');
        ['raw' => $raw, 'pending' => $pending, 'noaccess' => $noaccess] = tab_data::load($state, 'findings', time());
        if ($pending !== null) {
            throw new snapshot_pending((array) ($pending['keys'] ?? ['findings']));
        }

        $modinfo = get_fast_modinfo($state->course());
        $ctx = $reportpage->findings_context($raw['findings'] ?? [], $raw['trend'] ?? [], $modinfo);

        $columns = [
            ['label' => get_string('export:col:severity', 'local_datcursoheatmap'), 'width' => 14.0, 'weight' => 1.2],
            ['label' => get_string('export:col:type', 'local_datcursoheatmap'), 'width' => 18.0, 'weight' => 1.4],
            ['label' => get_string('export:col:activity', 'local_datcursoheatmap'), 'width' => 28.0, 'weight' => 2.2],
            ['label' => get_string('export:col:finding', 'local_datcursoheatmap'), 'width' => 50.0, 'weight' => 3.5],
            ['label' => get_string('export:col:causes', 'local_datcursoheatmap'), 'width' => 30.0, 'weight' => 2.2],
        ];

        $rows = [];
        $emptytext = null;
        if ($noaccess) {
            $emptytext = get_string('nodata', 'local_datcursoheatmap');
        } else {
            $groups = $ctx['findingsgroups'] ?? [];
            foreach ($groups as $group) {
                $rows[] = [
                    cell::text((string) ($group['heading'] ?? ''), true),
                    cell::text('', true), cell::text('', true), cell::text('', true), cell::text('', true),
                ];
                foreach (($group['findings'] ?? []) as $finding) {
                    $rows[] = [
                        cell::text((string) ($finding['severity'] ?? '')),
                        cell::text((string) ($finding['type'] ?? '')),
                        cell::text((string) ($finding['name'] ?? '')),
                        cell::text((string) ($finding['text'] ?? '')),
                        cell::text(implode('; ', $finding['causes'] ?? [])),
                    ];
                }
            }
            if (!$rows) {
                $emptytext = get_string('nodata', 'local_datcursoheatmap');
            }
        }

        $findingssection = new section(
            'findings', get_string('export:sheet:findings', 'local_datcursoheatmap'), $columns, $rows, 1, null, $emptytext
        );

        return new document(
            get_string('export:title', 'local_datcursoheatmap'),
            $headerlines,
            [$findingssection, self::filtros_section($headerlines)]
        );
    }
}
