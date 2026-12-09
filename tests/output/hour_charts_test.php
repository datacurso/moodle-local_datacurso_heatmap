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
 * {@see hour_charts}: the typical-week charts of the activity-per-hour tab, with their accessible tables.
 * Course or group level only: a figure from fewer students than the minimum group size is never shown.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\output\hour_charts
 */
final class hour_charts_test extends \advanced_testcase {
    /**
     * A calendar grid, one row per date.
     *
     * @param array $rows Per date, hour => count (null = no data).
     * @return array
     */
    private function grid(array $rows): array {
        $grid = [];
        foreach ($rows as $date => $counts) {
            $cells = [];
            foreach (range(0, 23) as $hour) {
                $count = array_key_exists($hour, $counts) ? $counts[$hour] : 0;
                $cells[] = ['hour' => $hour, 'nodata' => $count === null, 'outofperiod' => false, 'count' => $count ?? 0];
            }
            $grid[] = ['date' => $date, 'dow' => (int) gmdate('w', (int) strtotime($date . ' UTC')), 'cells' => $cells];
        }
        return $grid;
    }

    public function test_the_heatmap_card_has_seven_weekdays_by_twenty_four_hours_and_its_json(): void {
        $this->resetAfterTest();
        $context = hour_charts::context($this->grid(['2026-11-02' => [9 => 10, 10 => 7], '2026-11-03' => [9 => 6]]), null, 5);
        $config = json_decode($context['heatmap']['config'], true);
        $this->assertSame('heatmap', $config['kind']);
        $this->assertCount(7, $config['ylabels']);
        $this->assertCount(24, $config['xlabels']);
        $this->assertCount(7 * 24, $config['cells']);
        $this->assertSame(get_string('dayshort:1', 'local_datacurso_heatmap'), $config['ylabels'][0]);
        $this->assertSame(get_string('dayshort:0', 'local_datacurso_heatmap'), $config['ylabels'][6]);
        $this->assertSame(10, $config['max']);
        $this->assertSame(10, $context['max']);
    }

    public function test_a_cell_under_the_minimum_is_null_in_the_json_and_no_data_in_the_table(): void {
        $this->resetAfterTest();
        $context = hour_charts::context($this->grid(['2026-11-02' => [9 => 3, 10 => 12]]), null, 5);
        $config = json_decode($context['heatmap']['config'], true);
        $this->assertNull($config['cells'][9][2]);
        $this->assertSame(12, $config['cells'][10][2]);
        $this->assertStringNotContainsString('"3"', $context['heatmap']['config']);
        $nodata = get_string('nodata', 'local_datacurso_heatmap');
        $monday = $context['heatmap']['rows'][0]['cells'];
        $this->assertSame($nodata, $monday[9]['text']);
        $this->assertSame('12', $monday[10]['text']);
        $this->assertTrue($context['heatmap']['hasnote']);
    }

    public function test_the_table_of_a_chart_lists_every_figure_for_screen_readers(): void {
        $this->resetAfterTest();
        $context = hour_charts::context($this->grid(['2026-11-02' => [9 => 10]]), null, 5);
        $this->assertCount(24, $context['heatmap']['columns']);
        $this->assertCount(7, $context['heatmap']['rows']);
        $this->assertCount(24, $context['heatmap']['rows'][0]['cells']);
        $this->assertCount(24, $context['hour']['rows']);
        $this->assertSame('09', $context['hour']['rows'][9]['label']);
        $this->assertSame('10', $context['hour']['rows'][9]['cells'][0]['text']);
    }

    public function test_the_weekday_bars_come_from_the_daily_trend_and_are_omitted_without_it(): void {
        $this->resetAfterTest();
        $grid = $this->grid(['2026-11-02' => [9 => 10]]);
        $this->assertNull(hour_charts::context($grid, null, 5)['weekday']);
        $trend = ['available' => true, 'suppressed' => false, 'population' => 20, 'days' => [
            ['date' => '2026-11-02', 'count' => 12], ['date' => '2026-11-03', 'count' => 2],
        ]];
        $weekday = hour_charts::context($grid, $trend, 5)['weekday'];
        $config = json_decode($weekday['config'], true);
        $this->assertSame('bar', $config['kind']);
        $this->assertCount(7, $config['labels']);
        $this->assertSame(12, $config['values'][0]);
        $this->assertNull($config['values'][1], 'two students are never shown as a number');
        $this->assertSame(get_string('nodata', 'local_datacurso_heatmap'), $weekday['rows'][1]['cells'][0]['text']);
    }

    public function test_the_card_carries_the_button_texts_and_a_titled_heading(): void {
        $this->resetAfterTest();
        $context = hour_charts::context($this->grid(['2026-11-02' => [9 => 10]]), null, 5);
        foreach (['heatmap', 'hour'] as $card) {
            $this->assertNotSame('', $context[$card]['title']);
            $this->assertSame(get_string('hourcharts:viewtable', 'local_datacurso_heatmap'), $context[$card]['showlabel']);
            $this->assertSame(get_string('hourcharts:viewchart', 'local_datacurso_heatmap'), $context[$card]['hidelabel']);
        }
        $this->assertNotSame($context['heatmap']['id'], $context['hour']['id']);
    }
}
