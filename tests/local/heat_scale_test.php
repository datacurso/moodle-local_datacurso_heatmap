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

namespace local_datacurso_heatmap\local;

/**
 * The shared heat scale: the course map and the institutional view colour a value the same way.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\heat_scale
 */
final class heat_scale_test extends \advanced_testcase {
    /**
     * Reach values and their bucket.
     *
     * @return array
     */
    public static function reach_provider(): array {
        return [
            'zero' => [0.0, 1],
            'just under 20' => [19.9, 2],
            'exactly 20' => [20.0, 3],
            'middle' => [45.0, 4],
            'sixty-five' => [65.0, 5],
            'full' => [100.0, 6],
        ];
    }

    /**
     * Reach is bucketed with the course map thresholds (20/40/60/80, zero alone in bucket 1).
     *
     * @dataProvider reach_provider
     * @param float $value Reach percentage.
     * @param int $bucket Expected bucket.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('reach_provider')]
    public function test_reach_bucket(float $value, int $bucket): void {
        $this->assertSame($bucket, heat_scale::bucket('alcance', $value));
    }

    /**
     * Time is given in seconds and bucketed in minutes, like the map.
     */
    public function test_time_is_bucketed_in_minutes(): void {
        $this->assertSame(2, heat_scale::bucket('tiempo', 4 * MINSECS));
        $this->assertSame(6, heat_scale::bucket('tiempo', 2 * HOURSECS));
    }

    /**
     * The course map uses this same scale: the same reach gets the same bucket on the map.
     */
    public function test_course_map_uses_the_same_scale(): void {
        $method = new \ReflectionMethod(\local_datacurso_heatmap\output\report_page::class, 'metric_fixed_bucket');
        foreach ([0.0, 12.5, 20.0, 39.9, 60.0, 80.0, 100.0] as $value) {
            $this->assertSame(heat_scale::bucket('alcance', $value), $method->invoke(null, 'alcance', $value));
        }
    }
}
