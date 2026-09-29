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
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle. If not, see <http://www.gnu.org/licenses/>.

namespace local_datacurso_heatmap\local;

defined('MOODLE_INTERNAL') || die();

/**
 * {@see snapshot::status()}: the logic backing ajax/snapshot_status.php (design: "The logic lives
 * in snapshot::status() for testability" -- the ajax script itself is a thin
 * param-validate/capability-check/dispatch wrapper, exercised by
 * {@see \local_datacurso_heatmap\local\report_test} conventions for `group_filter()` denial and by
 * `plugin-qa` review of the endpoint's sesskey/capability/PARAM_* checks (A25).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\snapshot::status
 */
final class snapshot_status_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        snapshot::reset_request_state();
        course_revision::reset_cache();
    }

    /** ready=true only once every requested key has a matching, fresh, just-built row. */
    public function test_ready_true_only_when_every_key_is_fresh_and_recent(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $timezone = new \DateTimeZone('UTC');
        $since = time();
        snapshot_builder::build_course($course, $timezone);

        $result = snapshot::status($course->id, 0, ['matrix:last30'], $since - 60, $timezone, 'en');

        $this->assertTrue($result['ready']);
        $this->assertSame(0, $result['retryafter']);
    }

    /** A row built BEFORE the poll's own `since` is not "ready" yet, even though it is fresh. */
    public function test_ready_false_when_row_predates_since(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $timezone = new \DateTimeZone('UTC');
        snapshot_builder::build_course($course, $timezone);

        $result = snapshot::status($course->id, 0, ['matrix:last30'], time() + 3600, $timezone, 'en');

        $this->assertFalse($result['ready']);
        $this->assertSame(5, $result['retryafter']);
    }

    /** A missing row (never built) is not ready. */
    public function test_ready_false_when_row_missing(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();

        $result = snapshot::status($course->id, 0, ['matrix:last90'], time() - 60, new \DateTimeZone('UTC'), 'en');

        $this->assertFalse($result['ready']);
    }

    /** Several keys: ready only when ALL of them are; one missing key keeps the poll going. */
    public function test_ready_requires_every_key(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $timezone = new \DateTimeZone('UTC');
        $since = time() - 60;
        snapshot_builder::build_course($course, $timezone);

        $all = snapshot::status($course->id, 0, ['matrix:last30', 'findings:last30', 'cohortmeta:-'], $since, $timezone, 'en');
        $partial = snapshot::status($course->id, 0, ['matrix:last30', 'matrix:last90'], $since, $timezone, 'en');

        $this->assertSame(['success' => true, 'ready' => true, 'retryafter' => 0], $all);
        $this->assertSame(['success' => true, 'ready' => false, 'retryafter' => 5], $partial);
    }

    /** A datarev bump after the build makes the row not-ready again (it is stale now). */
    public function test_ready_false_after_datarev_bump(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $timezone = new \DateTimeZone('UTC');
        snapshot_builder::build_course($course, $timezone);
        course_revision::bump([$course->id]);

        $result = snapshot::status($course->id, 0, ['matrix:last30'], time() - 60, $timezone, 'en');

        $this->assertFalse($result['ready']);
    }

    /** With the snapshot layer unavailable, status() degrades to "always ready" (never hangs polling). */
    public function test_unavailable_layer_reports_ready(): void {
        $this->resetAfterTest();
        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');
        snapshot::reset_request_state();
        $course = $this->getDataGenerator()->create_course();

        $result = snapshot::status($course->id, 0, ['matrix:last30'], time(), new \DateTimeZone('UTC'), 'en');

        $this->assertTrue($result['ready']);
    }
}
