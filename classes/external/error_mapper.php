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
 * The closed list of errors the report page's web service functions answer with.
 *
 * The browser only ever gets an error code of this plugin with its own message: never the
 * capability that was missing, an SQL error, an exception message or debugging details.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class error_mapper {
    /** @var string Component of every error code. */
    private const COMPONENT = 'local_datacurso_heatmap';

    /**
     * The client-safe exception for an error raised while answering a request.
     *
     * @param \Throwable $exception The error raised.
     * @param string[] $clientcodes Error codes of this plugin the caller may see as they are.
     * @param string $fallback Error code for anything that is not a Moodle exception.
     * @return \moodle_exception
     */
    public static function client_exception(\Throwable $exception, array $clientcodes, string $fallback): \moodle_exception {
        if ($exception instanceof \required_capability_exception) {
            return self::exception('accessdenied');
        }
        if (!$exception instanceof \moodle_exception) {
            return self::exception($fallback);
        }
        $known = $exception->module === self::COMPONENT && in_array($exception->errorcode, $clientcodes, true);
        if ($known) {
            return self::exception($exception->errorcode, $exception->a);
        }
        return self::exception('invalidrequest');
    }

    /**
     * An exception with one of the plugin's client error codes.
     *
     * @param string $errorcode Error code, a string of the plugin.
     * @param mixed $a Values of the message.
     * @return \moodle_exception
     */
    public static function exception(string $errorcode, $a = null): \moodle_exception {
        return new \moodle_exception($errorcode, self::COMPONENT, '', $a);
    }
}
