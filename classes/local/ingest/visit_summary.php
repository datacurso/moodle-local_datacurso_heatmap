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

namespace local_datacurso_heatmap\local\ingest;

/**
 * Checks the structure of one visit summary sent by the browser tracker and expands it into readings.
 *
 * A summary covers one segment of one page visit: the active seconds measured in that segment,
 * the deepest scroll reached so far (or null when it did not grow) and, only when frustration
 * capture is on, its rage and dead click readings.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class visit_summary {
    /** @var int Maximum frustration readings carried by one visit summary. */
    public const MAX_FRUSTRATION = 20;

    /** @var string[] Reading types a frustration reading may have. */
    private const FRUSTRATION_TYPES = ['rageclick', 'deadclick'];

    /**
     * Expand one untrusted visit summary into readings, validating its own structure.
     *
     * The readings still go through {@see reading_validator::validate()}; their `eventid` is the
     * visit id, `seq` the segment number and `slot` their place within the segment.
     *
     * @param mixed $visit Untrusted decoded summary.
     * @return array[] Readings, possibly empty.
     * @throws \invalid_parameter_exception When the summary or one of its readings is malformed.
     */
    public static function expand($visit): array {
        self::require_valid_structure($visit);

        $readings = [];
        if ($visit['seconds'] >= 0.01) {
            $readings[] = self::reading($visit, 'time', 'time', $visit['seconds']);
        }
        if (isset($visit['scroll'])) {
            $readings[] = self::reading($visit, 'scroll', 'scroll', $visit['scroll']);
        }
        $frustration = self::frustration_readings($visit);
        return array_merge($readings, $frustration);
    }

    /**
     * Require the fields and value types of a summary.
     *
     * @param mixed $visit Untrusted decoded summary.
     * @return void
     * @throws \invalid_parameter_exception
     */
    private static function require_valid_structure($visit): void {
        if (
            !is_array($visit) || !isset($visit['visitid'], $visit['seq']) ||
                !array_key_exists('seconds', $visit) || !array_key_exists('cmid', $visit) ||
                !is_string($visit['visitid']) || !preg_match(reading_validator::UUID_PATTERN, $visit['visitid']) ||
                !is_int($visit['seq']) || $visit['seq'] < 1 ||
                (!is_int($visit['seconds']) && !is_float($visit['seconds'])) ||
                $visit['seconds'] < 0 || $visit['seconds'] > reading_validator::MAX_TIME_VALUE ||
                (isset($visit['scroll']) && !is_int($visit['scroll']) && !is_float($visit['scroll'])) ||
                (isset($visit['chapterid']) && (!is_int($visit['chapterid']) || $visit['chapterid'] < 0)) ||
                (isset($visit['frustration']) && (!is_array($visit['frustration']) ||
                    !array_is_list($visit['frustration']) ||
                    count($visit['frustration']) > self::MAX_FRUSTRATION))
        ) {
            throw new \invalid_parameter_exception('Invalid heatmap visit.');
        }
    }

    /**
     * Expand the frustration readings of a summary, each in its own slot.
     *
     * @param array $visit Summary with a valid structure.
     * @return array[] Readings.
     * @throws \invalid_parameter_exception When a reading is malformed.
     */
    private static function frustration_readings(array $visit): array {
        $frustration = $visit['frustration'] ?? [];
        $readings = [];
        foreach ($frustration as $index => $reading) {
            if (
                !is_array($reading) || !isset($reading['event_type'], $reading['value'], $reading['element_kind']) ||
                    !in_array($reading['event_type'], self::FRUSTRATION_TYPES, true) ||
                    !is_string($reading['element_kind'])
            ) {
                throw new \invalid_parameter_exception('Invalid heatmap visit.');
            }
            $slot = 'frustration-' . $index;
            $readings[] = self::reading($visit, $slot, $reading['event_type'], $reading['value'], $reading['element_kind']);
        }
        return $readings;
    }

    /**
     * Build one reading of a summary.
     *
     * @param array $visit Summary with a valid structure.
     * @param string $slot Place of the reading within its segment.
     * @param string $type Reading type.
     * @param mixed $value Untrusted reported value.
     * @param string|null $kind Element kind, only for frustration readings.
     * @return array
     */
    private static function reading(array $visit, string $slot, string $type, $value, ?string $kind = null): array {
        $chapterid = $visit['chapterid'] ?? 0;
        $reading = [
            'eventid' => $visit['visitid'],
            'seq' => $visit['seq'],
            'slot' => $slot,
            'event_type' => $type,
            'cmid' => $visit['cmid'],
            'chapterid' => $chapterid,
            'value' => $value,
        ];
        if ($kind !== null) {
            $reading['element_kind'] = $kind;
        }
        return $reading;
    }
}
