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

namespace local_datacurso_heatmap;

use local_datacurso_heatmap\local\report;

/**
 * Date-range shortcut presets : 7/30/90-day shortcuts plus "Todo el curso", the
 * latter capped at {@see report::MAX_STANDARD_RANGE_DAYS} days (was a flat 365-day
 * cap for every tab; now each tab passes its own ceiling -- these tests exercise the default,
 * used by the map/findings tabs).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\report::period_presets
 */
final class report_period_presets_test extends \advanced_testcase {
    /**
     * The 7/30/90-day shortcuts always end today and span exactly that many days (inclusive).
     */
    public function test_short_presets_span_the_expected_number_of_days(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['startdate' => time() - 10 * DAYSECS]);

        $presets = report::period_presets($course);

        $timezone = \core_date::get_user_timezone_object();
        $today = (new \DateTimeImmutable('today', $timezone))->format('Y-m-d');
        foreach (['7' => 7, '30' => 30, '90' => 90] as $key => $span) {
            $this->assertArrayHasKey($key, $presets);
            $this->assertSame($today, $presets[$key]['to'], "Preset $key must end today.");
            $days = ($presets[$key]['end'] - $presets[$key]['start']) / DAYSECS;
            $this->assertSame($span, (int) $days, "Preset $key must span exactly $span days.");
        }
    }

    /**
     * "Todo el curso" uses the real course start date when the course is within the cap.
     */
    public function test_all_course_preset_uses_real_start_date_when_within_the_cap(): void {
        $this->resetAfterTest();
        $timezone = \core_date::get_user_timezone_object();
        $startdate = (new \DateTimeImmutable('-100 days', $timezone))->setTime(0, 0);
        $course = $this->getDataGenerator()->create_course(['startdate' => $startdate->getTimestamp()]);

        $presets = report::period_presets($course, report::MAX_STANDARD_RANGE_DAYS);

        $this->assertArrayHasKey('all', $presets);
        $this->assertFalse($presets['all']['capped']);
        $this->assertSame($startdate->format('Y-m-d'), $presets['all']['from']);
    }

    /**
     * A course older than the cap is capped to the last MAX_STANDARD_RANGE_DAYS days, not its real start date.
     */
    public function test_all_course_preset_caps_a_course_older_than_the_cap(): void {
        $this->resetAfterTest();
        $timezone = \core_date::get_user_timezone_object();
        $startdate = (new \DateTimeImmutable('-900 days', $timezone))->setTime(0, 0);
        $course = $this->getDataGenerator()->create_course(['startdate' => $startdate->getTimestamp()]);

        $presets = report::period_presets($course, report::MAX_STANDARD_RANGE_DAYS);

        $this->assertArrayHasKey('all', $presets);
        $this->assertTrue($presets['all']['capped']);
        $today = new \DateTimeImmutable('today', $timezone);
        $this->assertSame(
            $today->modify('-' . (report::MAX_STANDARD_RANGE_DAYS - 1) . ' days')->format('Y-m-d'),
            $presets['all']['from']
        );
        $this->assertNotSame($startdate->format('Y-m-d'), $presets['all']['from']);
    }

    /**
     * A course with no real start date (startdate 0/unset, e.g. an old or badly-seeded course) is
     * treated the same as "longer than the cap" -- falling back to the last 365 days rather than
     * silently collapsing to a useless single-day range (see the docblock on
     * {@see report::period_presets()} for why).
     */
    public function test_all_course_preset_caps_a_course_with_no_real_start_date(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['startdate' => 0]);

        $presets = report::period_presets($course, report::MAX_STANDARD_RANGE_DAYS);

        $this->assertArrayHasKey('all', $presets);
        $this->assertTrue($presets['all']['capped']);
        $timezone = \core_date::get_user_timezone_object();
        $today = new \DateTimeImmutable('today', $timezone);
        $this->assertSame(
            $today->modify('-' . (report::MAX_STANDARD_RANGE_DAYS - 1) . ' days')->format('Y-m-d'),
            $presets['all']['from']
        );
    }

    /**
     * The "all" preset, capped or not, always ends today just like the short presets.
     */
    public function test_all_course_preset_always_ends_today(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['startdate' => 0]);

        $presets = report::period_presets($course, report::MAX_STANDARD_RANGE_DAYS);

        $timezone = \core_date::get_user_timezone_object();
        $today = (new \DateTimeImmutable('today', $timezone))->format('Y-m-d');
        $this->assertSame($today, $presets['all']['to']);
    }
}
