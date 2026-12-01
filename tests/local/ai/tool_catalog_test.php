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

namespace local_datacurso_heatmap\local\ai;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/datacurso_heatmap/tests/fixtures/ai_fixtures.php');

/**
 * The Heatmap tools an AI assistant registers: one per read-only function, built from the
 * function's own declaration, offered by Heatmap's capabilities and AI settings.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\ai\tool_catalog
 */
final class tool_catalog_test extends \advanced_testcase {
    use \local_datacurso_heatmap\ai_fixtures;

    /**
     * The functions declared in db/services.php.
     *
     * @return array Function name => declaration.
     */
    private function declared_functions(): array {
        global $CFG;
        $functions = [];
        include($CFG->dirroot . '/local/datacurso_heatmap/db/services.php');
        return $functions;
    }

    public function test_one_tool_per_report_function_with_its_description_and_capability(): void {
        $declared = $this->declared_functions() + tool_catalog::LOCAL_TOOLS;
        $tools = tool_catalog::tools();

        $this->assertCount(8, $tools);
        $this->assertEqualsCanonicalizing([
            'local_datacurso_heatmap_get_report_overview', 'local_datacurso_heatmap_get_course_map',
            'local_datacurso_heatmap_get_findings', 'local_datacurso_heatmap_compare_periods',
            'local_datacurso_heatmap_get_activity_calendar', 'local_datacurso_heatmap_get_activity_detail',
            'local_datacurso_heatmap_get_institutional_summary', 'local_datacurso_heatmap_get_course_story',
        ], array_column($tools, 'function'));
        foreach ($tools as $name => $tool) {
            $this->assertSame($name, $tool['name']);
            $this->assertMatchesRegularExpression('/^[a-zA-Z0-9_-]{1,64}$/', $name, 'OpenAI tool name rules');
            $this->assertStringStartsWith('heatmap_', $name);
            $function = $declared[$tool['function']];
            $this->assertSame($function['description'], $tool['description']);
            $this->assertSame($function['capabilities'], $tool['capability']);
        }
        $this->assertSame('local_datacurso_heatmap_get_course_map', $tools['heatmap_get_course_map']['function']);
        $this->assertSame('course', $tools['heatmap_get_course_map']['scope']);
        $this->assertSame('institutional', $tools['heatmap_get_institutional_summary']['scope']);
    }

    public function test_the_story_tool_is_a_local_read_only_course_tool_outside_db_services(): void {
        $this->resetAfterTest();
        $tools = tool_catalog::tools();

        $this->assertArrayNotHasKey('local_datacurso_heatmap_get_course_story', $this->declared_functions());
        $story = $tools['heatmap_get_course_story'];
        $this->assertSame(\local_datacurso_heatmap\external\get_course_story::class, $story['classname']);
        $this->assertTrue(tool_catalog::is_read_only('heatmap_get_course_story'));
        $this->assertSame('course', $story['scope']);
        $this->assertSame(['courseid'], $story['parameters']['required']);
        $this->assertSame(['courseid', 'from', 'to', 'groupid', 'format'], array_keys($story['parameters']['properties']));
        $this->assertSame('pdf', $story['parameters']['properties']['format']['default']);
        $this->assertStringContainsString('downloadurl', $story['description']);
        $this->assertStringContainsString('Markdown link', $story['description']);
    }

    public function test_the_story_tool_asks_for_a_new_call_for_every_other_file(): void {
        $this->resetAfterTest();
        $description = tool_catalog::tools()['heatmap_get_course_story']['description'];

        // The link is plain, but the model must still call the tool again for another file, never rewrite an old link.
        $this->assertStringContainsString('call this tool again', $description);
        $this->assertStringContainsString('another format, period or group', $description);
        $this->assertStringContainsString('never build, edit or reuse a link', $description);
    }

    public function test_run_executes_the_local_story_tool_as_the_current_user(): void {
        $fixture = $this->ai_course();
        $courseid = (int) $fixture['course']->id;
        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');
        $this->setUser($fixture['teacher']);

        $answer = tool_catalog::run('heatmap_get_course_story', ['courseid' => (string) $courseid, 'format' => 'xlsx']);

        $this->assertSame($courseid, $answer['meta']['courseid']);
        $this->assertStringContainsString('/local/datacurso_heatmap/story.php', $answer['downloadurl']);
        $this->assertStringEndsWith('.xlsx', $answer['filename']);
        $this->assert_no_student_data($answer, $fixture['students']);

        $this->setUser($fixture['students'][0]);
        $this->expectException(\required_capability_exception::class);
        tool_catalog::run('heatmap_get_course_story', ['courseid' => $courseid]);
    }

    public function test_run_refuses_invalid_arguments_of_the_local_tool(): void {
        $fixture = $this->ai_course();
        $this->setUser($fixture['teacher']);

        $this->expectException(\invalid_parameter_exception::class);
        tool_catalog::run('heatmap_get_course_story', ['courseid' => 'not a number']);
    }

    public function test_functions_of_the_report_page_are_never_offered_as_tools(): void {
        $this->resetAfterTest();
        $declared = $this->declared_functions();
        $tools = array_column(tool_catalog::tools(), 'function');
        $pagefunctions = [
            'local_datacurso_heatmap_request_refresh', 'local_datacurso_heatmap_get_refresh_status',
            'local_datacurso_heatmap_get_snapshot_status', 'local_datacurso_heatmap_get_intervention_recipients',
            'local_datacurso_heatmap_send_intervention',
        ];
        foreach ($pagefunctions as $function) {
            $this->assertArrayHasKey($function, $declared, $function);
            $this->assertNotContains($function, $tools, $function);
            $name = 'heatmap_' . substr($function, strlen('local_datacurso_heatmap_'));
            $this->assertFalse(tool_catalog::is_available($name, (int) get_admin()->id, \context_system::instance()), $name);
        }
    }

    public function test_parameters_are_the_json_schema_of_the_function_parameters(): void {
        $tools = tool_catalog::tools();

        $compare = $tools['heatmap_compare_periods']['parameters'];
        $this->assertSame('object', $compare['type']);
        $this->assertSame(['courseid', 'from', 'to'], $compare['required']);
        $this->assertSame(
            ['courseid', 'from', 'to', 'comparefrom', 'compareto', 'groupid', 'cohort', 'limit'],
            array_keys($compare['properties'])
        );
        $this->assertSame('integer', $compare['properties']['courseid']['type']);
        $this->assertSame('string', $compare['properties']['from']['type']);
        $this->assertSame('all', $compare['properties']['cohort']['default']);
        $this->assertSame(50, $compare['properties']['limit']['default']);
        $this->assertNotSame('', $compare['properties']['groupid']['description']);

        $detail = $tools['heatmap_get_activity_detail']['parameters'];
        $this->assertSame(['courseid', 'cmid'], $detail['required']);

        $institutional = $tools['heatmap_get_institutional_summary']['parameters'];
        $this->assertSame([], $institutional['required']);
        $this->assertSame(0, $institutional['properties']['categoryid']['default']);
    }

    public function test_definition_is_in_the_openai_function_format(): void {
        $definition = tool_catalog::definition('heatmap_get_findings');

        $this->assertSame('function', $definition['type']);
        $this->assertSame(['name', 'description', 'parameters'], array_keys($definition['function']));
        $this->assertSame('heatmap_get_findings', $definition['function']['name']);
        $this->assertSame(['courseid'], $definition['function']['parameters']['required']);
        $this->assertNotFalse(json_encode($definition));
    }

    public function test_unknown_tool_is_refused(): void {
        $this->expectException(\moodle_exception::class);
        tool_catalog::definition('heatmap_drop_tables');
    }

    public function test_course_tools_are_offered_by_the_report_capability_and_the_ai_setting(): void {
        $fixture = $this->ai_course();
        $teacher = (int) $fixture['teacher']->id;
        $student = (int) $fixture['students'][0]->id;
        $coursecontext = \context_course::instance((int) $fixture['course']->id);
        $modulecontext = \context_module::instance($fixture['cmids'][0]);
        $outsider = (int) $this->getDataGenerator()->create_user()->id;

        $this->assertTrue(tool_catalog::is_available('heatmap_get_course_map', $teacher, $coursecontext));
        $this->assertTrue(tool_catalog::is_available('heatmap_get_course_map', $teacher, $modulecontext));
        $this->assertFalse(tool_catalog::is_available('heatmap_get_course_map', $student, $coursecontext));
        $this->assertFalse(tool_catalog::is_available('heatmap_get_institutional_summary', $teacher, $coursecontext));

        // Outside a course page (Telegram, scheduled agents): offered to whoever can see a report somewhere.
        $system = \context_system::instance();
        $this->assertTrue(tool_catalog::is_available('heatmap_get_findings', $teacher, $system));
        $this->assertFalse(tool_catalog::is_available('heatmap_get_findings', $outsider, $system));
        $this->assertFalse(tool_catalog::is_available('heatmap_get_findings', $student, $system));

        set_config('aicourseenabled', 0, 'local_datacurso_heatmap');
        $this->assertFalse(tool_catalog::is_available('heatmap_get_course_map', $teacher, $coursecontext));
        $this->assertTrue(tool_catalog::is_available('heatmap_get_course_map', (int) get_admin()->id, $coursecontext));
        $this->assertFalse(tool_catalog::is_available('heatmap_drop_tables', (int) get_admin()->id, $coursecontext));
    }

    public function test_course_tools_are_not_offered_where_the_heatmap_is_off(): void {
        $fixture = $this->ai_course();
        $courseid = (int) $fixture['course']->id;
        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', (string) $courseid, 'local_datacurso_heatmap');
        \local_datacurso_heatmap\local\availability::reset_cache();

        $context = \context_course::instance($courseid);
        $this->assertFalse(tool_catalog::is_available('heatmap_get_course_map', (int) $fixture['teacher']->id, $context));
    }

    public function test_institutional_tool_is_offered_by_its_capability_in_the_category(): void {
        $this->resetAfterTest();
        set_config('aiinstitutionalenabled', 1, 'local_datacurso_heatmap');
        $generator = $this->getDataGenerator();
        $category = $generator->create_category();
        $other = $generator->create_category();
        $user = (int) $generator->create_user()->id;
        $managerrole = (int) \core\di::get(\moodle_database::class)->get_field('role', 'id', ['shortname' => 'manager']);
        role_assign($managerrole, $user, \context_coursecat::instance((int) $category->id));
        $name = 'heatmap_get_institutional_summary';

        $this->assertTrue(tool_catalog::is_available($name, $user, \context_coursecat::instance((int) $category->id)));
        $this->assertFalse(tool_catalog::is_available($name, $user, \context_coursecat::instance((int) $other->id)));
        $this->assertTrue(tool_catalog::is_available($name, $user, \context_system::instance()));
        $nobody = (int) $generator->create_user()->id;
        $this->assertFalse(tool_catalog::is_available($name, $nobody, \context_system::instance()));

        set_config('aiinstitutionalenabled', 0, 'local_datacurso_heatmap');
        $this->assertFalse(tool_catalog::is_available($name, $user, \context_coursecat::instance((int) $category->id)));
    }

    public function test_run_calls_the_function_as_the_current_user(): void {
        $fixture = $this->ai_course();
        $courseid = (int) $fixture['course']->id;
        $this->setUser($fixture['teacher']);

        $answer = tool_catalog::run('heatmap_get_course_map', ['courseid' => (string) $courseid, 'limit' => 2]);

        $this->assertSame($courseid, $answer['meta']['courseid']);
        $this->assertCount(2, $answer['activities']);
        $this->assertTrue($answer['meta']['truncated']);
        $this->assert_no_student_data($answer, $fixture['students']);

        $this->setUser($fixture['students'][0]);
        $this->expectException(\required_capability_exception::class);
        tool_catalog::run('heatmap_get_course_map', ['courseid' => $courseid]);
    }

    public function test_run_refuses_missing_and_invalid_arguments(): void {
        $fixture = $this->ai_course();
        $this->setUser($fixture['teacher']);

        try {
            tool_catalog::run('heatmap_get_activity_detail', ['courseid' => (int) $fixture['course']->id]);
            $this->fail('cmid is required.');
        } catch (\invalid_parameter_exception $exception) {
            $this->assertStringContainsString('cmid', $exception->debuginfo);
        }
        $this->expectException(\invalid_parameter_exception::class);
        tool_catalog::run('heatmap_get_course_map', ['courseid' => (int) $fixture['course']->id, 'from' => "1' OR 1=1"]);
    }

    public function test_a_tool_only_reads_when_its_function_is_declared_as_read(): void {
        foreach (array_keys(tool_catalog::tools()) as $name) {
            $this->assertTrue(tool_catalog::is_read_only($name), "$name must only read");
        }
        $this->expectException(\moodle_exception::class);
        tool_catalog::is_read_only('heatmap_no_such_tool');
    }
}
