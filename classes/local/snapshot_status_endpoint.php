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
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle. If not, see <http://www.gnu.org/licenses/>.

namespace local_datacurso_heatmap\local;

/**
 * Input validation and HTTP status-code mapping for ajax/snapshot_status.php (design D12: "the
 * logic moves to local\snapshot_status_endpoint ... so the mapping can be unit-tested" -- that
 * AJAX_SCRIPT entry point cannot itself be bootstrapped inside PHPUnit, the same constraint
 * documented on {@see \local_datacurso_heatmap\snapshot_status_guard_test}).
 *
 * Status codes (spec "Status codes reflect auth/capability failures" + "Input validation on
 * snapshot_status.php"):
 * - 401: not logged in / expired session ({@see \require_login_exception} and its subclass
 *   {@see \require_login_session_timeout_exception}, checked BEFORE the generic moodle_exception
 *   catch-all).
 * - 403: missing capability ({@see \required_capability_exception}), an unavailable report
 *   ('errornotavailable'), or a bad group filter ('invalidgroup', 'invalidsesskey').
 * - 400: malformed input ({@see \invalid_parameter_exception}, 'missingparam', this class's own
 *   'invalidrequest', or a missing course, {@see \dml_missing_record_exception}).
 * - 500: anything else, never leaked to the client beyond a generic error code.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class snapshot_status_endpoint {
    /** @var int Maximum number of keys accepted in a single poll (spec: "at most 10 keys"). */
    public const MAX_KEYS = 10;

    /** @var string Full-viewkey shape a client may ask about: "kind:relative-or-custom-id". */
    public const KEY_PATTERN = '/^[a-z]+:[a-z0-9:-]+$/';

    /**
     * Validate a poll request's own parameters, once auth/sesskey/availability have already
     * passed (design: "runs after auth/sesskey/availability"). Never returns a value -- a passing
     * request simply falls through; anything invalid throws.
     *
     * @param array $keys Raw `keys` array from the request (design: 1-10 keys, each matching
     *                    {@see self::KEY_PATTERN}).
     * @param int $since Requested cutoff timestamp; must be >= 0.
     * @param int $groupid Requested group id; must be >= 0.
     * @throws \moodle_exception errorcode 'invalidrequest' (local_datacurso_heatmap) on any failure.
     */
    public static function validate(array $keys, int $since, int $groupid): void {
        if (count($keys) < 1 || count($keys) > self::MAX_KEYS) {
            throw new \moodle_exception('invalidrequest', 'local_datacurso_heatmap');
        }
        foreach ($keys as $key) {
            if (!is_string($key) || !preg_match(self::KEY_PATTERN, $key)) {
                throw new \moodle_exception('invalidrequest', 'local_datacurso_heatmap');
            }
        }
        if ($since < 0 || $groupid < 0) {
            throw new \moodle_exception('invalidrequest', 'local_datacurso_heatmap');
        }
    }

    /**
     * Map a caught exception to its documented `[http status, JSON body]` pair. Order matters:
     * the session-timeout subclass is checked BEFORE its own parent class, and every specific
     * exception class/errorcode is checked before the generic moodle_exception/500 fallbacks.
     *
     * @param \Throwable $exception The exception caught around the endpoint's own request handling.
     * @return array{0: int, 1: array{success: bool, errorcode: string}}
     */
    public static function error_response(\Throwable $exception): array {
        if ($exception instanceof \require_login_session_timeout_exception) {
            return [401, self::body('sessiontimeout')];
        }
        if ($exception instanceof \require_login_exception) {
            return [401, self::body('requirelogin')];
        }
        if ($exception instanceof \required_capability_exception) {
            return [403, self::body('accessdenied')];
        }
        if ($exception instanceof \invalid_parameter_exception) {
            return [400, self::body('invalidrequest')];
        }
        if ($exception instanceof \dml_missing_record_exception) {
            return [400, self::body('invalidrequest')];
        }
        if ($exception instanceof \moodle_exception) {
            $errorcode = $exception->errorcode;
            if ($errorcode === 'errornotavailable') {
                return [403, self::body('unavailable')];
            }
            if (in_array($errorcode, ['invalidgroup', 'invalidsesskey'], true)) {
                return [403, self::body($errorcode)];
            }
            if (in_array($errorcode, ['missingparam', 'invalidrequest'], true)) {
                return [400, self::body('invalidrequest')];
            }
        }
        return [500, self::body('statusfailed')];
    }

    /**
     * Build the standard `{success: false, errorcode: ...}` JSON body.
     *
     * @param string $errorcode Client-facing error code.
     * @return array{success: bool, errorcode: string}
     */
    private static function body(string $errorcode): array {
        return ['success' => false, 'errorcode' => $errorcode];
    }
}
