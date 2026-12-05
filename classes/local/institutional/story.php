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

namespace local_datacurso_heatmap\local\institutional;

use local_datacurso_heatmap\local\export\story as export_story;
use local_datacurso_heatmap\local\export\story_bar;
use local_datacurso_heatmap\local\export\story_figure;
use local_datacurso_heatmap\local\export\story_point;
use local_datacurso_heatmap\local\heat_scale;
use local_datacurso_heatmap\local\story\verdict;
use local_datacurso_heatmap\output\institutional_cards;

/**
 * The institutional view (the site or a category) told as a story for its PDF, from the general
 * to the detail: four figures with their tone, sentences that read them, the subcategories with
 * data as bars (those with too little data in one sentence), a few highlighted courses and a few
 * that need attention, the cold activities by type and a three-part closing.
 *
 * Privacy and anti-ranking hold by construction: only course rows that are aggregable at the
 * current minimum group size are ever named with a figure, and nothing here reads people: no
 * teacher is ever named or compared. Every reading comes from {@see verdict}.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class story {
    /** @var int Subcategories drawn as bars, at most. */
    private const MAX_BARS = 10;

    /** @var int Highlighted courses and courses that need attention, at most each. */
    private const MAX_COURSES = 3;

    /** @var int Activity types named in the cold activities sentence, at most. */
    private const MAX_TYPES = 3;

    /** @var string Component of the language strings. */
    private const COMPONENT = 'local_datacurso_heatmap';

    /**
     * Build the story.
     *
     * @param array $tree {@see rollup::subtree()} result.
     * @param array $kpis {@see rollup::kpis()} of the subtree total.
     * @param array[] $courses {@see course_list::row()} rows of the courses of the permitted
     *      subtree ({@see course_list::subtree_rows()}): the category's own and its subcategories'.
     * @param int $k Minimum group size.
     * @return export_story
     */
    public static function build(array $tree, array $kpis, array $courses, int $k): export_story {
        $heading = self::str('inststory:title');
        if ($kpis['fewdata']) {
            // The single "too little data" sentence, without figures. Not an empty-state story:
            // that would replace the Excel sheet with the sentence, and the Excel keeps its tables.
            return new export_story($heading, [new story_point(self::str('inst:fewdatanotice'))]);
        }
        $hasown = (bool) $courses;
        $courses = array_values(array_filter(
            $courses,
            fn(array $course): bool => $course['aggregable'] && (int) $course['population'] >= $k
        ));
        $highlights = self::highlights($courses);
        $attention = self::attention($courses, $highlights);
        $children = self::children($tree['children'] ?? [], $k);

        return new export_story(
            $heading,
            self::overview($kpis),
            self::details($kpis, $highlights, $attention, $hasown ? $courses : null, $k),
            false,
            self::figures($tree['total']['last'], $kpis),
            self::bars($children['data']),
            self::bars_title(count($children['data']), $children['fewdata']),
            null,
            [],
            self::closing($kpis, $highlights, $attention),
        );
    }

    /**
     * The four figures: participation, mean reach, courses without activity and cold activities.
     *
     * @param array $last Last-window sums (active, pop).
     * @param array $kpis KPIs.
     * @return story_figure[]
     */
    private static function figures(array $last, array $kpis): array {
        $courses = array_sum($kpis['counts']);
        return [
            new story_figure(
                institutional_cards::percent((float) $kpis['participation']),
                self::str('inststory:fig:participation', (object) ['active' => (int) $last['active'], 'pop' => (int) $last['pop']]),
                verdict::participation((float) $kpis['participation'])
            ),
            new story_figure(
                institutional_cards::percent((float) $kpis['meanreach']),
                self::str('inststory:fig:meanreach'),
                verdict::reach((float) $kpis['meanreach'])
            ),
            new story_figure(
                $kpis['noactivity'] . ' / ' . $courses,
                self::str('inststory:fig:noactivity'),
                self::courses_tone($kpis)
            ),
            new story_figure(
                $kpis['cold'] . ' / ' . $kpis['cms'],
                self::str('inststory:fig:cold'),
                self::cold_tone($kpis)
            ),
        ];
    }

    /**
     * The tone of the courses without activity: the share of courses with students that had
     * activity, read like participation.
     *
     * @param array $kpis KPIs.
     * @return string
     */
    private static function courses_tone(array $kpis): string {
        $withstudents = (int) $kpis['counts']['active'] + (int) $kpis['noactivity'];
        if ($withstudents === 0) {
            return story_figure::NEUTRAL;
        }
        return verdict::participation((int) $kpis['counts']['active'] / $withstudents * 100);
    }

    /**
     * The tone of the cold activities: the share of tracked activities that got visits, read like
     * participation.
     *
     * @param array $kpis KPIs.
     * @return string
     */
    private static function cold_tone(array $kpis): string {
        if ($kpis['coldpct'] === null) {
            return story_figure::NEUTRAL;
        }
        return verdict::participation(100 - (float) $kpis['coldpct']);
    }

    /**
     * The sentences that read the figures, and the change against the previous 30 days.
     *
     * @param array $kpis KPIs.
     * @return story_point[]
     */
    private static function overview(array $kpis): array {
        $participation = (float) $kpis['participation'];
        $reach = (float) $kpis['meanreach'];
        $lines = [
            self::str(
                'inststory:participation:' . verdict::participation($participation),
                institutional_cards::percent($participation)
            ),
            self::str('inststory:reach:' . verdict::reach($reach), institutional_cards::percent($reach)),
            self::noactivity_sentence($kpis),
        ];
        if ($kpis['cold'] > 0) {
            $lines[] = self::str('inststory:cold', (object) ['cold' => (int) $kpis['cold'], 'cms' => (int) $kpis['cms']]);
        }
        $lines = array_merge($lines, self::change_sentences($kpis));
        return array_map(fn(string $line): story_point => new story_point($line), array_filter($lines));
    }

    /**
     * How many courses had no activity, and whether the activity is concentrated in a few.
     *
     * @param array $kpis KPIs.
     * @return string
     */
    private static function noactivity_sentence(array $kpis): string {
        $total = array_sum($kpis['counts']);
        $none = (int) $kpis['noactivity'];
        if ($none === 0) {
            return self::str('inststory:noactivity:none');
        }
        $a = (object) ['count' => $none, 'total' => $total];
        return self::str($none * 2 >= $total ? 'inststory:noactivity:most' : 'inststory:noactivity:some', $a);
    }

    /**
     * The change of participation and mean reach against the previous 30 days, only when both
     * periods have data (a previous period without activity is not a fall or a rise).
     *
     * @param array $kpis KPIs.
     * @return string[]
     */
    private static function change_sentences(array $kpis): array {
        $lines = [];
        foreach (['participation', 'meanreach'] as $region) {
            $change = self::change($kpis, $region);
            if ($change === null) {
                continue;
            }
            $direction = ['good' => 'up', 'worry' => 'down', 'neutral' => 'flat'][verdict::change($change)];
            $lines[] = self::str("inststory:change:$region:$direction", (object) [
                'points' => format_float(abs($change), 1),
                'courses' => (int) $kpis['trend']['courses'],
            ]);
        }
        return $lines ?: [self::str('inststory:change:none')];
    }

    /**
     * The change of a figure in points, or null when one of the two periods has no data.
     *
     * @param array $kpis KPIs.
     * @param string $region 'participation' or 'meanreach'.
     * @return float|null
     */
    private static function change(array $kpis, string $region): ?float {
        $trend = $kpis['trend'] ?? null;
        if ($trend === null || (float) $trend[$region . 'prev'] <= 0.0 || (float) $trend[$region . 'last'] <= 0.0) {
            return null;
        }
        return (float) $trend[$region];
    }

    /**
     * The direct subcategories split into those with data (sorted by mean reach, highest first)
     * and the number of those with too little data.
     *
     * @param array[] $children {@see rollup::subtree()} children.
     * @param int $k Minimum group size.
     * @return array{data: array[], fewdata: int}
     */
    private static function children(array $children, int $k): array {
        $data = [];
        $fewdata = 0;
        foreach ($children as $child) {
            $kpis = rollup::kpis($child['sums'], $k);
            if ($kpis['fewdata']) {
                $fewdata++;
                continue;
            }
            $last = $child['sums']['last'];
            $data[] = ['name' => (string) $child['name'], 'reach' => (float) $kpis['meanreach'],
                'active' => (int) $last['active'], 'pop' => (int) $last['pop']];
        }
        usort($data, fn(array $a, array $b): int => [$b['reach'], $a['name']] <=> [$a['reach'], $b['name']]);
        return ['data' => $data, 'fewdata' => $fewdata];
    }

    /**
     * The subcategories with data as bars, at most {@see self::MAX_BARS}.
     *
     * @param array[] $children Subcategories with data, sorted.
     * @return story_bar[]
     */
    private static function bars(array $children): array {
        return array_map(fn(array $child): story_bar => new story_bar(
            $child['name'],
            $child['reach'],
            heat_scale::bucket('alcance', $child['reach']),
            self::str('inststory:bar', (object) [
                'reach' => institutional_cards::percent($child['reach']),
                'active' => $child['active'],
                'pop' => $child['pop'],
            ])
        ), array_slice($children, 0, self::MAX_BARS));
    }

    /**
     * The sentence before the bars: which subcategories they show, and how many have too little
     * data to show figures.
     *
     * @param int $withdata Subcategories with data.
     * @param int $fewdata Subcategories with too little data.
     * @return string
     */
    private static function bars_title(int $withdata, int $fewdata): string {
        $parts = [];
        if ($withdata > self::MAX_BARS) {
            $parts[] = self::str('inststory:bars:top', (object) ['shown' => self::MAX_BARS, 'total' => $withdata]);
        } else if ($withdata > 0) {
            $parts[] = self::str('inststory:bars:all');
        }
        if ($fewdata > 0) {
            $parts[] = $fewdata === 1 ? self::str('inststory:bars:fewdataone') : self::str('inststory:bars:fewdata', $fewdata);
        }
        return implode(' ', $parts);
    }

    /**
     * The courses with activity and the highest reach, at most {@see self::MAX_COURSES}.
     *
     * @param array[] $courses Aggregable course rows.
     * @return array[]
     */
    private static function highlights(array $courses): array {
        $active = array_filter($courses, fn(array $course): bool => $course['status'] === 'active' && $course['reachpct'] > 0);
        usort($active, fn(array $a, array $b): int => [$b['reachpct'], $a['fullname']] <=> [$a['reachpct'], $b['fullname']]);
        return array_slice($active, 0, self::MAX_COURSES);
    }

    /**
     * The courses that need attention: first those without activity, then those with the lowest
     * reach or with cold activities, at most {@see self::MAX_COURSES}, never a highlighted one.
     *
     * @param array[] $courses Aggregable course rows.
     * @param array[] $highlights Highlighted courses.
     * @return array[]
     */
    private static function attention(array $courses, array $highlights): array {
        $taken = array_column($highlights, 'id');
        $silent = [];
        $low = [];
        foreach ($courses as $course) {
            if (in_array($course['id'], $taken, true)) {
                continue;
            }
            if ($course['status'] === 'noactivity') {
                $silent[] = $course;
            } else if (verdict::reach((float) $course['reachpct']) !== story_figure::GOOD || $course['coldcount'] > 0) {
                $low[] = $course;
            }
        }
        usort($low, fn(array $a, array $b): int =>
            [$a['reachpct'], $b['coldcount'], $a['fullname']] <=> [$b['reachpct'], $a['coldcount'], $b['fullname']]);
        return array_slice(array_merge($silent, $low), 0, self::MAX_COURSES);
    }

    /**
     * The detail: highlighted courses, courses that need attention and the cold activities by type.
     *
     * @param array $kpis KPIs.
     * @param array[] $highlights Highlighted courses.
     * @param array[] $attention Courses that need attention.
     * @param array[]|null $courses Aggregable course rows; null when the subtree has no course
     *      with figures at all.
     * @param int $k Minimum group size.
     * @return story_point[]
     */
    private static function details(array $kpis, array $highlights, array $attention, ?array $courses, int $k): array {
        $lines = [];
        if ($courses) {
            $lines[] = self::str($highlights ? 'inststory:highlights' : 'inststory:highlights:none');
            foreach ($highlights as $course) {
                $lines[] = self::str('inststory:highlight', (object) [
                    'name' => $course['fullname'],
                    'reach' => institutional_cards::percent((float) $course['reachpct']),
                    'active' => (int) $course['activeusers'],
                    'pop' => (int) $course['population'],
                ]);
            }
            $lines[] = self::str($attention ? 'inststory:attention' : 'inststory:attention:none');
            foreach ($attention as $course) {
                $lines[] = self::attention_sentence($course);
            }
        } else if ($courses !== null) {
            $lines[] = self::str('inststory:courses:none', $k);
        }
        $types = self::cold_types($kpis['bymod']);
        if ($types !== '') {
            $lines[] = self::str('inststory:coldtypes', $types);
        }
        return array_map(fn(string $line): story_point => new story_point($line), $lines);
    }

    /**
     * Why one course needs attention.
     *
     * @param array $course Course row.
     * @return string
     */
    private static function attention_sentence(array $course): string {
        if ($course['status'] === 'noactivity') {
            return self::str('inststory:attention:noactivity', $course['fullname']);
        }
        return self::str('inststory:attention:low', (object) [
            'name' => $course['fullname'],
            'reach' => institutional_cards::percent((float) $course['reachpct']),
            'cold' => (int) $course['coldcount'],
            'cms' => (int) $course['trackablecms'],
        ]);
    }

    /**
     * The activity types with the most cold activities, translated: "Pages (12), Files (8)".
     *
     * @param array[] $bymod {@see rollup::kpis()} `bymod`.
     * @return string '' when no activity is cold.
     */
    private static function cold_types(array $bymod): string {
        $cold = array_filter($bymod, fn(array $mod): bool => $mod['cold'] > 0);
        usort($cold, fn(array $a, array $b): int => [$b['cold'], $a['modname']] <=> [$a['cold'], $b['modname']]);
        $parts = array_map(
            fn(array $mod): string => self::module_name($mod['modname']) . ' (' . $mod['cold'] . ')',
            array_slice($cold, 0, self::MAX_TYPES)
        );
        return implode(', ', $parts);
    }

    /**
     * The translated plural name of an activity type, or its internal name when it has none.
     *
     * @param string $modname Module name ("page").
     * @return string
     */
    private static function module_name(string $modname): string {
        $component = 'mod_' . $modname;
        if (get_string_manager()->string_exists('modulenameplural', $component)) {
            return get_string('modulenameplural', $component);
        }
        return $modname;
    }

    /**
     * The three closing cards: the good, what worries and the first step.
     *
     * @param array $kpis KPIs.
     * @param array[] $highlights Highlighted courses.
     * @param array[] $attention Courses that need attention.
     * @return story_figure[]
     */
    private static function closing(array $kpis, array $highlights, array $attention): array {
        $worry = self::worry($kpis, $attention);
        return [
            new story_figure(self::str('story:closing:heading:good'), self::good($kpis, $highlights), story_figure::GOOD),
            new story_figure(self::str('story:closing:heading:worry'), $worry['text'], story_figure::WORRY),
            new story_figure(self::str('story:closing:heading:step'), self::step($worry['key'], $kpis), story_figure::NEUTRAL),
        ];
    }

    /**
     * The good: a participation or reach that reads good, or the first highlighted course.
     *
     * @param array $kpis KPIs.
     * @param array[] $highlights Highlighted courses.
     * @return string
     */
    private static function good(array $kpis, array $highlights): string {
        $participation = (float) $kpis['participation'];
        if (verdict::participation($participation) === story_figure::GOOD) {
            return self::str('inststory:closing:good:participation', institutional_cards::percent($participation));
        }
        if ($highlights) {
            return self::str('inststory:closing:good:course', (object) [
                'name' => $highlights[0]['fullname'],
                'reach' => institutional_cards::percent((float) $highlights[0]['reachpct']),
            ]);
        }
        $reach = (float) $kpis['meanreach'];
        if (verdict::reach($reach) === story_figure::GOOD) {
            return self::str('inststory:closing:good:reach', institutional_cards::percent($reach));
        }
        return self::str('inststory:closing:good:none');
    }

    /**
     * What worries: most courses without activity, a low participation, a low reach or cold
     * activities, in that order.
     *
     * @param array $kpis KPIs.
     * @param array[] $attention Courses that need attention.
     * @return array{key: string, text: string}
     */
    private static function worry(array $kpis, array $attention): array {
        $total = array_sum($kpis['counts']);
        $participation = (float) $kpis['participation'];
        $reach = (float) $kpis['meanreach'];
        if ($kpis['noactivity'] > 0 && $kpis['noactivity'] * 2 >= $total) {
            $a = (object) ['count' => (int) $kpis['noactivity'], 'total' => $total];
            $text = self::str('inststory:closing:worry:noactivity', $a);
            return ['key' => 'noactivity', 'text' => $text];
        }
        if (verdict::participation($participation) === story_figure::WORRY) {
            $text = self::str('inststory:closing:worry:participation', institutional_cards::percent($participation));
            return ['key' => 'participation', 'text' => $text];
        }
        if (verdict::reach($reach) === story_figure::WORRY) {
            return ['key' => 'reach', 'text' => self::str('inststory:closing:worry:reach', institutional_cards::percent($reach))];
        }
        if ($attention) {
            return ['key' => 'course', 'text' => self::attention_sentence($attention[0])];
        }
        if ($kpis['cold'] > 0) {
            $a = (object) ['cold' => (int) $kpis['cold'], 'cms' => (int) $kpis['cms']];
            $text = self::str('inststory:closing:worry:cold', $a);
            return ['key' => 'cold', 'text' => $text];
        }
        return ['key' => 'none', 'text' => self::str('inststory:closing:worry:none')];
    }

    /**
     * The first step, following what worries.
     *
     * @param string $worry Key of what worries.
     * @param array $kpis KPIs.
     * @return string
     */
    private static function step(string $worry, array $kpis): string {
        if ($worry === 'cold' || ($worry === 'none' && $kpis['cold'] > 0)) {
            $types = self::cold_types($kpis['bymod']);
            return $types !== '' ? self::str('inststory:closing:step:cold', $types) : self::str('inststory:closing:step:none');
        }
        return self::str('inststory:closing:step:' . $worry);
    }

    /**
     * A language string of the plugin.
     *
     * @param string $key String key.
     * @param mixed $a Placeholder value.
     * @return string
     */
    private static function str(string $key, $a = null): string {
        return get_string($key, self::COMPONENT, $a);
    }
}
