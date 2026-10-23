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

use local_datacurso_heatmap\local\population;
use local_datacurso_heatmap\local\report;
use local_datacurso_heatmap\local\snapshot;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/endpoint_runner.php');

/**
 * Executes the real page scripts (view.php, export.php, institutional.php,
 * institutional_export.php) up to their response: access checks, rendering and redirects.
 *
 * Moodle turns a redirect() inside a CLI run into a 'redirecterrordetected' exception, which is
 * how the tests see that a download answered with a redirect and a notice instead of a file.
 * The file download itself ends in send_file()'s die() and is covered by the exporter tests.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\export\request
 * @covers \local_datacurso_heatmap\local\export\institutional_exporter
 * @covers \local_datacurso_heatmap\output\report_page
 * @covers \local_datacurso_heatmap\output\institutional_page
 */
final class pages_test extends \advanced_testcase {
    use endpoint_runner;

    /** @var \stdClass Course fixture. */
    private \stdClass $course;

    /** @var \stdClass Editing teacher (viewreport). */
    private \stdClass $teacher;

    /** @var \stdClass Enrolled student. */
    private \stdClass $student;

    /**
     * Course with one activity, an editing teacher and one student.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        population::reset_cache();
        report::reset_request_cache();
        snapshot::reset_request_state();

        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course(['fullname' => 'Heatmap page course']);
        $generator->create_module('page', ['course' => $this->course->id]);
        $this->teacher = $generator->create_user();
        $generator->enrol_user($this->teacher->id, $this->course->id, 'editingteacher');
        $this->student = $generator->create_user();
        $generator->enrol_user($this->student->id, $this->course->id, 'student');
    }

    /**
     * Restore the request method other tests may rely on.
     */
    protected function tearDown(): void {
        unset($_SERVER['REQUEST_METHOD']);
        snapshot::reset_request_state();
        parent::tearDown();
    }

    /**
     * The report page renders for a teacher, with the course name and the report shell.
     */
    public function test_view_renders_report_for_teacher(): void {
        $this->setUser($this->teacher);

        $response = $this->run_endpoint('view.php', ['courseid' => $this->course->id], 'GET', false);

        $this->assertStringContainsString('Heatmap page course', $response['raw']);
        $this->assertStringContainsString('local-datacurso-heatmap', $response['raw']);
    }

    /**
     * A student cannot open the report page.
     */
    public function test_view_denied_for_student(): void {
        $this->setUser($this->student);

        $this->expectException(\required_capability_exception::class);
        $this->run_endpoint('view.php', ['courseid' => $this->course->id], 'GET', false);
    }

    /**
     * An unknown tab is rejected before anything is read.
     */
    public function test_export_rejects_unknown_tab(): void {
        $this->setUser($this->teacher);

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('invalidrequest', 'local_datacurso_heatmap'));
        $this->run_endpoint('export.php', [
            'courseid' => $this->course->id,
            'tab' => 'nosuchtab',
            'format' => 'xlsx',
        ], 'GET', false);
    }

    /**
     * An unknown file format is rejected before anything is read.
     */
    public function test_export_rejects_unknown_format(): void {
        $this->setUser($this->teacher);

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('invalidrequest', 'local_datacurso_heatmap'));
        $this->run_endpoint('export.php', [
            'courseid' => $this->course->id,
            'tab' => 'map',
            'format' => 'csv',
        ], 'GET', false);
    }

    /**
     * A student cannot download the report.
     */
    public function test_export_denied_for_student(): void {
        $this->setUser($this->student);

        $this->expectException(\required_capability_exception::class);
        $this->run_endpoint('export.php', [
            'courseid' => $this->course->id,
            'tab' => 'map',
            'format' => 'xlsx',
        ]);
    }

    /**
     * A download with a forged session key is refused: it builds data and logs an event.
     */
    public function test_export_requires_sesskey(): void {
        $this->setUser($this->teacher);

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('invalidsesskey', 'error'));
        $this->run_endpoint('export.php', [
            'courseid' => $this->course->id,
            'tab' => 'map',
            'format' => 'xlsx',
            'sesskey' => 'forged',
        ], 'GET', false);
    }

    /**
     * The report's download buttons post to an export URL that carries the session key.
     */
    public function test_view_export_buttons_post_with_sesskey(): void {
        $this->setUser($this->teacher);

        $response = $this->run_endpoint('view.php', ['courseid' => $this->course->id], 'GET', false);

        $this->assertMatchesRegularExpression(
            '~formaction="[^"]*/local/datacurso_heatmap/export\.php\?[^"]*sesskey=' . sesskey() . '[^"]*" formmethod="post"~',
            $response['raw']
        );
        $this->assertStringNotContainsString('formmethod="get"', $response['raw']);
    }

    /**
     * An institutional download with a forged session key is refused.
     */
    public function test_institutional_export_requires_sesskey(): void {
        $this->setAdminUser();

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('invalidsesskey', 'error'));
        $this->run_endpoint('institutional_export.php', ['format' => 'xlsx', 'sesskey' => 'forged'], 'GET', false);
    }

    /**
     * The institutional download buttons post to an export URL that carries the session key.
     */
    public function test_institutional_export_buttons_post_with_sesskey(): void {
        $this->setAdminUser();

        $response = $this->run_endpoint('institutional.php', [], 'GET', false);

        $this->assertMatchesRegularExpression(
            '~formaction="[^"]*/local/datacurso_heatmap/institutional_export\.php\?sesskey=' . sesskey() . '" formmethod="post"~',
            $response['raw']
        );
    }

    /**
     * The institutional view renders for an administrator.
     */
    public function test_institutional_renders_for_admin(): void {
        $this->setAdminUser();

        $response = $this->run_endpoint('institutional.php', [], 'GET', false);

        $this->assertStringContainsString(get_string('inst:title', 'local_datacurso_heatmap'), $response['raw']);
    }

    /**
     * A teacher without the institutional capability cannot open the institutional view.
     */
    public function test_institutional_denied_for_teacher(): void {
        $this->setUser($this->teacher);

        $this->expectException(\required_capability_exception::class);
        $this->run_endpoint('institutional.php', [], 'GET', false);
    }

    /**
     * A teacher without the institutional capability cannot download the institutional report.
     */
    public function test_institutional_export_denied_for_teacher(): void {
        $this->setUser($this->teacher);

        $this->expectException(\required_capability_exception::class);
        $this->run_endpoint('institutional_export.php', ['format' => 'xlsx']);
    }

    /**
     * An unknown institutional file format is rejected.
     */
    public function test_institutional_export_rejects_unknown_format(): void {
        $this->setAdminUser();

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('invalidrequest', 'local_datacurso_heatmap'));
        $this->run_endpoint('institutional_export.php', ['format' => 'csv'], 'GET', false);
    }
}
