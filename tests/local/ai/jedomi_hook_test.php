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
 * The callback for Jedomi's tool registry hook: registered in db/hooks.php even while the hook
 * class does not exist, and harmless when Jedomi or its tool contract is missing.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\ai\jedomi_hook
 * @covers \local_datacurso_heatmap\local\ai\jedomi_tool
 */
final class jedomi_hook_test extends \advanced_testcase {
    use \local_datacurso_heatmap\ai_fixtures;

    /** @var string Jedomi's tool registry hook. */
    private const HOOK = 'local_jedomi\hook\tool_registry';

    /**
     * A stand-in for Jedomi's hook that collects the tools added to it.
     *
     * @return object
     */
    private function registry(): object {
        return new class {
            /** @var object[] Tools added. */
            public array $tools = [];

            /**
             * Add a tool.
             *
             * @param object $tool Tool.
             * @return void
             */
            public function add_tool(object $tool): void {
                $this->tools[] = $tool;
            }
        };
    }

    public function test_callback_is_registered_for_the_jedomi_hook_without_any_debugging(): void {
        global $CFG;
        $manager = \core\hook\manager::phpunit_get_instance([
            'local_datacurso_heatmap' => $CFG->dirroot . '/local/datacurso_heatmap/db/hooks.php',
        ]);

        $callbacks = array_column($manager->get_callbacks_for_hook(self::HOOK), 'callback');

        $this->assertSame([jedomi_hook::class . '::tool_registry'], $callbacks);
        $this->assertDebuggingNotCalled();
    }

    public function test_a_hook_without_add_tool_is_left_alone(): void {
        $hook = new \stdClass();

        jedomi_hook::tool_registry($hook);

        $this->assertSame([], (array) $hook);
    }

    public function test_tools_are_added_only_when_jedomi_tool_contract_exists(): void {
        $registry = $this->registry();

        jedomi_hook::tool_registry($registry);

        if (!interface_exists(\local_jedomi\agent\tool\agent_tool::class)) {
            $this->assertSame([], $registry->tools);
            return;
        }
        $this->assertCount(8, $registry->tools);
        $names = [];
        foreach ($registry->tools as $tool) {
            $this->assertInstanceOf(\local_jedomi\agent\tool\agent_tool::class, $tool);
            $names[] = $tool->get_name();
            $this->assertSame(tool_catalog::definition($tool->get_name()), $tool->get_definition());
        }
        $this->assertSame(array_keys(tool_catalog::tools()), $names);
    }

    public function test_jedomi_tool_runs_the_function_and_answers_json(): void {
        if (!interface_exists(\local_jedomi\agent\tool\agent_tool::class)) {
            $this->markTestSkipped('Jedomi is not installed.');
        }
        $fixture = $this->ai_course();
        $courseid = (int) $fixture['course']->id;
        $tool = new jedomi_tool('heatmap_get_findings');
        $context = \context_course::instance($courseid);

        $this->assertTrue($tool->is_available((int) $fixture['teacher']->id, $context));
        $this->assertFalse($tool->is_available((int) $fixture['students'][0]->id, $context));

        $this->setUser($fixture['teacher']);
        $answer = json_decode($tool->execute((object) ['courseid' => $courseid]), true);
        $this->assertSame($courseid, $answer['meta']['courseid']);
        $this->assert_no_student_data($answer, $fixture['students']);

        $this->setUser($fixture['students'][0]);
        $refused = json_decode($tool->execute((object) ['courseid' => $courseid]), true);
        $this->assertSame(['error'], array_keys($refused));
        $this->assertNotSame('', $refused['error']);
    }

    /**
     * A tool that fails with an unexpected error (not a refusal) answers a generic error instead of
     * aborting the assistant's run, and keeps the details out of the answer.
     */
    public function test_jedomi_tool_answers_an_unexpected_failure_as_an_error(): void {
        if (!interface_exists(\local_jedomi\agent\tool\agent_tool::class)) {
            $this->markTestSkipped('Jedomi is not installed.');
        }
        $fixture = $this->ai_course();
        $courseid = (int) $fixture['course']->id;
        $this->setUser($fixture['teacher']);

        // The web service behind the tool now fails with an error that is not a moodle_exception.
        global $CFG, $DB;
        require_once($CFG->dirroot . '/local/datacurso_heatmap/tests/fixtures/failing_external_tool.php');
        $failing = \local_datacurso_heatmap\tests\fixtures\failing_external_tool::class;
        $DB->set_field('external_functions', 'classname', $failing, ['name' => 'local_datacurso_heatmap_get_findings']);

        $raw = (new jedomi_tool('heatmap_get_findings'))->execute((object) ['courseid' => $courseid]);

        $this->assertDebuggingCalled();
        $answer = json_decode($raw, true);
        $this->assertSame(['error' => get_string('ai:toolfailed', 'local_datacurso_heatmap')], $answer);
        $this->assertStringNotContainsString('private details', $raw);
    }

    public function test_jedomi_tool_declares_it_only_reads(): void {
        if (!interface_exists(\local_jedomi\agent\tool\agent_tool::class)) {
            $this->markTestSkipped('Jedomi is not installed.');
        }
        foreach (array_keys(tool_catalog::tools()) as $name) {
            $this->assertTrue((new jedomi_tool($name))->is_read_only(), "$name must only read");
        }
    }
}
