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
 * A time span in words ("4 mins 1 sec", "4 minutos 1 segundo"), with the singular or plural of
 * each unit from the report's own strings: some language packs give the plural for both forms of
 * core's units, which reads wrong next to a 1.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class duration {
    /** @var array<string, int> Units from the largest, with their length in seconds. */
    private const UNITS = ['day' => DAYSECS, 'hour' => HOURSECS, 'min' => MINSECS, 'sec' => 1];

    /**
     * Write a duration like core's format_time(): its largest unit and the next one when it is not
     * zero ("2 days 16 hours", "4 mins 1 sec"); zero or less reads "0 min", never "now".
     *
     * @param int $seconds Seconds.
     * @return string
     */
    public static function format(int $seconds): string {
        if ($seconds <= 0) {
            return get_string('duration:zero', 'local_datacurso_heatmap');
        }
        $counts = self::counts($seconds);
        $names = array_keys($counts);
        $nonzero = array_filter($counts);
        $largest = array_key_first($nonzero);
        $first = array_search($largest, $names, true);
        $shown = array_slice($counts, $first, 2, true);
        $kept = array_filter($shown);
        $parts = [];
        foreach ($kept as $unit => $count) {
            $parts[] = self::part($unit, $count);
        }
        return implode(' ', $parts);
    }

    /**
     * The same two largest units as {@see self::format()}, in their short form ("6 min 36 s"),
     * for a big figure where the long words do not fit; zero or less reads "0 min".
     *
     * @param int $seconds Seconds.
     * @return string
     */
    public static function short(int $seconds): string {
        $component = 'local_datacurso_heatmap';
        if ($seconds <= 0) {
            return get_string('duration:short:min', $component, 0);
        }
        $counts = self::counts($seconds);
        $names = array_keys($counts);
        $largest = array_key_first(array_filter($counts));
        $first = array_search($largest, $names, true);
        $kept = array_filter(array_slice($counts, $first, 2, true));
        $parts = [];
        foreach ($kept as $unit => $count) {
            $parts[] = get_string('duration:short:' . $unit, $component, $count);
        }
        return implode(' ', $parts);
    }

    /**
     * The Excel number format of a duration stored as a fraction of a day: minutes and seconds with
     * the same units as {@see self::short()} ("4 min 30 s").
     *
     * @return string
     */
    public static function excel_format(): string {
        $component = 'local_datacurso_heatmap';
        $min = trim(str_replace('M', '', get_string('duration:short:min', $component, 'M')));
        $sec = trim(str_replace('S', '', get_string('duration:short:sec', $component, 'S')));
        return '[m]" ' . $min . ' "ss" ' . $sec . '"';
    }

    /**
     * How many of each unit a duration holds, from the largest.
     *
     * @param int $seconds Seconds.
     * @return array<string, int>
     */
    private static function counts(int $seconds): array {
        $counts = [];
        $remainder = $seconds;
        foreach (self::UNITS as $unit => $length) {
            $counts[$unit] = intdiv($remainder, $length);
            $remainder -= $counts[$unit] * $length;
        }
        return $counts;
    }

    /**
     * One unit with its count, singular for one.
     *
     * @param string $unit Unit name.
     * @param int $count Count.
     * @return string
     */
    private static function part(string $unit, int $count): string {
        $key = 'duration:' . $unit . 's';
        if ($count === 1) {
            $key = 'duration:' . $unit;
        }
        return get_string($key, 'local_datacurso_heatmap', $count);
    }
}
