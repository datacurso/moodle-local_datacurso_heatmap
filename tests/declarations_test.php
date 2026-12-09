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

/**
 * What the plugin declares to Moodle: hook callbacks and web service functions.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class declarations_test extends \basic_testcase {
    /**
     * The hook callbacks the plugin declares.
     *
     * @return array
     */
    private function callbacks(): array {
        $callbacks = [];
        require(__DIR__ . '/../db/hooks.php');
        return $callbacks;
    }

    /**
     * The web service functions the plugin declares.
     *
     * @return array
     */
    private function functions(): array {
        $functions = [];
        require(__DIR__ . '/../db/services.php');
        return $functions;
    }

    public function test_hooks_declare_no_callback_into_jedomi(): void {
        $callbacks = $this->callbacks();

        $this->assertNotEmpty($callbacks);
        foreach ($callbacks as $callback) {
            $this->assertStringNotContainsString('jedomi', strtolower((string) $callback['hook']));
            $this->assertStringNotContainsString('jedomi', strtolower(json_encode($callback['callback'])));
        }
    }

    public function test_the_course_story_is_declared_as_a_read_web_service(): void {
        $functions = $this->functions();

        $name = 'local_datacurso_heatmap_get_course_story';
        $this->assertArrayHasKey($name, $functions);
        $this->assertSame('local_datacurso_heatmap\external\get_course_story', $functions[$name]['classname']);
        $this->assertSame('read', $functions[$name]['type']);
        $this->assertTrue($functions[$name]['ajax']);
        $this->assertSame('local/datacurso_heatmap:viewreport', $functions[$name]['capabilities']);
    }

    public function test_every_declared_function_class_exists(): void {
        foreach ($this->functions() as $name => $declaration) {
            $this->assertTrue(class_exists($declaration['classname']), $name);
        }
    }
}
