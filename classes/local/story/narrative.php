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
use local_datacurso_heatmap\local\report;

/**
 * The sentences of the course story: fixed language strings filled with the figures of a
 * {@see builder::build()} story, one list per chapter, from the general to the detail.
 *
 * No text is generated: the same story always gives the same sentences, in the user's language.
 * Figures are read as good, normal or worrying by {@see verdict}, so the sentences say what a
 * number means instead of repeating it; each chapter after the summary opens with a sentence that
 * leads from the one before ({@see self::bridge()}), and the story ends with three ideas
 * ({@see self::closing()}).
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
    public const CHAPTERS = ['cover', 'summary', 'movement', 'when', 'sections', 'stars', 'nudges', 'actions', 'closing',
        'howto'];

    /** @var string[] Chapters that carry figures, replaced by the privacy sentence when suppressed. */
    private const FIGURE_CHAPTERS = ['summary', 'movement', 'when', 'sections', 'stars', 'nudges', 'closing'];

    /** @var string[] Chapters that open with a sentence leading from the chapter before. */
    private const BRIDGED_CHAPTERS = ['movement', 'when', 'sections', 'stars', 'nudges', 'actions', 'closing'];

    /** @var int Shortest period, in days, whose length is told in months. */
    private const MONTHS_FROM_DAYS = 60;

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
     * The sentence that leads into a chapter from the one before ("Now let us see how far students
     * got..."); '' for the cover, the summary and the reading guide.
     *
     * @param string $key Chapter key.
     * @return string
     */
    public static function bridge(string $key): string {
        if (!in_array($key, self::BRIDGED_CHAPTERS, true)) {
            return '';
        }
        return get_string('story:bridge:' . $key, self::COMPONENT);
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
        if ($key === 'closing') {
            return array_map(fn(story_figure $card): string => $card->value . ': ' . $card->caption, self::closing($story));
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
     * Your course in 30 seconds: what the figures of the boxes mean. Participation read as good,
     * fair or low, then the visits and the time of each student who came in.
     *
     * @param array $story Story.
     * @return string[]
     */
    private static function summary(array $story): array {
        $movement = $story['movement'];
        $active = (int) $movement['active'];
        if ($active === 0 && (int) $movement['views'] === 0) {
            return [get_string('story:summary:nodata', self::COMPONENT)];
        }
        $pct = self::participation($story);
        $sentences = [get_string('story:summary:verdict:' . verdict::participation($pct), self::COMPONENT, percent::format($pct))];
        if ($active > 0) {
            $sentences[] = self::visits_sentence((int) round((int) $movement['views'] / $active));
            $sentences[] = self::time_sentence((int) round((int) $movement['seconds'] / $active));
        }
        return $sentences;
    }

    /**
     * Students who came in, in percent of the population, rounded.
     *
     * @param array $story Story.
     * @return int
     */
    public static function participation(array $story): int {
        $population = (int) $story['population'];
        if ($population <= 0) {
            return 0;
        }
        return (int) round((int) $story['movement']['active'] / $population * 100);
    }

    /**
     * "Each student who came in made about 20 visits to activities."
     *
     * @param int $visits Visits per active student, rounded.
     * @return string
     */
    private static function visits_sentence(int $visits): string {
        if ($visits <= 1) {
            return get_string('story:summary:pervisitone', self::COMPONENT);
        }
        return get_string('story:summary:pervisit', self::COMPONENT, $visits);
    }

    /**
     * "On average, each of them spent 1 hour 20 mins in the activities."
     *
     * @param int $seconds Active seconds per active student.
     * @return string
     */
    private static function time_sentence(int $seconds): string {
        if ($seconds <= 0) {
            return get_string('story:summary:notime', self::COMPONENT);
        }
        return get_string('story:summary:perstudent', self::COMPONENT, report::format_duration($seconds));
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
     * sentences write it: a word and the percent of the user's language ("up 278 %", "down 6 %").
     * It never starts with a sign, so a spreadsheet keeps it as plain text.
     *
     * @param int $change Change in percent.
     * @return string
     */
    public static function change_text(int $change): string {
        if ($change > 0) {
            return get_string('story:change:up', self::COMPONENT, percent::format($change));
        }
        if ($change < 0) {
            return get_string('story:change:down', self::COMPONENT, percent::format(abs($change)));
        }
        return percent::format(0);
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
        $sentences[] = self::average_sentence($story['trend']['days']);
        if ($story['trend']['truncated'] && ($story['trend']['windowfrom'] ?? '') !== '') {
            $sentences[] = self::window_sentence($story);
        }
        $quiet = $story['trend']['quiet'] ?? null;
        if ($quiet !== null) {
            $sentences[] = get_string('story:when:quiettail', self::COMPONENT, (object) [
                'date' => self::date(make_timestamp(...self::date_parts($quiet['from']))),
                'days' => (int) $quiet['days'],
            ]);
        }
        return $sentences;
    }

    /**
     * "On an average day, 8.6 students came in."
     *
     * @param array $days List of {date, count}.
     * @return string
     */
    private static function average_sentence(array $days): string {
        $average = array_sum(array_column($days, 'count')) / max(1, count($days));
        return get_string('story:when:average', self::COMPONENT, format_float($average, 1, true, true));
    }

    /**
     * "The chart shows 27 October to 26 November: the last 31 days of a period of 5 months."
     *
     * @param array $story Story.
     * @return string
     */
    private static function window_sentence(array $story): string {
        $trend = $story['trend'];
        $days = (int) $story['days'];
        $length = get_string('story:when:length:days', self::COMPONENT, $days);
        if ($days >= self::MONTHS_FROM_DAYS) {
            $length = get_string('story:when:length:months', self::COMPONENT, (int) round($days / 30.44));
        }
        return get_string('story:when:window', self::COMPONENT, (object) [
            'from' => self::date(make_timestamp(...self::date_parts($trend['windowfrom']))),
            'to' => self::date(make_timestamp(...self::date_parts($trend['windowto']))),
            'days' => count($trend['days']),
            'length' => $length,
        ]);
    }

    /**
     * The quiet stretch at the end of the daily chart, for the grey band: its first column and
     * length, and its label; null when the chart does not end quiet.
     *
     * @param array $story Story.
     * @return array{start: int, length: int, label: string}|null
     */
    public static function quiet_band(array $story): ?array {
        $quiet = $story['trend']['quiet'] ?? null;
        if ($quiet === null) {
            return null;
        }
        return ['start' => (int) $quiet['start'], 'length' => (int) $quiet['days'],
            'label' => get_string('story:when:quietband', self::COMPONENT)];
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
        $sentences = array_map(fn(array $section): string => self::section_sentence($section, $population), $story['sections']);
        $trend = self::sections_trend($story['sections']);
        if ($trend !== '') {
            array_unshift($sentences, $trend);
        }
        return $sentences;
    }

    /**
     * The path from the first section to the last, read by {@see verdict::section_trend()}: "As the
     * course goes on, fewer students get there: from 95% in Section 1 to 60% in Section 3." '' with
     * fewer than two sections.
     *
     * @param array[] $sections Sections of the story.
     * @return string
     */
    public static function sections_trend(array $sections): string {
        if (count($sections) < 2) {
            return '';
        }
        $first = reset($sections);
        $last = end($sections);
        $trend = verdict::section_trend((float) $first['reachpct'], (float) $last['reachpct']);
        return get_string('story:sections:trend:' . $trend, self::COMPONENT, (object) [
            'first' => $first['name'],
            'firstpct' => percent::format((float) $first['reachpct']),
            'last' => $last['name'],
            'lastpct' => percent::format((float) $last['reachpct']),
        ]);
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
     * What you can do now: an introduction, then one suggestion per finding type of the period,
     * naming the activity the finding is about and why, so every suggestion rests on the course's
     * own data. An activity the story did not show before is introduced with its section and level.
     *
     * @param array $story Story.
     * @return string[]
     */
    private static function actions(array $story): array {
        if (!$story['suggestions'] || $story['emptyreason'] !== '') {
            return [get_string('story:actions:none', self::COMPONENT)];
        }
        $lines = array_map(fn(array $suggestion): string => self::suggestion($story, $suggestion), $story['suggestions']);
        return array_merge([get_string('story:actions:intro', self::COMPONENT)], $lines);
    }

    /**
     * The suggestions as cards: the activity's module name (its icon), its name, why it is pointed
     * out and what to do. '' fields are left out of the card.
     *
     * @param array $story Story.
     * @return array[] List of {type, name, why, todo}.
     */
    public static function action_cards(array $story): array {
        $cards = [];
        foreach ($story['suggestions'] as $suggestion) {
            $type = (string) $suggestion['type'];
            $why = '';
            if ((string) $suggestion['name'] !== '') {
                $why = get_string('story:reason:' . $type, self::COMPONENT);
                $where = self::where($story, $suggestion, 'story:actions:wherecard');
                if ($where !== '') {
                    $why = $where . ' ' . $why;
                }
            }
            $cards[] = [
                'type' => (string) ($suggestion['modname'] ?? ''),
                'name' => (string) $suggestion['name'],
                'why' => $why,
                'todo' => get_string('story:suggest:' . $type, self::COMPONENT),
            ];
        }
        return $cards;
    }

    /**
     * One suggestion: "Activity: reason. Suggestion." when the finding names an activity, with the
     * activity's section and level first when the story did not show it before.
     *
     * @param array $story Story.
     * @param array $suggestion {type, name, cmid, modname, section}.
     * @return string
     */
    private static function suggestion(array $story, array $suggestion): string {
        $suggest = get_string('story:suggest:' . $suggestion['type'], self::COMPONENT);
        if ($suggestion['name'] === '') {
            return $suggest;
        }
        $reason = get_string('story:reason:' . $suggestion['type'], self::COMPONENT);
        $where = self::where($story, $suggestion, 'story:actions:where');
        if ($where !== '') {
            return $where . ' ' . $reason . ' ' . $suggest;
        }
        return get_string('story:suggest:line', self::COMPONENT, (object) [
            'name' => $suggestion['name'],
            'reason' => $reason,
            'suggest' => $suggest,
        ]);
    }

    /**
     * Where an activity the story did not show before (not a star nor a nudge) is: "Unit 1
     * handbook, in Section 2: 75% of the students opened it (Many)." '' when it was shown already
     * or its figures or section are unknown.
     *
     * @param array $story Story.
     * @param array $suggestion Suggestion.
     * @param string $key Language string.
     * @return string
     */
    private static function where(array $story, array $suggestion, string $key): string {
        $cmid = (int) ($suggestion['cmid'] ?? 0);
        $section = (string) ($suggestion['section'] ?? '');
        $shown = array_merge(array_column($story['stars'], 'cmid'), array_column($story['nudges'], 'cmid'));
        if ($cmid === 0 || $section === '' || in_array($cmid, $shown, true)) {
            return '';
        }
        $activity = array_column($story['activities'], null, 'cmid')[$cmid] ?? null;
        if ($activity === null) {
            return '';
        }
        return get_string($key, self::COMPONENT, (object) [
            'name' => $suggestion['name'],
            'section' => $section,
            'pct' => percent::format((float) $activity['reachpct']),
            'level' => self::level_word((int) $activity['level']),
        ]);
    }

    /**
     * In short: three cards, the good, what worries and the first step ({@see closing_sentences}).
     *
     * @param array $story Story.
     * @return story_figure[] Heading as value, sentence as caption.
     */
    public static function closing(array $story): array {
        return closing_sentences::cards($story);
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
