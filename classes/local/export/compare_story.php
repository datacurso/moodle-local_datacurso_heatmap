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

use local_datacurso_heatmap\local\story\verdict;

/**
 * The before / after tab's story: "In short" reads the figures (whether students reach more of
 * the course and stay longer, whether some activities lost many students) instead of repeating
 * them, then the activities that went down and up the most. An activity without any data in the
 * earlier period is new: it is never a gain, only named as new.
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
        // The context already says when a period has no students or data (and then lists no rows).
        $emptybefore = !empty($ctx['emptybefore']) || self::period_empty($rows, 'before');
        $emptyafter = !empty($ctx['emptyafter']) || self::period_empty($rows, 'after');
        if (!$rows && ($emptybefore xor $emptyafter)) {
            $key = $emptybefore ? 'emptybefore' : 'emptyafter';
            return story::empty_state($heading, get_string('export:story:compare:' . $key, tab_story::COMPONENT));
        }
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
        $newrows = array_values(array_filter($rows, fn(array $row): bool => self::is_new($row)));
        $details = array_merge(self::moves($rows, -1), self::moves($rows, 1));
        if (!$details && !$newrows) {
            $details = [new story_point(get_string('export:story:compare:nochange', tab_story::COMPONENT))];
        }
        foreach ($newrows as $row) {
            $details[] = new story_point(get_string('tabstory:compare:new', tab_story::COMPONENT, (string) $row['name']));
        }
        $kpi = $ctx['kpi'] ?? [];
        $drops = self::movers($rows, -1);
        $gains = self::movers($rows, 1);
        $visuals = compare_story_visuals::build($kpi, $drops, $gains);
        return new story($heading, self::overview($kpi, (bool) $newrows), tab_story::cap($details), false, ...$visuals);
    }

    /**
     * The general sentences: how the reach and (when its seconds are known) the time changed, read
     * by {@see verdict::change()}, whether some activities lost many students, and whether some
     * are new. No figure of the big boxes.
     *
     * @param array $kpi compare_context()'s `kpi`.
     * @param bool $hasnew Whether some activities have no data in the earlier period.
     * @return story_point[]
     */
    private static function overview(array $kpi, bool $hasnew): array {
        $reach = verdict::change(self::relative((float) ($kpi['avgreachbefore'] ?? 0), (float) ($kpi['avgreachafter'] ?? 0)));
        $points = [new story_point(get_string('tabstory:summary:compare:reach:' . $reach, tab_story::COMPONENT))];
        if (isset($kpi['avgtimebeforesecs'], $kpi['avgtimeaftersecs'])) {
            $time = verdict::change(self::relative((float) $kpi['avgtimebeforesecs'], (float) $kpi['avgtimeaftersecs']));
            $points[] = new story_point(get_string('tabstory:summary:compare:time:' . $time, tab_story::COMPONENT));
        }
        $drops = 'drops:none';
        if ((int) ($kpi['bigdropcount'] ?? 0) > 0) {
            $drops = 'drops';
        }
        $points[] = new story_point(get_string('tabstory:summary:compare:' . $drops, tab_story::COMPONENT));
        if ($hasnew) {
            $points[] = new story_point(get_string('tabstory:summary:compare:new', tab_story::COMPONENT));
        }
        return $points;
    }

    /**
     * The change in percent of the first value; null when the first is 0 (nothing to compare).
     *
     * @param float $before Before.
     * @param float $after After.
     * @return float|null
     */
    public static function relative(float $before, float $after): ?float {
        if ($before <= 0) {
            return null;
        }
        return ($after - $before) / $before * 100;
    }

    /**
     * Whether an activity had no data in the earlier period (no view, no reach) but has some in
     * the later one: new, so it has nothing to compare with.
     *
     * @param array $row compare_context() row.
     * @return bool
     */
    private static function is_new(array $row): bool {
        $before = (int) ($row['beforeviews'] ?? 0) > 0 || (float) ($row['beforereachpct'] ?? 0) > 0;
        $after = (int) ($row['afterviews'] ?? 0) > 0 || (float) ($row['afterreachpct'] ?? 0) > 0;
        return !$before && $after;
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
     * change first; the table's order breaks a tie. A new activity is never a gain.
     *
     * @param array $rows compare_context() rows.
     * @param int $sign -1 for the drops, 1 for the gains.
     * @return array Up to {@see self::TOP_MOVES} rows.
     */
    private static function movers(array $rows, int $sign): array {
        $moved = array_filter(
            $rows,
            fn(array $row): bool => (float) $row['deltareachpp'] * $sign > 0 && !self::is_new($row)
        );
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
