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

namespace local_datacurso_heatmap\local\ai;

use local_datacurso_heatmap\local\names;

/**
 * Findings of the report as data for the AI: the rule, its severity, what it is about, the
 * measured value against its reference and the possible causes as short labels.
 *
 * The finding's rendered paragraph is left out on purpose: the AI assistant replaces long free
 * text by placeholders at its strictest anonymisation level, and the figures already say what
 * the paragraph says.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class finding_rows {
    /** @var array<string,int> Severity => order, most severe first. */
    private const SEVERITY_ORDER = ['high' => 0, 'warn' => 1, 'info' => 2];

    /**
     * Shape finding structs for the AI, most severe first.
     *
     * @param array $findings Finding structs from {@see \local_datacurso_heatmap\local\findings}.
     * @param \stdClass $course Course record.
     * @return array[] Finding rows.
     */
    public static function export(array $findings, \stdClass $course): array {
        $modinfo = get_fast_modinfo($course);
        $rows = [];
        foreach ($findings as $finding) {
            $rows[] = self::row($finding, $course, $modinfo);
        }
        usort($rows, [self::class, 'compare']);
        return $rows;
    }

    /**
     * Order two rows: most severe first, otherwise as the report lists them.
     *
     * @param array $a Row.
     * @param array $b Row.
     * @return int
     */
    private static function compare(array $a, array $b): int {
        $ordera = self::SEVERITY_ORDER[$a['severity']] ?? 3;
        $orderb = self::SEVERITY_ORDER[$b['severity']] ?? 3;
        return $ordera <=> $orderb;
    }

    /**
     * One finding row.
     *
     * @param array $finding Finding struct.
     * @param \stdClass $course Course record.
     * @param \course_modinfo $modinfo Course modinfo.
     * @return array
     */
    private static function row(array $finding, \stdClass $course, \course_modinfo $modinfo): array {
        $sectionid = $finding['sectionid'] ?? null;
        $cmid = null;
        $activity = '';
        if ($sectionid === null && !empty($finding['cmid']) && isset($modinfo->cms[$finding['cmid']])) {
            $cmid = (int) $finding['cmid'];
            $activity = names::cm($modinfo->cms[$cmid]);
        }
        $cohort = $finding['cohort'] ?? '';
        $scope = self::scope($cohort);
        $type = (string) $finding['type'];
        $label = get_string('finding:type:' . $type, 'local_datacurso_heatmap');
        $causes = self::causes($finding['suggestedcauses'] ?? []);
        return [
            'type' => $type,
            'label' => $label,
            'severity' => (string) $finding['severity'],
            'cmid' => $cmid,
            'activity' => $activity,
            'sectionid' => self::section_id($sectionid),
            'section' => self::section_name($sectionid, $course, $modinfo),
            'cohort' => (string) $cohort,
            'scope' => $scope,
            'metric' => (string) $finding['metric'],
            'value' => (float) $finding['value'],
            'baseline' => (float) $finding['baseline'],
            'causes' => $causes,
        ];
    }

    /**
     * Whom a finding was computed over: every student of the group or course, or one grade level.
     *
     * @param mixed $cohort Grade level of the finding, or '' when it is about every student.
     * @return string allstudents or gradelevel.
     */
    private static function scope($cohort): string {
        if ((string) $cohort === '') {
            return 'allstudents';
        }
        return 'gradelevel';
    }

    /**
     * Section id of a section finding, or null.
     *
     * @param mixed $sectionid Section id or null.
     * @return int|null
     */
    private static function section_id($sectionid): ?int {
        if ($sectionid === null) {
            return null;
        }
        return (int) $sectionid;
    }

    /**
     * Section name of a section finding, or ''.
     *
     * @param mixed $sectionid Section id or null.
     * @param \stdClass $course Course record.
     * @param \course_modinfo $modinfo Course modinfo.
     * @return string
     */
    private static function section_name($sectionid, \stdClass $course, \course_modinfo $modinfo): string {
        if ($sectionid === null) {
            return '';
        }
        $section = $modinfo->get_section_info_by_id((int) $sectionid);
        if ($section === null) {
            return '';
        }
        return names::section($course, $section);
    }

    /**
     * Possible causes as short localized labels.
     *
     * @param string[] $ids Cause ids.
     * @return string[]
     */
    private static function causes(array $ids): array {
        $labels = [];
        foreach ($ids as $id) {
            $labels[] = get_string('finding:cause:' . $id, 'local_datacurso_heatmap');
        }
        return $labels;
    }

    /**
     * Keep only the findings that name one activity.
     *
     * @param array[] $rows Finding rows from {@see self::export()}.
     * @param int $cmid Course module id.
     * @return array[]
     */
    public static function for_activity(array $rows, int $cmid): array {
        $matching = array_filter($rows, fn(array $row): bool => $row['cmid'] === $cmid);
        return array_values($matching);
    }
}
