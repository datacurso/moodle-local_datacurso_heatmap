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
 * Runs a real plugin entry point (ajax/*.php, export.php, ...) inside the test process.
 *
 * The script file itself is executed: request parameters go through $_POST/$_GET exactly as a
 * browser would send them, and the HTTP status and printed body are captured. Config.php is
 * already loaded by the PHPUnit bootstrap, so the script's own require_once is a no-op; the only
 * side effect to neutralise is the script redefining AJAX_SCRIPT/READ_ONLY_SESSION, which the
 * bootstrap has already defined.
 *
 * Paths that call exit() (the POST-only 405 guard) or die() (send_file) cannot run in-process;
 * those stay covered by the source-order guards.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait endpoint_runner {
    /**
     * Execute one entry point and capture its response.
     *
     * @param string $script Path relative to the plugin root, e.g. 'ajax/save_batch.php'.
     * @param array $params Request parameters.
     * @param string $method HTTP method; POST parameters go to $_POST, GET ones to $_GET.
     * @param bool $withsesskey Whether to add the current user's valid sesskey.
     * @return array{status: int, body: mixed, raw: string} HTTP status, decoded JSON body and raw output.
     */
    protected function run_endpoint(string $script, array $params, string $method = 'POST', bool $withsesskey = true): array {
        // The scripts read and write these globals at file scope.
        global $CFG, $DB, $PAGE, $OUTPUT, $USER, $SESSION, $COURSE, $SITE;

        if ($withsesskey) {
            $params['sesskey'] = sesskey();
        }
        $_SERVER['REQUEST_METHOD'] = $method;
        $_POST = $method === 'POST' ? $params : [];
        $_GET = $method === 'POST' ? [] : $params;
        // A fresh request gets a fresh page: fixtures (welcome emails on enrolment) or an earlier
        // call may already have set up the theme, after which require_login() cannot set the course.
        $OUTPUT = new \bootstrap_renderer();
        $PAGE = new \moodle_page();

        // The PHPUnit runner has already printed output, so headers count as sent. From PHP 8.3
        // http_response_code() then refuses to set the code and warns instead; older versions set
        // it silently in the CLI. The handler keeps the code each refused call asked for, so the
        // status is captured the same way on every PHP version.
        $refusedstatus = null;
        set_error_handler(static function (int $errno, string $message) use (&$refusedstatus): bool {
            if (str_contains($message, 'Cannot set response code')) {
                foreach (debug_backtrace(0) as $frame) {
                    if (($frame['function'] ?? '') === 'http_response_code' && isset($frame['args'][0])) {
                        $refusedstatus = (int) $frame['args'][0];
                        break;
                    }
                }
                return true;
            }
            // The bootstrap already defined these request constants, and header() cannot send
            // anything either. Anything else is a real error.
            return str_contains($message, 'already defined') || str_contains($message, 'Cannot modify header information');
        }, E_WARNING);
        ob_start();
        try {
            http_response_code(200);
            require(__DIR__ . '/../../' . $script);
        } finally {
            $raw = (string) ob_get_clean();
            restore_error_handler();
            $_POST = [];
            $_GET = [];
        }

        return [
            'status' => $refusedstatus ?? (int) http_response_code(),
            'body' => json_decode($raw, true),
            'raw' => $raw,
        ];
    }
}
