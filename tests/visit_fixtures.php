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
 * Shared fixture for stored visit rows (one row per page visit).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait visit_fixtures {
    /** @var int Monotonic suffix that keeps every generated visit id unique. */
    private static int $visitsequence = 0;

    /**
     * Insert one stored visit row as the ingestor would have written it.
     *
     * Every field can be overridden. `timemodified` defaults to `timecreated`, and the visit
     * defaults to not merged yet (merged counters at 0).
     *
     * @param int $courseid Course id.
     * @param int $userid User id.
     * @param array $fields Fields to set or override.
     * @return int New row id.
     */
    protected function insert_visit(int $courseid, int $userid, array $fields = []): int {
        global $DB;
        self::$visitsequence++;
        $record = array_replace([
            'courseid' => $courseid,
            'userid' => $userid,
            'cmid' => null,
            'visitid' => sprintf('dddddddd-dddd-4ddd-8ddd-%012d', self::$visitsequence),
            'lastseq' => 1,
            'seconds' => 0,
            'maxscroll' => 0,
            'rageclicks' => 0,
            'deadclicks' => 0,
            'mergedseconds' => 0,
            'mergedrage' => 0,
            'mergeddead' => 0,
            'timecreated' => time(),
        ], $fields);
        $record['timemodified'] = $record['timemodified'] ?? $record['timecreated'];
        $record['element_selector'] = $record['element_selector']
            ?? ($record['cmid'] === null ? '#region-main' : '#module-' . $record['cmid']);
        return (int) $DB->insert_record('local_datacurso_heatmap_logs', (object) $record);
    }
}
