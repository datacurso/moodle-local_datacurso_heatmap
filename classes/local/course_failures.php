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
 * Courses whose calculation failed, kept in the state table so the health tab can list them.
 *
 * Two rows per failing course and calculation: `fail_<calc>_<courseid>` (consecutive failures) and
 * `failat_<calc>_<courseid>` (last failure time). A course's rows are removed as soon as it
 * calculates fine again. Only counts and times are stored, never the exception message.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class course_failures {
    /** @var string Institutional view calculation. */
    public const CALC_INST = 'inst';

    /** @var string Per-course stored figures calculation. */
    public const CALC_SNAP = 'snap';

    /** @var int Most entries listed. */
    public const LIMIT = 50;

    /** @var string Table of the state rows. */
    private const TABLE = 'local_datacurso_heatmap_state';

    /**
     * Note one more consecutive failure of a course.
     *
     * @param string $calc Calculation, {@see self::CALC_INST} or {@see self::CALC_SNAP}.
     * @param int $courseid Course id.
     * @return void
     */
    public static function record_failure(string $calc, int $courseid): void {
        state::increment("fail_{$calc}_{$courseid}");
        state::set("failat_{$calc}_{$courseid}", time());
    }

    /**
     * Forget the failures of a course that calculated fine.
     *
     * @param string $calc Calculation.
     * @param int $courseid Course id.
     * @return void
     */
    public static function clear(string $calc, int $courseid): void {
        global $DB;
        $DB->delete_records_list(self::TABLE, 'name', ["fail_{$calc}_{$courseid}", "failat_{$calc}_{$courseid}"]);
    }

    /**
     * Forget every failure of a course, for both calculations (the course was deleted).
     *
     * @param int $courseid Course id.
     * @return void
     */
    public static function clear_course(int $courseid): void {
        self::clear(self::CALC_INST, $courseid);
        self::clear(self::CALC_SNAP, $courseid);
    }

    /**
     * The failing courses, newest failure first.
     *
     * @param int $limit Most entries returned.
     * @return array[] Entries of courseid, calc, count and lastfailed.
     *      Shape: list<array{courseid: int, calc: string, count: int, lastfailed: int}>.
     */
    public static function list(int $limit = self::LIMIT): array {
        global $DB;
        $rows = $DB->get_records_select(
            self::TABLE,
            $DB->sql_like('name', ':pattern'),
            ['pattern' => 'failat\\_%'],
            'value DESC, id DESC',
            'name, value',
            0,
            $limit
        );
        $entries = [];
        foreach ($rows as $row) {
            if (!preg_match('/^failat_(inst|snap)_(\d+)$/', $row->name, $m)) {
                continue;
            }
            $entries[] = [
                'courseid' => (int) $m[2],
                'calc' => $m[1],
                'count' => state::get("fail_{$m[1]}_{$m[2]}", 1),
                'lastfailed' => (int) $row->value,
            ];
        }
        return $entries;
    }
}
