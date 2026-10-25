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
 * Unit tests for {@see snapshot_status_endpoint}:
 * `validate()`'s own input rules, and every documented exception-to-HTTP-status mapping in
 * `error_response()`. ajax/snapshot_status.php itself cannot be bootstrapped inside PHPUnit
 * (AJAX_SCRIPT, same constraint as {@see snapshot_status_guard_test}), which is exactly why this
 * logic lives in its own plain, directly-testable class.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\snapshot_status_endpoint
 */
final class snapshot_status_endpoint_test extends \advanced_testcase {
    public function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    // Tests for validate().

    /**
     * Validate accepts a well formed request.
     *
     * Case: MDL-CTR-002.
     */
    public function test_validate_accepts_a_well_formed_request(): void {
        $this->expectNotToPerformAssertions();
        snapshot_status_endpoint::validate(['map:7', 'calendar:30'], 0, 0);
    }

    /**
     * Validate rejects zero keys.
     *
     * Case: MDL-CTR-002.
     */
    public function test_validate_rejects_zero_keys(): void {
        $this->expectException(\moodle_exception::class);
        snapshot_status_endpoint::validate([], 0, 0);
    }

    /**
     * Validate rejects more than ten keys.
     *
     * Case: MDL-CTR-002.
     */
    public function test_validate_rejects_more_than_ten_keys(): void {
        $keys = [];
        for ($i = 0; $i < 11; $i++) {
            $keys[] = 'map:' . $i;
        }
        $this->assertCount(11, $keys);
        $this->expectException(\moodle_exception::class);
        snapshot_status_endpoint::validate($keys, 0, 0);
    }

    public function test_validate_accepts_exactly_ten_keys(): void {
        $keys = [];
        for ($i = 0; $i < 10; $i++) {
            $keys[] = 'map:' . $i;
        }
        $this->expectNotToPerformAssertions();
        snapshot_status_endpoint::validate($keys, 0, 0);
    }

    /**
     * Validation rejects a key outside the established pattern.
     *
     * Case: MDL-CTR-002.
     *
     * @dataProvider bad_key_provider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('bad_key_provider')]
    public function test_validate_rejects_a_key_outside_the_established_pattern(string $badkey): void {
        $this->expectException(\moodle_exception::class);
        snapshot_status_endpoint::validate([$badkey], 0, 0);
    }

    /**
     * Keys that do not match the established pattern.
     *
     * @return array<string, array{0: string}>
     */
    public static function bad_key_provider(): array {
        return [
            'no colon at all' => ['maponly'],
            'uppercase letters' => ['Map:7'],
            'leading colon' => [':7'],
            'spaces' => ['map: 7'],
            'special characters' => ['map:7;DROP'],
            'empty string' => [''],
        ];
    }

    public function test_validate_rejects_a_negative_since(): void {
        $this->expectException(\moodle_exception::class);
        snapshot_status_endpoint::validate(['map:7'], -1, 0);
    }

    public function test_validate_rejects_a_negative_groupid(): void {
        $this->expectException(\moodle_exception::class);
        snapshot_status_endpoint::validate(['map:7'], 0, -1);
    }

    public function test_validate_accepts_since_and_groupid_of_zero(): void {
        $this->expectNotToPerformAssertions();
        snapshot_status_endpoint::validate(['map:7'], 0, 0);
    }

    public function test_validate_rejects_a_non_string_key(): void {
        $this->expectException(\moodle_exception::class);
        // Malformed/decoded-JSON input can hand this class an int, array, etc. instead of a string.
        snapshot_status_endpoint::validate([42], 0, 0);
    }

    // Tests for error_response(): 401.

    public function test_require_login_session_timeout_maps_to_401(): void {
        [$status, $body] = snapshot_status_endpoint::error_response(new \require_login_session_timeout_exception());
        $this->assertSame(401, $status);
        $this->assertFalse($body['success']);
        $this->assertSame('sessiontimeout', $body['errorcode']);
    }

    /**
     * Require login maps to 401.
     *
     * Case: MDL-CTR-002.
     */
    public function test_require_login_maps_to_401(): void {
        [$status, $body] = snapshot_status_endpoint::error_response(new \require_login_exception('not logged in'));
        $this->assertSame(401, $status);
        $this->assertFalse($body['success']);
        $this->assertSame('requirelogin', $body['errorcode']);
    }

    // Tests for error_response(): 403.

    /**
     * Required capability maps to 403.
     *
     * Case: MDL-CTR-002.
     */
    public function test_required_capability_maps_to_403(): void {
        $context = \context_system::instance();
        $exception = new \required_capability_exception($context, 'local/datacurso_heatmap:viewreport', 'nopermissions', 'error');
        [$status, $body] = snapshot_status_endpoint::error_response($exception);
        $this->assertSame(403, $status);
        $this->assertFalse($body['success']);
        $this->assertSame('accessdenied', $body['errorcode']);
    }

    /**
     * Unavailable report maps to 403.
     *
     * Case: MDL-CTR-002.
     * Case: MDL-INT-012.
     */
    public function test_unavailable_report_maps_to_403(): void {
        $exception = new \moodle_exception('errornotavailable', 'local_datacurso_heatmap');
        [$status, $body] = snapshot_status_endpoint::error_response($exception);
        $this->assertSame(403, $status);
        $this->assertSame('unavailable', $body['errorcode']);
    }

    /**
     * Invalid group maps to 403.
     *
     * Case: MDL-CTR-002.
     */
    public function test_invalid_group_maps_to_403(): void {
        $exception = new \moodle_exception('invalidgroup', 'local_datacurso_heatmap');
        [$status, $body] = snapshot_status_endpoint::error_response($exception);
        $this->assertSame(403, $status);
        $this->assertSame('invalidgroup', $body['errorcode']);
    }

    /**
     * Invalid sesskey maps to 403.
     *
     * Case: MDL-CTR-002.
     */
    public function test_invalid_sesskey_maps_to_403(): void {
        $exception = new \moodle_exception('invalidsesskey', 'error');
        [$status, $body] = snapshot_status_endpoint::error_response($exception);
        $this->assertSame(403, $status);
        $this->assertSame('invalidsesskey', $body['errorcode']);
    }

    // Tests for error_response(): 400.

    /**
     * Invalid parameter exception maps to 400.
     *
     * Case: MDL-CTR-002.
     */
    public function test_invalid_parameter_exception_maps_to_400(): void {
        $exception = new \invalid_parameter_exception('bad param');
        [$status, $body] = snapshot_status_endpoint::error_response($exception);
        $this->assertSame(400, $status);
        $this->assertSame('invalidrequest', $body['errorcode']);
    }

    public function test_missingparam_maps_to_400(): void {
        $exception = new \moodle_exception('missingparam', 'error', '', 'since');
        [$status, $body] = snapshot_status_endpoint::error_response($exception);
        $this->assertSame(400, $status);
        $this->assertSame('invalidrequest', $body['errorcode']);
    }

    /**
     * Invalidrequest maps to 400.
     *
     * Case: MDL-CTR-002.
     */
    public function test_invalidrequest_maps_to_400(): void {
        $exception = new \moodle_exception('invalidrequest', 'local_datacurso_heatmap');
        [$status, $body] = snapshot_status_endpoint::error_response($exception);
        $this->assertSame(400, $status);
        $this->assertSame('invalidrequest', $body['errorcode']);
    }

    public function test_missing_course_maps_to_400(): void {
        $exception = new \dml_missing_record_exception('course');
        [$status, $body] = snapshot_status_endpoint::error_response($exception);
        $this->assertSame(400, $status);
        $this->assertSame('invalidrequest', $body['errorcode']);
    }

    // Tests for error_response(): 500.

    /**
     * An unmapped moodle exception falls back to 500.
     *
     * Case: MDL-CTR-002.
     */
    public function test_an_unmapped_moodle_exception_falls_back_to_500(): void {
        $exception = new \moodle_exception('generalexceptionmessage', 'error', '', 'boom');
        [$status, $body] = snapshot_status_endpoint::error_response($exception);
        $this->assertSame(500, $status);
        $this->assertSame('statusfailed', $body['errorcode']);
    }

    public function test_a_generic_throwable_falls_back_to_500(): void {
        [$status, $body] = snapshot_status_endpoint::error_response(new \RuntimeException('unexpected'));
        $this->assertSame(500, $status);
        $this->assertFalse($body['success']);
        $this->assertSame('statusfailed', $body['errorcode']);
    }

    public function test_a_dml_exception_that_is_not_a_missing_record_falls_back_to_500(): void {
        [$status, $body] = snapshot_status_endpoint::error_response(new \dml_exception('dmlwriteexception'));
        $this->assertSame(500, $status);
        $this->assertSame('statusfailed', $body['errorcode']);
    }
}
