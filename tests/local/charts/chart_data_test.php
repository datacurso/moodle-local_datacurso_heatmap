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

namespace local_datacurso_heatmap\local\charts;

/**
 * {@see chart_data}: the figures behind the charts of the Summary and the activity-per-hour tabs.
 * Every series leaves a value that comes from fewer students than the minimum group size empty
 * (null) and counts how many it hid; a zero stays a zero because it says nobody was there.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\charts\chart_data
 */
final class chart_data_test extends \basic_testcase {
    /**
     * Value of a point, or null when hidden.
     *
     * @return array
     */
    public static function floor_provider(): array {
        return [
            'zero stays' => [0, 5, 0],
            'one is hidden' => [1, 5, null],
            'four is hidden' => [4, 5, null],
            'five is shown' => [5, 5, 5],
            'above is shown' => [12, 5, 12],
            'floor of one never hides' => [1, 1, 1],
            'average under the floor is hidden' => [2.5, 5, null],
        ];
    }

    /**
     * A value between zero and the minimum group size is hidden; zero and larger values are kept.
     *
     * @dataProvider floor_provider
     * @param int|float $value Value.
     * @param int $floor Minimum group size.
     * @param int|float|null $expected Expected result.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('floor_provider')]
    public function test_floor_hides_only_what_is_between_zero_and_the_minimum($value, int $floor, $expected): void {
        $this->assertSame($expected, chart_data::floor($value, $floor));
    }

    /**
     * Points of a daily series.
     *
     * @param int[] $counts Counts per day, from 2026-11-01.
     * @return array
     */
    private function days(array $counts): array {
        $points = [];
        foreach ($counts as $index => $count) {
            $points[] = ['label' => gmdate('Y-m-d', 1793491200 + $index * DAYSECS), 'count' => $count];
        }
        return $points;
    }

    public function test_active_series_keeps_the_period_and_lines_the_previous_one_up_by_position(): void {
        $series = chart_data::active_series($this->days([6, 7, 8]), $this->days([5, 9]), 5);
        $this->assertSame(['2026-11-01', '2026-11-02', '2026-11-03'], $series['labels']);
        $this->assertSame([6, 7, 8], $series['current']);
        $this->assertSame([5, 9, null], $series['previous']);
        $this->assertSame(0, $series['hidden']);
    }

    public function test_active_series_leaves_days_under_the_minimum_empty_and_counts_them(): void {
        $series = chart_data::active_series($this->days([0, 3, 9, 4]), $this->days([2, 6, 6, 1]), 5);
        $this->assertSame([0, null, 9, null], $series['current']);
        $this->assertSame([null, 6, 6, null], $series['previous']);
        $this->assertSame(4, $series['hidden']);
    }

    public function test_active_series_without_a_previous_period_has_only_nulls_there(): void {
        $series = chart_data::active_series($this->days([6, 7]), [], 5);
        $this->assertSame([null, null], $series['previous']);
        $this->assertSame(0, $series['hidden']);
    }

    /**
     * One activity.
     *
     * @param string $name Name.
     * @param string $type Module name.
     * @param int $reach Students reached.
     * @param int $views Views.
     * @param bool $visible Visible to students.
     * @param int $population Students of the course.
     * @return array
     */
    private function activity(
        string $name,
        string $type,
        int $reach,
        int $views,
        bool $visible = true,
        int $population = 20
    ): array {
        static $cmid = 0;
        return ['cmid' => ++$cmid, 'name' => $name, 'type' => $type, 'visible' => $visible,
            'reachcount' => $reach, 'reachpct' => (int) round($reach / $population * 100), 'views' => $views];
    }

    public function test_by_type_adds_the_views_of_each_type_biggest_first(): void {
        $types = chart_data::by_type([
            $this->activity('A', 'page', 10, 30),
            $this->activity('B', 'quiz', 8, 50),
            $this->activity('C', 'page', 6, 15),
            $this->activity('D', 'forum', 7, 0),
        ], 5);
        $this->assertSame(['quiz', 'page', 'forum'], array_column($types, 'type'));
        $this->assertSame([50, 45, 0], array_column($types, 'value'));
    }

    public function test_by_type_hides_a_type_that_only_few_students_opened_and_skips_unopened_types(): void {
        $types = chart_data::by_type([
            $this->activity('A', 'page', 10, 30),
            $this->activity('B', 'quiz', 3, 9),
            $this->activity('C', 'forum', 0, 0),
        ], 5);
        $this->assertSame(['page', 'quiz'], array_column($types, 'type'));
        $this->assertSame([30, null], array_column($types, 'value'));
    }

    public function test_ranking_lists_the_most_and_the_least_visited_visible_activities(): void {
        $ranking = chart_data::ranking([
            $this->activity('A', 'page', 15, 1),
            $this->activity('B', 'page', 12, 1),
            $this->activity('C', 'page', 9, 1),
            $this->activity('D', 'page', 7, 1),
            $this->activity('E', 'page', 6, 1),
            $this->activity('F', 'page', 5, 1),
            $this->activity('G', 'page', 0, 0),
            $this->activity('Hidden', 'page', 0, 0, false),
        ], 2, 5);
        $this->assertSame(['A', 'B'], array_column($ranking['most'], 'name'));
        $this->assertSame([75, 60], array_column($ranking['most'], 'value'));
        $this->assertSame(['G', 'F'], array_column($ranking['least'], 'name'));
        $this->assertSame([0, 25], array_column($ranking['least'], 'value'));
    }

    public function test_ranking_leaves_an_activity_reached_by_few_students_empty(): void {
        $ranking = chart_data::ranking([
            $this->activity('A', 'page', 15, 1),
            $this->activity('B', 'page', 2, 1),
            $this->activity('C', 'page', 0, 0),
        ], 1, 5);
        $this->assertSame(['C'], array_column($ranking['least'], 'name'));
        $least = chart_data::ranking([
            $this->activity('A', 'page', 15, 1),
            $this->activity('B', 'page', 2, 1),
        ], 1, 5);
        $this->assertSame(['B'], array_column($least['least'], 'name'));
        $this->assertNull($least['least'][0]['value']);
        $this->assertSame(1, $least['hidden']);
    }

    public function test_ranking_never_repeats_an_activity_in_both_lists(): void {
        $ranking = chart_data::ranking([
            $this->activity('A', 'page', 15, 1),
            $this->activity('B', 'page', 9, 1),
            $this->activity('C', 'page', 7, 1),
        ], 3, 5);
        $this->assertSame(['A', 'B'], array_column($ranking['most'], 'name'));
        $this->assertSame(['C'], array_column($ranking['least'], 'name'));
    }

    public function test_monthly_gives_visits_and_active_students_and_hides_a_month_with_few_students(): void {
        $monthly = chart_data::monthly([
            ['label' => '2026-09', 'active' => 12, 'views' => 300],
            ['label' => '2026-10', 'active' => 3, 'views' => 40],
            ['label' => '2026-11', 'active' => 0, 'views' => 0],
        ], 5);
        $this->assertSame(['2026-09', '2026-10', '2026-11'], $monthly['labels']);
        $this->assertSame([300, null, 0], $monthly['visits']);
        $this->assertSame([12, null, 0], $monthly['active']);
        $this->assertSame(1, $monthly['hidden']);
    }
    public function test_weekday_averages_the_active_students_of_each_weekday_monday_first(): void {
        // 2026-11-02 is a Monday; two Mondays (10 and 6), one Tuesday (8).
        $weekday = chart_data::weekday([
            ['label' => '2026-11-02', 'count' => 10],
            ['label' => '2026-11-03', 'count' => 8],
            ['label' => '2026-11-09', 'count' => 6],
        ], 5);
        $this->assertSame([8, 8, null, null, null, null, null], $weekday['values']);
        $this->assertSame(0, $weekday['hidden']);
    }
    public function test_weekday_hides_an_average_under_the_minimum(): void {
        $weekday = chart_data::weekday([['label' => '2026-11-02', 'count' => 3], ['label' => '2026-11-03', 'count' => 0]], 5);
        $this->assertSame([null, 0], array_slice($weekday['values'], 0, 2));
        $this->assertSame(1, $weekday['hidden']);
    }
    /**
     * A calendar grid.
     *
     * @param array $rows Per date, the 24 counts (null = no data).
     * @return array
     */
    private function grid(array $rows): array {
        $grid = [];
        foreach ($rows as $date => $counts) {
            $cells = [];
            foreach ($counts as $hour => $count) {
                $cells[] = ['hour' => $hour, 'nodata' => $count === null, 'outofperiod' => false, 'count' => $count ?? 0];
            }
            $grid[] = ['date' => $date, 'dow' => (int) gmdate('w', (int) strtotime($date . ' UTC')), 'cells' => $cells];
        }
        return $grid;
    }

    public function test_hours_averages_the_active_students_of_each_hour_ignoring_hours_without_data(): void {
        $a = array_fill(0, 24, 0);
        $b = array_fill(0, 24, 0);
        $a[9] = 10;
        $b[9] = 6;
        $a[10] = 8;
        $b[10] = null;
        $hours = chart_data::hours($this->grid(['2026-11-02' => $a, '2026-11-03' => $b]), 5);
        $this->assertCount(24, $hours['values']);
        $this->assertSame(0, $hours['values'][0]);
        $this->assertSame(8, $hours['values'][9]);
        $this->assertSame(8, $hours['values'][10]);
        $this->assertSame(0, $hours['hidden']);
    }
    public function test_hours_hides_an_hour_whose_average_is_under_the_minimum(): void {
        $a = array_fill(0, 24, 0);
        $a[9] = 2;
        $hours = chart_data::hours($this->grid(['2026-11-02' => $a]), 5);
        $this->assertNull($hours['values'][9]);
        $this->assertSame(1, $hours['hidden']);
    }

    public function test_weekday_hour_averages_each_weekday_and_hour_monday_first(): void {
        // 2026-11-02 and 2026-11-09 are Mondays, 2026-11-08 is a Sunday.
        $a = array_fill(0, 24, 0);
        $b = array_fill(0, 24, 0);
        $c = array_fill(0, 24, 0);
        $a[9] = 10;
        $b[9] = 6;
        $c[9] = 7;
        $a[10] = 8;
        $b[10] = null;
        $result = chart_data::weekday_hour($this->grid(['2026-11-02' => $a, '2026-11-08' => $c, '2026-11-09' => $b]), 5);
        $byrow = [];
        foreach ($result['cells'] as [$hour, $row, $value]) {
            $byrow[$row][$hour] = $value;
        }
        $this->assertCount(7, $byrow);
        $this->assertSame(8, $byrow[0][9], 'Monday 09:00 averages 10 and 6');
        $this->assertSame(8, $byrow[0][10], 'an hour without data is left out of the average');
        $this->assertSame(7, $byrow[6][9], 'Sunday is the last row');
        $this->assertSame(0, $byrow[0][0], 'a zero stays a zero');
        $this->assertSame(8, $result['max']);
        $this->assertSame(0, $result['hidden']);
    }

    public function test_weekday_hour_hides_a_cell_under_the_minimum_and_a_weekday_without_data(): void {
        $a = array_fill(0, 24, 0);
        $a[9] = 3;
        $result = chart_data::weekday_hour($this->grid(['2026-11-02' => $a]), 5);
        $byrow = [];
        foreach ($result['cells'] as [$hour, $row, $value]) {
            $byrow[$row][$hour] = $value;
        }
        $this->assertNull($byrow[0][9], 'three students are never shown as a number');
        $this->assertSame(1, $result['hidden']);
        $this->assertNull($byrow[1][9], 'a weekday the period does not contain has no figure');
        $this->assertSame(0, $result['max']);
    }

    public function test_weekday_hour_never_carries_a_figure_between_zero_and_the_minimum(): void {
        $rows = [];
        foreach (range(2, 8) as $day) {
            $counts = [];
            foreach (range(0, 23) as $hour) {
                $counts[$hour] = ($day * $hour) % 7;
            }
            $rows[sprintf('2026-11-%02d', $day)] = $counts;
        }
        $result = chart_data::weekday_hour($this->grid($rows), 5);
        foreach ($result['cells'] as [, , $value]) {
            $this->assertTrue($value === null || $value === 0 || $value >= 5, 'figure: ' . var_export($value, true));
        }
    }

    public function test_sparkline_draws_the_values_between_the_lowest_and_the_highest(): void {
        $this->assertSame(['M0 20 L100 0'], chart_data::sparkline([0, 10], 100, 20));
        $this->assertSame(['M0 20 L50 10 L100 0'], chart_data::sparkline([0, 5, 10], 100, 20));
    }

    public function test_sparkline_keeps_the_line_inside_the_padding_so_the_stroke_is_never_cut(): void {
        $this->assertSame(['M2 18 L98 2'], chart_data::sparkline([0, 10], 100, 20, 2));
        $this->assertSame(['M2 10 L98 10'], chart_data::sparkline([4, 4], 100, 20, 2));
    }

    public function test_sparkline_of_a_flat_series_runs_through_the_middle(): void {
        $this->assertSame(['M0 10 L100 10'], chart_data::sparkline([4, 4], 100, 20));
    }

    public function test_sparkline_breaks_the_line_at_a_hidden_value_and_dots_a_lone_point(): void {
        $this->assertSame(['M0 10 L0 10', 'M100 10 L100 10'], chart_data::sparkline([3, null, 3], 100, 20));
        $this->assertSame([], chart_data::sparkline([null, null], 100, 20));
        $this->assertSame(['M0 10 L0 10'], chart_data::sparkline([7], 100, 20));
    }
}
