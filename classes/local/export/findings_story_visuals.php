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
 * The visuals of the findings tab's story: one big figure per group of findings (the urgent ones
 * worry), the first finding of each group as a card with its activity's icon and its reason, and
 * the three closing cards.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class findings_story_visuals {
    /** @var string Key of the group of urgent findings. */
    private const URGENT_GROUP = 'high';

    /**
     * The visuals, as named fields of {@see story}.
     *
     * @param array $groups findings_context()'s `findingsgroups` (at least one).
     * @return array {figures, cards, closing}.
     */
    public static function build(array $groups): array {
        $figures = array_map(fn(array $group): story_figure => self::figure($group), $groups);
        $cards = array_map(fn(array $group): array => self::card($group['findings'][0]), $groups);
        $closing = self::closing($groups);
        return ['figures' => $figures, 'cards' => $cards, 'closing' => $closing];
    }

    /**
     * The figure of one group: how many findings it has.
     *
     * @param array $group Findings group.
     * @return story_figure
     */
    private static function figure(array $group): story_figure {
        $tone = story_figure::NEUTRAL;
        if ($group['key'] === self::URGENT_GROUP) {
            $tone = story_figure::WORRY;
        }
        return new story_figure((string) $group['count'], (string) $group['heading'], $tone);
    }

    /**
     * The card of one finding: its activity's icon and name, what was found and its first
     * possible cause.
     *
     * @param array $finding Exported finding.
     * @return array {type, name, why, todo}.
     */
    private static function card(array $finding): array {
        $cmid = $finding['cmid'] ?? null;
        $todo = get_string('tabstory:findings:todo', tab_story::COMPONENT);
        $causes = $finding['causes'] ?? [];
        if ($causes) {
            $todo = get_string('tabstory:findings:cause', tab_story::COMPONENT, (string) $causes[0]);
        }
        $text = $finding['text'] ?? '';
        return [
            'type' => tab_story::modname($cmid),
            'name' => self::name($finding),
            'why' => (string) $text,
            'todo' => $todo,
        ];
    }

    /**
     * The name a finding is about: its activity, or the course for a section or course finding.
     *
     * @param array $finding Exported finding.
     * @return string
     */
    private static function name(array $finding): string {
        $name = $finding['name'] ?? '';
        if ((string) $name === '') {
            return get_string('tabstory:findings:course', tab_story::COMPONENT);
        }
        return (string) $name;
    }

    /**
     * The closing: calm when nothing is urgent, otherwise the first urgent finding and where to
     * start.
     *
     * @param array $groups Findings groups.
     * @return story_figure[]
     */
    private static function closing(array $groups): array {
        $urgent = array_values(array_filter($groups, fn(array $group): bool => $group['key'] === self::URGENT_GROUP));
        $first = null;
        if ($urgent) {
            $first = $urgent[0]['findings'][0];
        }
        $good = get_string('tabstory:closing:good:none:findings', tab_story::COMPONENT);
        $worry = get_string('tabstory:closing:worry:none:findings', tab_story::COMPONENT);
        $step = get_string('tabstory:closing:step:none:findings', tab_story::COMPONENT);
        if ($first === null) {
            $good = get_string('tabstory:closing:good:findings', tab_story::COMPONENT);
        }
        if ($first !== null) {
            $name = self::name($first);
            $text = $first['text'] ?? '';
            $worry = get_string('tabstory:closing:worry:findings', tab_story::COMPONENT, (object) [
                'name' => $name,
                'text' => (string) $text,
            ]);
            $step = get_string('tabstory:closing:step:findings', tab_story::COMPONENT, $name);
        }
        $goodcard = tab_story::closing_card('good', $good, $first === null);
        $worrycard = tab_story::closing_card('worry', $worry, $first !== null);
        $stepcard = tab_story::closing_card('step', $step, false);
        return [$goodcard, $worrycard, $stepcard];
    }
}
