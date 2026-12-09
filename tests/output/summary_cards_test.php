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

namespace local_datacurso_heatmap\output;

/**
 * {@see summary_cards}: the cards of the Summary tab (five figures with a trend, the quick read and the
 * four charts with their accessible tables), shaped for templates/summary.mustache. Course or group level
 * only: a figure from fewer students than the minimum group size is never in the context.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\output\summary_cards
 */
final class summary_cards_test extends \advanced_testcase {
    /**
     * A summary as {@see \local_datacurso_heatmap\local\charts\summary::build()} returns it.
     *
     * @param array $over Keys to replace.
     * @return array
     */
    private function summary(array $over = []): array {
        $series = fn(array $now, array $then): array => [
            'labels' => array_slice(['2026-11-01', '2026-11-02', '2026-11-03'], 0, count($now)),
            'current' => $now, 'previous' => $then, 'hidden' => 0,
        ];
        return $over + [
            'suppressed' => false, 'population' => 40, 'days' => 30, 'from' => '2026-11-01', 'to' => '2026-11-30',
            'figures' => [
                'active' => 21, 'total' => 17, 'visited' => 14, 'unvisited' => 3, 'reach' => 41,
                'previous' => ['active' => 19, 'total' => 17, 'visited' => 12, 'unvisited' => 5, 'reach' => 35],
            ],
            'top' => 'Task 1',
            'activeseries' => ['day' => $series([6, 9, 12], [5, 5, 7]), 'week' => $series([20], [18])],
            'types' => [
                ['type' => 'assign', 'value' => 40], ['type' => 'quiz', 'value' => 30], ['type' => 'forum', 'value' => 20],
                ['type' => 'page', 'value' => 10], ['type' => 'url', 'value' => 5],
            ],
            'ranking' => [
                'most' => [['name' => 'Task 1', 'value' => 71], ['name' => 'Quiz 1', 'value' => 60]],
                'least' => [['name' => 'Forum', 'value' => null], ['name' => 'Page', 'value' => 10]],
                'hidden' => 1,
            ],
            'monthly' => ['labels' => ['2026-10', '2026-11'], 'visits' => [300, null], 'active' => [18, null], 'hidden' => 1],
            'sparklines' => [
                'active' => [6, null, 12], 'visited' => [3, 4, 5], 'reach' => [10, 20, 30], 'unvisited' => [9, 8, 7],
            ],
        ];
    }

    public function test_five_tiles_with_their_figure_and_the_change_against_the_previous_period(): void {
        $this->resetAfterTest();
        $tiles = summary_cards::context($this->summary())['kpis'];
        $this->assertCount(5, $tiles);
        $this->assertSame(
            ['21', '14/17', '41 %', '3', '+6 pts'],
            array_column($tiles, 'value')
        );
        $this->assertSame('up', $tiles[0]['direction']);
        $this->assertSame('+2', $tiles[0]['delta']);
        $this->assertSame('good', $tiles[0]['tone']);
        $this->assertSame('+6 pts', $tiles[2]['delta']);
    }

    public function test_more_activities_without_a_visit_is_a_bad_change_and_fewer_is_a_good_one(): void {
        $this->resetAfterTest();
        $worse = $this->summary();
        $worse['figures']['unvisited'] = 6;
        $tile = summary_cards::context($worse)['kpis'][3];
        $this->assertSame('up', $tile['direction']);
        $this->assertSame('bad', $tile['tone']);
        $better = summary_cards::context($this->summary())['kpis'][3];
        $this->assertSame('down', $better['direction']);
        $this->assertSame('good', $better['tone']);
        $this->assertSame('-2', $better['delta']);
    }

    public function test_no_change_is_written_as_equal_and_no_previous_period_has_no_change_at_all(): void {
        $this->resetAfterTest();
        $same = $this->summary();
        $same['figures']['previous']['active'] = 21;
        $tile = summary_cards::context($same)['kpis'][0];
        $this->assertSame('same', $tile['direction']);
        $this->assertSame(get_string('summary:delta:same', 'local_datacurso_heatmap'), $tile['delta']);

        $none = $this->summary();
        $none['figures']['previous'] = null;
        $tiles = summary_cards::context($none)['kpis'];
        $this->assertFalse($tiles[0]['hasdelta']);
        $this->assertSame(get_string('summary:nochange', 'local_datacurso_heatmap'), $tiles[4]['value']);
    }

    public function test_the_trend_of_a_tile_breaks_at_a_hidden_week(): void {
        $this->resetAfterTest();
        $tile = summary_cards::context($this->summary())['kpis'][0];
        $this->assertTrue($tile['hasspark']);
        $this->assertCount(2, $tile['spark'], 'one stroke before and one after the hidden week');
        $this->assertMatchesRegularExpression('/^M[\d. ]+( L[\d. ]+)*$/', $tile['spark'][0]['path']);
    }

    public function test_the_quick_read_names_the_period_the_figures_and_the_most_visited_activity(): void {
        $this->resetAfterTest();
        $text = summary_cards::context($this->summary())['quickread'];
        $this->assertStringContainsString('21', $text);
        $this->assertStringContainsString('14', $text);
        $this->assertStringContainsString('17', $text);
        $this->assertStringContainsString('Task 1', $text);
        $this->assertStringContainsString('3', $text);

        $notop = $this->summary(['top' => null]);
        $this->assertStringNotContainsString('Task 1', summary_cards::context($notop)['quickread']);
    }

    public function test_the_active_students_chart_has_both_modes_and_a_table_for_each(): void {
        $this->resetAfterTest();
        $card = summary_cards::context($this->summary())['active'];
        $config = json_decode($card['config'], true);
        $this->assertSame('line', $config['kind']);
        $this->assertSame('day', $config['mode']);
        $this->assertSame([6, 9, 12], $config['modes']['day']['current']);
        $this->assertSame([20], $config['modes']['week']['current']);
        $this->assertSame(get_string('summary:series:previous', 'local_datacurso_heatmap'), $config['names']['previous']);
        $this->assertCount(2, $card['modes']);
        $this->assertTrue($card['modes'][0]['pressed']);
        $this->assertCount(2, $card['tables']);
        $this->assertFalse($card['tables'][0]['hidden']);
        $this->assertTrue($card['tables'][1]['hidden']);
        $this->assertCount(3, $card['tables'][0]['rows']);
    }

    public function test_a_hidden_point_is_null_in_the_json_and_no_data_in_the_table(): void {
        $this->resetAfterTest();
        $summary = $this->summary();
        $summary['activeseries']['day']['current'][1] = null;
        $summary['activeseries']['day']['hidden'] = 1;
        $card = summary_cards::context($summary)['active'];
        $this->assertNull(json_decode($card['config'], true)['modes']['day']['current'][1]);
        $this->assertSame(get_string('nodata', 'local_datacurso_heatmap'), $card['tables'][0]['rows'][1]['cells'][0]['text']);
        $this->assertTrue($card['hasnote']);
    }

    public function test_the_donut_keeps_the_three_biggest_types_and_groups_the_rest_as_other(): void {
        $this->resetAfterTest();
        $card = summary_cards::context($this->summary())['types'];
        $config = json_decode($card['config'], true);
        $this->assertSame('donut', $config['kind']);
        $this->assertCount(4, $config['items']);
        $this->assertSame(get_string('modulename', 'mod_assign'), $config['items'][0]['name']);
        $this->assertSame(15, $config['items'][3]['value']);
        $this->assertSame(get_string('summary:othertypes', 'local_datacurso_heatmap'), $config['items'][3]['name']);
    }

    public function test_the_ranking_marks_each_activity_most_or_least_and_hides_a_small_one(): void {
        $this->resetAfterTest();
        $card = summary_cards::context($this->summary())['ranking'];
        $config = json_decode($card['config'], true);
        $this->assertSame('hbar', $config['kind']);
        $this->assertSame(['high', 'high', 'low', 'low'], array_column($config['items'], 'tone'));
        $this->assertSame([71, 60, null, 10], array_column($config['items'], 'value'));
        $this->assertSame(get_string('nodata', 'local_datacurso_heatmap'), $card['tables'][0]['rows'][2]['cells'][0]['text']);
    }

    public function test_the_monthly_chart_draws_only_the_active_students_and_keeps_the_visits_for_the_table(): void {
        $this->resetAfterTest();
        $card = summary_cards::context($this->summary())['monthly'];
        $config = json_decode($card['config'], true);
        $this->assertSame('bar', $config['kind']);
        $this->assertSame([18, null], $config['values']);
        $this->assertArrayNotHasKey('visits', $config);
        $this->assertSame(0, $config['labelinterval']);
        $this->assertCount(2, $card['tables'][0]['columns']);
        $this->assertSame('300', $card['tables'][0]['rows'][0]['cells'][1]['text']);
        $this->assertSame(get_string('nodata', 'local_datacurso_heatmap'), $card['tables'][0]['rows'][1]['cells'][1]['text']);
    }

    public function test_under_the_minimum_nothing_is_in_the_context_but_the_message(): void {
        $this->resetAfterTest();
        $hidden = $this->summary(['suppressed' => true, 'figures' => null, 'top' => null]);
        $context = summary_cards::context($hidden);
        $this->assertFalse($context['hasfigures']);
        $this->assertNotSame('', $context['message']);
        $this->assertArrayNotHasKey('kpis', $context);
        $this->assertArrayNotHasKey('active', $context);
        $this->assertArrayNotHasKey('ranking', $context);
    }

    public function test_a_view_still_being_prepared_is_marked_pending(): void {
        $this->resetAfterTest();
        $context = summary_cards::pending_context(['matrix:x', 'matrix:y'], 3, 1790000000);
        $this->assertSame(['groupid' => 3, 'since' => 1790000000, 'keys' => 'matrix:x,matrix:y'], $context);
    }
}
