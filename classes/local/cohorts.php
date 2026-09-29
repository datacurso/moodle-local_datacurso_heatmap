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
 * Grade-based cohorts: "high" and "at risk" buckets of the trackable population, computed over
 * the course's own aggregate grade item (spec P1/Cohorts).
 *
 * A student with no final grade for the course is excluded from BOTH buckets — this is enforced
 * simply by never selecting them (the underlying SQL filters `finalgrade IS NOT NULL`), not by a
 * later subtraction, so there is no way for a NULL-grade student to leak into either bucket.
 *
 * Every bucket is subject to k-anonymity ({@see config::min_cohort_size()}): a bucket with fewer
 * contributing students than the configured floor is returned with its `userids` emptied and
 * `suppressed` set, rather than partial/inferred data (spec P1/k-Anonymity Suppression).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class cohorts {
    /**
     * Compute the high/at-risk cohorts for a course, optionally restricted to one group.
     *
     * @param int $courseid Course ID.
     * @param int $groupid Group ID, or 0 for the whole course.
     * @return array{available: bool, needsupdate: bool, high: array, risk: array}
     */
    public static function compute(int $courseid, int $groupid = 0): array {
        global $DB;

        report::require_group_scope($courseid, $groupid);

        $item = $DB->get_record('grade_items', ['courseid' => $courseid, 'itemtype' => 'course']);
        // No course grade item, or a degenerate min/max range: the selector cannot be computed
        // (spec P1/No course grade_item disables the selector).
        if (!$item || (float) $item->grademax <= (float) $item->grademin) {
            return self::disabled_result();
        }

        $trackable = array_flip(population::trackable_userids($courseid, $groupid));
        $needsupdate = (bool) $item->needsupdate;
        if (!$trackable) {
            return self::empty_result($needsupdate);
        }

        $records = $DB->get_records('grade_grades', ['itemid' => $item->id], '', 'userid, finalgrade');
        $highpct = config::cohort_high_pct();
        $riskpct = config::cohort_risk_pct();
        $range = (float) $item->grademax - (float) $item->grademin;

        $high = [];
        $risk = [];
        foreach ($records as $record) {
            if ($record->finalgrade === null || !isset($trackable[(int) $record->userid])) {
                continue;
            }
            $pct = ((float) $record->finalgrade - (float) $item->grademin) / $range * 100;
            if ($pct >= $highpct) {
                $high[] = (int) $record->userid;
            } else if ($pct < $riskpct) {
                $risk[] = (int) $record->userid;
            }
            // Otherwise the student falls in the unnamed "mid" band: counted in neither cohort.
        }

        return [
            'available' => true,
            'needsupdate' => $needsupdate,
            'high' => self::bucket($high),
            'risk' => self::bucket($risk),
        ];
    }

    /**
     * Cohort selector metadata WITHOUT userids (report-snapshots change): the persisted
     * `cohortmeta` snapshot must never carry per-student identity (spec/Privacy), unlike
     * {@see self::compute()}'s own `userids`, which report::matrix() still needs for its per-cohort
     * filtering and is never itself persisted.
     *
     * @param int $courseid Course ID.
     * @param int $groupid Group ID, or 0 for the whole course.
     * @return array{available: bool, needsupdate: bool, high: array{count:int,suppressed:bool},
     *      risk: array{count:int,suppressed:bool}}
     */
    public static function meta(int $courseid, int $groupid = 0): array {
        report::require_group_scope($courseid, $groupid);
        if (!snapshot::available() && !snapshot::building()) {
            return self::meta_uncached($courseid, $groupid);
        }
        // Window-less kind: persisted as `cohortmeta:-` with windowstart = windowend = 0.
        return snapshot::fetch('cohortmeta', get_course($courseid), 0, 0, $groupid,
            fn() => self::meta_uncached($courseid, $groupid));
    }

    /**
     * {@see self::meta()}'s actual computation, never routed through the snapshot layer.
     *
     * @param int $courseid Course ID.
     * @param int $groupid Group ID, or 0 for the whole course.
     * @return array
     */
    private static function meta_uncached(int $courseid, int $groupid): array {
        $full = self::compute($courseid, $groupid);
        return [
            'available' => $full['available'],
            'needsupdate' => $full['needsupdate'],
            'high' => ['count' => $full['high']['count'], 'suppressed' => $full['high']['suppressed']],
            'risk' => ['count' => $full['risk']['count'], 'suppressed' => $full['risk']['suppressed']],
        ];
    }

    /**
     * Build one bucket's output, suppressing it under the k-anonymity floor.
     *
     * @param int[] $userids Contributing user ids.
     * @return array{userids: int[], count: int, suppressed: bool}
     */
    private static function bucket(array $userids): array {
        $count = count($userids);
        $suppressed = $count < config::min_cohort_size();
        return [
            'userids' => $suppressed ? [] : $userids,
            'count' => $count,
            'suppressed' => $suppressed,
        ];
    }

    /**
     * Result shape when the selector is disabled (no usable course grade item).
     *
     * @return array{available: bool, needsupdate: bool, high: array, risk: array}
     */
    private static function disabled_result(): array {
        return [
            'available' => false,
            'needsupdate' => false,
            'high' => self::bucket([]),
            'risk' => self::bucket([]),
        ];
    }

    /**
     * Result shape when the grade item is usable but there is no trackable population to bucket.
     *
     * @param bool $needsupdate Whether the course grade item needs a gradebook recalculation.
     * @return array{available: bool, needsupdate: bool, high: array, risk: array}
     */
    private static function empty_result(bool $needsupdate): array {
        return [
            'available' => true,
            'needsupdate' => $needsupdate,
            'high' => self::bucket([]),
            'risk' => self::bucket([]),
        ];
    }
}
