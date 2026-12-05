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
use core_external\external_description;
use core_external\external_multiple_structure;
use core_external\external_single_structure;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/webservice/tests/helpers.php');
require_once($CFG->dirroot . '/local/datacurso_heatmap/tests/fixtures/ai_fixtures.php');

/**
 * The seven read-only report functions: declaration, permissions, privacy and declared returns.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\external\get_report_overview
 * @covers \local_datacurso_heatmap\external\get_course_map
 * @covers \local_datacurso_heatmap\external\get_findings
 * @covers \local_datacurso_heatmap\external\compare_periods
 * @covers \local_datacurso_heatmap\external\get_activity_calendar
 * @covers \local_datacurso_heatmap\external\get_activity_detail
 * @covers \local_datacurso_heatmap\external\get_institutional_summary
 * @covers \local_datacurso_heatmap\external\structures
 */
final class report_functions_test extends \externallib_advanced_testcase {
    use \local_datacurso_heatmap\ai_fixtures;

    /** @var string[] Function name => class. */
    private const FUNCTIONS = [
        'local_datacurso_heatmap_get_report_overview' => get_report_overview::class,
        'local_datacurso_heatmap_get_course_map' => get_course_map::class,
        'local_datacurso_heatmap_get_findings' => get_findings::class,
        'local_datacurso_heatmap_compare_periods' => compare_periods::class,
        'local_datacurso_heatmap_get_activity_calendar' => get_activity_calendar::class,
        'local_datacurso_heatmap_get_activity_detail' => get_activity_detail::class,
        'local_datacurso_heatmap_get_institutional_summary' => get_institutional_summary::class,
    ];

    /**
     * Call every course function with its arguments.
     *
     * @param array $fixture Fixture from {@see ai_course()}.
     * @return array<string, array> Function name => answer.
     */
    private function call_course_functions(array $fixture): array {
        $courseid = (int) $fixture['course']->id;
        $today = date('Y-m-d');
        $weekago = date('Y-m-d', time() - 6 * DAYSECS);
        return [
            'local_datacurso_heatmap_get_report_overview' => get_report_overview::execute($courseid),
            'local_datacurso_heatmap_get_course_map' => get_course_map::execute($courseid),
            'local_datacurso_heatmap_get_findings' => get_findings::execute($courseid),
            'local_datacurso_heatmap_compare_periods' => compare_periods::execute($courseid, $weekago, $today),
            'local_datacurso_heatmap_get_activity_calendar' => get_activity_calendar::execute($courseid),
            'local_datacurso_heatmap_get_activity_detail' => get_activity_detail::execute($courseid, $fixture['cmids'][0]),
        ];
    }

    /**
     * Assert that a value carries exactly the keys its structure declares, recursively: the AI
     * assistant sends the result as it is, without cleaning it.
     *
     * @param external_description $structure Declared structure.
     * @param mixed $value Returned value.
     * @param string $path Path, for the message.
     * @return void
     */
    private function assert_declared(external_description $structure, $value, string $path): void {
        if ($structure instanceof external_multiple_structure) {
            $this->assertIsArray($value, $path);
            $this->assertSame(array_values($value), $value, "$path is a list");
            foreach ($value as $index => $item) {
                $this->assert_declared($structure->content, $item, "$path/$index");
            }
            return;
        }
        if ($structure instanceof external_single_structure) {
            $this->assertIsArray($value, $path);
            $this->assertEqualsCanonicalizing(array_keys($structure->keys), array_keys($value), "Keys of $path");
            foreach ($structure->keys as $key => $child) {
                $this->assert_declared($child, $value[$key], "$path/$key");
            }
        }
    }

    public function test_seven_read_only_functions_are_declared_for_ajax(): void {
        global $DB;
        $this->resetAfterTest();
        foreach (self::FUNCTIONS as $name => $class) {
            $record = $DB->get_record('external_functions', ['name' => $name], '*', MUST_EXIST);
            $this->assertSame(ltrim($class, '\\'), ltrim($record->classname, '\\'), $name);
            $info = external_api::external_function_info($name);
            $this->assertSame('read', $info->type, $name);
            $this->assertTrue((bool) $info->allowed_from_ajax, $name);
            $this->assertStringContainsString('Heatmap', $info->description, $name);
        }
    }

    public function test_descriptions_carry_the_words_a_teacher_would_use(): void {
        $this->resetAfterTest();
        $text = '';
        foreach (array_keys(self::FUNCTIONS) as $name) {
            $text .= ' ' . external_api::external_function_info($name)->description;
        }
        $words = ['heatmap', 'course engagement', 'activity', 'students reached', 'findings', 'compare periods',
            'calendar', 'institutional'];
        foreach ($words as $word) {
            $this->assertStringContainsString($word, strtolower($text), $word);
        }
    }

    public function test_answers_carry_only_declared_fields_and_no_student_data(): void {
        $fixture = $this->ai_course();
        $this->setUser($fixture['teacher']);

        foreach ($this->call_course_functions($fixture) as $name => $answer) {
            $class = self::FUNCTIONS[$name];
            $this->assert_declared($class::execute_returns(), $answer, $name);
            external_api::clean_returnvalue($class::execute_returns(), $answer);
            $this->assert_no_student_data($answer, $fixture['students']);
            $this->assertSame(6, $answer['meta']['population'], $name);
        }
    }

    public function test_figures_under_the_minimum_are_never_returned(): void {
        $fixture = $this->ai_course(4);
        $this->setUser($fixture['teacher']);

        foreach ($this->call_course_functions($fixture) as $name => $answer) {
            $this->assertTrue($answer['meta']['suppressed'], $name);
            $this->assertSame(0, $answer['meta']['population'], $name);
        }
    }

    public function test_a_student_cannot_call_any_course_function(): void {
        $fixture = $this->ai_course();
        $this->setUser($fixture['students'][0]);
        $courseid = (int) $fixture['course']->id;

        $calls = [
            fn() => get_report_overview::execute($courseid),
            fn() => get_course_map::execute($courseid),
            fn() => get_findings::execute($courseid),
            fn() => compare_periods::execute($courseid, date('Y-m-d'), date('Y-m-d')),
            fn() => get_activity_calendar::execute($courseid),
            fn() => get_activity_detail::execute($courseid, $fixture['cmids'][0]),
        ];
        foreach ($calls as $index => $call) {
            try {
                $call();
                $this->fail("Call $index must be refused.");
            } catch (\required_capability_exception $exception) {
                $this->assertSame('nopermissions', $exception->errorcode);
            }
        }
    }

    public function test_ai_setting_off_refuses_teachers_but_not_the_administrator(): void {
        $fixture = $this->ai_course();
        set_config('aicourseenabled', 0, 'local_datacurso_heatmap');
        $courseid = (int) $fixture['course']->id;

        $this->setUser($fixture['teacher']);
        try {
            get_course_map::execute($courseid);
            $this->fail('The AI setting is off.');
        } catch (\moodle_exception $exception) {
            $this->assertSame(get_string('ai:disabled', 'local_datacurso_heatmap'), $exception->getMessage());
        }

        $this->setAdminUser();
        $answer = get_course_map::execute($courseid);
        $this->assertSame(6, $answer['meta']['population']);
    }

    public function test_a_teacher_of_another_course_cannot_read_this_one(): void {
        $fixture = $this->ai_course();
        $other = $this->getDataGenerator()->create_course();
        $stranger = $this->getDataGenerator()->create_and_enrol($other, 'editingteacher');
        $this->setUser($stranger);

        $this->expectException(\require_login_exception::class);
        get_findings::execute((int) $fixture['course']->id);
    }

    public function test_institutional_summary_needs_its_capability(): void {
        $this->resetAfterTest();
        set_config('aiinstitutionalenabled', 1, 'local_datacurso_heatmap');
        $category = $this->getDataGenerator()->create_category();
        $this->setUser($this->getDataGenerator()->create_user());

        try {
            get_institutional_summary::execute((int) $category->id);
            $this->fail('Without viewinstitutional the summary is refused.');
        } catch (\required_capability_exception $exception) {
            $this->assertSame('nopermissions', $exception->errorcode);
        }

        $this->setAdminUser();
        $answer = get_institutional_summary::execute((int) $category->id);
        $this->assert_declared(get_institutional_summary::execute_returns(), $answer, 'institutional');
        $this->assertTrue($answer['pending']);
        $this->assertTrue($answer['meta']['pending']);
        $cleaned = external_api::clean_returnvalue(get_institutional_summary::execute_returns(), $answer);
        $this->assertTrue($cleaned['meta']['pending'], 'The web service keeps meta.pending for Jedomi.');
    }

    public function test_jedomi_runs_the_functions_as_the_teacher_and_the_administrator(): void {
        if (!class_exists(\local_jedomi\local\ws_runner::class)) {
            $this->markTestSkipped('Jedomi is not installed.');
        }
        $fixture = $this->ai_course();
        $courseid = (int) $fixture['course']->id;

        foreach ([$fixture['teacher'], get_admin()] as $user) {
            $this->setUser($user);
            foreach (array_keys(self::FUNCTIONS) as $name) {
                $method = \local_jedomi\local\ws_runner::resolve($name);
                $args = ['courseid' => (string) $courseid, 'cmid' => $fixture['cmids'][0],
                    'from' => date('Y-m-d', time() - 6 * DAYSECS), 'to' => date('Y-m-d')];
                if ($name === 'local_datacurso_heatmap_get_institutional_summary') {
                    $args = ['categoryid' => (int) $fixture['course']->category];
                    if (!is_siteadmin()) {
                        continue;
                    }
                }
                // Jedomi validates the arguments like a web service call: only the declared ones are sent.
                $declared = $method->getDeclaringClass()->getName()::execute_parameters()->keys;
                $args = array_intersect_key($args, $declared);
                $answer = \local_jedomi\local\ws_runner::call($method, $args);
                $this->assertIsArray($answer, $name);
                $json = json_encode($answer);
                $this->assertNotFalse($json, $name);
                $this->assert_no_student_data($answer, $fixture['students']);
            }
        }
    }

    public function test_jedomi_search_finds_each_function_with_a_teacher_question(): void {
        if (!class_exists(\local_jedomi\schema\ws_indexer::class)) {
            $this->markTestSkipped('Jedomi is not installed.');
        }
        $this->resetAfterTest();
        $queries = [
            'heatmap course engagement overview' => 'local_datacurso_heatmap_get_report_overview',
            'heatmap course map activity students reached' => 'local_datacurso_heatmap_get_course_map',
            'heatmap findings activities to review' => 'local_datacurso_heatmap_get_findings',
            'heatmap compare periods before after' => 'local_datacurso_heatmap_compare_periods',
            'heatmap activity calendar hours students active' => 'local_datacurso_heatmap_get_activity_calendar',
            'heatmap detail of one activity' => 'local_datacurso_heatmap_get_activity_detail',
            'heatmap institutional category summary' => 'local_datacurso_heatmap_get_institutional_summary',
        ];
        $names = array_keys(self::FUNCTIONS);
        // Jedomi indexes every function of the site first; a broken declaration of another plugin
        // only raises a debugging notice there.
        \local_jedomi\schema\ws_indexer::search('heatmap', $names, 1);
        $this->resetDebugging();
        foreach ($queries as $query => $expected) {
            $found = \local_jedomi\schema\ws_indexer::search($query, $names, 3);
            $foundnames = array_column($found, 'name');
            $this->assertContains($expected, $foundnames, $query);
        }
    }

    public function test_institutional_summary_of_a_missing_category_looks_like_a_forbidden_one(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('aiinstitutionalenabled', 1, 'local_datacurso_heatmap');
        $hidden = $this->getDataGenerator()->create_category(['visible' => 0]);
        $missing = (int) $DB->get_field_sql('SELECT MAX(id) FROM {course_categories}') + 1000;
        $this->setUser($this->getDataGenerator()->create_user());

        $outcomes = [];
        foreach ([(int) $hidden->id, $missing] as $categoryid) {
            try {
                get_institutional_summary::execute($categoryid);
                $this->fail("Category $categoryid must be refused");
            } catch (\moodle_exception $exception) {
                $outcomes[] = [get_class($exception), $exception->errorcode, $exception->getMessage()];
            }
        }

        $this->assertSame($outcomes[0], $outcomes[1]);
        $this->assertSame('nopermissions', $outcomes[1][1]);
    }
}
