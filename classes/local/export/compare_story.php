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

/**
 * The before / after tab's story: the average reach and time before and after and the big drops,
 * then the activities that went down and up the most.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class compare_story {
    /** @var int Activities listed for each direction. */
    private const TOP_MOVES = 3;

    /**
     * Build the story.
     *
     * @param ?array $ctx {@see \local_datacurso_heatmap\output\report_page::compare_context()} result,
     *      or null when not computed.
     * @param bool $noaccess Whether the viewer may see no group data at all.
     * @return story
     */
    public static function build(?array $ctx, bool $noaccess): story {
        $heading = tab_story::heading('compare');
        $nodata = get_string('nodata', tab_story::COMPONENT);
        if ($noaccess || $ctx === null) {
            return story::empty_state($heading, $nodata);
        }
        if (!empty($ctx['suppressed'])) {
            return story::empty_state($heading, (string) $ctx['suppressedmessage']);
        }
        $rows = $ctx['rows'] ?? [];
        $emptybefore = self::period_empty($rows, 'before');
        $emptyafter = self::period_empty($rows, 'after');
        if (!$rows || ($emptybefore && $emptyafter)) {
            return story::empty_state($heading, $nodata);
        }
        // A period without any activity makes every activity "go up from 0 %" (or down to it):
        // say that period has no data instead.
        if ($emptybefore) {
            return story::empty_state($heading, get_string('export:story:compare:emptybefore', tab_story::COMPONENT));
        }
        if ($emptyafter) {
            return story::empty_state($heading, get_string('export:story:compare:emptyafter', tab_story::COMPONENT));
        }
        $details = array_merge(self::moves($rows, -1), self::moves($rows, 1));
        if (!$details) {
            $details = [new story_point(get_string('export:story:compare:nochange', tab_story::COMPONENT))];
        }
        $kpi = $ctx['kpi'] ?? [];
        $drops = self::movers($rows, -1);
        $gains = self::movers($rows, 1);
        $visuals = compare_story_visuals::build($kpi, $drops, $gains);
        return new story($heading, self::overview($kpi), $details, false, ...$visuals);
    }

    /**
     * The general sentences, from the same figures as the screen's summary cards.
     *
     * @param array $kpi compare_context()'s `kpi`.
     * @return story_point[]
     */
    private static function overview(array $kpi): array {
        $change = $kpi['avgreachchange'] ?? [];
        $reach = get_string('export:story:compare:reach', tab_story::COMPONENT, (string) ($change['deltadisplay'] ?? ''));
        $time = get_string('export:story:compare:time', tab_story::COMPONENT, (object) [
            'before' => (string) ($kpi['avgtimebefore'] ?? ''),
            'after' => (string) ($kpi['avgtimeafter'] ?? ''),
        ]);
        $drops = (int) ($kpi['bigdropcount'] ?? 0);
        $dropkey = 'export:story:compare:bigdrops';
        if ($drops === 1) {
            $dropkey = 'export:story:compare:bigdropsone';
        }
        return [
            new story_point($reach),
            new story_point($time),
            new story_point(get_string($dropkey, tab_story::COMPONENT), (string) $drops),
        ];
    }

    /**
     * Whether one of the two periods has no activity at all: no activity was viewed or reached.
     *
     * @param array $rows compare_context() rows.
     * @param string $side 'before' or 'after'.
     * @return bool
     */
    private static function period_empty(array $rows, string $side): bool {
        $active = array_filter(
            $rows,
            fn(array $row): bool => (int) ($row[$side . 'views'] ?? 0) > 0 || (int) ($row[$side . 'reachpct'] ?? 0) > 0
        );
        return $rows && !$active;
    }

    /**
     * The rows of the activities that went down ($sign -1) or up ($sign 1) the most, biggest
     * change first; the table's order breaks a tie.
     *
     * @param array $rows compare_context() rows.
     * @param int $sign -1 for the drops, 1 for the gains.
     * @return array Up to {@see self::TOP_MOVES} rows.
     */
    private static function movers(array $rows, int $sign): array {
        $moved = array_filter($rows, fn(array $row): bool => (float) $row['deltareachpp'] * $sign > 0);
        // The sort is stable, so the table's order breaks a tie.
        usort($moved, fn(array $a, array $b): int => ((float) $b['deltareachpp'] * $sign) <=> ((float) $a['deltareachpp'] * $sign));
        return array_slice($moved, 0, self::TOP_MOVES);
    }

    /**
     * The sentences of the activities that went down ($sign -1) or up ($sign 1) the most, biggest
     * change first; the table's order breaks a tie.
     *
     * @param array $rows compare_context() rows.
     * @param int $sign -1 for the drops, 1 for the gains.
     * @return story_point[]
     */
    private static function moves(array $rows, int $sign): array {
        $top = self::movers($rows, $sign);
        $key = 'export:story:compare:up';
        if ($sign < 0) {
            $key = 'export:story:compare:down';
        }
        return array_map(fn(array $row): story_point => new story_point(get_string($key, tab_story::COMPONENT, (object) [
            'name' => (string) $row['name'],
            'change' => (string) $row['deltadisplay'],
        ])), $top);
    }
}
