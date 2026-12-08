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
 * The trackable population of a course (or one of its groups): enrolled holders of the
 * `track` capability, minus anyone who also holds `viewreport`.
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
    /**
     * @var array<string,array{ids:int[],excluded:int}> Memoized population keyed by
     *      "courseid:groupid:consentkey".
     */
    private static array $cache = [];

    /** @var ?int[] Memoized ids of the roles that allow tracking, null until first read. */
    private static ?array $trackroleids = null;

    /** @var int Largest course id list per IN clause of {@see self::courses_with_students()}. */
    private const CHUNK = 500;

    /**
     * Trackable user ids for a course, optionally restricted to one group.
     *
     * @param int $courseid Course ID.
     * @param int $groupid Group ID, or 0 for the whole course.
     * @return int[] Trackable user ids, in no particular order.
     */
    public static function trackable_userids(int $courseid, int $groupid = 0): array {
        return self::memo($courseid, $groupid)['ids'];
    }

    /**
     * Whether today's trackable population of a course (or one group) is under the minimum group size.
     *
     * The one rule behind every "too few students" decision that has to look at today's people
     * rather than at a stored figure: the course story, the active-students count and the snapshot
     * layer (which must never serve a stored summary computed when there were more students).
     *
     * @param int $courseid Course ID.
     * @param int $groupid Group ID, or 0 for the whole course.
     * @return bool True when no figure of that scope may be shown.
     */
    public static function below_floor(int $courseid, int $groupid = 0): bool {
        return count(self::trackable_userids($courseid, $groupid)) < config::min_cohort_size();
    }

    /**
     * How many otherwise-trackable users the consent gate leaves out (teacher indicator). Report
     * viewers are never counted: they were never tracked in the first place. 0 while the gate is off.
     *
     * @param int $courseid Course ID.
     * @param int $groupid Group ID, or 0 for the whole course.
     * @return int
     */
    public static function excluded_count(int $courseid, int $groupid = 0): int {
        return self::memo($courseid, $groupid)['excluded'];
    }

    /**
     * Memoized population for one (courseid, groupid) pair under the current consent settings.
     *
     * @param int $courseid Course ID.
     * @param int $groupid Group ID.
     * @return array{ids:int[],excluded:int}
     */
    private static function memo(int $courseid, int $groupid): array {
        // Config-only key (no DB read): a consent switch/mode/policy/scope change never serves a stale set.
        $consentkey = consent::is_active()
            ? consent::mode() . '|' . consent::policyid() . '|' . consent::scope_key()
            : '';
        $key = $courseid . ':' . $groupid . ':' . $consentkey;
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
        self::$trackroleids = null;
    }

    /**
     * SQL true when a course has at least one student: an active enrolment of a user who holds,
     * in the course, a role that allows tracking. Cheap enough for every course of a list, at the
     * price of ignoring permission overrides (the computed status, from the real population, has
     * the final word once the course has data). Kept here, next to the rest of the population
     * rules, so the institutional view never reads role assignments itself.
     *
     * @param string $alias Course table alias.
     * @return array{0:string,1:array} [SQL fragment, named params].
     */
    public static function has_students_sql(string $alias): array {
        global $DB;
        $roleids = self::track_roleids();
        if (!$roleids) {
            return ['1 = 0', []];
        }
        [$rolesql, $params] = $DB->get_in_or_equal($roleids, SQL_PARAMS_NAMED, 'instquickrole');
        $now = time();
        $sql = "EXISTS (SELECT 1
                          FROM {enrol} qe
                          JOIN {user_enrolments} que ON que.enrolid = qe.id
                          JOIN {context} qctx ON qctx.instanceid = qe.courseid AND qctx.contextlevel = :instquickctxlevel
                          JOIN {role_assignments} qra ON qra.contextid = qctx.id AND qra.userid = que.userid
                         WHERE qe.courseid = $alias.id AND qe.status = :instquickenrol AND que.status = :instquickactive
                               AND que.timestart <= :instquicknow1 AND (que.timeend = 0 OR que.timeend > :instquicknow2)
                               AND qra.roleid $rolesql)";
        return [$sql, $params + [
            'instquickctxlevel' => CONTEXT_COURSE,
            'instquickenrol' => ENROL_INSTANCE_ENABLED,
            'instquickactive' => ENROL_USER_ACTIVE,
            'instquicknow1' => $now,
            'instquicknow2' => $now,
        ]];
    }

    /**
     * The courses of a list that have at least one student ({@see self::has_students_sql()}), in
     * one query per {@see self::CHUNK} ids rather than one per course.
     *
     * @param int[] $courseids Course ids.
     * @return array<int,true> The ids of the courses with students, as keys.
     */
    public static function courses_with_students(array $courseids): array {
        global $DB;
        $courseids = array_values(array_unique(array_map('intval', $courseids)));
        if (!$courseids) {
            return [];
        }
        [$studentssql, $params] = self::has_students_sql('c');
        $found = [];
        foreach (array_chunk($courseids, self::CHUNK) as $chunk) {
            [$insql, $inparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'popstudentcourse');
            $ids = $DB->get_fieldset_sql(
                "SELECT c.id FROM {course} c WHERE c.id $insql AND $studentssql",
                $params + $inparams
            );
            foreach ($ids as $id) {
                $found[(int) $id] = true;
            }
        }
        return $found;
    }

    /**
     * Whether a role is one that allows tracking, by the plugin's own definition (the `track`
     * capability), so a change of that role can change a course's population.
     *
     * @param int $roleid Role id.
     * @return bool
     */
    public static function is_tracked_role(int $roleid): bool {
        return in_array($roleid, self::track_roleids(), true);
    }

    /**
     * Whether a user holds, in a course, a role that allows tracking (one query at most).
     *
     * @param int $userid User id.
     * @param int $courseid Course id.
     * @return bool
     */
    public static function holds_tracked_role(int $userid, int $courseid): bool {
        global $DB;
        $roleids = self::track_roleids();
        if (!$roleids || $userid <= 0) {
            return false;
        }
        $context = \context_course::instance($courseid, IGNORE_MISSING);
        if (!$context) {
            return false;
        }
        [$insql, $params] = $DB->get_in_or_equal($roleids, SQL_PARAMS_NAMED);
        $params['userid'] = $userid;
        $params['contextid'] = $context->id;
        $select = "userid = :userid AND contextid = :contextid AND roleid $insql";
        return $DB->record_exists_select('role_assignments', $select, $params);
    }

    /**
     * Ids of the roles that allow tracking, read once per request ({@see self::reset_cache()}).
     *
     * @return int[]
     */
    private static function track_roleids(): array {
        if (self::$trackroleids === null) {
            self::$trackroleids = array_keys(
                get_roles_with_capability('local/datacurso_heatmap:track', CAP_ALLOW, \context_system::instance())
            );
        }
        return self::$trackroleids;
    }

    /**
     * Compute the trackable population for one (courseid, groupid) pair.
     *
     * A courseid can legitimately reach here for a course that no longer exists — raw
     * interaction/logstore rows are never retroactively cleaned up when a course is deleted (this
     * plugin's own {@see \local_datacurso_heatmap\observer} only reacts going forward), and the
     * hourly-backfill fix ({@see \local_datacurso_heatmap\local\aggregator::seed_hourly_backfill_once()})
     * means the hourly stage can now reach years-old rows that predate a course deletion. Without
     * this guard, {@see \context_course::instance()} throws `dml_missing_record_exception` for
     * that phantom courseid, which {@see \local_datacurso_heatmap\local\aggregator::stage_hourly()}'s
     * transaction rollback re-throws — permanently stalling the hourly watermark on that one hour,
     * since every future run would hit the exact same phantom course again. A deleted course has
     * no one left to track, so "no trackable population" is the correct, safe answer here, not an
     * error.
     *
     * Consent: while the gate is on, the SAME enrolled query also carries the consent flag via
     * CASE WHEN, so one query yields both the trackable ids and the excluded count, and every
     * denominator, k-anonymity check and cohort built on this population shrinks without being
     * touched. While the gate is off the SQL is exactly the pre-consent one.
     *
     * @param int $courseid Course ID.
     * @param int $groupid Group ID, or 0 for the whole course.
     * @return array{ids:int[],excluded:int} Trackable user ids and the consent-excluded count.
     */
    private static function compute(int $courseid, int $groupid): array {
        global $DB;
        $empty = ['ids' => [], 'excluded' => 0];
        try {
            $context = \context_course::instance($courseid);
        } catch (\dml_missing_record_exception $exception) {
            return $empty;
        }

        [$trackedsql, $trackedparams] = get_enrolled_sql($context, 'local/datacurso_heatmap:track', $groupid, true);
        // A course outside the consent scope is computed as with the gate off.
        if (consent::is_active() && consent::applies_to($courseid)) {
            [$csql, $cparams] = consent::sql_filter('t.id', (string) $courseid, 'dchmcsp');
            $flags = $DB->get_records_sql_menu(
                "SELECT t.id, CASE WHEN $csql THEN 1 ELSE 0 END AS ok FROM ($trackedsql) t",
                $trackedparams + $cparams
            );
            $tracked = array_map('intval', array_keys($flags));
            $declined = array_map('intval', array_keys(array_filter($flags, fn($ok) => (int) $ok === 0)));
        } else {
            $tracked = array_map('intval', $DB->get_fieldset_sql($trackedsql, $trackedparams));
            $declined = [];
        }
        if (!$tracked) {
            return $empty;
        }

        [$viewreportsql, $viewreportparams] = get_enrolled_sql(
            $context,
            'local/datacurso_heatmap:viewreport',
            $groupid,
            true
        );
        $viewreport = array_map('intval', $DB->get_fieldset_sql($viewreportsql, $viewreportparams));

        $excluded = array_diff($declined, $viewreport);
        return [
            'ids' => array_values(array_diff($tracked, $viewreport, $declined)),
            'excluded' => count($excluded),
        ];
    }
}
