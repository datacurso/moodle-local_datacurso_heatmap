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

namespace local_datacurso_heatmap\local\export;

use local_datacurso_heatmap\event\report_exported;
use local_datacurso_heatmap\local\snapshot;

/**
 * {@see request::handle()} mirrors the page's own security exactly (spec: "Security matches the
 * page exactly") and never computes inline on a download.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\export\request
 */
final class export_request_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        snapshot::reset_request_state();
    }

    /**
     * Denied without capability.
     *
     * Case: MDL-INT-031.
     * Case: MDL-INT-038.
     */
    public function test_denied_without_capability(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $this->setUser($student);

        $this->expectException(\required_capability_exception::class);
        request::handle($course, 'map', 'xlsx');
    }

    /**
     * Denied for foreign group redirects with notice.
     *
     * Case: MDL-INT-022.
     */
    public function test_denied_for_foreign_group_redirects_with_notice(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['groupmode' => SEPARATEGROUPS, 'forcegroupmode' => 1]);
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'teacher');
        $this->setUser($teacher);

        $result = request::handle($course, 'map', 'xlsx');

        $this->assertArrayHasKey('redirect', $result, 'a teacher with no group must be redirected, not shown whole-course data');
        $this->assertSame(get_string('export:nogroupaccess', 'local_datacurso_heatmap'), $result['message']);
        $this->assertSame(\core\output\notification::NOTIFY_WARNING, $result['level']);
    }

    /**
     * Successful xlsx export produces a real file and fires the event.
     *
     * Case: MDL-INT-031.
     * Case: MDL-E2E-009.
     */
    public function test_successful_xlsx_export_produces_a_real_file_and_fires_the_event(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        // Kill switch: a brand-new course has no snapshot row yet, and serve-only mode would
        // otherwise always queue an adhoc build and redirect pending on the very first export.
        // This test asserts the SYNCHRONOUS, inline-compute path (design's own "Else" branch);
        // {@see \local_datacurso_heatmap\local\snapshot_serveonly_test} covers the pending path.
        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');

        $sink = $this->redirectEvents();
        $result = request::handle($course, 'map', 'xlsx');
        $events = $sink->get_events();
        $sink->close();

        $this->assertArrayHasKey('path', $result);
        $this->assertFileExists($result['path']);
        $this->assertStringEndsWith('.xlsx', $result['filename']);
        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $result['mimetype']);
        $this->assertStringContainsString('heatmap-', $result['filename']);
        $this->assertStringContainsString('-map-', $result['filename']);

        $reportevents = array_values(array_filter($events, fn($event) => $event instanceof report_exported));
        $this->assertCount(1, $reportevents);
        $this->assertSame('map', $reportevents[0]->other['tab']);
        $this->assertSame('xlsx', $reportevents[0]->other['format']);
        $this->assertSame((int) $course->id, (int) $reportevents[0]->courseid);
    }

    /**
     * Successful pdf export produces a real pdf file.
     *
     * Case: MDL-INT-031.
     * Case: MDL-E2E-009.
     */
    public function test_successful_pdf_export_produces_a_real_pdf_file(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');

        $result = request::handle($course, 'calendar', 'pdf');

        $this->assertArrayHasKey('path', $result);
        $this->assertFileExists($result['path']);
        $this->assertStringEndsWith('.pdf', $result['filename']);
        $this->assertSame('application/pdf', $result['mimetype']);
        $bytes = file_get_contents($result['path']);
        $this->assertStringStartsWith('%PDF', $bytes);
    }

    /**
     * Filename carries the compare range only for the compare tab.
     *
     * Case: MDL-INT-031.
     */
    public function test_filename_carries_the_compare_range_only_for_the_compare_tab(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');

        $mapresult = request::handle($course, 'map', 'xlsx');
        $this->assertStringNotContainsString('-vs-', $mapresult['filename']);

        $compareresult = request::handle($course, 'compare', 'xlsx');
        $this->assertStringContainsString('-vs-', $compareresult['filename']);
    }

    /**
     * When the view is still being prepared the download goes back to the report with "This view
     * is still being prepared. Try downloading it again in a moment.".
     *
     * Case: MDL-INT-031.
     */
    public function test_download_of_a_view_still_being_prepared_returns_to_the_report(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        // Enough students to reach the minimum group size: a smaller population is computed on the
        // spot (it is always suppressed), so only a course above the floor has a view to prepare.
        for ($i = 0; $i < \local_datacurso_heatmap\local\config::min_cohort_size(); $i++) {
            $this->getDataGenerator()->enrol_user($this->getDataGenerator()->create_user()->id, $course->id, 'student');
        }
        \local_datacurso_heatmap\local\population::reset_cache();

        $result = request::handle($course, 'map', 'xlsx');

        $this->assertArrayHasKey('redirect', $result);
        $this->assertSame(get_string('export:pending', 'local_datacurso_heatmap'), $result['message']);
        $this->assertStringContainsString('/local/datacurso_heatmap/view.php', $result['redirect']->out(false));
    }

    /**
     * The file name carries a zero-padded date and time (day 1 to 9 included), like the story's.
     */
    public function test_filename_timestamp_is_zero_padded(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->setAdminUser();
        $method = new \ReflectionMethod(request::class, 'filename');
        $method->setAccessible(true);
        $state = \local_datacurso_heatmap\local\view_state::from_array($course, []);
        $time = make_timestamp(2026, 12, 5, 0, 21, 0, 99, false);

        $filename = $method->invoke(null, $course, $state, 'map', 'xlsx', $time);

        $this->assertStringEndsWith('-20261205-0021.xlsx', $filename);
    }
}
