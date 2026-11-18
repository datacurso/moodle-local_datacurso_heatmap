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
 * The compare tab's second ("compare with") range, resolved from the "Compare with" choice and
 * the two compare-with dates.
 *
 * The filter form always sends the two dates, prefilled with the previous period it showed, so
 * the choice decides: "previous" ignores them and takes the period of equal length just before
 * the current one ({@see report::default_compare_range()}); "custom" uses them. A request without
 * a known choice (an old link) is custom when it carries a date, as before the choice existed.
 * Overlap with the current period is NOT detected here: {@see report::compare()} validates it
 * (see {@see tab_data::load()}).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class compare_range {
    /** @var string The period of equal length just before the current one. */
    public const PRESET_PREVIOUS = 'previous';

    /** @var string The two submitted compare-with dates. */
    public const PRESET_CUSTOM = 'custom';

    /**
     * Resolve the compare-with range. A teacher who chose "previous", or never touched the
     * compare inputs, gets the previous period, never the "choose two ranges" error, which is
     * reserved for a range they actually submitted.
     *
     * @param string $preset Submitted choice ('' when not sent).
     * @param string $comparefrom Submitted "from" ('' when not sent).
     * @param string $compareto Submitted "to" ('' when not sent).
     * @param array $cmpdates The compare tab's own resolved current period.
     * @return array{dates: ?array, from: string, to: string, error: string, submitted: bool, preset: string}
     */
    public static function resolve(string $preset, string $comparefrom, string $compareto, array $cmpdates): array {
        $hasdates = $comparefrom !== '' || $compareto !== '';
        if ($preset === self::PRESET_PREVIOUS || !$hasdates) {
            return self::previous($cmpdates);
        }
        return self::custom($comparefrom, $compareto);
    }

    /**
     * The previous period of equal length.
     *
     * @param array $cmpdates The compare tab's own resolved current period.
     * @return array{dates: array, from: string, to: string, error: string, submitted: bool, preset: string}
     */
    private static function previous(array $cmpdates): array {
        $dates = report::default_compare_range($cmpdates['from'], $cmpdates['to'], report::MAX_COMPARE_RANGE_DAYS);
        return [
            'dates' => $dates,
            'from' => $dates['from'],
            'to' => $dates['to'],
            'error' => '',
            'submitted' => false,
            'preset' => self::PRESET_PREVIOUS,
        ];
    }

    /**
     * The submitted range; an invalid one stays as typed, with the error string.
     *
     * @param string $comparefrom Submitted "from".
     * @param string $compareto Submitted "to".
     * @return array{dates: ?array, from: string, to: string, error: string, submitted: bool, preset: string}
     */
    private static function custom(string $comparefrom, string $compareto): array {
        $result = [
            'dates' => null,
            'from' => $comparefrom,
            'to' => $compareto,
            'error' => '',
            'submitted' => true,
            'preset' => self::PRESET_CUSTOM,
        ];
        try {
            $dates = report::date_filters($comparefrom, $compareto, report::MAX_COMPARE_RANGE_DAYS);
        } catch (\moodle_exception $exception) {
            $result['error'] = get_string('invalidcomparerange', 'local_datacurso_heatmap');
            return $result;
        }
        $result['dates'] = $dates;
        $result['from'] = $dates['from'];
        $result['to'] = $dates['to'];
        return $result;
    }
}
