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

use local_datacurso_heatmap\local\snapshot_pending;
use local_datacurso_heatmap\local\tab_data;
use local_datacurso_heatmap\local\view_state;
use local_datacurso_heatmap\output\report_page;

/**
 * The findings tab's download: the findings grouped by priority in the same order as the page,
 * with their localized severity and type.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class findings_export {
    /** @var string Component. */
    private const COMPONENT = 'local_datacurso_heatmap';

    /**
     * Build the document. The before / after trend's pending state surfaces here, since its
     * cards render on this tab.
     *
     * @param view_state $state Validated view state.
     * @param report_page $reportpage Report page renderable.
     * @return document
     * @throws snapshot_pending When the findings cannot be served yet.
     */
    public static function build(view_state $state, report_page $reportpage): document {
        ['raw' => $raw, 'pending' => $pending, 'noaccess' => $noaccess] = tab_data::load($state, 'findings', time());
        if ($pending !== null) {
            throw new snapshot_pending((array) ($pending['keys'] ?? ['findings']));
        }
        // After the data is read, so the data age names the prepared views this download used.
        $headerlines = export_header::lines($state, 'findings');
        $modinfo = get_fast_modinfo($state->course());
        $rawfindings = $raw['findings'] ?? [];
        $rawtrend = $raw['trend'] ?? [];
        $ctx = $reportpage->findings_context($rawfindings, $rawtrend, $modinfo);
        $rows = self::rows($ctx, $noaccess);

        $findingssection = new section(
            'findings',
            get_string('export:sheet:findings', self::COMPONENT),
            self::columns(),
            $rows,
            1,
            null,
            self::empty_text($noaccess, $rows)
        );
        $sections = [$findingssection, export_header::filtros_section($headerlines)];
        $story = tab_story::findings($ctx, $noaccess);
        return new document(get_string('export:title', self::COMPONENT), $headerlines, $sections, '', '', false, $story);
    }

    /**
     * Priority (the page's group), severity, type, activity (wrapping, for long names), finding
     * (wrapping) and causes.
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
            $column('priority', 20.0, 1.4),
            $column('severity', 14.0, 1.2),
            $column('type', 18.0, 1.4),
            ['wrap' => true] + $column('activity', 40.0, 2.2),
            ['wrap' => true] + $column('finding', 60.0, 3.5),
            $column('causes', 30.0, 2.2),
        ];
    }

    /**
     * One row per finding, in the page's group order, each carrying its group's title in the
     * Priority column (no title rows, so the table sorts and filters by priority).
     *
     * @param array $ctx Findings context.
     * @param bool $noaccess Whether the viewer may see no group data.
     * @return cell[][]
     */
    private static function rows(array $ctx, bool $noaccess): array {
        if ($noaccess) {
            return [];
        }
        $rows = [];
        foreach (($ctx['findingsgroups'] ?? []) as $group) {
            $heading = (string) ($group['heading'] ?? '');
            foreach (($group['findings'] ?? []) as $finding) {
                $rows[] = self::finding_row($finding, $heading);
            }
        }
        return $rows;
    }

    /**
     * One finding, with the page's own localized severity and type labels, never raw codes.
     *
     * @param array $finding Exported finding.
     * @param string $heading The title of the finding's group.
     * @return cell[]
     */
    private static function finding_row(array $finding, string $heading): array {
        $causes = implode('; ', $finding['causes'] ?? []);
        return [
            cell::text($heading),
            cell::text(self::label('finding:severity:', (string) ($finding['severity'] ?? ''))),
            cell::text(self::label('finding:type:', (string) ($finding['type'] ?? ''))),
            cell::text((string) ($finding['name'] ?? '')),
            cell::text((string) ($finding['text'] ?? '')),
            cell::text(self::capitalize_first($causes)),
        ];
    }

    /**
     * The empty-table text: "no data" without access, the page's own empty state without
     * findings, or null when there are rows.
     *
     * @param bool $noaccess Whether the viewer may see no group data.
     * @param array $rows Table rows.
     * @return ?string
     */
    private static function empty_text(bool $noaccess, array $rows): ?string {
        if ($noaccess) {
            return get_string('nodata', self::COMPONENT);
        }
        if ($rows) {
            return null;
        }
        return get_string('finding:empty', self::COMPONENT);
    }

    /**
     * A finding's code (severity or type) as its localized label; the raw code when a future
     * code has no string yet.
     *
     * @param string $prefix Lang string key prefix ('finding:severity:' or 'finding:type:').
     * @param string $code Raw code.
     * @return string
     */
    private static function label(string $prefix, string $code): string {
        if ($code === '') {
            return '';
        }
        $key = $prefix . $code;
        if (!get_string_manager()->string_exists($key, self::COMPONENT)) {
            return $code;
        }
        return get_string($key, self::COMPONENT);
    }

    /**
     * Capitalize the first character: the causes stand in their own cell, not after a lead-in.
     *
     * @param string $text Text.
     * @return string
     */
    private static function capitalize_first(string $text): string {
        if ($text === '') {
            return '';
        }
        $first = \core_text::substr($text, 0, 1);
        $rest = \core_text::substr($text, 1);
        return \core_text::strtoupper($first) . $rest;
    }
}
