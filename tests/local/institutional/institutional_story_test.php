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

use local_datacurso_heatmap\local\export\story_figure;
use local_datacurso_heatmap\local\export\story_point;
use local_datacurso_heatmap\local\story\verdict;

/**
 * The institutional view told as a story for its PDF ({@see story}): figures with their tone,
 * interpreting sentences, subcategory bars, highlighted courses and courses that need attention
 * (only those with at least the privacy minimum of students) and the closing.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\institutional\story
 */
final class institutional_story_test extends \advanced_testcase {
    /** @var int Privacy minimum used by the tests. */
    private const K = 5;

    /**
     * An aggregable window payload, as course_stats stores it.
     *
     * @param int $pop Population.
     * @param int $active Active users.
     * @param int $cold Cold cms.
     * @param int $cms Trackable cms.
     * @return array
     */
    private static function agg(int $pop, int $active, int $cold = 0, int $cms = 4): array {
        return [
            'status' => $active > 0 ? 'active' : 'noactivity', 'population' => $pop, 'activeusers' => $active,
            'reachpct' => round($active / $pop * 100, 1), 'trackablecms' => $cms, 'coldcount' => $cold,
            'cold' => [], 'bymod' => ['page' => ['cms' => $cms, 'cold' => $cold]],
        ];
    }

    /**
     * A subtree like {@see rollup::subtree()} returns it.
     *
     * @param array $total Total sums.
     * @param array[] $children Children {id, name, sums}.
     * @return array
     */
    private static function tree(array $total, array $children = []): array {
        return ['total' => $total, 'own' => null, 'children' => $children, 'builtat' => 1];
    }

    /**
     * A course row in the {@see course_list::row()} shape.
     *
     * @param string $name Full name.
     * @param string $status Status.
     * @param int|null $pop Population (null: not aggregable).
     * @param float|null $reach Reach, %.
     * @param int $cold Cold activities.
     * @param int $cms Tracked activities.
     * @return array
     */
    private static function course(string $name, string $status, ?int $pop, ?float $reach = null, int $cold = 0, int $cms = 4): array {
        $aggregable = $pop !== null;
        return [
            'id' => crc32($name), 'fullname' => $name, 'status' => $status, 'statuslabel' => $status,
            'aggregable' => $aggregable, 'population' => $pop, 'activeusers' => $aggregable ? $pop : null,
            'reachpct' => $aggregable ? (float) $reach : null, 'coldcount' => $aggregable ? $cold : null,
            'trackablecms' => $aggregable ? $cms : null,
        ];
    }

    /**
     * Build the story of a total with optional children and courses.
     *
     * @param array $total Total sums.
     * @param array[] $children Children.
     * @param array[] $courses Course rows.
     * @return \local_datacurso_heatmap\local\export\story
     */
    private static function build(array $total, array $children = [], array $courses = []): \local_datacurso_heatmap\local\export\story {
        return story::build(self::tree($total, $children), rollup::kpis($total, self::K), $courses, self::K);
    }

    /**
     * Every sentence of a story, overview, bars title and details.
     *
     * @param \local_datacurso_heatmap\local\export\story $story Story.
     * @return string
     */
    private static function text(\local_datacurso_heatmap\local\export\story $story): string {
        $points = array_merge($story->overview, $story->details);
        $lines = array_map(fn(story_point $point): string => trim($point->figure . ' ' . $point->text), $points);
        $lines[] = $story->barstitle;
        foreach ($story->closing as $card) {
            $lines[] = $card->caption;
        }
        return implode("\n", $lines);
    }

    /**
     * Four figures: participation, mean reach, courses without activity and cold activities; the
     * participation reads good from 80 %, normal from 50 % and worrying below.
     */
    public function test_four_figures_take_their_tone_from_the_verdict(): void {
        $cases = [[8, story_figure::GOOD], [7, story_figure::NEUTRAL], [5, story_figure::NEUTRAL], [4, story_figure::WORRY]];
        foreach ($cases as [$active, $tone]) {
            $total = rollup::course_sums(self::agg(10, $active), self::agg(10, $active));
            $story = self::build($total);
            $this->assertCount(4, $story->figures);
            $this->assertSame($tone, $story->figures[0]->tone, "participation of $active / 10");
            $this->assertSame(verdict::reach($active * 10.0), $story->figures[1]->tone);
        }
    }

    /**
     * The figure of courses without activity counts them over every course; the cold figure
     * counts the cold activities over the tracked ones.
     */
    public function test_course_and_cold_figures_count_over_their_totals(): void {
        $total = rollup::add(
            rollup::course_sums(self::agg(10, 8, 1, 4), self::agg(10, 8)),
            rollup::course_sums(self::agg(10, 0, 4, 4), self::agg(10, 0))
        );
        $story = self::build($total);
        $this->assertSame('1 / 2', $story->figures[2]->value);
        $this->assertSame('5 / 8', $story->figures[3]->value);
        $this->assertSame(story_figure::NEUTRAL, $story->figures[2]->tone, 'one of two courses had activity');
    }

    /**
     * Fewer than the privacy minimum in the whole tree: the story is the single "too little data"
     * sentence, without figures, bars or closing. It is not marked as an empty state, which would
     * replace the Excel sheet with the sentence: the institutional Excel keeps its tables.
     */
    public function test_fewdata_tree_is_the_single_sentence(): void {
        $story = self::build(rollup::course_sums(self::agg(3, 2), self::agg(3, 2)));
        $this->assertFalse($story->is_empty_state());
        $this->assertSame([], $story->figures);
        $this->assertSame([], $story->bars);
        $this->assertSame([], $story->closing);
        $this->assertCount(1, $story->overview);
        $this->assertSame(get_string('inst:fewdatanotice', 'local_datacurso_heatmap'), $story->overview[0]->text);
    }

    /**
     * Subcategories with data become bars sorted by mean reach, at most ten; those with too little
     * data are told in one sentence instead of one row each.
     */
    public function test_subcategories_with_data_are_bars_and_the_rest_one_sentence(): void {
        $children = [];
        for ($i = 1; $i <= 12; $i++) {
            $sums = rollup::course_sums(self::agg(10, min(10, $i)), self::agg(10, min(10, $i)));
            $children[] = ['id' => $i, 'name' => 'Data ' . $i, 'sums' => $sums];
        }
        for ($i = 1; $i <= 3; $i++) {
            $children[] = ['id' => 100 + $i, 'name' => 'Few ' . $i, 'sums' => rollup::course_sums(self::agg(2, 1), self::agg(2, 1))];
        }
        $total = rollup::course_sums(self::agg(200, 150), self::agg(200, 150));

        $story = self::build($total, $children);

        $this->assertCount(10, $story->bars);
        $this->assertSame(100.0, $story->bars[0]->pct);
        $this->assertGreaterThanOrEqual($story->bars[9]->pct, $story->bars[8]->pct);
        $labels = array_map(fn($bar): string => $bar->label, $story->bars);
        $this->assertNotContains('Few 1', $labels);
        $this->assertStringContainsString(
            get_string('inststory:bars:fewdata', 'local_datacurso_heatmap', 3),
            $story->barstitle
        );
        $this->assertStringNotContainsString('Few 2', self::text($story));
    }

    /**
     * Highlighted courses and courses that need attention come only from courses with at least
     * the privacy minimum of students: a course under it is never named with figures.
     */
    public function test_courses_under_the_privacy_minimum_are_never_named(): void {
        $total = rollup::course_sums(self::agg(40, 30), self::agg(40, 30));
        $courses = [
            self::course('Tiny course', 'fewstudents', null),
            self::course('Bright course', 'active', 10, 95.0),
            self::course('Quiet course', 'noactivity', 10, 0.0, 4, 4),
            self::course('Mid course', 'active', 10, 40.0, 2, 4),
        ];

        $story = self::build($total, [], $courses);
        $text = self::text($story);

        $this->assertStringNotContainsString('Tiny course', $text);
        $this->assertStringContainsString('Bright course', $text);
        $this->assertStringContainsString(get_string('inststory:attention:noactivity', 'local_datacurso_heatmap', 'Quiet course'), $text);
        $this->assertStringContainsString('Mid course', $text);
    }

    /**
     * At most three highlighted courses, by highest reach, and three that need attention: the
     * courses without activity first.
     */
    public function test_three_highlighted_and_three_needing_attention(): void {
        $total = rollup::course_sums(self::agg(100, 60), self::agg(100, 60));
        $courses = [];
        foreach ([90, 85, 80, 75] as $reach) {
            $courses[] = self::course('High ' . $reach, 'active', 10, (float) $reach);
        }
        foreach ([1, 2, 3, 4] as $n) {
            $courses[] = self::course('Silent ' . $n, 'noactivity', 10, 0.0, 4, 4);
        }

        $text = self::text(self::build($total, [], $courses));

        foreach (['High 90', 'High 85', 'High 80', 'Silent 1', 'Silent 2', 'Silent 3'] as $name) {
            $this->assertStringContainsString($name, $text);
        }
        $this->assertStringNotContainsString('High 75', $text);
        $this->assertStringNotContainsString('Silent 4', $text);
    }

    /**
     * The change against the previous 30 days is only told when both periods have data: a
     * previous period without activity never reads as a fall of many points.
     */
    public function test_change_is_told_only_when_both_periods_have_data(): void {
        $withboth = self::build(rollup::course_sums(self::agg(10, 8), self::agg(10, 4)));
        $up = get_string('inststory:change:participation:up', 'local_datacurso_heatmap', (object) [
            'points' => format_float(40.0, 1), 'courses' => 1,
        ]);
        $this->assertStringContainsString($up, self::text($withboth));

        $emptyprev = self::build(rollup::course_sums(self::agg(10, 8), self::agg(10, 0)));
        $text = self::text($emptyprev);
        $this->assertStringNotContainsString(format_float(80.0, 1) . ' ', $text);
        $this->assertStringContainsString(get_string('inststory:change:none', 'local_datacurso_heatmap'), $text);
        foreach (['up', 'down', 'flat'] as $direction) {
            $prefix = explode('{', get_string_manager()->get_string(
                'inststory:change:participation:' . $direction,
                'local_datacurso_heatmap'
            ))[0];
            $this->assertStringNotContainsString($prefix, $text);
        }
    }

    /**
     * The closing has its three cards (the good, what worries, the first step), each with a
     * sentence, also when nothing stands out.
     */
    public function test_closing_has_three_cards(): void {
        $story = self::build(rollup::course_sums(self::agg(10, 6), self::agg(10, 6)));
        $this->assertCount(3, $story->closing);
        $this->assertSame([story_figure::GOOD, story_figure::WORRY, story_figure::NEUTRAL], array_map(
            fn(story_figure $card): string => $card->tone,
            $story->closing
        ));
        foreach ($story->closing as $card) {
            $this->assertNotSame('', $card->caption);
        }
    }

    /**
     * Cold activities are told by their translated activity type, never the internal module name.
     */
    public function test_cold_activities_are_told_by_translated_type(): void {
        $total = rollup::course_sums(self::agg(10, 8, 3, 4), self::agg(10, 8));
        $text = self::text(self::build($total));
        $this->assertStringContainsString(get_string('modulenameplural', 'mod_page'), $text);
        $this->assertStringNotContainsString('page (', $text);
    }
}
