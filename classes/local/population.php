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
 * The trackable population of a course (or one of its groups): enrolled holders of the
 * `track` capability, minus anyone who also holds `viewreport` (DD4/DD5).
 *
 * The subtraction is deliberate belt-and-suspenders: the `track` capability's own archetypes
 * only grant it to the student role, so a default site never needs it, but a misconfigured role
 * (a custom "assistant" role, or an admin who broadened `track` site-wide) must still never let a
 * teacher/manager count as a tracked learner in the hourly calendar or any cohort-derived metric.
 *
 * Results are memoized per (courseid, groupid) for the lifetime of one aggregation run, since
 * {@see \local_datacurso_heatmap\local\aggregator::run()}'s hourly stage asks the same course/group
 * pair repeatedly across many closed hours. {@see self::reset_cache()} is called once per run
 * (never mid-run) so a run never sees a stale answer from a previous run's enrolment snapshot.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class population {
    /** @var array<string,int[]> Memoized trackable user ids keyed by "courseid:groupid". */
    private static array $cache = [];

    /**
     * Trackable user ids for a course, optionally restricted to one group.
     *
     * @param int $courseid Course ID.
     * @param int $groupid Group ID, or 0 for the whole course.
     * @return int[] Trackable user ids, in no particular order.
     */
    public static function trackable_userids(int $courseid, int $groupid = 0): array {
        $key = $courseid . ':' . $groupid;
        if (!array_key_exists($key, self::$cache)) {
            self::$cache[$key] = self::compute($courseid, $groupid);
        }
        return self::$cache[$key];
    }

    /**
     * Clear the memoized population, so the next call recomputes from current enrolments.
     *
     * @return void
     */
    public static function reset_cache(): void {
        self::$cache = [];
    }

    /**
     * Compute the trackable population for one (courseid, groupid) pair.
     *
     * B10: a courseid can legitimately reach here for a course that no longer exists — raw
     * interaction/logstore rows are never retroactively cleaned up when a course is deleted (this
     * plugin's own {@see \local_datacurso_heatmap\observer} only reacts going forward), and the B10
     * hourly-backfill fix ({@see \local_datacurso_heatmap\local\aggregator::seed_hourly_backfill_once()})
     * means the hourly stage can now reach years-old rows that predate a course deletion. Without
     * this guard, {@see \context_course::instance()} throws `dml_missing_record_exception` for
     * that phantom courseid, which {@see \local_datacurso_heatmap\local\aggregator::stage_hourly()}'s
     * transaction rollback re-throws — permanently stalling the hourly watermark on that one hour,
     * since every future run would hit the exact same phantom course again. A deleted course has
     * no one left to track, so "no trackable population" is the correct, safe answer here, not an
     * error.
     *
     * @param int $courseid Course ID.
     * @param int $groupid Group ID, or 0 for the whole course.
     * @return int[] Trackable user ids.
     */
    private static function compute(int $courseid, int $groupid): array {
        global $DB;
        try {
            $context = \context_course::instance($courseid);
        } catch (\dml_missing_record_exception $exception) {
            return [];
        }

        [$trackedsql, $trackedparams] = get_enrolled_sql($context, 'local/datacurso_heatmap:track', $groupid, true);
        $tracked = array_map('intval', $DB->get_fieldset_sql($trackedsql, $trackedparams));
        if (!$tracked) {
            return [];
        }

        [$viewreportsql, $viewreportparams] = get_enrolled_sql(
            $context, 'local/datacurso_heatmap:viewreport', $groupid, true);
        $viewreport = array_map('intval', $DB->get_fieldset_sql($viewreportsql, $viewreportparams));

        return array_values(array_diff($tracked, $viewreport));
    }
}
