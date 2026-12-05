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

use local_datacurso_heatmap\event\report_exported;
use local_datacurso_heatmap\local\population;
use local_datacurso_heatmap\local\snapshot;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/datacurso_heatmap/tests/fixtures/ai_fixtures.php');
require_once($CFG->dirroot . '/local/datacurso_heatmap/tests/fixtures/endpoint_runner.php');

/**
 * The course story download: from the report button (session key) or from a signed link, with
 * the report's own access checks on every download.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\story\request
 */
final class request_test extends \advanced_testcase {
    use \local_datacurso_heatmap\ai_fixtures;
    use \local_datacurso_heatmap\endpoint_runner;

    protected function setUp(): void {
        parent::setUp();
        snapshot::reset_request_state();
    }

    protected function tearDown(): void {
        snapshot::reset_request_state();
        population::reset_cache();
        parent::tearDown();
    }

    /**
     * The demo course with the snapshot layer off and the teacher logged in.
     *
     * @return array {@see ai_fixtures::ai_course()}.
     */
    private function course(): array {
        $data = $this->ai_course(6);
        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');
        $this->setUser($data['teacher']);
        return $data;
    }

    /**
     * The period of the last ten days.
     *
     * @return int[] [start, end].
     */
    private function period(): array {
        $end = usergetmidnight(time()) + DAYSECS;
        return [$end - 10 * DAYSECS, $end];
    }

    public function test_a_pdf_download_is_a_real_file_and_logs_the_story_export(): void {
        $data = $this->course();
        [$start, $end] = $this->period();

        $sink = $this->redirectEvents();
        $result = request::handle($data['course'], $start, $end, 0, 'pdf');
        $events = array_values(array_filter($sink->get_events(), fn($event) => $event instanceof report_exported));
        $sink->close();

        $this->assertStringStartsWith('%PDF', file_get_contents($result['path']));
        $this->assertSame('application/pdf', $result['mimetype']);
        $this->assertMatchesRegularExpression(
            '/^heatmap-.+-story-\d{4}-\d{2}-\d{2}_\d{4}-\d{2}-\d{2}-\d{8}-\d{4}\.pdf$/',
            $result['filename']
        );
        $this->assertCount(1, $events);
        $this->assertSame(['tab' => 'story', 'format' => 'pdf'], $events[0]->other);
        $this->assertSame((int) $data['course']->id, (int) $events[0]->courseid);
    }

    public function test_an_excel_download_is_a_real_workbook(): void {
        $data = $this->course();
        [$start, $end] = $this->period();

        $result = request::handle($data['course'], $start, $end, 0, 'xlsx');

        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $result['mimetype']);
        $this->assertStringStartsWith('PK', file_get_contents($result['path']));
        $this->assertStringEndsWith('.xlsx', $result['filename']);
    }

    public function test_without_the_report_capability_the_download_is_refused(): void {
        $data = $this->course();
        $this->setUser($data['students'][0]);
        [$start, $end] = $this->period();

        $this->expectException(\required_capability_exception::class);
        request::handle($data['course'], $start, $end, 0, 'pdf');
    }

    public function test_a_foreign_group_returns_to_the_report_with_a_notice(): void {
        $data = $this->course();
        $course = $data['course'];
        $course->groupmode = SEPARATEGROUPS;
        $course->groupmodeforce = 1;
        update_course($course);
        $other = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        $this->setUser($teacher);
        [$start, $end] = $this->period();

        $result = request::handle(get_course($course->id), $start, $end, (int) $other->id, 'pdf');

        $this->assertSame(get_string('export:nogroupaccess', 'local_datacurso_heatmap'), $result['message']);
        $this->assertStringContainsString('/local/datacurso_heatmap/view.php', $result['redirect']->out(false));
    }

    public function test_unprepared_data_returns_to_the_report_saying_it_is_pending(): void {
        $data = $this->course();
        set_config('snapshotsenabled', 1, 'local_datacurso_heatmap');
        [$start, $end] = $this->period();

        $result = request::handle($data['course'], $start, $end, 0, 'pdf');

        $this->assertSame(get_string('export:pending', 'local_datacurso_heatmap'), $result['message']);
        $this->assertSame(\core\output\notification::NOTIFY_INFO, $result['level']);
        $this->assertFalse(snapshot::serveonly(), 'serve-only never leaks into the rest of the request');
    }

    /**
     * The plain link parameters of the last ten days.
     *
     * @return string[] [from, to] as YYYY-MM-DD.
     */
    private function dates(): array {
        return [userdate(time() - 9 * DAYSECS, '%Y-%m-%d', 99, false), userdate(time(), '%Y-%m-%d', 99, false)];
    }

    public function test_a_plain_link_gives_a_real_pdf_for_the_requested_dates(): void {
        $data = $this->course();
        [$from, $to] = $this->dates();

        $result = request::from_link($data['course'], $from, $to, 0, 'pdf');

        $this->assertStringStartsWith('%PDF', file_get_contents($result['path']));
        $this->assertSame('application/pdf', $result['mimetype']);
        $this->assertStringContainsString('-story-' . $from . '_' . $to . '-', $result['filename']);
    }

    public function test_a_plain_link_gives_a_real_workbook_for_the_requested_dates(): void {
        $data = $this->course();
        [$from, $to] = $this->dates();

        $result = request::from_link($data['course'], $from, $to, 0, 'xlsx');

        $this->assertStringStartsWith('PK', file_get_contents($result['path']));
        $this->assertStringEndsWith('.xlsx', $result['filename']);
        $this->assertStringContainsString('-story-' . $from . '_' . $to . '-', $result['filename']);
    }

    public function test_editing_the_format_of_a_valid_link_gives_the_other_file(): void {
        $data = $this->course();
        [$from, $to] = $this->dates();
        $url = link::create((int) $data['course']->id, $from, $to, 0, 'pdf');
        $edited = new \moodle_url($url, ['format' => 'xlsx']);

        $pdf = request::from_link($data['course'], $url->get_param('from'), $url->get_param('to'), 0, $url->get_param('format'));
        $xlsx = request::from_link(
            $data['course'],
            $edited->get_param('from'),
            $edited->get_param('to'),
            0,
            $edited->get_param('format')
        );

        $this->assertStringStartsWith('%PDF', file_get_contents($pdf['path']));
        $this->assertStringStartsWith('PK', file_get_contents($xlsx['path']));
    }

    public function test_a_plain_link_without_dates_uses_the_map_default_period(): void {
        $data = $this->course();

        $result = request::from_link($data['course'], '', '', 0, 'pdf');

        $this->assertArrayHasKey('path', $result);
        $this->assertStringStartsWith('%PDF', file_get_contents($result['path']));
    }

    public function test_a_plain_link_with_only_the_first_day_runs_until_today(): void {
        $data = $this->course();
        [$from, $to] = $this->dates();

        $result = request::from_link($data['course'], $from, '', 0, 'xlsx');

        $this->assertStringContainsString('-story-' . $from . '_' . $to . '-', $result['filename']);
    }

    public function test_a_plain_link_is_refused_to_a_student(): void {
        $data = $this->course();
        $this->setUser($data['students'][0]);
        [$from, $to] = $this->dates();

        $this->expectException(\required_capability_exception::class);
        request::from_link($data['course'], $from, $to, 0, 'pdf');
    }

    public function test_a_plain_link_is_refused_to_the_teacher_of_another_course(): void {
        $data = $this->course();
        $other = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($other, 'editingteacher');
        $this->setUser($teacher);
        [$from, $to] = $this->dates();

        $this->expectException(\required_capability_exception::class);
        request::from_link($data['course'], $from, $to, 0, 'pdf');
    }

    public function test_a_plain_link_rechecks_the_capability(): void {
        $data = $this->course();
        [$from, $to] = $this->dates();
        $role = $this->getDataGenerator()->create_role();
        $context = \context_course::instance($data['course']->id);
        assign_capability('local/datacurso_heatmap:viewreport', CAP_PROHIBIT, $role, $context);
        role_assign($role, $data['teacher']->id, $context);

        $this->expectException(\required_capability_exception::class);
        request::from_link($data['course'], $from, $to, 0, 'pdf');
    }

    public function test_a_plain_link_to_a_group_outside_the_users_groups_returns_to_the_report(): void {
        $data = $this->course();
        $course = $data['course'];
        $course->groupmode = SEPARATEGROUPS;
        $course->groupmodeforce = 1;
        update_course($course);
        $other = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        $this->setUser($teacher);
        [$from, $to] = $this->dates();

        $result = request::from_link(get_course($course->id), $from, $to, (int) $other->id, 'pdf');

        $this->assertSame(get_string('export:nogroupaccess', 'local_datacurso_heatmap'), $result['message']);
        $this->assertStringContainsString('/local/datacurso_heatmap/view.php', $result['redirect']->out(false));
    }

    public function test_a_plain_link_to_a_group_of_another_course_returns_to_the_report(): void {
        $data = $this->course();
        $foreign = $this->getDataGenerator()->create_group(['courseid' => $this->getDataGenerator()->create_course()->id]);
        [$from, $to] = $this->dates();

        $result = request::from_link($data['course'], $from, $to, (int) $foreign->id, 'pdf');

        $this->assertSame(get_string('export:nogroupaccess', 'local_datacurso_heatmap'), $result['message']);
    }

    /**
     * Links the report would never have produced.
     *
     * @return array
     */
    public static function invalid_link_provider(): array {
        return [
            'reversed dates' => ['2026-11-30', '2026-11-01', 'pdf', 'invaliddates'],
            'range longer than the map allows' => ['2025-01-01', '2026-11-30', 'pdf', 'invaliddates'],
            'malformed from' => ['01/11/2026', '2026-11-30', 'pdf', 'invaliddates'],
            'impossible date' => ['2026-02-31', '2026-03-05', 'pdf', 'invaliddates'],
            'malformed to' => ['2026-11-01', 'tomorrow', 'xlsx', 'invaliddates'],
            'unknown format' => ['2026-11-01', '2026-11-30', 'docx', 'invalidrequest'],
            'empty format' => ['2026-11-01', '2026-11-30', '', 'invalidrequest'],
        ];
    }

    /**
     * An invalid plain link goes back to the report with a notice and nothing is exported.
     *
     * @dataProvider invalid_link_provider
     * @param string $from From.
     * @param string $to To.
     * @param string $format Format.
     * @param string $notice Language string of the notice.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalid_link_provider')]
    public function test_an_invalid_plain_link_returns_to_the_report_with_a_notice(
        string $from,
        string $to,
        string $format,
        string $notice
    ): void {
        $data = $this->course();

        $result = request::from_link($data['course'], $from, $to, 0, $format);

        $this->assertArrayNotHasKey('path', $result);
        $this->assertSame(get_string($notice, 'local_datacurso_heatmap'), $result['message']);
        $this->assertSame(\core\output\notification::NOTIFY_ERROR, $result['level']);
        $this->assertStringContainsString('/local/datacurso_heatmap/view.php', $result['redirect']->out(false));
    }

    public function test_the_form_uses_the_dates_applied_on_the_map(): void {
        $data = $this->course();
        $from = userdate(time() - 5 * DAYSECS, '%Y-%m-%d', 99, false);
        $to = userdate(time(), '%Y-%m-%d', 99, false);
        $_POST = ['mapfrom' => $from, 'mapto' => $to];

        try {
            $result = request::from_form($data['course'], 'pdf');
        } finally {
            $_POST = [];
        }

        $this->assertStringContainsString('-story-' . $from . '_' . $to . '-', $result['filename']);
    }

    public function test_a_request_with_submitted_form_data_is_a_form_download(): void {
        $_POST = ['sesskey' => 'abc', 'format' => 'pdf'];

        try {
            $this->assertTrue(request::is_form_submission());
        } finally {
            $_POST = [];
        }
    }

    public function test_a_request_without_submitted_form_data_is_a_link_download(): void {
        $_POST = [];
        $_GET = ['courseid' => 2, 'format' => 'pdf'];

        try {
            $this->assertFalse(request::is_form_submission());
        } finally {
            $_GET = [];
        }
    }

    public function test_story_php_refuses_a_post_without_the_session_key(): void {
        $data = $this->course();

        $this->expectExceptionMessage(get_string('missingparam', 'error', 'sesskey'));
        $this->run_endpoint('story.php', ['courseid' => $data['course']->id, 'format' => 'pdf'], 'POST', false);
    }

    public function test_story_php_sends_an_unknown_or_missing_format_back_to_the_report(): void {
        $data = $this->course();

        foreach ([['format' => 'docx'], []] as $params) {
            try {
                $this->run_endpoint('story.php', ['courseid' => $data['course']->id] + $params);
                $this->fail('An unknown format returns to the report');
            } catch (\moodle_exception $exception) {
                $this->assertSame('redirecterrordetected', $exception->errorcode);
            }
        }
    }

    public function test_the_form_with_an_unknown_format_returns_to_the_report(): void {
        $data = $this->course();

        $result = request::from_form($data['course'], 'docx');

        $this->assertSame(get_string('invalidrequest', 'local_datacurso_heatmap'), $result['message']);
        $this->assertSame(\core\output\notification::NOTIFY_ERROR, $result['level']);
    }

    public function test_story_php_sends_a_student_link_back_with_a_refusal(): void {
        $data = $this->course();
        $this->setUser($data['students'][0]);
        [$from, $to] = $this->dates();

        $this->expectException(\required_capability_exception::class);
        $this->run_endpoint('story.php', ['courseid' => $data['course']->id, 'from' => $from, 'to' => $to], 'GET', false);
    }

    public function test_story_php_sends_an_invalid_link_back_to_the_report(): void {
        $data = $this->course();

        $this->expectExceptionMessage(get_string('redirecterrordetected', 'error'));
        $this->run_endpoint(
            'story.php',
            ['courseid' => $data['course']->id, 'from' => '2026-11-30', 'to' => '2026-11-01', 'format' => 'pdf'],
            'GET',
            false
        );
    }

    public function test_story_php_with_a_pending_confirmed_link_redirects_to_the_report(): void {
        $data = $this->course();
        set_config('snapshotsenabled', 1, 'local_datacurso_heatmap');
        [$from, $to] = $this->dates();

        try {
            $this->run_endpoint(
                'story.php',
                ['courseid' => $data['course']->id, 'from' => $from, 'to' => $to, 'format' => 'pdf', 'linkconfirm' => 1],
                'POST'
            );
            $this->fail('A pending story redirects');
        } catch (\moodle_exception $exception) {
            $this->assertSame('redirecterrordetected', $exception->errorcode);
        }
    }

    public function test_a_link_opened_with_get_only_shows_a_confirmation_and_exports_nothing(): void {
        $data = $this->course();
        [$from, $to] = $this->dates();
        $sink = $this->redirectEvents();

        $response = $this->run_endpoint(
            'story.php',
            ['courseid' => $data['course']->id, 'from' => $from, 'to' => $to, 'format' => 'pdf'],
            'GET',
            false
        );

        $this->assertCount(0, array_filter(
            $sink->get_events(),
            fn($event) => $event instanceof report_exported
        ));
        $raw = $response['raw'];
        $this->assertMatchesRegularExpression(
            '~<form[^>]*method="post"[^>]*action="[^"]*/local/datacurso_heatmap/story\.php"~',
            $raw
        );
        $fields = [
            'courseid' => $data['course']->id, 'from' => $from, 'to' => $to, 'format' => 'pdf',
            'sesskey' => sesskey(), 'linkconfirm' => 1,
        ];
        foreach ($fields as $name => $value) {
            $this->assertMatchesRegularExpression('~<input[^>]*name="' . $name . '"[^>]*value="' . $value . '"~', $raw, $name);
        }
        $this->assertStringContainsString($data['course']->fullname, $raw);
    }

    public function test_the_confirmation_of_an_invalid_link_returns_to_the_report(): void {
        $data = $this->course();

        $result = request::preview($data['course'], '2026-11-30', '2026-11-01', 0, 'pdf');

        $this->assertSame(get_string('invaliddates', 'local_datacurso_heatmap'), $result['message']);
        $this->assertArrayHasKey('redirect', $result);
    }

    public function test_the_confirmation_is_refused_without_the_report_capability(): void {
        $data = $this->course();
        $this->setUser($data['students'][0]);
        [$from, $to] = $this->dates();

        $this->expectException(\required_capability_exception::class);
        request::preview($data['course'], $from, $to, 0, 'pdf');
    }

    public function test_only_a_post_with_the_confirmation_marker_is_a_confirmed_link(): void {
        $_POST = ['courseid' => 2, 'linkconfirm' => 1];
        $_GET = [];
        try {
            $this->assertTrue(request::is_confirmed_link());
            $_POST = ['courseid' => 2, 'mapfrom' => '2026-11-01'];
            $this->assertFalse(request::is_confirmed_link());
            $_POST = [];
            $_GET = ['courseid' => 2, 'linkconfirm' => 1];
            $this->assertFalse(request::is_confirmed_link());
        } finally {
            $_GET = [];
            $_POST = [];
        }
    }
}
