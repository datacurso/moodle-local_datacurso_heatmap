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
 * Core format_time(0) returns the localized word for "just
 * now" ("now" / "ahora"), which is the wrong reading everywhere this plugin formats a genuine
 * zero-length DURATION (as opposed to an elapsed-since-an-instant lag). report::format_duration()
 * must never produce that word for a duration.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\report::format_duration
 */
final class report_format_duration_test extends \advanced_testcase {
    /**
     * A zero-second duration must never render as core's "now"/"ahora".
     *
     * Case: MDL-UNIT-048.
     */
    public function test_zero_seconds_never_reads_as_now(): void {
        $this->resetAfterTest();

        $result = report::format_duration(0);

        $this->assertSame(get_string('duration:zero', 'local_datacurso_heatmap'), $result);
        $this->assertStringNotContainsString('now', strtolower($result));
    }

    /**
     * A negative duration (defensive clamp) is treated the same as zero.
     *
     * Case: MDL-UNIT-048.
     */
    public function test_negative_seconds_is_clamped_to_zero(): void {
        $this->resetAfterTest();

        $this->assertSame(report::format_duration(0), report::format_duration(-5));
    }

    /**
     * A real, positive duration reads in English in full words, like every other duration.
     *
     * Case: MDL-UNIT-048.
     */
    public function test_positive_duration_reads_in_full_words(): void {
        $this->resetAfterTest();

        $this->assertSame('1 minute 30 seconds', report::format_duration(90));
    }

    /**
     * Times read as seconds, minutes or hours depending on their size, and zero reads "0 min",
     * never "no data".
     *
     * Case: MDL-UNIT-048.
     */
    public function test_durations_read_in_a_readable_unit_and_zero_is_zero_minutes(): void {
        $this->resetAfterTest();

        $this->assertStringContainsString('0 min', report::format_duration(0));
        $this->assertStringContainsString('seconds', report::format_duration(45));
        $this->assertStringContainsString('minutes', report::format_duration(5 * MINSECS));
        $this->assertStringContainsString('hour', report::format_duration(2 * HOURSECS));
    }
}
