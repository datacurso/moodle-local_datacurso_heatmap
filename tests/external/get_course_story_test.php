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

namespace local_datacurso_heatmap\external;

use core_external\external_api;
use local_datacurso_heatmap\local\population;
use local_datacurso_heatmap\local\snapshot;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/webservice/tests/helpers.php');
require_once($CFG->dirroot . '/local/datacurso_heatmap/tests/fixtures/ai_fixtures.php');

/**
 * The AI assistant's course story tool: a short summary and a plain download link for the
 * current teacher, built from the plugin's fixed templates.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\external\get_course_story
 * @covers \local_datacurso_heatmap\local\ai\story_tool
 */
final class get_course_story_test extends \externallib_advanced_testcase {
    use \local_datacurso_heatmap\ai_fixtures;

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
     * Call the function and clean its answer like the web service layer does.
     *
     * @param int $courseid Course id.
     * @param string $from First day.
     * @param string $to Last day.
     * @param string $format pdf or xlsx.
     * @return array
     */
    private function call(int $courseid, string $from = '', string $to = '', string $format = 'pdf'): array {
        $answer = get_course_story::execute($courseid, $from, $to, 0, $format);
        return external_api::clean_returnvalue(get_course_story::execute_returns(), $answer);
    }

    public function test_the_teacher_gets_a_summary_and_a_link_bound_to_them(): void {
        $fixture = $this->ai_course();
        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');
        $this->setUser($fixture['teacher']);
        $courseid = (int) $fixture['course']->id;
        $from = userdate(time() - 9 * DAYSECS, '%Y-%m-%d', 99, false);
        $to = userdate(time(), '%Y-%m-%d', 99, false);

        $answer = $this->call($courseid, $from, $to, 'xlsx');

        $this->assertFalse($answer['meta']['pending']);
        $this->assertSame($from, $answer['meta']['from']);
        $this->assertSame(6, $answer['summary']['activestudents']);
        $this->assertSame(6, $answer['summary']['population']);
        $this->assertSame(21, $answer['summary']['views']);
        $this->assertSame(840, $answer['summary']['activeseconds']);
        $this->assertSame(['Unit 1 reading', 'Unit 2 video'], $answer['summary']['stars']);
        $this->assertSame(['Unit 3 extra'], $answer['summary']['nudges']);
        $url = new \moodle_url($answer['downloadurl']);
        $this->assertSame((new \moodle_url('/local/datacurso_heatmap/story.php'))->out(false), $url->out_omit_querystring());
        $this->assertSame(
            ['courseid' => (string) $courseid, 'from' => $from, 'to' => $to, 'format' => 'xlsx'],
            $url->params()
        );
        $this->assertArrayNotHasKey('expires', $answer);
        $this->assertStringEndsWith('.xlsx', $answer['filename']);
        $this->assertStringContainsString('-story-' . $from . '_' . $to, $answer['filename']);
        $this->assertStringNotContainsString('sesskey', $answer['downloadurl']);
        $this->assertStringNotContainsString('token', $answer['downloadurl']);
    }

    public function test_the_link_label_comes_in_the_language_of_the_user(): void {
        $fixture = $this->ai_course();
        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');
        $this->setUser($fixture['teacher']);
        $courseid = (int) $fixture['course']->id;
        $this->install_plugin_spanish();

        $english = $this->call($courseid, '', '', 'pdf');
        $this->assertSame(get_string('story:pdflabel', 'local_datacurso_heatmap'), $english['downloadlabel']);
        $this->assertSame('Download the course story as PDF', $english['downloadlabel']);
        $excel = $this->call($courseid, '', '', 'xlsx');
        $this->assertSame('Download the course story as Excel', $excel['downloadlabel']);

        force_current_language('es');
        try {
            $pdf = $this->call($courseid, '', '', 'pdf');
            $xlsx = $this->call($courseid, '', '', 'xlsx');
        } finally {
            force_current_language('');
        }
        $this->assertSame('Descargar la historia del curso en PDF', $pdf['downloadlabel']);
        $this->assertSame('Descargar la historia del curso en Excel', $xlsx['downloadlabel']);
    }

    public function test_the_label_is_empty_without_a_link(): void {
        $fixture = $this->ai_course(4);
        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');
        $this->setUser($fixture['teacher']);

        $answer = $this->call((int) $fixture['course']->id);

        $this->assertSame('', $answer['downloadurl']);
        $this->assertSame('', $answer['downloadlabel']);
    }

    /**
     * Make the Spanish strings of the plugin available as a language pack would.
     */
    private function install_plugin_spanish(): void {
        global $CFG;
        $dir = $CFG->langotherroot . '/es';
        make_writable_directory($dir);
        file_put_contents($dir . '/langconfig.php', "<?php\n\$string['thislanguage'] = 'Español';\n"
            . "\$string['thislanguageint'] = 'Spanish';\n\$string['parentlanguage'] = '';\n");
        copy(
            $CFG->dirroot . '/local/datacurso_heatmap/lang/es/local_datacurso_heatmap.php',
            $dir . '/local_datacurso_heatmap.php'
        );
        get_string_manager()->reset_caches(true);
    }

    public function test_the_answer_is_small_and_names_no_student(): void {
        $fixture = $this->ai_course();
        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');
        $this->setUser($fixture['teacher']);

        $answer = $this->call((int) $fixture['course']->id);

        $this->assertLessThan(10240, strlen(json_encode($answer)));
        $this->assert_no_student_data($answer, $fixture['students']);
    }

    public function test_data_being_prepared_is_pending_without_a_link(): void {
        $fixture = $this->ai_course();
        set_config('snapshotsenabled', 1, 'local_datacurso_heatmap');
        $this->setUser($fixture['teacher']);
        $from = userdate(time() - 175 * DAYSECS, '%Y-%m-%d', 99, false);

        $answer = $this->call((int) $fixture['course']->id, $from);

        $this->assertTrue($answer['meta']['pending']);
        $this->assertArrayNotHasKey('error', $answer);
        $this->assertSame('', $answer['downloadurl']);
    }

    public function test_a_group_under_the_minimum_gets_no_figures_and_no_link(): void {
        $fixture = $this->ai_course(4);
        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');
        $this->setUser($fixture['teacher']);

        $answer = $this->call((int) $fixture['course']->id);

        $this->assertTrue($answer['meta']['suppressed']);
        $this->assertNull($answer['summary']['activestudents']);
        $this->assertSame([], $answer['summary']['stars']);
        $this->assertSame('', $answer['downloadurl']);
    }

    public function test_students_cannot_use_it(): void {
        $fixture = $this->ai_course();
        $this->setUser($fixture['students'][0]);

        $this->expectException(\required_capability_exception::class);
        $this->call((int) $fixture['course']->id);
    }

    public function test_the_legacy_course_ai_setting_does_not_refuse_it(): void {
        $fixture = $this->ai_course();
        set_config('aicourseenabled', 0, 'local_datacurso_heatmap');
        $this->setUser($fixture['teacher']);

        $answer = $this->call((int) $fixture['course']->id);

        $this->assertArrayHasKey('meta', $answer);
    }

    public function test_an_unknown_format_is_refused(): void {
        $fixture = $this->ai_course();
        $this->setUser($fixture['teacher']);

        $this->expectException(\invalid_parameter_exception::class);
        $this->call((int) $fixture['course']->id, '', '', 'docx');
    }
}
