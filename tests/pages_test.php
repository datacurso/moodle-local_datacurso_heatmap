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
     *
     * Case: MDL-INT-018.
     */
    public function test_view_renders_report_for_teacher(): void {
        $this->setUser($this->teacher);

        $response = $this->run_endpoint('view.php', ['courseid' => $this->course->id], 'GET', false);

        $this->assertStringContainsString('Heatmap page course', $response['raw']);
        $this->assertStringContainsString('local-datacurso-heatmap', $response['raw']);
    }

    /**
     * A student cannot open the report page.
     *
     * Case: MDL-INT-018.
     * Case: MDL-INT-038.
     */
    public function test_view_denied_for_student(): void {
        $this->setUser($this->student);

        $this->expectException(\required_capability_exception::class);
        $this->run_endpoint('view.php', ['courseid' => $this->course->id], 'GET', false);
    }

    /**
     * An unknown tab is rejected before anything is read.
     *
     * Case: MDL-INT-031.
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
     *
     * Case: MDL-INT-031.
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
     *
     * Case: MDL-INT-031.
     * Case: MDL-INT-038.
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
     *
     * Case: MDL-INT-031.
     * Case: MDL-E2E-009.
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
     *
     * Case: MDL-INT-031.
     * Case: MDL-UNIT-035.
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
     *
     * Case: MDL-INT-034.
     */
    public function test_institutional_export_requires_sesskey(): void {
        $this->setAdminUser();

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('invalidsesskey', 'error'));
        $this->run_endpoint('institutional_export.php', ['format' => 'xlsx', 'sesskey' => 'forged'], 'GET', false);
    }

    /**
     * The institutional download buttons post to an export URL that carries the session key.
     *
     * Case: MDL-INT-034.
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
     *
     * Case: MDL-INT-033.
     */
    public function test_institutional_renders_for_admin(): void {
        $this->setAdminUser();

        $response = $this->run_endpoint('institutional.php', [], 'GET', false);

        $this->assertStringContainsString(get_string('inst:title', 'local_datacurso_heatmap'), $response['raw']);
    }

    /**
     * A teacher without the institutional capability cannot open the institutional view.
     *
     * Case: MDL-INT-033.
     * Case: MDL-E2E-010.
     */
    public function test_institutional_denied_for_teacher(): void {
        $this->setUser($this->teacher);

        $this->expectException(\required_capability_exception::class);
        $this->run_endpoint('institutional.php', [], 'GET', false);
    }

    /**
     * A teacher without the institutional capability cannot download the institutional report.
     *
     * Case: MDL-INT-034.
     */
    public function test_institutional_export_denied_for_teacher(): void {
        $this->setUser($this->teacher);

        $this->expectException(\required_capability_exception::class);
        $this->run_endpoint('institutional_export.php', ['format' => 'xlsx']);
    }

    /**
     * An unknown institutional file format is rejected.
     *
     * Case: MDL-INT-034.
     */
    public function test_institutional_export_rejects_unknown_format(): void {
        $this->setAdminUser();

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('invalidrequest', 'local_datacurso_heatmap'));
        $this->run_endpoint('institutional_export.php', ['format' => 'csv'], 'GET', false);
    }

    /**
     * The report has the four tabs: course map, activity per hour, before / after and findings.
     *
     * Case: MDL-INT-018.
     */
    public function test_view_shows_the_four_report_tabs(): void {
        $this->setUser($this->teacher);

        $response = $this->run_endpoint('view.php', ['courseid' => $this->course->id], 'GET', false);

        foreach (['tab:map', 'tab:calendar', 'tab:compare', 'tab:findings'] as $key) {
            $this->assertStringContainsString(s(get_string($key, 'local_datacurso_heatmap')), $response['raw'], $key);
        }
    }

    /**
     * With the standard log disabled the report warns that the reach is not being recorded.
     *
     * Case: MDL-INT-018.
     */
    public function test_view_warns_when_the_standard_log_is_disabled(): void {
        set_config('enabled_stores', '', 'tool_log');
        $this->setUser($this->teacher);

        $response = $this->run_endpoint('view.php', ['courseid' => $this->course->id], 'GET', false);

        $this->assertStringContainsString(
            s(get_string('health:warning:nologstore', 'local_datacurso_heatmap')),
            $response['raw']
        );
    }

    /**
     * The direct link to the data health tab sends an administrator to it and refuses anyone else.
     *
     * Case: MDL-INT-036.
     * Case: MDL-INT-038.
     */
    public function test_health_link_is_only_for_site_administrators(): void {
        $this->setUser($this->teacher);
        try {
            $this->run_endpoint('health.php', [], 'GET', false);
            $this->fail('A teacher must not open the data health tab.');
        } catch (\required_capability_exception $exception) {
            $this->assertSame('nopermissions', $exception->errorcode);
        }

        $this->setAdminUser();
        try {
            $this->run_endpoint('health.php', [], 'GET', false);
            $this->fail('The administrator must be redirected to the data health tab.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('redirecterrordetected', $exception->errorcode);
        }
    }

    /**
     * The template documents can only be opened by a site administrator.
     *
     * Case: MDL-INT-043.
     * Case: MDL-INT-038.
     */
    public function test_template_documents_are_only_for_site_administrators(): void {
        $this->setUser($this->teacher);

        $this->expectException(\required_capability_exception::class);
        $this->run_endpoint('docs.php', ['doc' => 'dpia-template'], 'GET', false);
    }

    /**
     * The side column of the report has the AI analysis card with its explanation and button,
     * the data age, "Refresh now", the download card, the metric legend and the number of
     * contributing students.
     *
     * Case: MDL-INT-054.
     */
    public function test_report_side_column_has_every_documented_piece(): void {
        $this->setUser($this->teacher);

        $raw = $this->run_endpoint('view.php', ['courseid' => $this->course->id], 'GET', false)['raw'];

        $this->assertStringContainsString('data-region="analysis-section"', $raw);
        $this->assertStringContainsString(s(get_string('analysisheading', 'local_datacurso_heatmap')), $raw);
        // The explanation may hold an apostrophe that each renderer escapes its own way.
        $explain = strtok(get_string('analysisexplain', 'local_datacurso_heatmap'), "'");
        $this->assertStringContainsString($explain, $raw);
        $this->assertStringContainsString(s(get_string('analysisbutton', 'local_datacurso_heatmap')), $raw);
        $this->assertStringContainsString('data-region="freshness"', $raw);
        $this->assertStringContainsString('data-region="refresh-button"', $raw);
        $this->assertStringContainsString('data-region="infobar-download-map"', $raw);
        $this->assertStringContainsString('data-region="sidebar-legend"', $raw);
        $this->assertStringContainsString('local-datacurso-heatmap-maptoolbar-population', $raw);
    }

    /**
     * "Request AI analysis" returns an analysis built from aggregated data without names, and the
     * tabs keep their own metric, grade level and periods.
     *
     * Case: MDL-INT-042.
     */
    public function test_ai_analysis_returns_an_analysis_and_keeps_the_tab_filters(): void {
        $this->markTestSkipped('Pending in 1.0.2: the analysis is not connected to any service: the button only '
            . 'answers that AI analysis is not available yet.');
    }

    /**
     * "Request AI analysis" sends every tab's own filters (metric, grade level, periods, sort), so
     * the reloaded report keeps them; the browser reopens the active tab.
     *
     * Case: MDL-INT-042.
     */
    public function test_ai_analysis_button_keeps_every_tab_filter(): void {
        $this->setUser($this->teacher);
        $today = new \DateTimeImmutable('today', \core_date::get_user_timezone_object());
        $day = fn(int $offset): string => $today->modify($offset . ' days')->format('Y-m-d');
        $filters = [
            'courseid' => $this->course->id, 'metric' => 'tiempo', 'mapcohort' => 'high',
            'mapfrom' => $day(-20), 'mapto' => $day(-2), 'calfrom' => $day(-9), 'calto' => $day(-1),
            'cmpfrom' => $day(-6), 'cmpto' => $day(0), 'cmpcohort' => 'risk', 'comparefrom' => $day(-30),
            'compareto' => $day(-24), 'fndfrom' => $day(-5), 'fndto' => $day(0), 'cmpsort' => 'desc',
        ];

        $raw = $this->run_endpoint('view.php', $filters, 'GET', false)['raw'];

        $this->assertMatchesRegularExpression('/<form[^>]*data-region="analysis-form"/', $raw);
        $form = substr($raw, strpos($raw, 'data-region="analysis-form"'));
        $form = substr($form, 0, strpos($form, '</form>'));
        unset($filters['courseid']);
        foreach ($filters as $name => $value) {
            $this->assertStringContainsString('name="' . $name . '" value="' . $value . '"', $form, $name);
        }

        // Pressing the button reloads the report with the same filters on every tab.
        $raw = $this->run_endpoint('view.php', ['courseid' => $this->course->id, 'analysis' => 1] + $filters)['raw'];
        $form = substr($raw, strpos($raw, 'data-region="analysis-form"'));
        $form = substr($form, 0, strpos($form, '</form>'));
        foreach ($filters as $name => $value) {
            $this->assertStringContainsString('name="' . $name . '" value="' . $value . '"', $form, "after: $name");
        }
    }
}
