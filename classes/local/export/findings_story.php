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
 * The findings tab's story: how many findings this period has and how many of each priority, the
 * before / after trends apart, then one sentence per finding that needs attention.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class findings_story {
    /** @var string Key of the group listed one finding at a time. */
    private const LISTED_GROUP = 'high';

    /** @var string Key of the before / after trend group. */
    private const TREND_GROUP = 'trend';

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
        $visuals = findings_story_visuals::build($groups);
        return new story($heading, self::overview($groups), self::details($groups), false, ...$visuals);
    }

    /**
     * The findings of this period and one sentence per priority group, then the before / after
     * trends, which follow the two periods of the before / after tab and never count as this
     * period's findings.
     *
     * @param array $groups findings_context()'s `findingsgroups`.
     * @return story_point[]
     */
    private static function overview(array $groups): array {
        $periodgroups = array_filter($groups, fn(array $group): bool => $group['key'] !== self::TREND_GROUP);
        $points = [self::period_total(array_sum(array_column($periodgroups, 'count')))];
        foreach ($periodgroups as $group) {
            $text = get_string('export:story:findings:group', tab_story::COMPONENT, (string) $group['heading']);
            $points[] = new story_point($text, (string) $group['count']);
        }
        $trendgroups = array_filter($groups, fn(array $group): bool => $group['key'] === self::TREND_GROUP);
        $trends = array_sum(array_column($trendgroups, 'count'));
        if ($trends > 0) {
            $points[] = new story_point(get_string(self::singular('trend', $trends), tab_story::COMPONENT), (string) $trends);
        }
        return $points;
    }

    /**
     * How many findings this period has, or the page's own "no findings" sentence.
     *
     * @param int $total Findings of this period.
     * @return story_point
     */
    private static function period_total(int $total): story_point {
        if ($total === 0) {
            return new story_point(get_string('finding:empty', tab_story::COMPONENT));
        }
        return new story_point(get_string(self::singular('total', $total), tab_story::COMPONENT), (string) $total);
    }

    /**
     * One sentence per finding that needs attention, then where the rest are: "the other N" only
     * after some were listed.
     *
     * @param array $groups findings_context()'s `findingsgroups`.
     * @return story_point[]
     */
    private static function details(array $groups): array {
        $listedgroups = array_filter($groups, fn(array $group): bool => $group['key'] === self::LISTED_GROUP);
        $listedfindings = array_merge([], ...array_column($listedgroups, 'findings'));
        $listed = array_map(fn(array $finding): story_point => self::finding_sentence($finding), $listedfindings);
        // Only this period's findings: the before / after trends are told apart, never "other findings".
        $periodgroups = array_filter($groups, fn(array $group): bool => $group['key'] !== self::TREND_GROUP);
        $rest = array_sum(array_column($periodgroups, 'count')) - count($listedfindings);
        $points = tab_story::cap($listed);
        if ($rest < 1) {
            return $points;
        }
        $name = 'alltable';
        if ($listed) {
            $name = 'others';
        }
        if ($rest === 1) {
            $points[] = new story_point(get_string(self::singular($name, 1), tab_story::COMPONENT));
            return $points;
        }
        $points[] = new story_point(get_string('export:story:findings:' . $name, tab_story::COMPONENT, $rest));
        return $points;
    }

    /**
     * The string key of a findings sentence, in the singular when the count is one.
     *
     * @param string $name Sentence name ('total', 'trend', 'alltable' or 'others').
     * @param int $count Count the sentence gives.
     * @return string
     */
    private static function singular(string $name, int $count): string {
        $key = 'export:story:findings:' . $name;
        if ($count !== 1) {
            return $key;
        }
        if ($name === 'others') {
            return 'export:story:findings:otherone';
        }
        return $key . 'one';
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
