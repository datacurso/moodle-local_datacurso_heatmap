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

namespace local_datacurso_heatmap\local\story;

use local_datacurso_heatmap\local\export\story_figure;

/**
 * The fixed thresholds that turn a figure into good, normal or worrying, each tested on its border.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\story\verdict
 */
final class verdict_test extends \basic_testcase {
    public function test_participation_is_good_from_80_and_worrying_under_50(): void {
        $this->assertSame(story_figure::GOOD, verdict::participation(100));
        $this->assertSame(story_figure::GOOD, verdict::participation(80));
        $this->assertSame(story_figure::NEUTRAL, verdict::participation(79));
        $this->assertSame(story_figure::NEUTRAL, verdict::participation(50));
        $this->assertSame(story_figure::WORRY, verdict::participation(49));
        $this->assertSame(story_figure::WORRY, verdict::participation(0));
    }

    public function test_a_drop_between_sections_worries_from_25_points(): void {
        $this->assertSame(story_figure::GOOD, verdict::drop(95, 86), 'a drop of 9');
        $this->assertSame(story_figure::NEUTRAL, verdict::drop(95, 85), 'a drop of 10');
        $this->assertSame(story_figure::NEUTRAL, verdict::drop(95, 71), 'a drop of 24');
        $this->assertSame(story_figure::WORRY, verdict::drop(95, 70), 'a drop of 25');
        $this->assertSame(story_figure::GOOD, verdict::drop(40, 90), 'a rise is good');
    }

    public function test_the_section_trend_names_a_drop_a_slow_fall_a_steady_path_or_a_rise(): void {
        $this->assertSame('drop', verdict::section_trend(95, 60));
        $this->assertSame('drop', verdict::section_trend(95, 70));
        $this->assertSame('slow', verdict::section_trend(95, 71));
        $this->assertSame('slow', verdict::section_trend(95, 85));
        $this->assertSame('steady', verdict::section_trend(95, 86));
        $this->assertSame('steady', verdict::section_trend(86, 95));
        $this->assertSame('rise', verdict::section_trend(85, 95));
    }

    public function test_a_change_against_the_previous_period_counts_from_ten_percent(): void {
        $this->assertSame(story_figure::GOOD, verdict::change(10));
        $this->assertSame(story_figure::NEUTRAL, verdict::change(9));
        $this->assertSame(story_figure::NEUTRAL, verdict::change(0));
        $this->assertSame(story_figure::NEUTRAL, verdict::change(-9));
        $this->assertSame(story_figure::WORRY, verdict::change(-10));
        $this->assertSame(story_figure::NEUTRAL, verdict::change(null), 'nothing to compare with');
    }

    public function test_a_quiet_tail_needs_three_days_in_a_row_at_zero(): void {
        $days = [
            ['date' => '2026-11-20', 'count' => 4],
            ['date' => '2026-11-21', 'count' => 0],
            ['date' => '2026-11-22', 'count' => 3],
            ['date' => '2026-11-23', 'count' => 0],
            ['date' => '2026-11-24', 'count' => 0],
        ];
        $this->assertNull(verdict::quiet_tail($days), 'two days are not a quiet tail');

        $days[] = ['date' => '2026-11-25', 'count' => 0];
        $this->assertSame(['start' => 3, 'from' => '2026-11-23', 'days' => 3], verdict::quiet_tail($days));

        $this->assertNull(verdict::quiet_tail([]));
        $silent = array_fill(0, 4, ['date' => '2026-11-01', 'count' => 0]);
        $this->assertNull(verdict::quiet_tail($silent), 'a chart without any movement has no tail to point out');
    }

    public function test_reach_follows_the_levels_of_the_map(): void {
        $this->assertSame(story_figure::GOOD, verdict::level(6));
        $this->assertSame(story_figure::GOOD, verdict::level(5));
        $this->assertSame(story_figure::NEUTRAL, verdict::level(4));
        $this->assertSame(story_figure::NEUTRAL, verdict::level(3));
        $this->assertSame(story_figure::WORRY, verdict::level(2));
        $this->assertSame(story_figure::WORRY, verdict::level(1));
        $this->assertSame(story_figure::GOOD, verdict::reach(95));
        $this->assertSame(story_figure::WORRY, verdict::reach(0));
    }
}
