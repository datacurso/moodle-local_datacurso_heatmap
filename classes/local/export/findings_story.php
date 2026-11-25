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
 * The findings tab's story: how many findings and how many of each priority, then one sentence
 * per finding that needs attention.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class findings_story {
    /** @var string Key of the group listed one finding at a time. */
    private const LISTED_GROUP = 'high';

    /**
     * Build the story.
     *
     * @param array $ctx {@see \local_datacurso_heatmap\output\report_page::findings_context()} result.
     * @param bool $noaccess Whether the viewer may see no group data at all.
     * @return story
     */
    public static function build(array $ctx, bool $noaccess): story {
        $heading = tab_story::heading('findings');
        if ($noaccess) {
            return story::empty_state($heading, get_string('nodata', tab_story::COMPONENT));
        }
        $groups = $ctx['findingsgroups'] ?? [];
        if (!$groups) {
            return story::empty_state($heading, get_string('finding:empty', tab_story::COMPONENT));
        }
        return new story($heading, self::overview($groups), self::details($groups));
    }

    /**
     * The total, then one sentence per priority group.
     *
     * @param array $groups findings_context()'s `findingsgroups`.
     * @return story_point[]
     */
    private static function overview(array $groups): array {
        $total = array_sum(array_column($groups, 'count'));
        $key = 'export:story:findings:total';
        if ($total === 1) {
            $key = 'export:story:findings:totalone';
        }
        $points = [new story_point(get_string($key, tab_story::COMPONENT), (string) $total)];
        foreach ($groups as $group) {
            $text = get_string('export:story:findings:group', tab_story::COMPONENT, (string) $group['heading']);
            $points[] = new story_point($text, (string) $group['count']);
        }
        return $points;
    }

    /**
     * One sentence per finding that needs attention, then the others as a count.
     *
     * @param array $groups findings_context()'s `findingsgroups`.
     * @return story_point[]
     */
    private static function details(array $groups): array {
        $listed = [];
        $others = 0;
        foreach ($groups as $group) {
            if ($group['key'] !== self::LISTED_GROUP) {
                $others += (int) $group['count'];
                continue;
            }
            $listed = array_map(fn(array $finding): story_point => self::finding_sentence($finding), $group['findings']);
        }
        $points = tab_story::cap($listed);
        if ($others === 1) {
            $points[] = new story_point(get_string('export:story:findings:otherone', tab_story::COMPONENT));
        } else if ($others > 1) {
            $points[] = new story_point(get_string('export:story:findings:others', tab_story::COMPONENT, $others));
        }
        return $points;
    }

    /**
     * One finding: its activity or section, then what was found.
     *
     * @param array $finding Exported finding.
     * @return story_point
     */
    private static function finding_sentence(array $finding): story_point {
        return new story_point(get_string('export:story:findings:item', tab_story::COMPONENT, (object) [
            'name' => (string) ($finding['name'] ?? ''),
            'text' => (string) ($finding['text'] ?? ''),
        ]));
    }
}
