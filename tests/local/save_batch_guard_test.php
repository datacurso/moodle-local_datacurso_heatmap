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

namespace local_datacurso_heatmap\local;

/**
 * Source-order guard for the read-only-session endpoint.
 *
 * ajax/save_batch.php cannot be bootstrapped inside PHPUnit (it is an AJAX_SCRIPT entry point that
 * calls exit()/http_response_code() before Moodle is even loaded on some code paths), so this test
 * inspects the source text directly and asserts the required statement order:
 * `define('READ_ONLY_SESSION', true)` BEFORE the `config.php` include, and
 * `require_sesskey()` BEFORE `\core\session\manager::write_close()`. That order must hold
 * regardless of whether $CFG->enable_read_only_sessions is enabled site-wide — the explicit
 * write_close() call is what actually releases the session lock either way.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\ingestor
 */
final class save_batch_guard_test extends \advanced_testcase {
    /**
     * The READ_ONLY_SESSION constant must be defined before config.php is required.
     */
    public function test_read_only_session_defined_before_config_include(): void {
        $source = $this->source();
        $defineposition = strpos($source, "define('READ_ONLY_SESSION', true)");
        $configposition = strpos($source, "require_once(__DIR__ . '/../../../config.php')");
        $this->assertNotFalse($defineposition, 'READ_ONLY_SESSION must be defined in save_batch.php');
        $this->assertNotFalse($configposition, 'save_batch.php must include config.php');
        $this->assertLessThan(
            $configposition,
            $defineposition,
            'READ_ONLY_SESSION must be defined before config.php is included'
        );
    }

    /**
     * Sesskey must still be validated before the session lock is released.
     *
     * Case: MDL-INT-005.
     */
    public function test_sesskey_validated_before_write_close(): void {
        $source = $this->source();
        $sesskeyposition = strpos($source, 'require_sesskey()');
        $writecloseposition = strpos($source, '\core\session\manager::write_close()');
        $this->assertNotFalse($sesskeyposition, 'save_batch.php must call require_sesskey()');
        $this->assertNotFalse($writecloseposition, 'save_batch.php must call write_close()');
        $this->assertLessThan(
            $writecloseposition,
            $sesskeyposition,
            'require_sesskey() must run before the session lock is released'
        );
    }

    /**
     * require_login() must also run before the session lock is released.
     *
     * Case: MDL-INT-005.
     */
    public function test_login_validated_before_write_close(): void {
        $source = $this->source();
        $loginposition = strpos($source, 'require_login(');
        $writecloseposition = strpos($source, '\core\session\manager::write_close()');
        $this->assertNotFalse($loginposition, 'save_batch.php must call require_login()');
        $this->assertLessThan(
            $writecloseposition,
            $loginposition,
            'require_login() must run before the session lock is released'
        );
    }

    /**
     * The endpoint takes the per-visit summaries and still takes the older event list.
     *
     * Case: MDL-UNIT-018.
     */
    public function test_visit_summaries_and_legacy_events_are_routed(): void {
        $source = $this->source();
        $this->assertStringContainsString("optional_param('visits', null, PARAM_RAW)", $source);
        $this->assertStringContainsString('ingestor::save_visits($courseid, $items)', $source);
        $this->assertStringContainsString("required_param('events', PARAM_RAW)", $source);
        $this->assertStringContainsString('ingestor::save_batch($courseid, $items)', $source);
    }

    /**
     * Read the endpoint's source once.
     *
     * @return string Raw PHP source of ajax/save_batch.php.
     */
    private function source(): string {
        return file_get_contents(__DIR__ . '/../../ajax/save_batch.php');
    }
}
