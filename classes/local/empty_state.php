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

use local_datacurso_heatmap\local\institutional\course_stats;
use local_datacurso_heatmap\local\story\active_students;

/**
 * Why a tab of the course report, or the institutional view, has nothing to show.
 *
 * Every tab that finds itself without data asks here for the one cause, so the welcome it shows
 * ({@see \local_datacurso_heatmap\output\empty_state}) can say why it is empty and what to do. The
 * rules are those the institutional view already uses for the status of a course
 * ({@see course_stats::status()}): no students, the students the consent gate leaves out, too few
 * students for the minimum group size, and only then activity. Two causes belong to this class:
 * the data was never calculated (no aggregation has completed since the course appeared) and the
 * period simply has no activity.
 *
 * A null cause means the selection has data, so the tab renders as usual. Nothing here reads the
 * figures: only counts and the aggregation watermark.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class empty_state {
    /** @var string No aggregation has completed since the course (or the plugin) appeared. */
    public const NOTCOMPUTED = 'notcomputed';

    /** @var string No students are enrolled in the course or group. */
    public const NOSTUDENTS = 'nostudents';

    /** @var string The students the consent gate leaves out are what keeps the group under the minimum. */
    public const PRIVACY = 'privacy';

    /** @var string Fewer students than the minimum group size. */
    public const FEWSTUDENTS = 'fewstudents';

    /** @var string Enough students, none of them active in the period. */
    public const NOACTIVITY = 'noactivity';

    /** @var string[] Every cause, in the order a tab evaluates them (the first that applies wins). */
    public const CAUSES = [self::NOTCOMPUTED, self::NOSTUDENTS, self::PRIVACY, self::FEWSTUDENTS, self::NOACTIVITY];

    /**
     * The cause of an empty selection of one course, or null when it has data.
     *
     * @param \stdClass $course Course record.
     * @param int $groupid Group id; 0 is the whole course.
     * @param int $start Inclusive Unix timestamp of the period.
     * @param int $end Exclusive Unix timestamp of the period.
     * @param bool $hidden Whether the report already hides this selection under the minimum group size
     *      (a grade level with too few students), although the course or group as a whole has enough.
     * @return ?string One of {@see self::CAUSES}, or null.
     */
    public static function for_course(\stdClass $course, int $groupid, int $start, int $end, bool $hidden = false): ?string {
        $courseid = (int) $course->id;
        $trackable = count(population::trackable_userids($courseid, $groupid));
        if ($trackable < config::min_cohort_size()) {
            return course_stats::under_k_status($trackable, population::excluded_count($courseid, $groupid));
        }
        if ($hidden) {
            return self::FEWSTUDENTS;
        }
        if ((int) active_students::count($course, $start, $end, $groupid) > 0) {
            return null;
        }
        return self::computed_since((int) $course->timecreated) ? self::NOACTIVITY : self::NOTCOMPUTED;
    }

    /**
     * The cause of an empty comparison: set only when EVERY period has none.
     *
     * With data in any period the comparison still has something to show (that period's figures), so
     * it is not empty and gets no welcome screen. When all periods are empty the cause of the first
     * (earliest) one is returned; causes that depend on the population (no students, too few,
     * privacy) are the same for every period, and the aggregation state is shared too, so the first
     * is as informative as any.
     *
     * @param \stdClass $course Course record.
     * @param int $groupid Group id; 0 is the whole course.
     * @param array $periods Periods to look at.
     *      Shape: array<int,array{start:int,end:int}>.
     * @param bool $hidden Whether the report hides the selection under the minimum group size.
     * @return ?string One of {@see self::CAUSES}, or null when any period has data.
     */
    public static function for_periods(\stdClass $course, int $groupid, array $periods, bool $hidden = false): ?string {
        $first = null;
        foreach ($periods as $period) {
            $cause = self::for_course($course, $groupid, (int) $period['start'], (int) $period['end'], $hidden);
            if ($cause === null) {
                return null;
            }
            $first ??= $cause;
        }
        return $first;
    }

    /**
     * The cause of an institutional view without figures, read off the statuses of the courses it counts.
     *
     * @param array $kpis {@see \local_datacurso_heatmap\local\institutional\rollup::kpis()} result.
     * @return ?string One of {@see self::CAUSES}, or null when the view has figures.
     */
    public static function for_category(array $kpis): ?string {
        if (empty($kpis['fewdata'])) {
            return null;
        }
        if (state::get('lastrun', 0) <= 0) {
            return self::NOTCOMPUTED;
        }
        $counts = $kpis['counts'];
        if (!array_sum($counts)) {
            return self::NOSTUDENTS;
        }
        if ((int) $kpis['aggregable'] > 0) {
            return self::FEWSTUDENTS;
        }
        foreach ([self::PRIVACY, self::FEWSTUDENTS, self::NOSTUDENTS] as $status) {
            if ((int) ($counts[$status] ?? 0) > 0) {
                return $status;
            }
        }
        return self::NOACTIVITY;
    }

    /**
     * Whether an aggregation completed after a course appeared, so its figures could exist.
     *
     * @param int $since Unix timestamp the course appeared.
     * @return bool
     */
    private static function computed_since(int $since): bool {
        $lastrun = state::get('lastrun', 0);
        return $lastrun > 0 && $lastrun >= $since;
    }
}
