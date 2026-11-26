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

/**
 * The course map tab's story: how many activities have data, what the colour measures, the
 * highest and lowest activity, then one sentence per section.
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
        $overview = self::overview($activities, $metric, (string) ($ctx['legendunit'] ?? ''));
        $details = self::section_sentences($sections, $metric);
        $bysection = array_map(fn(array $section): array => [
            'name' => self::section_name($section),
            'activities' => self::section_activities($section, $metric),
        ], $sections);
        $visuals = map_story_visuals::build($activities, $bysection, $metric);
        return new story($heading, $overview, tab_story::cap($details), false, ...$visuals);
    }

    /**
     * The general sentences.
     *
     * @param array $activities Activities in course order, each {name, value, display, nodata}.
     * @param string $metric Selected metric.
     * @param string $unit The metric's unit caption.
     * @return story_point[]
     */
    private static function overview(array $activities, string $metric, string $unit): array {
        $measured = array_values(array_filter($activities, fn(array $activity): bool => !$activity['nodata']));
        $outof = get_string('export:story:outof', tab_story::COMPONENT, (object) [
            'count' => count($measured),
            'total' => count($activities),
        ]);
        $metricname = get_string('metric:' . $metric, tab_story::COMPONENT);
        $points = [
            new story_point(get_string('export:story:map:withdata', tab_story::COMPONENT), $outof),
            new story_point(get_string('export:story:map:metric', tab_story::COMPONENT, (object) [
                'metric' => $metricname,
                'unit' => $unit,
            ])),
        ];
        $highest = self::extreme($measured, 1);
        if ($highest !== null) {
            $text = get_string('export:story:map:highest', tab_story::COMPONENT, $highest['name']);
            $points[] = new story_point($text, $highest['display']);
        }
        $lowest = self::extreme($measured, -1);
        if ($lowest !== null && count($measured) > 1) {
            $text = get_string('export:story:map:lowest', tab_story::COMPONENT, $lowest['name']);
            $points[] = new story_point($text, $lowest['display']);
        }
        $missing = count($activities) - count($measured);
        $missingkey = 'export:story:map:nodata';
        if ($missing === 1) {
            $missingkey = 'export:story:map:nodataone';
        }
        if ($missing > 0) {
            $points[] = new story_point(get_string($missingkey, tab_story::COMPONENT), (string) $missing);
        }
        return $points;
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
     * @param array $sections Exported sections.
     * @param string $metric Selected metric.
     * @return story_point[]
     */
    private static function section_sentences(array $sections, string $metric): array {
        $points = [];
        foreach ($sections as $section) {
            $points[] = self::section_sentence($section, $metric);
        }
        return $points;
    }

    /**
     * The sentence of one section, its subsections included.
     *
     * @param array $section Exported section.
     * @param string $metric Selected metric.
     * @return story_point
     */
    private static function section_sentence(array $section, string $metric): story_point {
        $name = self::section_name($section);
        $activities = self::section_activities($section, $metric);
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
     * The name of an exported section.
     *
     * @param array $section Exported section.
     * @return string
     */
    private static function section_name(array $section): string {
        $name = $section['name'] ?? $section['sectionname'] ?? '';
        return (string) $name;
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
