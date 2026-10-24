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
 * The Before/After tab must default to the previous period of equal
 * length immediately before the current range, rather than showing only a validation error the
 * first time it is opened.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\report::default_compare_range
 */
final class report_compare_defaults_test extends \advanced_testcase {
    /**
     * A 25-day range gets a 25-day "before" range ending the day before it starts.
     *
     * Case: MDL-UNIT-013.
     */
    public function test_default_range_is_the_equal_length_period_right_before_the_current_one(): void {
        $this->resetAfterTest();

        $default = report::default_compare_range('2026-09-01', '2026-09-25');

        $this->assertSame('2026-08-07', $default['from']);
        $this->assertSame('2026-08-31', $default['to']);
    }

    /**
     * A single-day range gets a single-day "before" range: the day right before it.
     *
     * Case: MDL-UNIT-013.
     */
    public function test_default_range_for_a_single_day_current_range(): void {
        $this->resetAfterTest();

        $default = report::default_compare_range('2026-09-25', '2026-09-25');

        $this->assertSame('2026-09-24', $default['from']);
        $this->assertSame('2026-09-24', $default['to']);
    }

    /**
     * The default range never overlaps the current one and always passes validation cleanly.
     *
     * Case: MDL-UNIT-013.
     */
    public function test_default_range_never_overlaps_the_current_range(): void {
        $this->resetAfterTest();

        $current = report::date_filters('2026-09-01', '2026-09-25');
        $default = report::default_compare_range($current['from'], $current['to']);

        // Must not throw: the default is valid and non-overlapping by construction.
        report::validate_compare_ranges(
            ['start' => $default['start'], 'end' => $default['end']],
            ['start' => $current['start'], 'end' => $current['end']]
        );
        $this->assertLessThanOrEqual($current['start'], $default['end']);
    }
}
