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

use local_datacurso_heatmap\local\duration;

/**
 * The course tabs' stories read their figures instead of repeating them: "In short" says whether
 * a figure is good, normal or worrying, unnamed sections read "Section N", the closing cards keep
 * the glyph of their part, the activity-by-hour story has its daily chart, and an activity
 * without data in the earlier period is never a gain.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\export\tab_story
 * @covers \local_datacurso_heatmap\local\export\map_story
 * @covers \local_datacurso_heatmap\local\export\map_story_visuals
 * @covers \local_datacurso_heatmap\local\export\calendar_story
 * @covers \local_datacurso_heatmap\local\export\calendar_story_visuals
 * @covers \local_datacurso_heatmap\local\export\compare_story
 * @covers \local_datacurso_heatmap\local\export\compare_story_visuals
 * @covers \local_datacurso_heatmap\local\export\findings_story
 * @covers \local_datacurso_heatmap\local\export\findings_story_visuals
 * @covers \local_datacurso_heatmap\local\export\story_figure
 * @covers \local_datacurso_heatmap\local\duration
 */
final class tab_story_review_test extends \advanced_testcase {
    /** @var string Component. */
    private const COMPONENT = 'local_datacurso_heatmap';

    /**
     * One activity of the map context, measured on reach.
     *
     * @param string $name Activity name.
     * @param ?float $reach Reach, %, or null for no data.
     * @return array
     */
    private static function cm(string $name, ?float $reach): array {
        $entry = ['name' => 'alcance', 'nodata' => true, 'value' => 0, 'display' => 'Sin datos'];
        if ($reach !== null) {
            $entry = ['name' => 'alcance', 'nodata' => false, 'value' => $reach, 'display' => $reach . ' %'];
        }
        return ['iscm' => true, 'issection' => false, 'name' => $name, 'modname' => 'page', 'metrics' => [$entry]];
    }

    /**
     * A map context on reach.
     *
     * @param array $sections Sections, each {name, children} (and optionally id).
     * @return array
     */
    private static function map_ctx(array $sections): array {
        return ['suppressed' => false, 'currentmetric' => 'alcance', 'legendunit' => '', 'sections' => $sections,
            'singlecm' => null];
    }

    /**
     * The texts and figures of a list of sentences, one string each.
     *
     * @param story_point[] $points Sentences.
     * @return string[]
     */
    private static function texts(array $points): array {
        return array_map(fn(story_point $point): string => trim($point->figure . ' ' . $point->text), $points);
    }

    /**
     * Assert no sentence repeats the value of a big figure.
     *
     * @param story $story Story.
     * @return void
     */
    private function assert_overview_does_not_repeat_the_figures(story $story): void {
        $overview = implode("\n", self::texts($story->overview));
        foreach ($story->figures as $figure) {
            $this->assertStringNotContainsString($figure->value, $overview, 'the figure "' . $figure->value . '" is repeated');
        }
        foreach ($story->overview as $point) {
            $this->assertSame('', $point->figure, 'an interpretation, not a number: ' . $point->text);
        }
    }

    public function test_map_in_short_reads_the_level_and_the_path_instead_of_the_figures(): void {
        $ctx = self::map_ctx([
            ['name' => 'Unit 1', 'children' => [self::cm('Forum A', 95), self::cm('Page B', 90)]],
            ['name' => 'Unit 2', 'children' => [self::cm('Quiz C', 85), self::cm('Page D', null)]],
            ['name' => 'Unit 3', 'children' => [self::cm('Page E', 40)]],
        ]);

        $story = tab_story::map($ctx);

        $metric = get_string('metric:alcance', self::COMPONENT);
        $texts = self::texts($story->overview);
        $this->assertSame(get_string('tabstory:summary:map:level:good', self::COMPONENT, $metric), $texts[0]);
        $this->assertContains(get_string('tabstory:summary:map:path:drop', self::COMPONENT), $texts, 'from 92.5 % to 40 %');
        $this->assertContains(get_string('tabstory:summary:map:unopened', self::COMPONENT), $texts);
        $this->assert_overview_does_not_repeat_the_figures($story);
        foreach (['Forum A', 'Page E'] as $name) {
            $this->assertStringNotContainsString($name, implode("\n", $texts), 'the highest and lowest are in the figures');
        }
    }

    public function test_map_in_short_reads_a_low_course_and_a_full_course(): void {
        $ctx = self::map_ctx([['name' => 'Unit 1', 'children' => [self::cm('A', 5), self::cm('B', 8)]]]);

        $story = tab_story::map($ctx);

        $metric = get_string('metric:alcance', self::COMPONENT);
        $texts = self::texts($story->overview);
        $this->assertSame(get_string('tabstory:summary:map:level:worry', self::COMPONENT, $metric), $texts[0]);
        $this->assertContains(get_string('tabstory:summary:map:allopened', self::COMPONENT), $texts);
        $this->assertNotContains(get_string('tabstory:summary:map:path:steady', self::COMPONENT), $texts, 'one section, no path');
    }

    public function test_map_unnamed_sections_read_section_n_like_the_course_story(): void {
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['format' => 'topics', 'numsections' => 2]);
        $modinfo = get_fast_modinfo($course);
        $named = $modinfo->get_section_info(2);
        course_update_section($course, $named, ['name' => 'Week two']);
        $modinfo = get_fast_modinfo($course);
        $ids = array_map(fn(int $num): int => (int) $modinfo->get_section_info($num)->id, [0, 1, 2]);
        $ctx = self::map_ctx([
            ['id' => $ids[0], 'name' => 'General', 'children' => [self::cm('A', 50)]],
            ['id' => $ids[1], 'name' => 'New section', 'children' => [self::cm('B', 40)]],
            ['id' => $ids[2], 'name' => 'Week two', 'children' => [self::cm('C', 30)]],
        ]);
        $ctx['courseid'] = (int) $course->id;

        $story = tab_story::map($ctx);

        $fallback = get_string('story:sections:fallback', self::COMPONENT, 1);
        $this->assertSame(['General', $fallback, 'Week two'], array_map(fn(story_bar $bar): string => $bar->label, $story->bars));
        $this->assertStringStartsWith($fallback . ':', $story->details[1]->text);
    }

    public function test_closing_cards_keep_the_glyph_of_their_part_whatever_the_tone(): void {
        $ctx = self::map_ctx([['name' => 'Unit 1', 'children' => [self::cm('Page A', 50), self::cm('Page B', 45)]]]);

        $story = tab_story::map($ctx);

        $this->assertSame(['+', '!', '»'], array_map(fn(story_figure $card): string => $card->glyph, $story->closing));
        $this->assertSame(story_figure::NEUTRAL, $story->closing[0]->tone, 'nothing good found: neutral, still a "+"');
        $this->assertSame('', (new story_figure('1', 'One'))->glyph, 'a figure has no glyph of its own by default');
    }

    /**
     * A findings group.
     *
     * @param string $key Severity key.
     * @param string[] $names Activity names.
     * @return array
     */
    private static function findings_group(string $key, array $names): array {
        $findings = array_map(fn(string $name): array => ['name' => $name, 'text' => 'Few visits.', 'cmid' => null,
            'causes' => []], $names);
        return ['key' => $key, 'heading' => 'Heading ' . $key, 'count' => count($findings), 'findings' => $findings];
    }

    public function test_findings_in_short_reads_the_urgency_instead_of_the_counts(): void {
        $ctx = ['findingsgroups' => [
            self::findings_group('high', ['Forum A']),
            self::findings_group('warn', ['Page B', 'Page C', 'Page D']),
            self::findings_group('trend', ['Page E', 'Page F', 'Page G', 'Page H']),
        ]];

        $story = tab_story::findings($ctx, false);

        $this->assertSame([
            get_string('tabstory:summary:findings:urgent', self::COMPONENT, 'Heading high'),
            get_string('tabstory:summary:findings:trend', self::COMPONENT),
        ], self::texts($story->overview));
        $this->assert_overview_does_not_repeat_the_figures($story);
        $this->assertSame(get_string('tabstory:closing:good:none:findings', self::COMPONENT), $story->closing[0]->caption);
        $this->assertStringNotContainsString(
            get_string('tab:findings', self::COMPONENT),
            $story->closing[0]->caption,
            'not a pointer to the table'
        );
        $this->assertSame('+', $story->closing[0]->glyph);
    }

    public function test_findings_in_short_is_calm_without_urgent_findings(): void {
        $story = tab_story::findings(['findingsgroups' => [self::findings_group('warn', ['Page B'])]], false);

        $this->assertSame([get_string('tabstory:summary:findings:calm', self::COMPONENT)], self::texts($story->overview));
        $this->assertSame(story_figure::GOOD, $story->closing[0]->tone);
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

    /**
     * A five-day period, active in the evening on the first two days, then quiet.
     *
     * @return array{0: array, 1: array, 2: array} [context, grid, trend].
     */
    private static function quiet_calendar(): array {
        [$ctx, $grid] = self::calendar_input([
            ['2026-10-30', 5, [19 => 4, 20 => 2]],
            ['2026-10-31', 6, [19 => 3, 20 => 5]],
            ['2026-11-01', 0, []],
            ['2026-11-02', 1, []],
            ['2026-11-03', 2, []],
        ]);
        $trend = ['available' => true, 'suppressed' => false, 'days' => [
            ['date' => '2026-10-30', 'count' => 5], ['date' => '2026-10-31', 'count' => 6],
            ['date' => '2026-11-01', 'count' => 0], ['date' => '2026-11-02', 'count' => 0],
            ['date' => '2026-11-03', 'count' => 0],
        ]];
        return [$ctx, $grid, $trend];
    }

    public function test_calendar_has_a_daily_chart_with_its_quiet_tail(): void {
        [$ctx, $grid, $trend] = self::quiet_calendar();

        $story = tab_story::calendar($ctx, $grid, $trend, false);

        $this->assertNotNull($story->daily);
        $this->assertSame(['30', '31', '01', '02', '03'], $story->daily['labels']);
        $this->assertSame([5, 6, 0, 0, 0], $story->daily['values']);
        $this->assertSame(
            ['start' => 2, 'length' => 3, 'label' => get_string('story:when:quietband', self::COMPONENT)],
            $story->daily['quiet']
        );
        $this->assertSame([0, 2], array_keys($story->daily['sublabels']), 'the month under the first day and the 1st');
        $this->assertSame(get_string('tabstory:calendar:daily', self::COMPONENT), $story->daily['caption']);
        $this->assertCount(24, $story->columns['labels'], 'the hours chart stays');
    }

    public function test_calendar_has_no_daily_chart_without_a_trend_or_for_one_day(): void {
        [$ctx, $grid] = self::calendar_input([['2026-11-16', 1, [9 => 2]], ['2026-11-17', 2, [9 => 1]]]);
        $this->assertNull(tab_story::calendar($ctx, $grid, null, false)->daily);

        [$ctx, $grid] = self::calendar_input([['2026-11-16', 1, [9 => 2]]]);
        $trend = ['available' => true, 'suppressed' => false, 'days' => [['date' => '2026-11-16', 'count' => 2]]];
        $this->assertNull(tab_story::calendar($ctx, $grid, $trend, false)->daily);
    }

    public function test_calendar_in_short_reads_the_rhythm_and_the_time_of_day(): void {
        [$ctx, $grid, $trend] = self::quiet_calendar();

        $story = tab_story::calendar($ctx, $grid, $trend, false);

        $this->assertSame([
            get_string('tabstory:summary:calendar:days:worry', self::COMPONENT),
            get_string('tabstory:summary:calendar:time:evening', self::COMPONENT),
        ], self::texts($story->overview), 'two active days of five; most activity from 19:00');
        $this->assert_overview_does_not_repeat_the_figures($story);
    }

    public function test_calendar_busiest_slot_is_told_apart_from_the_busiest_hour(): void {
        [$ctx, $grid, $trend] = self::quiet_calendar();

        $story = tab_story::calendar($ctx, $grid, $trend, false);

        // Hour 19 adds up to 7 over every day; the single busiest slot is 20:00 on the 31st (5).
        $this->assertSame(get_string('tabstory:fig:calendar:peakhour', self::COMPONENT, 7), $story->figures[1]->caption);
        $slot = get_string('export:story:calendar:peak', self::COMPONENT, (object) [
            'day' => 'Day 2026-10-31', 'from' => '20', 'to' => '21',
        ]);
        $this->assertSame('5 ' . $slot, self::texts($story->details)[0], 'the slot is a detail, not the summary');
        $this->assertNotSame(
            get_string('tabstory:fig:calendar:peakhour', self::COMPONENT, 7),
            get_string('export:story:calendar:peak', self::COMPONENT, (object) ['day' => 'x', 'from' => '20', 'to' => '21'])
        );
    }

    /**
     * A compare row.
     *
     * @param string $name Activity name.
     * @param float $before Reach before, %.
     * @param float $after Reach after, %.
     * @param int $beforeviews Views before.
     * @return array
     */
    private static function compare_row(string $name, float $before, float $after, int $beforeviews = 4): array {
        return [
            'cmid' => 0, 'name' => $name, 'deltareachpp' => $after - $before, 'deltadisplay' => 'change ' . ($after - $before),
            'beforeviews' => $beforeviews, 'afterviews' => 6, 'beforereachpct' => $before, 'afterreachpct' => $after,
        ];
    }

    /**
     * A compare context.
     *
     * @param array $rows Rows.
     * @return array
     */
    private static function compare_ctx(array $rows): array {
        return ['suppressed' => false, 'suppressedmessage' => '', 'rows' => $rows, 'kpi' => [
            'avgreachbefore' => 41, 'avgreachafter' => 49, 'avgreachchange' => ['deltadisplay' => 'from 41 % to 49 %'],
            'avgtimebefore' => '6 minutes 36 seconds', 'avgtimeafter' => '8 minutes 21 seconds',
            'avgtimebeforesecs' => 396, 'avgtimeaftersecs' => 501, 'bigdropcount' => 1,
        ]];
    }

    public function test_compare_activity_without_earlier_data_is_new_not_a_gain(): void {
        $rows = [
            self::compare_row('Down', 85, 33),
            self::compare_row('Handbook', 0, 78, 0),
            self::compare_row('Review', 18, 55),
        ];

        $story = tab_story::compare(self::compare_ctx($rows), false);

        $this->assertSame(
            get_string('tabstory:closing:good:compare', self::COMPONENT, (object) ['name' => 'Review', 'change' => 'change 37']),
            $story->closing[0]->caption
        );
        $this->assertNotContains('Handbook', array_map(fn(story_bar $bar): string => $bar->label, $story->bars));
        $details = self::texts($story->details);
        $this->assertContains(get_string('tabstory:compare:new', self::COMPONENT, 'Handbook'), $details);
        foreach ($details as $line) {
            $this->assertStringNotContainsString('change 78', $line, 'never told as a rise');
        }
        $this->assertContains(get_string('tabstory:summary:compare:new', self::COMPONENT), self::texts($story->overview));
    }

    public function test_compare_in_short_reads_the_changes_and_the_figures_are_compact(): void {
        $story = tab_story::compare(self::compare_ctx([self::compare_row('Down', 85, 33)]), false);

        $this->assertSame([
            get_string('tabstory:summary:compare:reach:good', self::COMPONENT),
            get_string('tabstory:summary:compare:time:good', self::COMPONENT),
            get_string('tabstory:summary:compare:drops', self::COMPONENT),
        ], self::texts($story->overview), '+20 % of reach, +27 % of time, one big drop');
        $this->assert_overview_does_not_repeat_the_figures($story);
        $time = get_string('tabstory:fig:value:fromto', self::COMPONENT, (object) [
            'before' => duration::short(396), 'after' => duration::short(501),
        ]);
        $this->assertSame($time, $story->figures[1]->value);
    }

    public function test_short_duration_keeps_two_compact_units(): void {
        $this->assertSame('6 min 36 s', duration::short(396));
        $this->assertSame('45 s', duration::short(45));
        $this->assertSame('2 h 2 min', duration::short(7322));
        $this->assertSame('1 d', duration::short(86400 + 60));
        $this->assertSame('0 min', duration::short(0));
    }
}
