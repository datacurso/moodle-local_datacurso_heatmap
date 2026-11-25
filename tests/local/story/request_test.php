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

    public function test_a_signed_link_downloads_its_own_period_group_and_format(): void {
        $data = $this->course();
        [$start, $end] = $this->period();
        $url = link::create((int) $data['teacher']->id, (int) $data['course']->id, $start, $end, 0, 'xlsx');

        $result = request::from_token($data['course'], (string) $url->get_param('token'), (int) $data['teacher']->id);

        $this->assertStringEndsWith('.xlsx', $result['filename']);
        $this->assertStringContainsString('-story-' . userdate($start, '%Y-%m-%d', 99, false), $result['filename']);
    }

    public function test_a_signed_link_for_another_course_is_refused(): void {
        $data = $this->course();
        [$start, $end] = $this->period();
        $other = $this->getDataGenerator()->create_course();
        $url = link::create((int) $data['teacher']->id, (int) $other->id, $start, $end, 0, 'pdf');

        $result = request::from_token($data['course'], (string) $url->get_param('token'), (int) $data['teacher']->id);

        $this->assertSame(get_string('story:link:invalid', 'local_datacurso_heatmap'), $result['message']);
        $this->assertSame(\core\output\notification::NOTIFY_ERROR, $result['level']);
        $this->assertStringContainsString('/local/datacurso_heatmap/view.php', $result['redirect']->out(false));
    }

    public function test_an_expired_or_foreign_link_returns_to_the_report_with_its_reason(): void {
        $data = $this->course();
        [$start, $end] = $this->period();
        $clock = $this->mock_clock_with_frozen(time());
        $mine = link::create((int) $data['teacher']->id, (int) $data['course']->id, $start, $end, 0, 'pdf');
        $foreign = link::create((int) $data['students'][0]->id, (int) $data['course']->id, $start, $end, 0, 'pdf');
        $clock->bump(DAYSECS);

        $expired = request::from_token($data['course'], (string) $mine->get_param('token'), (int) $data['teacher']->id);
        $other = request::from_token($data['course'], (string) $foreign->get_param('token'), (int) $data['teacher']->id);

        $this->assertSame(get_string('story:link:expired', 'local_datacurso_heatmap'), $expired['message']);
        $this->assertSame(get_string('story:link:invalid', 'local_datacurso_heatmap'), $other['message']);
    }

    public function test_a_signed_link_rechecks_the_capability(): void {
        $data = $this->course();
        [$start, $end] = $this->period();
        $url = link::create((int) $data['teacher']->id, (int) $data['course']->id, $start, $end, 0, 'pdf');
        $role = $this->getDataGenerator()->create_role();
        $context = \context_course::instance($data['course']->id);
        assign_capability('local/datacurso_heatmap:viewreport', CAP_PROHIBIT, $role, $context);
        role_assign($role, $data['teacher']->id, $context);

        $this->expectException(\required_capability_exception::class);
        request::from_token($data['course'], (string) $url->get_param('token'), (int) $data['teacher']->id);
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

    public function test_a_signed_link_with_an_inverted_or_huge_period_returns_to_the_report(): void {
        $data = $this->course();
        [$start, $end] = $this->period();
        $teacher = (int) $data['teacher']->id;
        $courseid = (int) $data['course']->id;
        $inverted = link::create($teacher, $courseid, $end, $start, 0, 'pdf');
        $huge = link::create($teacher, $courseid, $end - 400 * DAYSECS, $end, 0, 'pdf');

        foreach ([$inverted, $huge] as $url) {
            $result = request::from_token($data['course'], (string) $url->get_param('token'), $teacher);
            $this->assertSame(get_string('story:link:invalid', 'local_datacurso_heatmap'), $result['message']);
            $this->assertSame(\core\output\notification::NOTIFY_ERROR, $result['level']);
        }
    }

    public function test_story_php_sends_a_foreign_link_back_to_the_report(): void {
        $data = $this->course();
        [$start, $end] = $this->period();
        $url = link::create((int) $data['students'][0]->id, (int) $data['course']->id, $start, $end, 0, 'pdf');

        $this->expectExceptionMessage(get_string('redirecterrordetected', 'error'));
        $this->run_endpoint('story.php', ['courseid' => $data['course']->id, 'token' => $url->get_param('token')], 'GET', false);
    }

    public function test_story_php_sends_an_expired_link_back_to_the_report(): void {
        $data = $this->course();
        [$start, $end] = $this->period();
        $clock = $this->mock_clock_with_frozen(time());
        $url = link::create((int) $data['teacher']->id, (int) $data['course']->id, $start, $end, 0, 'pdf');
        $clock->bump(DAYSECS);

        $this->expectExceptionMessage(get_string('redirecterrordetected', 'error'));
        $this->run_endpoint('story.php', ['courseid' => $data['course']->id, 'token' => $url->get_param('token')], 'GET', false);
    }

    public function test_story_php_with_a_pending_link_redirects_to_the_report(): void {
        $data = $this->course();
        set_config('snapshotsenabled', 1, 'local_datacurso_heatmap');
        [$start, $end] = $this->period();
        $url = link::create((int) $data['teacher']->id, (int) $data['course']->id, $start, $end, 0, 'pdf');

        try {
            $this->run_endpoint(
                'story.php',
                ['courseid' => $data['course']->id, 'token' => $url->get_param('token')],
                'GET',
                false
            );
            $this->fail('A pending story redirects');
        } catch (\moodle_exception $exception) {
            $this->assertSame('redirecterrordetected', $exception->errorcode);
        }
    }
}
