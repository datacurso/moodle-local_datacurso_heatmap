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
 * Decodes the JSON list the browser tracker sends, before the ingestor validates each item.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class visit_payload {
    /** @var int Maximum length, in bytes, of the JSON text of one send. */
    public const MAX_LENGTH = 32768;

    /** @var int Maximum nesting depth of the JSON text (list, visit, readings, reading). */
    private const MAX_DEPTH = 8;

    /**
     * Decode the JSON text of one send into a list of untrusted items.
     *
     * @param string $raw JSON text as received.
     * @return array The decoded items; each one still needs the ingestor's own validation.
     * @throws \invalid_parameter_exception When the text is too long, is not JSON or is not a list.
     */
    public static function decode(string $raw): array {
        if (strlen($raw) > self::MAX_LENGTH) {
            throw new \invalid_parameter_exception('Visit list exceeds maximum length.');
        }
        $items = json_decode($raw, true, self::MAX_DEPTH);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \invalid_parameter_exception('Visit list is not valid JSON.');
        }
        $trimmed = ltrim($raw);
        if (!is_array($items) || !str_starts_with($trimmed, '[')) {
            throw new \invalid_parameter_exception('Visit list must be a JSON array.');
        }
        return $items;
    }
}
