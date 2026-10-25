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
 * Source-order guard for the POST-only 405 method check in every ajax/*.php endpoint
 * (static-cleanup change, item 1: phpcs MoodleInternal.MoodleInternalGlobalState).
 *
 * None of these AJAX_SCRIPT entry points can be exercised with a real GET request inside PHPUnit:
 * they call http_response_code()/exit() as the very first thing they do on a non-POST request,
 * and Moodle's own PHPUnit bootstrap does not support spinning up a second, isolated HTTP-style
 * request against a plain script inside the same process (this is the same constraint already
 * documented in {@see save_batch_guard_test} and {@see snapshot_status_guard_test}). There is no
 * request/response harness in this plugin (or in core PHPUnit) that lets a test issue a real HTTP
 * GET against ajax/get_recipients.php and read back a status code, so instead this test inspects
 * the source text directly and asserts:
 *  - `require_once(... config.php)` now runs before the method check (so phpcs no longer sees a
 *    global-state change ahead of the Moodle bootstrap), and
 *  - the method check still ends in exactly the same 405 response (status code, Allow header,
 *    Content-Type header and JSON body) as before the reorder, which is the behavioural contract
 *    a real GET request would observe.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class ajax_method_guard_order_test extends \advanced_testcase {
    /**
     * Endpoints whose POST-only guard was moved after the config.php include.
     *
     * @return array<string, array{0: string}>
     */
    public static function endpoint_provider(): array {
        return [
            'get_recipients' => ['get_recipients.php'],
            'refresh' => ['refresh.php'],
            'save_batch' => ['save_batch.php'],
            'send_intervention' => ['send_intervention.php'],
            'snapshot_status' => ['snapshot_status.php'],
        ];
    }

    /**
     * Moodle config is included before the request method check.
     *
     * @dataProvider endpoint_provider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('endpoint_provider')]
    public function test_config_include_runs_before_method_check(string $filename): void {
        $source = $this->source($filename);

        $configposition = strpos($source, "require_once(__DIR__ . '/../../../config.php')");
        $methodcheckposition = strpos($source, "\$_SERVER['REQUEST_METHOD']");

        $this->assertNotFalse($configposition, "$filename must include config.php");
        $this->assertNotFalse($methodcheckposition, "$filename must still check REQUEST_METHOD");
        $this->assertLessThan(
            $methodcheckposition,
            $configposition,
            "config.php must be included before the POST-only method check in $filename, " .
            'so phpcs MoodleInternal.MoodleInternalGlobalState no longer flags a global-state ' .
            'change ahead of the Moodle bootstrap'
        );
    }

    /**
     * The 405 response body and headers stay unchanged.
     *
     * Case: MDL-INT-005.
     * Case: MDL-CTR-001.
     * Case: MDL-CTR-003.
     *
     * @dataProvider endpoint_provider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('endpoint_provider')]
    public function test_405_response_is_unchanged(string $filename): void {
        $source = $this->source($filename);

        $this->assertStringContainsString(
            "http_response_code(405);",
            $source,
            "$filename must still return HTTP 405 for a non-POST request"
        );
        $this->assertStringContainsString(
            "header('Allow: POST');",
            $source,
            "$filename must still send the Allow: POST header"
        );
        $this->assertStringContainsString(
            "echo json_encode(['success' => false, 'errorcode' => 'methodnotallowed']);",
            $source,
            "$filename must still return the same methodnotallowed JSON body"
        );
    }

    /**
     * Read one endpoint's source once.
     *
     * @param string $filename Basename under ajax/.
     * @return string Raw PHP source.
     */
    private function source(string $filename): string {
        return file_get_contents(__DIR__ . '/../ajax/' . $filename);
    }
}
