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

use local_datacurso_heatmap\local\export\story_figure;
use local_datacurso_heatmap\local\percent;

/**
 * The closing of the course story ("In short"): the good, what worries and the first step, each
 * a card with its own sentence when there is nothing to say. The figures are read by
 * {@see verdict}, the same reading every other chapter uses.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class closing_sentences {
    /** @var string Language component. */
    private const COMPONENT = 'local_datacurso_heatmap';

    /**
     * In short: three cards, the good (the first star, or a good participation), what worries
     * (the largest fall between two sections in a row, or the first nudge) and the first step (the
     * first suggestion). Each has its own sentence when there is nothing to say.
     *
     * @param array $story Story.
     * @return story_figure[] Heading as value, sentence as caption.
     */
    public static function cards(array $story): array {
        return [
            self::closing_good($story),
            self::closing_worry($story),
            self::closing_step($story),
        ];
    }

    /**
     * The good: the first star, or a good participation.
     *
     * @param array $story Story.
     * @return story_figure
     */
    private static function closing_good(array $story): story_figure {
        $heading = get_string('story:closing:heading:good', self::COMPONENT);
        if ($story['stars']) {
            $star = $story['stars'][0];
            $a = (object) ['name' => $star['name'], 'pct' => percent::format((float) $star['reachpct'])];
            return new story_figure($heading, get_string('story:closing:good', self::COMPONENT, $a), story_figure::GOOD);
        }
        $pct = narrative::participation($story);
        if (verdict::participation($pct) === story_figure::GOOD) {
            $text = get_string('story:closing:good:participation', self::COMPONENT, percent::format($pct));
            return new story_figure($heading, $text, story_figure::GOOD);
        }
        return new story_figure($heading, get_string('story:closing:good:none', self::COMPONENT));
    }

    /**
     * What worries: the largest fall of reach between two sections in a row (from
     * {@see verdict::DROP_SLOW} points), or the first nudge.
     *
     * @param array $story Story.
     * @return story_figure
     */
    private static function closing_worry(array $story): story_figure {
        $heading = get_string('story:closing:heading:worry', self::COMPONENT);
        $drop = self::largest_drop($story['sections']);
        if ($drop !== null) {
            [$previous, $section] = $drop;
            $text = get_string('story:closing:worry', self::COMPONENT, (object) [
                'section' => $section['name'],
                'pct' => percent::format((float) $section['reachpct']),
                'previous' => percent::format((float) $previous['reachpct']),
            ]);
            return new story_figure($heading, $text, story_figure::WORRY);
        }
        if ($story['nudges']) {
            $nudge = $story['nudges'][0];
            $text = get_string('story:closing:worry:unopened', self::COMPONENT, $nudge['name']);
            if ((int) $nudge['reachcount'] > 0) {
                $text = get_string('story:closing:worry:nudge', self::COMPONENT, (object) [
                    'name' => $nudge['name'],
                    'pct' => percent::format((float) $nudge['reachpct']),
                ]);
            }
            return new story_figure($heading, $text, story_figure::WORRY);
        }
        return new story_figure($heading, get_string('story:closing:worry:none', self::COMPONENT), story_figure::GOOD);
    }

    /**
     * The two sections in a row with the largest fall of reach, when it reaches
     * {@see verdict::DROP_SLOW} points.
     *
     * @param array[] $sections Sections of the story.
     * @return array[]|null [section before, section after].
     */
    private static function largest_drop(array $sections): ?array {
        $sections = array_values($sections);
        $best = null;
        $largest = verdict::DROP_SLOW - 1;
        for ($index = 1; $index < count($sections); $index++) {
            $fall = (float) $sections[$index - 1]['reachpct'] - (float) $sections[$index]['reachpct'];
            if ($fall > $largest) {
                $largest = $fall;
                $best = [$sections[$index - 1], $sections[$index]];
            }
        }
        return $best;
    }

    /**
     * The first step: the first suggestion, with its activity.
     *
     * @param array $story Story.
     * @return story_figure
     */
    private static function closing_step(array $story): story_figure {
        $heading = get_string('story:closing:heading:step', self::COMPONENT);
        if (!$story['suggestions']) {
            return new story_figure($heading, get_string('story:closing:step:none', self::COMPONENT));
        }
        $first = $story['suggestions'][0];
        $suggest = get_string('story:suggest:' . $first['type'], self::COMPONENT);
        if ($first['name'] !== '') {
            $a = (object) ['name' => $first['name'], 'suggest' => $suggest];
            $suggest = get_string('story:closing:step', self::COMPONENT, $a);
        }
        return new story_figure($heading, $suggest);
    }
}
