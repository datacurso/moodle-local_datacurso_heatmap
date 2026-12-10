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
 * {@see tab_story} turns the context each course tab already computed into short sentences, from
 * the general to the detail, without reading the database and without naming any student.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\export\tab_story
 * @covers \local_datacurso_heatmap\local\export\map_story
 * @covers \local_datacurso_heatmap\local\export\calendar_story
 * @covers \local_datacurso_heatmap\local\export\compare_story
 * @covers \local_datacurso_heatmap\local\export\findings_story
 * @covers \local_datacurso_heatmap\local\export\story
 * @covers \local_datacurso_heatmap\local\export\story_point
 */
final class tab_story_test extends \advanced_testcase {
    /** @var string Component. */
    private const COMPONENT = 'local_datacurso_heatmap';

    /**
     * One activity of the map context, with its reach entry.
     *
     * @param string $name Activity name.
     * @param ?int $reach Reach in percent, or null for no data.
     * @return array
     */
    private static function cm(string $name, ?int $reach): array {
        $entry = ['name' => 'alcance', 'nodata' => true, 'value' => 0, 'display' => 'Sin datos', 'levelbucket' => 0];
        if ($reach !== null) {
            $entry = ['name' => 'alcance', 'nodata' => false, 'value' => $reach, 'display' => $reach . '%', 'levelbucket' => 3];
        }
        return ['iscm' => true, 'issection' => false, 'name' => $name, 'metrics' => [$entry]];
    }

    /**
     * A map context with the given sections.
     *
     * @param array $sections Sections, each {name, children}.
     * @return array
     */
    private static function map_ctx(array $sections): array {
        return [
            'suppressed' => false,
            'currentmetric' => 'alcance',
            'legendunit' => get_string('unitlabel:alcance', self::COMPONENT),
            'sections' => $sections,
            'singlecm' => null,
        ];
    }

    /**
     * Every sentence of a story, overview then details.
     *
     * @param story $story Story.
     * @return string[]
     */
    private static function lines(story $story): array {
        $points = array_merge($story->overview, $story->details);
        return array_map(fn(story_point $point): string => trim($point->figure . ' ' . $point->text), $points);
    }

    /**
     * The last point of a list.
     *
     * @param story_point[] $points Points.
     * @return story_point
     */
    private static function last(array $points): story_point {
        return $points[array_key_last($points)];
    }

    public function test_map_counts_activities_with_data_and_names_highest_and_lowest(): void {
        $ctx = self::map_ctx([
            ['name' => 'Unit 1', 'children' => [self::cm('Forum A', 80), self::cm('Page B', null), self::cm('Quiz C', 20)]],
            ['name' => 'Unit 2', 'children' => [self::cm('Page D', 55), self::cm('Page E', null)]],
        ]);

        $story = tab_story::map($ctx);

        $this->assertSame(get_string('tab:map', self::COMPONENT), $story->heading);
        $this->assertFalse($story->is_empty_state());
        // In short reads the figures (an average of 52 %, a steady path, some activities unopened).
        $metric = get_string('metric:alcance', self::COMPONENT);
        $this->assertSame([
            get_string('tabstory:summary:map:level:neutral', self::COMPONENT, $metric),
            get_string('tabstory:summary:map:path:steady', self::COMPONENT),
            get_string('tabstory:summary:map:unopened', self::COMPONENT),
            get_string('export:story:map:metric', self::COMPONENT, (object) [
                'metric' => $metric,
                'unit' => get_string('unitlabel:alcance', self::COMPONENT),
            ]),
        ], array_map(fn(story_point $point): string => $point->text, $story->overview));
        $this->assertStringContainsString('Forum A', $story->figures[1]->caption, 'the highest is a figure');
        $this->assertStringContainsString('Quiz C', $story->figures[2]->caption, 'the lowest is a figure');
        $this->assertCount(2, $story->details, 'one sentence per section');
        $this->assertStringStartsWith('Unit 1:', $story->details[0]->text);
        $this->assertStringContainsString('Forum A', $story->details[0]->text);
    }

    public function test_map_tie_is_resolved_by_course_order(): void {
        $ctx = self::map_ctx([
            ['name' => 'Unit 1', 'children' => [self::cm('First', 50), self::cm('Second', 50), self::cm('Low', 10)]],
        ]);

        $story = tab_story::map($ctx);

        $this->assertStringContainsString('First', $story->figures[1]->caption);
        $this->assertStringNotContainsString('Second', $story->figures[1]->caption);
    }

    public function test_map_nested_subsection_counts_into_its_section(): void {
        $nested = ['iscm' => false, 'issection' => true, 'name' => 'Sub', 'children' => [self::cm('Deep', 90)]];
        $ctx = self::map_ctx([['name' => 'Unit 1', 'children' => [self::cm('Top', 10), $nested]]]);

        $story = tab_story::map($ctx);

        $this->assertCount(1, $story->details);
        $this->assertStringContainsString('Deep', $story->details[0]->text);
        $this->assertStringContainsString('90%', $story->details[0]->text);
    }

    public function test_map_lists_twelve_sections_then_the_rest_as_a_count(): void {
        $sections = [];
        for ($i = 1; $i <= 15; $i++) {
            $sections[] = ['name' => 'Unit ' . $i, 'children' => [self::cm('Page ' . $i, $i)]];
        }

        $story = tab_story::map(self::map_ctx($sections));

        $this->assertCount(tab_story::MAX_DETAILS + 1, $story->details);
        $this->assertSame(get_string('export:story:more', self::COMPONENT, 3), self::last($story->details)->text);
    }

    public function test_map_section_without_data_says_so(): void {
        $ctx = self::map_ctx([
            ['name' => 'Unit 1', 'children' => [self::cm('Page A', 40)]],
            ['name' => 'Unit 2', 'children' => [self::cm('Page B', null)]],
        ]);

        $story = tab_story::map($ctx);

        $this->assertSame(get_string('export:story:map:sectionempty', self::COMPONENT, 'Unit 2'), $story->details[1]->text);
    }

    public function test_map_single_activity_names_only_the_highest(): void {
        $ctx = self::map_ctx([['name' => 'Unit 1', 'children' => [self::cm('Only', 70)]]]);

        $story = tab_story::map($ctx);

        $this->assertCount(2, $story->figures, 'no lowest');
        $this->assertNotContains(
            get_string('tabstory:summary:map:unopened', self::COMPONENT),
            array_map(fn(story_point $point): string => $point->text, $story->overview),
            'no "without data" sentence'
        );
    }

    public function test_map_single_activity_course_reads_its_singlecm(): void {
        $ctx = self::map_ctx([]);
        $ctx['singlecm'] = self::cm('Lone page', 65);

        $story = tab_story::map($ctx);

        $this->assertStringContainsString('Lone page', $story->figures[1]->caption);
        $this->assertSame([], $story->details);
    }

    public function test_map_suppressed_group_is_one_sentence_without_figures(): void {
        $ctx = self::map_ctx([['name' => 'Unit 1', 'children' => [self::cm('Student Alice Doe', 80)]]]);
        $ctx['suppressed'] = true;

        $story = tab_story::map($ctx);

        $this->assertTrue($story->is_empty_state());
        $expected = get_string('suppressedcohort', self::COMPONENT, \local_datacurso_heatmap\local\config::min_cohort_size());
        $this->assertSame([$expected], self::lines($story));
        $this->assertSame([], $story->details);
    }

    public function test_map_without_activities_says_no_data(): void {
        $story = tab_story::map(self::map_ctx([]));

        $this->assertTrue($story->is_empty_state());
        $this->assertSame([get_string('nodata', self::COMPONENT)], self::lines($story));
    }

    public function test_map_without_students_says_so(): void {
        $ctx = self::map_ctx([['name' => 'Unit 1', 'children' => [self::cm('Page A', null)]]]);
        $ctx['population'] = 0;

        $story = tab_story::map($ctx);

        $this->assertTrue($story->is_empty_state());
        $this->assertSame([get_string('story:empty:nostudents', self::COMPONENT)], self::lines($story));
    }

    public function test_map_says_some_activities_are_not_opened_without_counting_them(): void {
        $ctx = self::map_ctx([['name' => 'Unit 1', 'children' => [self::cm('Page A', 40), self::cm('Page B', null)]]]);

        $story = tab_story::map($ctx);

        $this->assertContains(
            get_string('tabstory:summary:map:unopened', self::COMPONENT),
            array_map(fn(story_point $point): string => $point->text, $story->overview)
        );
    }

    public function test_map_without_any_data_in_the_period_says_so(): void {
        $ctx = self::map_ctx([['name' => 'Unit 1', 'children' => [self::cm('Page A', null), self::cm('Page B', null)]]]);

        $story = tab_story::map($ctx);

        $this->assertTrue($story->is_empty_state());
        $this->assertSame([get_string('export:story:periodnodata', self::COMPONENT)], self::lines($story));
    }

    public function test_calendar_days_without_data_are_not_idle_days(): void {
        [$ctx, $grid] = self::calendar_input([
            ['2026-11-16', 1, [10 => 1]],
            ['2026-11-17', 2, []],
            ['2026-11-18', 3, []],
        ]);
        $nodata = array_map(fn(array $cell): array => ['nodata' => true] + $cell, $grid['grid'][2]['cells']);
        $grid['grid'][2]['cells'] = $nodata;

        $story = tab_story::calendar($ctx, $grid, null, false);

        $this->assertSame(get_string('export:story:calendar:peakone', self::COMPONENT, (object) [
            'day' => 'Day 2026-11-16', 'from' => '10', 'to' => '11',
        ]), $story->details[0]->text);
        $figures = $story->figures;
        $this->assertSame('1', $figures[array_key_last($figures)]->value, 'only the measured day without activity');
        $this->assertSame(get_string('export:story:calendar:hourone', self::COMPONENT, (object) [
            'from' => '10', 'to' => '11',
        ]), $story->details[1]->text);
    }

    public function test_calendar_busiest_day_with_one_student_uses_the_singular(): void {
        [$ctx, $grid] = self::calendar_input([['2026-11-16', 1, [10 => 1]], ['2026-11-17', 2, [9 => 1]]]);
        $trend = ['available' => true, 'suppressed' => false, 'days' => [
            ['date' => '2026-11-16', 'count' => 1],
            ['date' => '2026-11-17', 'count' => 1],
        ]];

        $story = tab_story::calendar($ctx, $grid, $trend, false);

        $date = \local_datacurso_heatmap\local\story\narrative::date(make_timestamp(2026, 11, 16));
        $this->assertSame(get_string('tabstory:fig:calendar:peakday', self::COMPONENT, $date), $story->figures[0]->caption);
        $this->assertSame('1', $story->figures[0]->value);
    }

    public function test_calendar_of_a_single_day_speaks_of_that_day(): void {
        [$ctx, $grid] = self::calendar_input([['2026-11-04', 3, [10 => 5, 11 => 1]]]);
        $trend = ['available' => true, 'suppressed' => false, 'days' => [['date' => '2026-11-04', 'count' => 6]]];

        $story = tab_story::calendar($ctx, $grid, $trend, false);

        $this->assertCount(1, $story->overview, 'no rhythm of the days when the period is that one day');
        $this->assertCount(2, $story->figures, 'no "busiest day" when the period is that one day');
        $this->assertSame([
            get_string('export:story:calendar:hourday', self::COMPONENT, (object) ['from' => '10', 'to' => '11', 'count' => 5]),
            get_string('export:story:calendar:hourdayone', self::COMPONENT, (object) ['from' => '11', 'to' => '12']),
        ], array_map(fn(story_point $point): string => $point->text, array_slice($story->details, 1)));
    }

    /**
     * A raw calendar grid and its context rows: one row per day, counts by hour.
     *
     * @param array $days Each [date, dow, [hour => count]].
     * @return array{0: array, 1: array} [context, raw grid].
     */
    private static function calendar_input(array $days): array {
        $grid = [];
        $rows = [];
        foreach ($days as [$date, $dow, $counts]) {
            $cells = [];
            for ($hour = 0; $hour < 24; $hour++) {
                $cells[] = ['hour' => $hour, 'nodata' => false, 'count' => $counts[$hour] ?? 0];
            }
            $grid[] = ['date' => $date, 'dow' => $dow, 'cells' => $cells];
            $rows[] = ['dayname' => 'Day ' . $date, 'cells' => []];
        }
        $ctx = ['available' => true, 'suppressed' => false, 'rows' => $rows];
        return [$ctx, ['available' => true, 'suppressed' => false, 'grid' => $grid]];
    }

    public function test_calendar_names_the_busiest_hour_day_and_idle_days(): void {
        [$ctx, $grid] = self::calendar_input([
            ['2026-11-16', 1, [10 => 4, 18 => 2]],
            ['2026-11-17', 2, [10 => 9, 11 => 9, 18 => 1]],
            ['2026-11-18', 3, []],
        ]);
        $trend = ['available' => true, 'suppressed' => false, 'days' => [
            ['date' => '2026-11-16', 'count' => 5],
            ['date' => '2026-11-17', 'count' => 11],
            ['date' => '2026-11-18', 'count' => 0],
        ]];

        $story = tab_story::calendar($ctx, $grid, $trend, false);

        $this->assertSame(get_string('tab:calendar', self::COMPONENT), $story->heading);
        // The busiest single slot leads the details, told apart from the busiest hour overall.
        $this->assertSame('9', $story->details[0]->figure);
        $this->assertStringContainsString('Day 2026-11-17', $story->details[0]->text);
        $this->assertStringContainsString('10:00', $story->details[0]->text, 'the first of two tied hours');
        $this->assertSame('11', $story->figures[0]->value);
        $this->assertSame('1', $story->figures[2]->value, 'one day without activity');
        // Busiest hours: 10 (13), 11 (9), 18 (3); then the quietest weekday among the present ones.
        $this->assertStringContainsString('10:00', $story->details[1]->text);
        $this->assertStringContainsString('13', $story->details[1]->text);
        $this->assertStringContainsString('11:00', $story->details[2]->text);
        $this->assertStringContainsString('18:00', $story->details[3]->text);
        $this->assertStringContainsString(get_string('wednesday', 'calendar'), $story->details[4]->text);
    }

    public function test_calendar_last_hour_ends_at_midnight(): void {
        [$ctx, $grid] = self::calendar_input([['2026-11-16', 1, [23 => 3]]]);

        $story = tab_story::calendar($ctx, $grid, null, false);

        $this->assertStringContainsString('24:00', $story->details[0]->text);
        $this->assertSame(
            [get_string('tabstory:summary:calendar:time:evening', self::COMPONENT)],
            array_map(fn(story_point $point): string => $point->text, $story->overview),
            'one day: only the time of day'
        );
    }

    public function test_calendar_without_any_activity_says_so(): void {
        [$ctx, $grid] = self::calendar_input([['2026-11-16', 1, []]]);

        $story = tab_story::calendar($ctx, $grid, null, false);

        $this->assertTrue($story->is_empty_state());
        $this->assertSame([get_string('export:story:calendar:none', self::COMPONENT)], self::lines($story));
    }

    public function test_calendar_suppressed_or_noaccess_is_one_sentence(): void {
        [$ctx, $grid] = self::calendar_input([['2026-11-16', 1, [9 => 7]]]);
        $suppressed = ['available' => true, 'suppressed' => true, 'rows' => []];

        $story = tab_story::calendar($suppressed, $grid, null, false);
        $min = \local_datacurso_heatmap\local\config::min_cohort_size();
        $this->assertSame([get_string('calendar:suppressed', self::COMPONENT, $min)], self::lines($story));
        $this->assertTrue($story->is_empty_state());

        $story = tab_story::calendar($ctx, $grid, null, true);
        $this->assertSame([get_string('calendar:unavailable', self::COMPONENT)], self::lines($story));

        $story = tab_story::calendar(['available' => false], null, null, false);
        $this->assertSame([get_string('calendar:unavailable', self::COMPONENT)], self::lines($story));
    }

    /**
     * A compare context row.
     *
     * @param string $name Activity name.
     * @param float $delta Reach change in points.
     * @return array
     */
    private static function compare_row(string $name, float $delta): array {
        return [
            'name' => $name, 'sectionname' => 'S', 'deltareachpp' => $delta, 'deltadisplay' => 'change ' . $delta,
            'beforeviews' => 4, 'afterviews' => 6, 'beforereachpct' => 40, 'afterreachpct' => 50,
        ];
    }

    /**
     * A compare context with the given rows.
     *
     * @param array $rows Rows.
     * @return array
     */
    private static function compare_ctx(array $rows): array {
        return [
            'suppressed' => false,
            'suppressedmessage' => '',
            'rows' => $rows,
            'kpi' => [
                'avgreachbefore' => 39,
                'avgreachafter' => 54,
                'avgreachchange' => ['deltadisplay' => 'from 39% to 54% (+15 points, +38%)'],
                'avgtimebefore' => '2 mins',
                'avgtimeafter' => '3 mins',
                'bigdropcount' => 2,
            ],
        ];
    }

    public function test_compare_summarises_the_kpis_and_the_biggest_moves(): void {
        $ctx = self::compare_ctx([
            self::compare_row('Drop 30', -30), self::compare_row('Drop 25', -25), self::compare_row('Drop 5', -5),
            self::compare_row('Drop 1', -1), self::compare_row('Flat', 0), self::compare_row('Up 4', 4),
            self::compare_row('Up 40', 40),
        ]);

        $story = tab_story::compare($ctx, false);

        $this->assertSame(get_string('tab:compare', self::COMPONENT), $story->heading);
        // A reach of +38 % reads good; without the seconds the time is not read; two big drops.
        $this->assertSame([
            get_string('tabstory:summary:compare:reach:good', self::COMPONENT),
            get_string('tabstory:summary:compare:drops', self::COMPONENT),
        ], array_map(fn(story_point $point): string => $point->text, $story->overview));
        $lines = array_map(fn(story_point $point): string => $point->text, $story->details);
        $this->assertSame([
            get_string('export:story:compare:down', self::COMPONENT, (object) ['name' => 'Drop 30', 'change' => 'change -30']),
            get_string('export:story:compare:down', self::COMPONENT, (object) ['name' => 'Drop 25', 'change' => 'change -25']),
            get_string('export:story:compare:down', self::COMPONENT, (object) ['name' => 'Drop 5', 'change' => 'change -5']),
            get_string('export:story:compare:up', self::COMPONENT, (object) ['name' => 'Up 40', 'change' => 'change 40']),
            get_string('export:story:compare:up', self::COMPONENT, (object) ['name' => 'Up 4', 'change' => 'change 4']),
        ], $lines);
    }

    public function test_compare_reads_the_moves_whatever_the_table_sort(): void {
        $ctx = self::compare_ctx([self::compare_row('Up 9', 9), self::compare_row('Down 3', -3), self::compare_row('Down 8', -8)]);
        $ctx['kpi']['bigdropcount'] = 1;

        $story = tab_story::compare($ctx, false);

        $this->assertStringContainsString('Down 8', $story->details[0]->text);
        $this->assertStringContainsString('Down 3', $story->details[1]->text);
        $this->assertStringContainsString('Up 9', $story->details[2]->text);
        $this->assertContains(
            get_string('tabstory:summary:compare:drops', self::COMPONENT),
            array_map(fn(story_point $point): string => $point->text, $story->overview)
        );
    }

    public function test_compare_without_moves_says_nothing_changed(): void {
        $story = tab_story::compare(self::compare_ctx([self::compare_row('Flat', 0)]), false);

        $this->assertSame([get_string('export:story:compare:nochange', self::COMPONENT)], array_map(
            fn(story_point $point): string => $point->text,
            $story->details
        ));
    }

    public function test_compare_with_an_empty_earlier_period_says_so_instead_of_rises(): void {
        $rows = [self::compare_row('Page A', 95), self::compare_row('Page B', 60)];
        $rows = array_map(fn(array $row): array => ['beforeviews' => 0, 'beforereachpct' => 0] + $row, $rows);

        $story = tab_story::compare(self::compare_ctx($rows), false);

        $this->assertTrue($story->is_empty_state());
        $this->assertSame([get_string('export:story:compare:emptybefore', self::COMPONENT)], self::lines($story));
    }

    public function test_compare_with_an_empty_later_period_says_so_instead_of_drops(): void {
        $rows = [self::compare_row('Page A', -95)];
        $rows = array_map(fn(array $row): array => ['afterviews' => 0, 'afterreachpct' => 0] + $row, $rows);

        $story = tab_story::compare(self::compare_ctx($rows), false);

        $this->assertTrue($story->is_empty_state());
        $this->assertSame([get_string('export:story:compare:emptyafter', self::COMPONENT)], self::lines($story));
    }

    public function test_compare_with_both_periods_empty_has_no_data(): void {
        $rows = [['beforeviews' => 0, 'beforereachpct' => 0, 'afterviews' => 0, 'afterreachpct' => 0] + self::compare_row('A', 0)];

        $story = tab_story::compare(self::compare_ctx($rows), false);

        $this->assertSame([get_string('nodata', self::COMPONENT)], self::lines($story));
    }

    public function test_compare_without_data_or_access_or_privacy_is_one_sentence(): void {
        $nodata = [get_string('nodata', self::COMPONENT)];
        $this->assertSame($nodata, self::lines(tab_story::compare(null, false)));
        $this->assertSame($nodata, self::lines(tab_story::compare(self::compare_ctx([self::compare_row('A', 3)]), true)));
        $this->assertSame($nodata, self::lines(tab_story::compare(self::compare_ctx([]), false)));

        $suppressed = self::compare_ctx([]);
        $suppressed['suppressed'] = true;
        $suppressed['suppressedmessage'] = 'Hidden for privacy.';
        $story = tab_story::compare($suppressed, false);
        $this->assertTrue($story->is_empty_state());
        $this->assertSame(['Hidden for privacy.'], self::lines($story));
    }

    /**
     * A findings group.
     *
     * @param string $key Severity key.
     * @param array $names Finding activity names.
     * @return array
     */
    private static function findings_group(string $key, array $names): array {
        $findings = array_map(fn(string $name): array => ['name' => $name, 'text' => 'Few visits.'], $names);
        return ['key' => $key, 'heading' => 'Heading ' . $key, 'count' => count($findings), 'findings' => $findings];
    }

    public function test_findings_counts_by_priority_and_lists_the_high_ones(): void {
        $ctx = ['findingsgroups' => [
            self::findings_group('high', ['Forum A', 'Quiz B']),
            self::findings_group('warn', ['Page C']),
            self::findings_group('trend', ['Page D', 'Page E']),
        ]];

        $story = tab_story::findings($ctx, false);

        $this->assertSame(get_string('tab:findings', self::COMPONENT), $story->heading);
        $this->assertSame([
            get_string('tabstory:summary:findings:urgent', self::COMPONENT, 'Heading high'),
            get_string('tabstory:summary:findings:trend', self::COMPONENT),
        ], array_map(fn(story_point $point): string => $point->text, $story->overview));
        $this->assertSame([
            get_string('export:story:findings:item', self::COMPONENT, (object) ['name' => 'Forum A', 'text' => 'Few visits.']),
            get_string('export:story:findings:item', self::COMPONENT, (object) ['name' => 'Quiz B', 'text' => 'Few visits.']),
            get_string('export:story:findings:otherone', self::COMPONENT),
        ], array_map(
            fn(story_point $point): string => $point->text,
            $story->details
        ), 'the trends are not findings of this period');
    }

    public function test_findings_with_one_finding_uses_the_singular(): void {
        $story = tab_story::findings(['findingsgroups' => [self::findings_group('warn', ['Page C'])]], false);

        $this->assertSame(get_string('tabstory:summary:findings:calm', self::COMPONENT), $story->overview[0]->text);
        $this->assertSame([get_string('export:story:findings:alltableone', self::COMPONENT)], array_map(
            fn(story_point $point): string => $point->text,
            $story->details
        ), 'nothing was detailed before, so no "other" finding');
    }

    public function test_findings_without_high_ones_point_to_the_table_without_others(): void {
        $ctx = ['findingsgroups' => [self::findings_group('warn', ['A', 'B']), self::findings_group('info', ['C'])]];

        $story = tab_story::findings($ctx, false);

        $this->assertSame([get_string('export:story:findings:alltable', self::COMPONENT, 3)], array_map(
            fn(story_point $point): string => $point->text,
            $story->details
        ));
    }

    public function test_trend_only_findings_say_this_period_has_none(): void {
        $story = tab_story::findings(['findingsgroups' => [self::findings_group('trend', ['Page D'])]], false);

        $this->assertFalse($story->is_empty_state());
        $this->assertSame(get_string('finding:empty', self::COMPONENT), $story->overview[0]->text);
        $this->assertSame('', $story->overview[0]->figure);
        $this->assertSame(get_string('tabstory:summary:findings:trend', self::COMPONENT), $story->overview[1]->text);
        $this->assertSame('', $story->overview[1]->figure);
        $this->assertCount(2, $story->overview);
    }

    public function test_findings_lists_at_most_twelve_high_findings(): void {
        $names = array_map(fn(int $i): string => 'Activity ' . $i, range(1, 14));

        $story = tab_story::findings(['findingsgroups' => [self::findings_group('high', $names)]], false);

        $this->assertCount(tab_story::MAX_DETAILS + 1, $story->details);
        $this->assertSame(get_string('export:story:more', self::COMPONENT, 2), self::last($story->details)->text);
    }

    public function test_findings_empty_or_noaccess_is_one_sentence(): void {
        $story = tab_story::findings(['findingsgroups' => []], false);
        $this->assertSame([get_string('finding:empty', self::COMPONENT)], self::lines($story));
        $this->assertTrue($story->is_empty_state());

        $story = tab_story::findings(['findingsgroups' => [self::findings_group('high', ['A'])]], true);
        $this->assertSame([get_string('nodata', self::COMPONENT)], self::lines($story));
    }

    public function test_story_point_keeps_text_and_optional_figure(): void {
        $point = new story_point('activities have data.', '3 of 5');
        $this->assertSame('3 of 5', $point->figure);
        $this->assertSame('', (new story_point('Plain sentence.'))->figure);
    }
}
