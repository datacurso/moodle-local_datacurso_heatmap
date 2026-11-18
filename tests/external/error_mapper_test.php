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

/**
 * The closed list of error codes the report's web service functions answer with.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\external\error_mapper
 */
final class error_mapper_test extends \advanced_testcase {
    public function test_a_capability_error_never_says_which_capability(): void {
        $context = \context_system::instance();
        $original = new \required_capability_exception($context, 'local/datacurso_heatmap:viewreport', 'nopermissions', '');

        $exception = error_mapper::client_exception($original, [], 'refreshfailed');

        $this->assertSame('accessdenied', $exception->errorcode);
        $this->assertSame('local_datacurso_heatmap', $exception->module);
        $this->assertStringNotContainsString('viewreport', $exception->getMessage());
        $this->assertSame(get_string('accessdenied', 'local_datacurso_heatmap'), $exception->getMessage());
    }

    public function test_a_client_code_of_the_plugin_keeps_its_code_and_values(): void {
        $values = (object) ['subject' => 255, 'body' => 4000];
        $original = new \moodle_exception('interventionmessagetoolong', 'local_datacurso_heatmap', '', $values);

        $exception = error_mapper::client_exception($original, ['interventionmessagetoolong'], 'sendfailed');

        $this->assertSame('interventionmessagetoolong', $exception->errorcode);
        $this->assertSame(get_string('interventionmessagetoolong', 'local_datacurso_heatmap', $values), $exception->getMessage());
    }

    public function test_any_other_moodle_error_is_a_generic_invalid_request(): void {
        $original = new \moodle_exception('invaliddates', 'local_datacurso_heatmap', '', null, 'SELECT secret FROM table');

        $exception = error_mapper::client_exception($original, ['interventioncooldown'], 'sendfailed');

        $this->assertSame('invalidrequest', $exception->errorcode);
        $this->assertEmpty($exception->debuginfo);
    }

    public function test_a_client_code_from_another_component_is_not_trusted(): void {
        $original = new \moodle_exception('interventioncooldown', 'error');

        $exception = error_mapper::client_exception($original, ['interventioncooldown'], 'sendfailed');

        $this->assertSame('invalidrequest', $exception->errorcode);
    }

    public function test_an_unexpected_error_answers_the_fallback_code(): void {
        $original = new \RuntimeException('Disk full at /var/www/moodledata');

        $exception = error_mapper::client_exception($original, [], 'recipientsfailed');

        $this->assertSame('recipientsfailed', $exception->errorcode);
        $this->assertStringNotContainsString('moodledata', $exception->getMessage());
    }

    public function test_every_code_a_function_can_answer_has_its_message(): void {
        $codes = ['accessdenied', 'invalidrequest', 'refreshfailed', 'refreshstatusfailed', 'statusfailed', 'unavailable',
            'invalidgroup', 'requirelogin', 'sessiontimeout', 'invalidsesskey', 'recipientsfailed', 'sendfailed'];
        foreach ($codes as $code) {
            $this->assertTrue(get_string_manager()->string_exists($code, 'local_datacurso_heatmap'), $code);
            $this->assertSame($code, error_mapper::exception($code)->errorcode);
        }
    }
}
