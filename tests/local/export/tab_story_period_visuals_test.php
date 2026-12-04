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
 * The visuals of the activity-by-hour, before / after and findings tabs' stories: big figures
 * with their tone, the hours chart or the before / after bars, the findings cards and the three
 * closing cards.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\export\tab_story
 * @covers \local_datacurso_heatmap\local\export\calendar_story
 * @covers \local_datacurso_heatmap\local\export\calendar_story_visuals
 * @covers \local_datacurso_heatmap\local\export\compare_story
 * @covers \local_datacurso_heatmap\local\export\compare_story_visuals
 * @covers \local_datacurso_heatmap\local\export\findings_story
 * @covers \local_datacurso_heatmap\local\export\findings_story_visuals
 */
final class tab_story_period_visuals_test extends \advanced_testcase {
    /** @var string Component. */
    private const COMPONENT = 'local_datacurso_heatmap';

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
     * A raw calendar grid and its context rows.
     *
     * @param array $days Each [date, dow, [hour => count]].
     * @return array{0: array, 1: array}
     */
    private static function calendar_input(array $days): array {
        $grid = [];
        $rows = [];
        foreach ($days as [$date, $dow, $counts]) {
            $cells = array_map(
                fn(int $hour): array => ['hour' => $hour, 'nodata' => false, 'count' => $counts[$hour] ?? 0],
                range(0, 23)
            );
            $grid[] = ['date' => $date, 'dow' => $dow, 'cells' => $cells];
            $rows[] = ['dayname' => 'Day ' . $date, 'cells' => []];
        }
        return [['available' => true, 'suppressed' => false, 'rows' => $rows], ['available' => true, 'grid' => $grid]];
    }

    public function test_calendar_has_hour_columns_figures_and_a_quiet_tail_closing(): void {
        [$ctx, $grid] = self::calendar_input([
            ['2026-11-16', 1, [10 => 4, 18 => 2]],
            ['2026-11-17', 2, [10 => 9, 11 => 3]],
            ['2026-11-18', 3, []],
            ['2026-11-19', 4, []],
            ['2026-11-20', 5, []],
        ]);
        $trend = ['available' => true, 'suppressed' => false, 'days' => [
            ['date' => '2026-11-16', 'count' => 5], ['date' => '2026-11-17', 'count' => 11],
            ['date' => '2026-11-18', 'count' => 0], ['date' => '2026-11-19', 'count' => 0],
            ['date' => '2026-11-20', 'count' => 0],
        ]];

        $story = tab_story::calendar($ctx, $grid, $trend, false);

        $this->assertCount(24, $story->columns['labels']);
        $this->assertSame('00', $story->columns['labels'][0]);
        $this->assertSame(13, $story->columns['values'][10]);
        $this->assertSame(3, $story->columns['values'][11]);
        $this->assertSame(get_string('tabstory:calendar:columns', self::COMPONENT), $story->columns['caption']);
        $date = \local_datacurso_heatmap\local\story\narrative::date(make_timestamp(2026, 11, 17));
        $hour = get_string('tabstory:fig:value:hour', self::COMPONENT, (object) ['from' => '10', 'to' => '11']);
        $this->assertSame([
            ['11', get_string('tabstory:fig:calendar:peakday', self::COMPONENT, $date), story_figure::NEUTRAL],
            [$hour, get_string('tabstory:fig:calendar:peakhour', self::COMPONENT, 13), story_figure::NEUTRAL],
            ['3', get_string('tabstory:fig:calendar:idle', self::COMPONENT), story_figure::WORRY],
        ], self::figures($story->figures), 'two active days out of five read worrying');
        $from = \local_datacurso_heatmap\local\story\narrative::date(make_timestamp(2026, 11, 18));
        $tail = get_string('tabstory:closing:worry:calendar', self::COMPONENT, (object) ['date' => $from, 'days' => 3]);
        $this->assertSame($tail, $story->closing[1]->caption);
        $this->assertSame(story_figure::WORRY, $story->closing[1]->tone);
        $this->assertSame(
            get_string('tabstory:closing:good:calendar', self::COMPONENT, (object) ['from' => '10', 'to' => '11']),
            $story->closing[0]->caption
        );
        $this->assertContains($tail, array_map(fn(story_point $point): string => $point->text, $story->details));
    }

    public function test_calendar_without_trend_or_idle_days_has_no_day_figure_and_no_worry(): void {
        [$ctx, $grid] = self::calendar_input([['2026-11-16', 1, [9 => 2]], ['2026-11-17', 2, [9 => 1]]]);

        $story = tab_story::calendar($ctx, $grid, null, false);

        $this->assertCount(2, $story->figures, 'the hour and the days without activity');
        $this->assertSame(
            ['0', get_string('tabstory:fig:calendar:idle', self::COMPONENT), story_figure::GOOD],
            self::figures($story->figures)[1]
        );
        $this->assertSame(get_string('tabstory:closing:worry:none:calendar', self::COMPONENT), $story->closing[1]->caption);
        $this->assertSame(story_figure::NEUTRAL, $story->closing[1]->tone);
    }

    public function test_calendar_idle_days_worry_when_the_trend_has_no_quiet_tail(): void {
        [$ctx, $grid] = self::calendar_input([
            ['2026-11-16', 1, []], ['2026-11-17', 2, []], ['2026-11-18', 3, [8 => 1]],
        ]);

        $story = tab_story::calendar($ctx, $grid, null, false);

        $this->assertSame(get_string('tabstory:closing:worry:idle:calendar', self::COMPONENT, 2), $story->closing[1]->caption);
    }

    /**
     * A compare row.
     *
     * @param string $name Activity name.
     * @param float $before Reach before, %.
     * @param float $after Reach after, %.
     * @return array
     */
    private static function compare_row(string $name, float $before, float $after): array {
        return [
            'cmid' => 0, 'name' => $name, 'deltareachpp' => $after - $before, 'deltadisplay' => 'change ' . ($after - $before),
            'beforeviews' => 4, 'afterviews' => 6, 'beforereachpct' => $before, 'afterreachpct' => $after,
        ];
    }

    /**
     * A compare context.
     *
     * @param array $rows Rows.
     * @param int $before Average reach before.
     * @param int $after Average reach after.
     * @param int $drops Big drops.
     * @return array
     */
    private static function compare_ctx(array $rows, int $before = 40, int $after = 50, int $drops = 1): array {
        return ['suppressed' => false, 'suppressedmessage' => '', 'rows' => $rows, 'kpi' => [
            'avgreachbefore' => $before, 'avgreachafter' => $after, 'avgreachchange' => ['deltadisplay' => 'x'],
            'avgtimebefore' => '2 mins', 'avgtimeafter' => '3 mins', 'bigdropcount' => $drops,
        ]];
    }

    public function test_compare_has_toned_figures_before_after_bars_and_a_closing(): void {
        $rows = [self::compare_row('Down', 80, 50), self::compare_row('Up', 20, 60), self::compare_row('Flat', 30, 30)];

        $story = tab_story::compare(self::compare_ctx($rows), false);

        $pct = fn(float $value): string => \local_datacurso_heatmap\local\percent::format($value);
        $fromto = fn(string $before, string $after): string => get_string(
            'tabstory:fig:value:fromto',
            self::COMPONENT,
            (object) ['before' => $before, 'after' => $after]
        );
        $this->assertSame([
            [$fromto($pct(40), $pct(50)), get_string('tabstory:fig:compare:reach', self::COMPONENT), story_figure::GOOD],
            [$fromto('2 mins', '3 mins'), get_string('tabstory:fig:compare:time', self::COMPONENT), story_figure::NEUTRAL],
            ['1', get_string('tabstory:fig:compare:bigdrops', self::COMPONENT), story_figure::WORRY],
        ], self::figures($story->figures));
        $this->assertSame(get_string('tabstory:compare:barstitle', self::COMPONENT), $story->barstitle);
        $this->assertSame(['Down', '', 'Up', ''], array_map(fn(story_bar $bar): string => $bar->label, $story->bars));
        $this->assertSame([80.0, 50.0, 20.0, 60.0], array_map(fn(story_bar $bar): float => $bar->pct, $story->bars));
        $this->assertSame(0, $story->bars[0]->level, 'before in the theme colour');
        $this->assertSame(get_string('tabstory:compare:before', self::COMPONENT, $pct(80)), $story->bars[0]->caption);
        $after = (object) ['pct' => $pct(50), 'change' => 'change -30'];
        $this->assertSame(get_string('tabstory:compare:after', self::COMPONENT, $after), $story->bars[1]->caption);
        $this->assertSame([
            get_string('tabstory:closing:good:compare', self::COMPONENT, (object) ['name' => 'Up', 'change' => 'change 40']),
            get_string('tabstory:closing:worry:compare', self::COMPONENT, (object) ['name' => 'Down', 'change' => 'change -30']),
            get_string('tabstory:closing:step:compare', self::COMPONENT, 'Down'),
        ], array_map(fn(story_figure $card): string => $card->caption, $story->closing));
    }

    public function test_compare_without_drops_or_gains_closes_with_the_fallbacks(): void {
        $story = tab_story::compare(self::compare_ctx([self::compare_row('Flat', 30, 30)], 0, 30, 0), false);

        $this->assertSame(story_figure::NEUTRAL, $story->figures[0]->tone, 'nothing to compare a 0 % reach with');
        $this->assertSame(story_figure::GOOD, $story->figures[2]->tone, 'no big drop');
        $this->assertSame([], $story->bars);
        $this->assertSame([
            get_string('tabstory:closing:good:none:compare', self::COMPONENT),
            get_string('tabstory:closing:worry:none:compare', self::COMPONENT),
            get_string('tabstory:closing:step:none:compare', self::COMPONENT),
        ], array_map(fn(story_figure $card): string => $card->caption, $story->closing));
    }

    /**
     * A findings group.
     *
     * @param string $key Severity key.
     * @param array $findings Findings, each {name, text, cmid, causes}.
     * @return array
     */
    private static function findings_group(string $key, array $findings): array {
        return ['key' => $key, 'heading' => 'Heading ' . $key, 'count' => count($findings), 'findings' => $findings];
    }

    /**
     * A finding.
     *
     * @param ?string $name Activity name, null for a section or course finding.
     * @param ?int $cmid Course module id.
     * @param string[] $causes Possible causes.
     * @return array
     */
    private static function finding(?string $name, ?int $cmid = null, array $causes = []): array {
        return ['name' => $name, 'text' => 'Few visits.', 'cmid' => $cmid, 'causes' => $causes];
    }

    public function test_findings_have_one_figure_per_group_cards_with_icons_and_a_closing(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $forum = $this->getDataGenerator()->create_module('forum', ['course' => $course->id, 'name' => 'Forum A']);
        $ctx = ['findingsgroups' => [
            self::findings_group('high', [self::finding('Forum A', (int) $forum->cmid, ['It is hidden.']), self::finding('B')]),
            self::findings_group('warn', [self::finding(null)]),
            self::findings_group('trend', [self::finding('Page D')]),
        ]];

        $story = tab_story::findings($ctx, false);

        $this->assertSame([
            ['2', 'Heading high', story_figure::WORRY],
            ['1', 'Heading warn', story_figure::NEUTRAL],
            ['1', 'Heading trend', story_figure::NEUTRAL],
        ], self::figures($story->figures));
        $this->assertSame(
            ['Forum A', get_string('tabstory:findings:course', self::COMPONENT), 'Page D'],
            array_column($story->cards, 'name'),
            'the first finding of each group'
        );
        $this->assertSame(['forum', '', ''], array_column($story->cards, 'type'), 'the icon of a real activity only');
        $this->assertSame('Few visits.', $story->cards[0]['why']);
        $this->assertSame(get_string('tabstory:findings:cause', self::COMPONENT, 'It is hidden.'), $story->cards[0]['todo']);
        $this->assertSame(get_string('tabstory:findings:todo', self::COMPONENT), $story->cards[1]['todo']);
        $this->assertSame([
            get_string('tabstory:closing:good:none:findings', self::COMPONENT),
            get_string('tabstory:closing:worry:findings', self::COMPONENT, (object) ['name' => 'Forum A', 'text' => 'Few visits.']),
            get_string('tabstory:closing:step:findings', self::COMPONENT, 'Forum A'),
        ], array_map(fn(story_figure $card): string => $card->caption, $story->closing));
        $this->assertSame(story_figure::WORRY, $story->closing[1]->tone);
    }

    public function test_findings_without_high_ones_close_calmly(): void {
        $ctx = ['findingsgroups' => [self::findings_group('info', [self::finding('A', 999999)])]];

        $story = tab_story::findings($ctx, false);

        $this->assertSame([''], array_column($story->cards, 'type'), 'an unknown course module has no icon');
        $this->assertSame([
            get_string('tabstory:closing:good:findings', self::COMPONENT),
            get_string('tabstory:closing:worry:none:findings', self::COMPONENT),
            get_string('tabstory:closing:step:none:findings', self::COMPONENT),
        ], array_map(fn(story_figure $card): string => $card->caption, $story->closing));
        $this->assertSame(story_figure::GOOD, $story->closing[0]->tone);
    }
}
