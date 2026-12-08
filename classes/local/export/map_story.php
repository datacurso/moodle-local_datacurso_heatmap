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
use local_datacurso_heatmap\local\story\verdict;

/**
 * The course map tab's story: "In short" reads the figures (how the course does on the chosen
 * measure, how the sections hold from the first to the last, whether every activity is in use)
 * instead of repeating them, then one sentence per section. Unnamed sections read "Section N",
 * as in the course story.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class map_story {
    /**
     * Build the story.
     *
     * @param array $ctx {@see \local_datacurso_heatmap\output\report_page::map_context()} result.
     * @return story
     */
    public static function build(array $ctx): story {
        $heading = tab_story::heading('map');
        if (!empty($ctx['suppressed'])) {
            $sentence = get_string('suppressedcohort', tab_story::COMPONENT, config::min_cohort_size());
            return story::empty_state($heading, $sentence);
        }
        if (isset($ctx['population']) && (int) $ctx['population'] === 0 && empty($ctx['consentemptytext'])) {
            return story::empty_state($heading, get_string('story:empty:nostudents', tab_story::COMPONENT));
        }
        $metric = (string) ($ctx['currentmetric'] ?? 'alcance');
        $sections = $ctx['sections'] ?? [];
        $activities = self::section_activities(['children' => $sections], $metric);
        if (!empty($ctx['singlecm'])) {
            $activities[] = self::activity($ctx['singlecm'], $metric);
        }
        if (!$activities) {
            return story::empty_state($heading, get_string('nodata', tab_story::COMPONENT));
        }
        if (!self::has_data($activities)) {
            return story::empty_state($heading, get_string('export:story:periodnodata', tab_story::COMPONENT));
        }
        $courseid = (int) ($ctx['courseid'] ?? 0);
        $bysection = array_map(fn(array $section): array => [
            'name' => self::section_name($section, $courseid),
            'activities' => self::section_activities($section, $metric),
        ], $sections);
        $overview = self::overview($activities, $bysection, $metric, (string) ($ctx['legendunit'] ?? ''));
        $details = self::section_sentences($bysection);
        $visuals = map_story_visuals::build($activities, $bysection, $metric);
        return new story($heading, $overview, tab_story::cap($details), false, ...$visuals);
    }

    /**
     * The general sentences: how the course reads on the measure, the path through the sections,
     * whether every activity is in use, and what the colours show. No figure of the big boxes.
     *
     * @param array $activities Activities in course order, each {name, value, display, nodata}.
     * @param array $bysection Top-level sections, each {name, activities}.
     * @param string $metric Selected metric.
     * @param string $unit The metric's unit caption.
     * @return story_point[]
     */
    private static function overview(array $activities, array $bysection, string $metric, string $unit): array {
        $metricname = get_string('metric:' . $metric, tab_story::COMPONENT);
        $tone = map_story_visuals::tone($metric, (float) map_story_visuals::average($activities));
        $points = [new story_point(get_string('tabstory:summary:map:level:' . $tone, tab_story::COMPONENT, $metricname))];
        $path = self::path($bysection, $metric);
        if ($path !== null) {
            $points[] = new story_point(get_string('tabstory:summary:map:path:' . $path, tab_story::COMPONENT));
        }
        $measured = array_filter($activities, fn(array $activity): bool => !$activity['nodata']);
        $coverage = 'allopened';
        if (count($measured) < count($activities)) {
            $coverage = 'unopened';
        }
        $points[] = new story_point(get_string('tabstory:summary:map:' . $coverage, tab_story::COMPONENT));
        $points[] = new story_point(get_string('export:story:map:metric', tab_story::COMPONENT, (object) [
            'metric' => $metricname,
            'unit' => $unit,
        ]));
        return $points;
    }

    /**
     * How a percent measure holds from the first section with data to the last
     * ({@see verdict::section_trend()}); null for another measure or fewer than two sections.
     *
     * @param array $bysection Sections, each {name, activities}.
     * @param string $metric Selected metric.
     * @return string|null 'drop', 'slow', 'steady' or 'rise'.
     */
    private static function path(array $bysection, string $metric): ?string {
        if (!in_array($metric, map_story_visuals::PERCENT_METRICS, true)) {
            return null;
        }
        $averages = array_map(fn(array $section): ?float => map_story_visuals::average($section['activities']), $bysection);
        $known = array_values(array_filter($averages, fn(?float $average): bool => $average !== null));
        if (count($known) < 2) {
            return null;
        }
        return verdict::section_trend($known[0], $known[count($known) - 1]);
    }

    /**
     * Whether any activity has data for the selected metric.
     *
     * @param array $activities Activities.
     * @return bool
     */
    private static function has_data(array $activities): bool {
        foreach ($activities as $activity) {
            if (!$activity['nodata']) {
                return true;
            }
        }
        return false;
    }

    /**
     * The activity with the highest ($sign 1) or lowest ($sign -1) value; the first in course
     * order wins a tie.
     *
     * @param array $measured Activities with data, in course order.
     * @param int $sign 1 for the highest, -1 for the lowest.
     * @return ?array
     */
    public static function extreme(array $measured, int $sign): ?array {
        $best = null;
        foreach ($measured as $activity) {
            if ($best === null || ($activity['value'] - $best['value']) * $sign > 0) {
                $best = $activity;
            }
        }
        return $best;
    }

    /**
     * One sentence per top-level section.
     *
     * @param array $bysection Sections, each {name, activities}.
     * @return story_point[]
     */
    private static function section_sentences(array $bysection): array {
        return array_map(fn(array $section): story_point => self::section_sentence($section), $bysection);
    }

    /**
     * The sentence of one section, its subsections included.
     *
     * @param array $section {name, activities}.
     * @return story_point
     */
    private static function section_sentence(array $section): story_point {
        $name = $section['name'];
        $activities = $section['activities'];
        $measured = array_values(array_filter($activities, fn(array $activity): bool => !$activity['nodata']));
        $best = self::extreme($measured, 1);
        if ($best === null) {
            return new story_point(get_string('export:story:map:sectionempty', tab_story::COMPONENT, $name));
        }
        return new story_point(get_string('export:story:map:section', tab_story::COMPONENT, (object) [
            'name' => $name,
            'withdata' => count($measured),
            'total' => count($activities),
            'value' => $best['display'],
            'best' => $best['name'],
        ]));
    }

    /**
     * The name of an exported section: its own name, or "Section N" for a section without one
     * (Moodle would say "New section" for each), as in the course story. The first section keeps
     * the map's name.
     *
     * @param array $section Exported section.
     * @param int $courseid Course id, 0 when unknown (the map's name is kept).
     * @return string
     */
    private static function section_name(array $section, int $courseid): string {
        $name = (string) ($section['name'] ?? $section['sectionname'] ?? '');
        $id = (int) ($section['id'] ?? 0);
        if ($courseid <= 0 || $id <= 0) {
            return $name;
        }
        $info = get_fast_modinfo($courseid)->get_section_info_by_id($id);
        if ($info === null || (int) $info->section === 0 || trim((string) $info->name) !== '') {
            return $name;
        }
        return get_string('story:sections:fallback', tab_story::COMPONENT, (int) $info->section);
    }

    /**
     * Every activity inside a section, nested subsections included, in course order.
     *
     * @param array $node Exported section (or the root holding the top-level sections).
     * @param string $metric Selected metric.
     * @return array Activities, each {name, type, value, display, nodata}.
     */
    private static function section_activities(array $node, string $metric): array {
        $activities = [];
        foreach (($node['children'] ?? []) as $child) {
            $found = [self::activity($child, $metric)];
            if (empty($child['iscm'])) {
                $found = self::section_activities($child, $metric);
            }
            array_push($activities, ...$found);
        }
        return $activities;
    }

    /**
     * One activity's name and its value for the selected metric.
     *
     * @param array $cm Exported activity.
     * @param string $metric Selected metric.
     * @return array{name: string, type: string, value: float, display: string, nodata: bool}
     */
    private static function activity(array $cm, string $metric): array {
        $entry = self::metric_entry($cm['metrics'] ?? [], $metric);
        $type = $cm['modname'] ?? '';
        return [
            'name' => (string) ($cm['name'] ?? ''),
            'type' => (string) $type,
            'value' => (float) ($entry['value'] ?? 0),
            'display' => (string) ($entry['display'] ?? ''),
            'nodata' => $entry === null || !empty($entry['nodata']),
        ];
    }

    /**
     * The selected metric's entry, whether `metrics` is keyed by name or a list of named entries.
     *
     * @param array $metrics Activity metrics.
     * @param string $metric Selected metric.
     * @return ?array
     */
    private static function metric_entry(array $metrics, string $metric): ?array {
        foreach ($metrics as $key => $entry) {
            $name = $entry['name'] ?? $key;
            if ($name === $metric) {
                return $entry;
            }
        }
        return null;
    }
}
