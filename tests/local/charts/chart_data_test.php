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
}
