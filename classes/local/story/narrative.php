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

use local_datacurso_heatmap\local\percent;

/**
 * The sentences of the course story: fixed language strings filled with the figures of a
 * {@see builder::build()} story, one list per chapter, from the general to the detail.
 *
 * No text is generated: the same story always gives the same sentences, in the user's language.
 * Counts of students are always written as students and durations always go through
 * {@see \local_datacurso_heatmap\local\report::format_duration()}. Each chapter has its own
 * sentence when there is nothing to tell, and a story under the minimum group size gives no
 * figure in any chapter. The activity sentences ({@see activity_sentences}) are public so the
 * PDF cards and other summaries reuse them.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class narrative {
    /** @var string[] Chapter keys, in reading order. */
    public const CHAPTERS = ['cover', 'summary', 'movement', 'when', 'sections', 'stars', 'nudges', 'actions', 'howto'];

    /** @var string[] Chapters that carry figures, replaced by the privacy sentence when suppressed. */
    private const FIGURE_CHAPTERS = ['summary', 'movement', 'when', 'sections', 'stars', 'nudges'];

    /** @var string Language component. */
    private const COMPONENT = 'local_datacurso_heatmap';

    /**
     * The sentences of every chapter.
     *
     * @param array $story {@see builder::build()}.
     * @return array<string, string[]> Chapter key => sentences, in chapter order.
     */
    public static function chapters(array $story): array {
        $chapters = [];
        foreach (self::CHAPTERS as $key) {
            $chapters[$key] = self::chapter($story, $key);
        }
        return $chapters;
    }

    /**
     * Title of one chapter.
     *
     * @param string $key Chapter key.
     * @return string
     */
    public static function title(string $key): string {
        return get_string('story:chapter:' . $key, self::COMPONENT);
    }

    /**
     * The chapters the PDF prints after the cover. Without figures (no students, no activity or
     * too few students) every figure chapter would repeat the same sentence: only the first one
     * is printed, under its title, then the suggestions and how to read the report.
     *
     * @param array $story Story.
     * @return string[] Chapter keys, in reading order, without the cover.
     */
    public static function printed_chapters(array $story): array {
        $keys = array_slice(self::CHAPTERS, 1);
        if (!$story['suppressed'] && $story['emptyreason'] === '') {
            return $keys;
        }
        $first = self::FIGURE_CHAPTERS[0];
        return array_values(array_filter($keys, fn(string $key): bool =>
            $key === $first || !in_array($key, self::FIGURE_CHAPTERS, true)));
    }

    /**
     * The word of one heat level ("Almost everyone"), written next to its colour.
     *
     * @param int $level Heat level, 1 to 6.
     * @return string
     */
    public static function level_word(int $level): string {
        $level = max(1, min(6, $level));
        return get_string('story:level:' . $level, self::COMPONENT);
    }

    /**
     * The sentences of one chapter.
     *
     * @param array $story Story.
     * @param string $key Chapter key.
     * @return string[]
     */
    private static function chapter(array $story, string $key): array {
        $figures = in_array($key, self::FIGURE_CHAPTERS, true);
        if ($story['suppressed'] && $figures) {
            return [get_string('story:suppressed', self::COMPONENT, $story['minsize'])];
        }
        if ($story['emptyreason'] !== '' && $figures) {
            return [get_string('story:empty:' . $story['emptyreason'], self::COMPONENT)];
        }
        $method = [self::class, $key];
        if (in_array($key, ['stars', 'nudges'], true)) {
            $method = [activity_sentences::class, $key];
        }
        return call_user_func($method, $story);
    }

    /**
     * Cover: course, period and group.
     *
     * @param array $story Story.
     * @return string[]
     */
    private static function cover(array $story): array {
        $from = self::date($story['start']);
        $to = self::date($story['end'] - 1);
        $period = $from === $to
            ? get_string('story:cover:day', self::COMPONENT, $from)
            : get_string('story:cover:period', self::COMPONENT, (object) ['from' => $from, 'to' => $to]);
        $group = get_string('story:cover:allgroups', self::COMPONENT);
        if ($story['groupname'] !== '') {
            $group = get_string('story:cover:group', self::COMPONENT, $story['groupname']);
        }
        return [$story['coursename'], $period, $group];
    }

    /**
     * Your course in 30 seconds: students who came in, visits and time.
     *
     * @param array $story Story.
     * @return string[]
     */
    private static function summary(array $story): array {
        $movement = $story['movement'];
        if ((int) $movement['active'] === 0 && (int) $movement['views'] === 0) {
            return [get_string('story:summary:nodata', self::COMPONENT)];
        }
        return [self::active_sentence($story), self::views_sentence((int) $movement['views']),
            self::time_sentence((int) $movement['seconds'])];
    }

    /**
     * "13 of 14 students (93%) came into the course at least once."
     *
     * @param array $story Story.
     * @return string
     */
    private static function active_sentence(array $story): string {
        $population = (int) $story['population'];
        $active = (int) $story['movement']['active'];
        $pct = 0;
        if ($population > 0) {
            $pct = (int) round($active / $population * 100);
        }
        $key = 'story:summary:active';
        if ($population === 1) {
            $key = 'story:summary:activeone';
        }
        $a = (object) ['active' => $active, 'population' => $population, 'pct' => percent::format($pct)];
        return get_string($key, self::COMPONENT, $a);
    }

    /**
     * "There were 340 visits to activities."
     *
     * @param int $views Views.
     * @return string
     */
    private static function views_sentence(int $views): string {
        if ($views === 1) {
            return get_string('story:summary:viewsone', self::COMPONENT);
        }
        return get_string('story:summary:views', self::COMPONENT, $views);
    }

    /**
     * "Students spent 18 hours 20 mins in total in the activities."
     *
     * @param int $seconds Active seconds.
     * @return string
     */
    private static function time_sentence(int $seconds): string {
        if ($seconds <= 0) {
            return get_string('story:summary:notime', self::COMPONENT);
        }
        $duration = \local_datacurso_heatmap\local\report::format_duration($seconds);
        return get_string('story:summary:time', self::COMPONENT, $duration);
    }

    /**
     * More or less movement than the previous period of the same length.
     *
     * @param array $story Story.
     * @return string[]
     */
    private static function movement(array $story): array {
        $previous = $story['previous'];
        $from = self::date(make_timestamp(...self::date_parts($previous['from'])));
        $to = self::date(make_timestamp(...self::date_parts($previous['to'])));
        $range = $from === $to
            ? get_string('story:range:day', self::COMPONENT, $from)
            : get_string('story:range', self::COMPONENT, (object) ['from' => $from, 'to' => $to]);
        $a = (object) [
            'range' => $range,
            'views' => (int) $story['movement']['views'],
            'previous' => (int) $previous['views'],
            'pct' => percent::format(abs((int) $previous['change'])),
        ];
        $key = 'story:movement:same';
        if ($previous['change'] === null) {
            $key = 'story:movement:noprevious';
        } else if ($previous['change'] > 0) {
            $key = 'story:movement:more';
        } else if ($previous['change'] < 0) {
            $key = 'story:movement:less';
        }
        return [get_string($key, self::COMPONENT, $a)];
    }

    /**
     * The change of the visits against the previous period, as the card, the Excel and the
     * sentences write it: an arrow, the sign and the percent of the user's language ("▲ +278 %").
     * It never starts with a sign, so a spreadsheet keeps it as plain text.
     *
     * @param int $change Change in percent.
     * @return string
     */
    public static function change_text(int $change): string {
        $percent = percent::signed($change);
        if ($change > 0) {
            return '▲ ' . $percent;
        }
        return $change < 0 ? '▼ ' . $percent : $percent;
    }

    /**
     * When the course moved: the busiest day of the daily trend.
     *
     * @param array $story Story.
     * @return string[]
     */
    private static function when(array $story): array {
        $busiest = $story['trend']['busiest'];
        if ($busiest === null) {
            return [get_string('story:when:nodata', self::COMPONENT)];
        }
        $sentences = [get_string('story:when:intro', self::COMPONENT)];
        $date = self::date(make_timestamp(...self::date_parts($busiest['date'])));
        $key = 'story:when:busiest';
        if ((int) $busiest['count'] === 1) {
            $key = 'story:when:busiestone';
        }
        $sentences[] = get_string($key, self::COMPONENT, (object) ['date' => $date, 'count' => $busiest['count']]);
        if ($story['trend']['truncated']) {
            $sentences[] = get_string('story:when:truncated', self::COMPONENT);
        }
        return $sentences;
    }

    /**
     * The path through the sections.
     *
     * @param array $story Story.
     * @return string[]
     */
    private static function sections(array $story): array {
        if (!$story['sections']) {
            return [get_string('story:sections:nodata', self::COMPONENT)];
        }
        $population = (int) $story['population'];
        return array_map(fn(array $section): string => self::section_sentence($section, $population), $story['sections']);
    }

    /**
     * One section: almost everyone, some or nobody came through it.
     *
     * @param array $section {name, reachcount, reachpct, level}.
     * @param int $population Students the figures count.
     * @return string
     */
    public static function section_sentence(array $section, int $population): string {
        $a = (object) [
            'name' => $section['name'],
            'count' => $section['reachcount'],
            'population' => $population,
            'pct' => percent::format((float) $section['reachpct']),
        ];
        $key = 'story:sections:some';
        if ((int) $section['reachcount'] === 0) {
            $key = 'story:sections:none';
        } else if ((int) $section['level'] === 6) {
            $key = 'story:sections:most';
        }
        return get_string($key, self::COMPONENT, $a);
    }

    /**
     * What you can do now: one suggestion per finding type of the period, naming the activity
     * the finding is about and why, so every suggestion rests on the course's own data.
     *
     * @param array $story Story.
     * @return string[]
     */
    private static function actions(array $story): array {
        if (!$story['suggestions'] || $story['emptyreason'] !== '') {
            return [get_string('story:actions:none', self::COMPONENT)];
        }
        return array_map([self::class, 'suggestion'], $story['suggestions']);
    }

    /**
     * One suggestion: "Activity: reason. Suggestion." when the finding names an activity.
     *
     * @param array $suggestion {type, name}.
     * @return string
     */
    private static function suggestion(array $suggestion): string {
        $suggest = get_string('story:suggest:' . $suggestion['type'], self::COMPONENT);
        if ($suggestion['name'] === '') {
            return $suggest;
        }
        return get_string('story:suggest:line', self::COMPONENT, (object) [
            'name' => $suggestion['name'],
            'reason' => get_string('story:reason:' . $suggestion['type'], self::COMPONENT),
            'suggest' => $suggest,
        ]);
    }

    /**
     * How to read this report: the figures, the colours and the privacy rules.
     *
     * @param array $story Story.
     * @return string[]
     */
    private static function howto(array $story): array {
        $sentences = [
            get_string('story:howto:reach', self::COMPONENT),
            get_string('story:howto:time', self::COMPONENT),
            get_string('story:howto:scroll', self::COMPONENT),
            get_string('story:howto:colours', self::COMPONENT, (object) [
                'lowest' => self::level_word(1),
                'highest' => self::level_word(6),
            ]),
            get_string('story:howto:success', self::COMPONENT),
            get_string('story:howto:privacy', self::COMPONENT, $story['minsize']),
        ];
        if ($story['privacynote'] !== '') {
            $sentences[] = $story['privacynote'];
        }
        return $sentences;
    }

    /**
     * A date in the user's language and time zone ("18 November 2026").
     *
     * @param int $timestamp Unix timestamp.
     * @return string
     */
    public static function date(int $timestamp): string {
        $format = get_string('strftimedate', 'langconfig');
        return userdate($timestamp, $format);
    }

    /**
     * Year, month and day of a 'Y-m-d' date, for make_timestamp().
     *
     * @param string $date Date as 'Y-m-d'.
     * @return int[]
     */
    private static function date_parts(string $date): array {
        $parts = explode('-', $date);
        return array_map('intval', $parts);
    }
}
