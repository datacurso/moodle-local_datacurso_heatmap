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

use local_datacurso_heatmap\local\ai\activity_catalog;
use local_datacurso_heatmap\local\ai\activity_metrics;
use local_datacurso_heatmap\local\course_map;
use local_datacurso_heatmap\local\heat_scale;
use local_datacurso_heatmap\local\report;

/**
 * The activity part of the course story: every activity of the map with its figures, the
 * sections, the three activities that worked best ("stars"), the three that need a nudge and the
 * suggestions that follow from the findings.
 *
 * Success means participation: how many students opened an activity, then how long they stayed,
 * then how far they read. The plugin reads no completion or grade per activity.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class ranking {
    /** @var int Number of stars and of nudges. */
    public const TOP = 3;

    /** @var int Largest number of suggestions. */
    public const MAX_SUGGESTIONS = 3;

    /**
     * Every activity of the map with its figures and heat level, in course order.
     *
     * @param \stdClass $course Course record.
     * @param array $matrix {@see report::matrix()} of the period.
     * @return array[] List of activities: cmid, name, type, section, visible, reachcount,
     *      reachpct, views, avgtimeseconds, scrollpct, level.
     */
    public static function activities(\stdClass $course, array $matrix): array {
        $population = (int) $matrix['population'];
        $catalog = activity_catalog::build($course);
        $activities = [];
        foreach ($catalog as $cmid => $activity) {
            $row = $matrix['metrics'][$cmid] ?? null;
            $figures = activity_metrics::from_row($row, $population, false);
            unset($figures['frustration']);
            $share = report::reach_share($figures['reachcount'], $population);
            $activities[] = $activity + $figures + ['level' => heat_scale::bucket('alcance', $share)];
        }
        return $activities;
    }

    /**
     * Total views and active seconds of the map's activities.
     *
     * @param array $metrics Matrix metrics, cmid => row.
     * @param array[] $activities Activities from {@see self::activities()}.
     * @return array{views: int, seconds: int}
     */
    public static function totals(array $metrics, array $activities): array {
        $views = 0;
        $seconds = 0;
        foreach ($activities as $activity) {
            $row = $metrics[$activity['cmid']] ?? [];
            $views += (int) ($row['views'] ?? 0);
            $seconds += (int) round((float) ($row['seconds'] ?? 0));
        }
        return ['views' => $views, 'seconds' => $seconds];
    }

    /**
     * The visible activities students opened most, then stayed longest in, then read furthest.
     * Ties keep the course order.
     *
     * @param array[] $activities Activities.
     * @return array[] At most {@see self::TOP} activities.
     */
    public static function stars(array $activities): array {
        $reached = array_filter($activities, fn(array $activity): bool => $activity['visible'] && $activity['reachcount'] > 0);
        usort($reached, fn(array $a, array $b): int => self::sort_key($b) <=> self::sort_key($a));
        return array_slice($reached, 0, self::TOP);
    }

    /**
     * The visible activities that are not stars, least opened first, each with the finding that
     * names it (null when none does). Ties keep the course order.
     *
     * @param array[] $activities Activities.
     * @param array[] $stars Stars.
     * @param array[] $findings {@see \local_datacurso_heatmap\local\findings::compute()}.
     * @return array[] At most {@see self::TOP} activities, each with a `finding` type or null.
     */
    public static function nudges(array $activities, array $stars, array $findings): array {
        $starids = array_column($stars, 'cmid');
        $others = array_filter(
            $activities,
            fn(array $activity): bool => $activity['visible'] && !in_array($activity['cmid'], $starids, true)
        );
        usort($others, fn(array $a, array $b): int => self::sort_key($a) <=> self::sort_key($b));
        $nudges = array_slice($others, 0, self::TOP);
        $bycm = self::finding_by_cm($findings);
        return array_map(fn(array $activity): array => $activity + ['finding' => $bycm[$activity['cmid']] ?? null], $nudges);
    }

    /**
     * Each section of the course map with the highest reach of its activities, in course order.
     * Sections are told apart by the map, never by name, so two sections with the same name stay
     * two rows; a section without any activity of the map is left out. A section without a name
     * of its own is called by its number ("Section 2"); the first section keeps Moodle's name.
     *
     * @param \stdClass $course Course record.
     * @param array[] $activities Activities.
     * @param int $population Students the figures count.
     * @return array[] List of {name, reachcount, reachpct, level}.
     */
    public static function sections(\stdClass $course, array $activities, int $population): array {
        $map = course_map::build($course);
        $modinfo = get_fast_modinfo($course);
        $reach = array_column($activities, 'reachcount', 'cmid');
        $sections = [];
        foreach ($map['sections'] as $node) {
            $section = self::section_reach($node, $reach, self::section_label($modinfo, $node));
            if ($section !== null) {
                $sections[] = self::section_figures($section, $population);
            }
        }
        return $sections;
    }

    /**
     * The section of every activity of the map, named as {@see self::sections()} names it.
     *
     * @param \stdClass $course Course record.
     * @return array<int, string> cmid => section name.
     */
    public static function section_labels(\stdClass $course): array {
        $map = course_map::build($course);
        $modinfo = get_fast_modinfo($course);
        $labels = [];
        foreach ($map['sections'] as $node) {
            $label = self::section_label($modinfo, $node);
            foreach (self::section_cmids($node) as $cmid) {
                $labels[$cmid] = $label;
            }
        }
        return $labels;
    }

    /**
     * The finding types of the period, in the order findings lists them, without repeats, each
     * with the activity its first finding is about: its name, cmid, module name (for its icon)
     * and section ('' and 0 when it names none).
     *
     * @param array[] $findings {@see \local_datacurso_heatmap\local\findings::compute()}.
     * @param array[] $activities Activities from {@see self::activities()}.
     * @param array<int, string> $sections Section name of each cmid ({@see self::section_labels()}).
     * @return array[] At most {@see self::MAX_SUGGESTIONS} entries {type, name, cmid, modname, section}.
     */
    public static function suggestions(array $findings, array $activities, array $sections = []): array {
        $bycm = array_column($activities, null, 'cmid');
        $bytype = [];
        foreach ($findings as $finding) {
            $type = (string) $finding['type'];
            if (isset($bytype[$type])) {
                continue;
            }
            $activity = $bycm[(int) ($finding['cmid'] ?? 0)] ?? null;
            $cmid = $activity === null ? 0 : (int) $activity['cmid'];
            $bytype[$type] = [
                'type' => $type,
                'name' => $activity === null ? '' : (string) $activity['name'],
                'cmid' => $cmid,
                'modname' => $activity === null ? '' : (string) $activity['type'],
                'section' => (string) ($sections[$cmid] ?? ''),
            ];
        }
        return array_slice(array_values($bytype), 0, self::MAX_SUGGESTIONS);
    }

    /**
     * The order of success: reach, then average time, then reading; a missing figure is lowest.
     *
     * @param array $activity Activity.
     * @return int[]
     */
    private static function sort_key(array $activity): array {
        $time = $activity['avgtimeseconds'] ?? -1;
        $scroll = $activity['scrollpct'] ?? -1;
        return [(int) $activity['reachcount'], (int) $time, (int) $scroll];
    }

    /**
     * The first finding type that names each activity.
     *
     * @param array[] $findings Findings.
     * @return array<int, string> cmid => finding type.
     */
    private static function finding_by_cm(array $findings): array {
        $bycm = [];
        foreach ($findings as $finding) {
            $cmid = (int) ($finding['cmid'] ?? 0);
            if ($cmid > 0 && !isset($bycm[$cmid])) {
                $bycm[$cmid] = (string) $finding['type'];
            }
        }
        return $bycm;
    }

    /**
     * The highest reach of the activities of one section node, nested sections included.
     *
     * @param array $node Section node of {@see course_map::build()}.
     * @param int[] $reach Students reached, keyed by cmid.
     * @param string $name Name of the section.
     * @return array{name: string, reachcount: int}|null Null when the section has no activity.
     */
    private static function section_reach(array $node, array $reach, string $name): ?array {
        $cmids = self::section_cmids($node);
        $counts = array_intersect_key($reach, array_flip($cmids));
        if (!$counts) {
            return null;
        }
        return ['name' => $name, 'reachcount' => (int) max($counts)];
    }

    /**
     * The name of a section node: its own name, "Section N" when it has none, or the map's name
     * for the first section (Moodle's "General"). The map itself is left as it is.
     *
     * @param \course_modinfo $modinfo Course modinfo.
     * @param array $node Section node of {@see course_map::build()}.
     * @return string
     */
    private static function section_label(\course_modinfo $modinfo, array $node): string {
        $info = $modinfo->get_section_info_by_id((int) ($node['id'] ?? 0));
        if ($info === null || (int) $info->section === 0 || trim((string) $info->name) !== '') {
            return (string) $node['name'];
        }
        return get_string('story:sections:fallback', 'local_datacurso_heatmap', (int) $info->section);
    }

    /**
     * The cmids of one section node, nested sections included.
     *
     * @param array $node Section node.
     * @return int[]
     */
    private static function section_cmids(array $node): array {
        $cmids = [];
        foreach ($node['children'] as $child) {
            if ($child['type'] === 'section') {
                $cmids = array_merge($cmids, self::section_cmids($child));
                continue;
            }
            $cmids[] = (int) $child['cmid'];
        }
        return $cmids;
    }

    /**
     * Reach percent and heat level of one section.
     *
     * @param array $section {name, reachcount}.
     * @param int $population Students the figures count.
     * @return array{name: string, reachcount: int, reachpct: int, level: int}
     */
    private static function section_figures(array $section, int $population): array {
        $share = report::reach_share($section['reachcount'], $population);
        return $section + ['reachpct' => (int) round($share), 'level' => heat_scale::bucket('alcance', $share)];
    }
}
