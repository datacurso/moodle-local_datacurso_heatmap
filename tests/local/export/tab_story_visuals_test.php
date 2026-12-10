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
 * The visuals of the course map tab's story: big figures with their tone, one bar per section,
 * the best and weakest activities as cards and the three closing cards. A story with nothing to
 * tell keeps no visuals.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\export\tab_story
 * @covers \local_datacurso_heatmap\local\export\map_story
 * @covers \local_datacurso_heatmap\local\export\map_story_visuals
 */
final class tab_story_visuals_test extends \advanced_testcase {
    /** @var string Component. */
    private const COMPONENT = 'local_datacurso_heatmap';

    /**
     * One activity of the map context.
     *
     * @param string $name Activity name.
     * @param ?float $value Value of the metric, or null for no data.
     * @param string $metric Metric name.
     * @param string $modname Module name.
     * @return array
     */
    private static function cm(string $name, ?float $value, string $metric = 'alcance', string $modname = 'page'): array {
        $entry = ['name' => $metric, 'nodata' => true, 'value' => 0, 'display' => 'Sin datos'];
        if ($value !== null) {
            $entry = ['name' => $metric, 'nodata' => false, 'value' => $value, 'display' => 'v' . $value];
        }
        return ['iscm' => true, 'issection' => false, 'name' => $name, 'modname' => $modname, 'metrics' => [$entry]];
    }

    /**
     * A map context.
     *
     * @param array $sections Sections, each {name, children}.
     * @param string $metric Selected metric.
     * @return array
     */
    private static function map_ctx(array $sections, string $metric = 'alcance'): array {
        return ['suppressed' => false, 'currentmetric' => $metric, 'legendunit' => '', 'sections' => $sections, 'singlecm' => null];
    }

    /**
     * The headings of the closing cards.
     *
     * @return string[]
     */
    private static function closing_headings(): array {
        $heading = fn(string $part): string => get_string('story:closing:heading:' . $part, self::COMPONENT);
        return [$heading('good'), $heading('worry'), $heading('step')];
    }

    /**
     * Value, caption and tone of each figure.
     *
     * @param story_figure[] $figures Figures.
     * @return array[]
     */
    private static function figures(array $figures): array {
        return array_map(fn(story_figure $figure): array => [$figure->value, $figure->caption, $figure->tone], $figures);
    }

    /**
     * Assert a story carries no visuals at all.
     *
     * @param story $story Story.
     * @return void
     */
    private function assert_no_visuals(story $story): void {
        $this->assertTrue($story->is_empty_state());
        $this->assertSame([], $story->figures);
        $this->assertSame([], $story->bars);
        $this->assertNull($story->columns);
        $this->assertSame([], $story->cards);
        $this->assertSame([], $story->closing);
    }

    public function test_map_has_figures_section_bars_cards_and_a_closing(): void {
        $ctx = self::map_ctx([
            ['name' => 'Unit 1', 'children' => [self::cm('Forum A', 90, 'alcance', 'forum'), self::cm('Page B', null)]],
            ['name' => 'Unit 2', 'children' => [self::cm('Quiz C', 10, 'alcance', 'quiz'), self::cm('Page D', 50)]],
            ['name' => 'Unit 3', 'children' => [self::cm('Page E', null)]],
        ]);

        $story = tab_story::map($ctx);

        $this->assertSame([
            [get_string('tabstory:fig:value:outof', self::COMPONENT, (object) ['count' => 3, 'total' => 5]),
                get_string('tabstory:fig:map:withdata', self::COMPONENT), story_figure::NEUTRAL],
            ['v90', get_string('tabstory:fig:map:highest', self::COMPONENT, 'Forum A'), story_figure::GOOD],
            ['v10', get_string('tabstory:fig:map:lowest', self::COMPONENT, 'Quiz C'), story_figure::WORRY],
        ], self::figures($story->figures));
        $this->assertSame(
            get_string('tabstory:map:barstitle', self::COMPONENT, get_string('metric:alcance', self::COMPONENT)),
            $story->barstitle
        );
        $this->assertCount(3, $story->bars, 'one bar per section');
        $this->assertSame('Unit 1', $story->bars[0]->label);
        $this->assertEqualsWithDelta(90.0, $story->bars[0]->pct, 0.01, 'a percent metric fills by its own value');
        $this->assertSame(\local_datacurso_heatmap\local\heat_scale::bucket('alcance', 90), $story->bars[0]->level);
        $this->assertEqualsWithDelta(30.0, $story->bars[1]->pct, 0.01, 'average of the measured activities');
        $this->assertSame(0.0, $story->bars[2]->pct);
        $this->assertSame(get_string('tabstory:map:barempty', self::COMPONENT), $story->bars[2]->caption);
        // Three measured activities: one best and one furthest behind, so both columns match.
        $this->assertSame(['Forum A', 'Quiz C'], array_column($story->cards, 'name'));
        $this->assertSame(['forum', 'quiz'], array_column($story->cards, 'type'));
        $this->assertSame(get_string('tabstory:map:card:best', self::COMPONENT, 'v90'), $story->cards[0]['why']);
        $this->assertSame(get_string('tabstory:map:todo:weak', self::COMPONENT), $story->cards[1]['todo']);
        $this->assertSame(self::closing_headings(), array_map(fn(story_figure $card): string => $card->value, $story->closing));
        $this->assertSame(
            [story_figure::GOOD, story_figure::WORRY, story_figure::NEUTRAL],
            array_map(fn(story_figure $card): string => $card->tone, $story->closing)
        );
        $this->assertSame(get_string('tabstory:closing:step:map', self::COMPONENT, 'Quiz C'), $story->closing[2]->caption);
    }

    public function test_map_cards_take_at_most_three_best_and_three_weakest(): void {
        $children = [];
        foreach ([95, 85, 75, 65, 55, 45, 35, 25] as $value) {
            $children[] = self::cm('Act ' . $value, $value);
        }

        $story = tab_story::map(self::map_ctx([['name' => 'Unit 1', 'children' => $children]]));

        $this->assertSame(['Act 95', 'Act 85', 'Act 75', 'Act 25', 'Act 35', 'Act 45'], array_column($story->cards, 'name'));
    }

    public function test_map_with_only_middling_activities_closes_with_the_fallbacks(): void {
        $ctx = self::map_ctx([['name' => 'Unit 1', 'children' => [self::cm('Page A', 50), self::cm('Page B', 45)]]]);

        $story = tab_story::map($ctx);

        $this->assertSame([
            get_string('tabstory:closing:good:none:map', self::COMPONENT),
            get_string('tabstory:closing:worry:none:map', self::COMPONENT),
            get_string('tabstory:closing:step:none:map', self::COMPONENT),
        ], array_map(fn(story_figure $card): string => $card->caption, $story->closing));
        $this->assertSame(
            [story_figure::NEUTRAL, story_figure::NEUTRAL, story_figure::NEUTRAL],
            array_map(fn(story_figure $card): string => $card->tone, $story->closing)
        );
    }

    public function test_map_single_activity_has_one_card_and_no_lowest_figure(): void {
        $story = tab_story::map(self::map_ctx([['name' => 'Unit 1', 'children' => [self::cm('Only', 70)]]]));

        $this->assertCount(2, $story->figures, 'no lowest figure');
        $this->assertSame(['Only'], array_column($story->cards, 'name'));
        $this->assertSame(get_string('tabstory:closing:worry:none:map', self::COMPONENT), $story->closing[1]->caption);
    }

    public function test_map_frustration_reads_the_lowest_value_as_the_best(): void {
        $ctx = self::map_ctx([['name' => 'Unit 1', 'children' => [
            self::cm('Calm', 0.2, 'frustracion'), self::cm('Angry', 5.0, 'frustracion'),
        ]]], 'frustracion');

        $story = tab_story::map($ctx);

        $this->assertSame(story_figure::WORRY, $story->figures[1]->tone, 'the highest frustration worries');
        $this->assertSame(story_figure::GOOD, $story->figures[2]->tone, 'the lowest frustration is good');
        $this->assertSame(['Calm', 'Angry'], array_column($story->cards, 'name'));
        $this->assertEqualsWithDelta(100.0, $story->bars[0]->pct, 0.01, 'a non-percent metric fills against the top section');
    }

    public function test_map_time_bars_compare_sections_against_the_busiest(): void {
        $ctx = self::map_ctx([
            ['name' => 'Unit 1', 'children' => [self::cm('A', 600, 'tiempo')]],
            ['name' => 'Unit 2', 'children' => [self::cm('B', 150, 'tiempo')]],
        ], 'tiempo');

        $story = tab_story::map($ctx);

        $this->assertEqualsWithDelta(100.0, $story->bars[0]->pct, 0.01);
        $this->assertEqualsWithDelta(25.0, $story->bars[1]->pct, 0.01);
        $duration = \local_datacurso_heatmap\local\report::format_duration(600);
        $this->assertStringStartsWith($duration, $story->bars[0]->caption);
    }

    public function test_empty_or_suppressed_tabs_keep_no_visuals(): void {
        $suppressed = self::map_ctx([['name' => 'Unit 1', 'children' => [self::cm('A', 80)]]]);
        $suppressed['suppressed'] = true;
        $this->assert_no_visuals(tab_story::map($suppressed));
        $this->assert_no_visuals(tab_story::map(self::map_ctx([])));
        $this->assert_no_visuals(tab_story::calendar(['available' => false], null, null, false));
        $this->assert_no_visuals(tab_story::compare(null, false));
        $this->assert_no_visuals(tab_story::findings(['findingsgroups' => []], false));
    }
}
