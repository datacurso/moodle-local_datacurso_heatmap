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
use local_datacurso_heatmap\local\view_state;
use local_datacurso_heatmap\output\report_page;

/**
 * What every course tab download shares: the report details (course, view, periods, group,
 * filters, data age, author, date, privacy), the "Filters" table built from them and the heat
 * legend with its "no data" entry.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class export_header {
    /** @var string Compact "no data" cell glyph; the full word is spelled out once in the legend. */
    public const NODATA_SYMBOL = '—';

    /** @var string Component. */
    private const COMPONENT = 'local_datacurso_heatmap';

    /**
     * Append a "— No data" entry to a set of heat-level legend swatches, so the compact
     * {@see self::NODATA_SYMBOL} cell glyph is explained once per table.
     *
     * @param array $swatches Raw legend_swatches()-shaped entries.
     *      Shape: array{bucket: int, rangelabel: string}[].
     * @return array<int, array{level: int, text: string}>
     */
    public static function legend_with_nodata(array $swatches): array {
        $legend = array_map(
            fn(array $swatch): array => ['level' => (int) $swatch['bucket'], 'text' => (string) $swatch['rangelabel']],
            $swatches
        );
        if ($legend) {
            $legend[] = ['level' => 0, 'text' => self::NODATA_SYMBOL . ' ' . get_string('nodata', self::COMPONENT)];
        }
        return $legend;
    }

    /**
     * The report details: course, tab, period (A and B on the before / after tab), grade level,
     * group, metric, sort, data age, author, date, privacy floor and consent note.
     *
     * @param view_state $state Parsed request state.
     * @param string $tab Tab key.
     * @return array<int, array{label: string, value: string}>
     */
    public static function lines(view_state $state, string $tab): array {
        $course = $state->course();
        $tabinfo = $state->tab($tab);
        $lines = [
            self::line('course', names::course($course)),
            self::line('tab', get_string('tab:' . $tab, self::COMPONENT)),
        ];
        array_push($lines, ...self::period_lines($state, $tab, $tabinfo));
        if (!empty($tabinfo['cohort'])) {
            $lines[] = self::line('cohort', get_string('cohort:' . $tabinfo['cohort'], self::COMPONENT));
        }
        $group = $tabinfo['group'] ?? ['groupid' => 0, 'groups' => []];
        $groupid = (int) ($group['groupid'] ?? 0);
        $lines[] = self::line('group', self::group_name($group, $groupid));
        if ($tab === 'map') {
            $lines[] = self::line('metric', get_string('metric:' . $state->metric(), self::COMPONENT));
        }
        if ($tab === 'compare' && $state->cmpsort() !== '') {
            $lines[] = self::line('sort', get_string('export:sort:' . $state->cmpsort(), self::COMPONENT));
        }
        array_push($lines, ...self::closing_lines());
        // The same teacher-facing consent note the screen shows; none when nobody is excluded.
        $consentnote = report_page::privacy_note($course->id, $groupid);
        if ($consentnote !== null) {
            $lines[] = self::line('consent', $consentnote['text']);
        }
        return $lines;
    }

    /**
     * A "Filters" section from the report details: a plain label / value list without headers.
     *
     * @param array $headerlines Header lines.
     *      Shape: array<int, array{label: string, value: string}>.
     * @return section
     */
    public static function filtros_section(array $headerlines): section {
        $columns = [
            ['label' => '', 'width' => 22.0, 'weight' => 1.0],
            ['label' => '', 'width' => 40.0, 'weight' => 2.0],
        ];
        $rows = array_map(
            fn(array $line): array => [cell::text($line['label'], true), cell::text($line['value'])],
            $headerlines
        );
        return new section('filtros', get_string('export:sheet:filters', self::COMPONENT), $columns, $rows, 0);
    }

    /**
     * The period lines. On the before / after tab both ranges are named "Period A" (the tab's own
     * range) and "Period B" (the range it is compared with), whether the teacher chose it or the
     * default previous period applies.
     *
     * @param view_state $state Parsed request state.
     * @param string $tab Tab key.
     * @param array $tabinfo {@see view_state::tab()} result.
     * @return array<int, array{label: string, value: string}>
     */
    private static function period_lines(view_state $state, string $tab, array $tabinfo): array {
        $dates = $tabinfo['dates'] ?? ['from' => '', 'to' => '', 'clamped' => false, 'maxdays' => 0];
        $period = ($dates['from'] ?? '') . ' → ' . ($dates['to'] ?? '');
        if (!empty($dates['clamped'])) {
            $period .= ' (' . get_string('period:rangeclamped', self::COMPONENT, $dates['maxdays'] ?? 0) . ')';
        }
        if ($tab !== 'compare') {
            return [self::line('period', $period)];
        }
        $lines = [['label' => get_string('export:compare:perioda', self::COMPONENT), 'value' => $period]];
        $compare = $state->compare();
        $from = (string) ($compare['from'] ?? '');
        $to = (string) ($compare['to'] ?? '');
        if ($from !== '' || $to !== '') {
            $lines[] = ['label' => get_string('export:compare:periodb', self::COMPONENT), 'value' => $from . ' → ' . $to];
        }
        return $lines;
    }

    /**
     * The selected group's name, or "all" for the whole course.
     *
     * @param array $group {@see view_state::tab()}'s group entry.
     * @param int $groupid Selected group id.
     * @return string
     */
    private static function group_name(array $group, int $groupid): string {
        if ($groupid > 0 && isset($group['groups'][$groupid])) {
            return $group['groups'][$groupid]->name;
        }
        return get_string('cohort:all', self::COMPONENT);
    }

    /**
     * Data age, author, date and privacy floor.
     *
     * @return array<int, array{label: string, value: string}>
     */
    private static function closing_lines(): array {
        global $USER;
        $timezone = \core_date::get_user_timezone_object()->getName();
        return [
            self::line('freshness', report_page::freshness_text()),
            self::line('generatedby', fullname($USER)),
            self::line('generated', userdate(time()) . ' (' . $timezone . ')'),
            self::line('privacy', (string) config::min_cohort_size()),
        ];
    }

    /**
     * One report detail, labelled by its `export:filter:*` string.
     *
     * @param string $key Filter key.
     * @param string $value Value.
     * @return array{label: string, value: string}
     */
    private static function line(string $key, string $value): array {
        return ['label' => get_string('export:filter:' . $key, self::COMPONENT), 'value' => $value];
    }
}
