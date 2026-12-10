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
 * The rows of the course map's activities table for the Report Builder system report: the same
 * figures as the map (the map period, group and grade level, the minimum group size and the group
 * access of the viewer), one record per activity in the order of the course, ready to fill
 * {@see rows_table}.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class activity_rows {
    /** @var string Temporary table of the rows. */
    public const TABLE = 'local_datacurso_heatmap_act';

    /** @var array<string, string> Columns of the temporary table. */
    public const FIELDS = [
        'position' => rows_table::INT,
        'cmid' => rows_table::INT,
        'name' => rows_table::CHAR,
        'sectionname' => rows_table::CHAR,
        'typename' => rows_table::CHAR,
        'reached' => rows_table::INT,
        'reachpct' => rows_table::INT,
        'views' => rows_table::INT,
        'avgseconds' => rows_table::INT,
        'scroll' => rows_table::INT,
    ];

    /**
     * The records of the activities of the map, none when the viewer has no group, the data is
     * still being prepared or the group is under the minimum size.
     *
     * @param \stdClass $course Course.
     * @param array $raw Raw view state values (see {@see view_state::from_array()}).
     * @return array<int, array<string, mixed>>
     */
    public static function records(\stdClass $course, array $raw): array {
        $state = view_state::from_array($course, $raw);
        if ($state->group_empty('map')) {
            return [];
        }
        $tab = $state->tab('map');
        try {
            $matrix = report::matrix(
                $course,
                (int) $tab['dates']['start'],
                (int) $tab['dates']['end'],
                (int) $tab['group']['groupid'],
                (string) $tab['cohort']
            );
        } catch (snapshot_pending $exception) {
            return [];
        }
        if ($matrix['suppressed']) {
            return [];
        }
        $records = [];
        foreach (course_map::build($course)['cms'] as $cmid => $cm) {
            if (!$cm['trackable']) {
                continue;
            }
            $row = $matrix['metrics'][$cmid] ?? [];
            $reached = (int) ($row['reach'] ?? 0);
            $timereach = (int) ($row['timereach'] ?? 0);
            $measured = $timereach > 0 && (float) ($row['seconds'] ?? 0) > 0;
            $records[] = [
                'position' => count($records),
                'cmid' => (int) $cmid,
                'name' => rows_table::fit((string) $cm['name']),
                'sectionname' => rows_table::fit($cm['sectionname'] ?? null),
                'typename' => rows_table::fit(get_string('modulename', (string) $cm['modname'])),
                'reached' => $reached,
                'reachpct' => (int) round(report::reach_share($reached, (int) $matrix['population'])),
                'views' => (int) ($row['views'] ?? 0),
                'avgseconds' => $measured ? (int) round((float) $row['seconds'] / $timereach) : null,
                'scroll' => (int) ($row['scrollreach'] ?? 0) > 0 ? (int) round((float) $row['scroll']) : null,
            ];
        }
        return $records;
    }
}
