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

use local_datacurso_heatmap\output\report_page;

/**
 * The rows of the Before / after table for the Report Builder system report: the comparison the
 * tab already computes (consent, groups and the minimum group size applied), one record per
 * activity, ready to fill {@see rows_table}.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class compare_rows {
    /** @var string Temporary table of the rows. */
    public const TABLE = 'local_datacurso_heatmap_cmp';

    /** @var array<string, string> Columns of the temporary table. */
    public const FIELDS = [
        'cmid' => rows_table::INT,
        'name' => rows_table::CHAR,
        'sectionname' => rows_table::CHAR,
        'reachbefore' => rows_table::INT,
        'reachafter' => rows_table::INT,
        'deltareachpp' => rows_table::DECIMAL,
        'viewsbefore' => rows_table::INT,
        'viewsafter' => rows_table::INT,
        'timebefore' => rows_table::INT,
        'timeafter' => rows_table::INT,
        'changestatus' => rows_table::CHAR,
        'changetext' => rows_table::CHAR,
        'changemeaning' => rows_table::CHAR,
    ];

    /**
     * The records of the activities of a comparison, none when it is pending, empty, hidden for
     * privacy or out of the viewer's reach.
     *
     * @param \stdClass $course Course.
     * @param array $raw Raw view state values (see {@see view_state::from_array()}).
     * @return array<int, array<string, mixed>>
     */
    public static function records(\stdClass $course, array $raw): array {
        $state = view_state::from_array($course, $raw);
        try {
            $data = tab_data::load($state, 'compare', time());
        } catch (\moodle_exception $exception) {
            return [];
        }
        if ($data['noaccess'] || $data['pending'] !== null || ($data['raw']['compare'] ?? null) === null) {
            return [];
        }
        $tab = $state->tab('compare');
        $page = new report_page($course, 'alcance', (string) $tab['cohort'], (int) $tab['group']['groupid'], []);
        $context = $page->compare_context($data['raw']['compare']);
        $records = [];
        // With one period empty the table lists the figures of the other, the empty side and the change
        // without a value (null reads "No data").
        $int = static fn(mixed $value): ?int => $value === null ? null : (int) $value;
        foreach (($context['rows'] ?? []) ?: ($context['partialrows'] ?? []) as $row) {
            $records[] = [
                'cmid' => (int) $row['cmid'],
                'name' => rows_table::fit((string) $row['name']),
                'sectionname' => rows_table::fit($row['sectionname'] ?? null),
                'reachbefore' => $int($row['beforereachpct']),
                'reachafter' => $int($row['afterreachpct']),
                'deltareachpp' => $row['deltareachpp'] === null ? null : (float) $row['deltareachpp'],
                'viewsbefore' => $int($row['beforeviews']),
                'viewsafter' => $int($row['afterviews']),
                'timebefore' => $row['beforetimeknown'] ? (int) $row['beforeavgseconds'] : null,
                'timeafter' => $row['aftertimeknown'] ? (int) $row['afteravgseconds'] : null,
                'changestatus' => (string) $row['changestatus'],
                'changetext' => rows_table::fit((string) $row['changebadge']),
                'changemeaning' => rows_table::fit((string) $row['changemeaning']),
            ];
        }
        return $records;
    }
}
