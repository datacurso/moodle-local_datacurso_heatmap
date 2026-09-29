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

defined('MOODLE_INTERNAL') || die();

/**
 * Detects whether the standard logstore reader is available, and for how long.
 *
 * The aggregator's "alcance" (views) metric is sourced entirely from
 * `course_module_viewed` events in the standard logstore (D3): this class is the single place
 * that knows whether that source currently exists and how far back it reaches, so both the
 * aggregator (to skip the logstore stage cleanly) and, later, the report/health panel (to show a
 * partial-data notice) read the same detection logic instead of duplicating it.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class logstore {
    /**
     * Whether the standard logstore reader is currently enabled on this site.
     *
     * Always reloads the log manager rather than trusting its process-cached singleton: this is
     * called at most once per aggregator run (every few minutes), so the reload cost is
     * negligible, and it avoids a footgun where an admin disabling/enabling
     * `tool_log`'s `logstore_standard` mid-request (as PHPUnit tests routinely do) would
     * otherwise see stale results for the rest of the process.
     *
     * @return bool True if `logstore_standard` is a registered, enabled sql_reader.
     */
    public static function is_enabled(): bool {
        return self::standard_reader() !== null;
    }

    /**
     * The standard logstore's configured retention, in days.
     *
     * @return int Days of history kept, or 0 meaning "never deleted" (unlimited).
     */
    public static function loglifetime_days(): int {
        return (int) get_config('logstore_standard', 'loglifetime');
    }

    /**
     * Whether the logstore is enabled and its retention covers a range of this many days.
     *
     * @param int $rangedays Width, in days, of the report's selected date range.
     * @return bool True if the logstore can fully answer "alcance" for that whole range.
     */
    public static function covers_days(int $rangedays): bool {
        if (!self::is_enabled()) {
            return false;
        }
        $lifetime = self::loglifetime_days();
        return $lifetime === 0 || $lifetime >= $rangedays;
    }

    /**
     * Find the enabled `logstore_standard` reader, if any.
     *
     * @return \core\log\sql_reader|null
     */
    private static function standard_reader(): ?\core\log\sql_reader {
        $manager = get_log_manager(true);
        foreach ((array) $manager->get_readers('core\log\sql_reader') as $reader) {
            if ($reader instanceof \logstore_standard\log\store) {
                return $reader;
            }
        }
        return null;
    }
}
