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
 * Deterministic finding rules (spec P2): every rule is plain SQL/PHP over
 * {@see \local_datacurso_heatmap\local\report}'s aggregate queries — never raw logs or the
 * logstore live — and every rule is self-contained: the AI layer ({@see
 * \local_datacurso_heatmap\ai\datacurso_provider}) only narrates/prioritizes these structs, it is
 * never required for a finding to exist (spec P2/Panel Functions Without AI).
 *
 * Every rule is gated by k-anonymity ({@see config::min_cohort_size()}, default 5): a
 * cm/cohort/section with fewer contributing students than the floor is silently skipped rather
 * than partially reported. Wording is deliberately non-accusatory (spec P2/Non-Accusatory
 * Wording): every finding string names measurable facts (percentages, counts) and never blames a
 * named student or the teacher; `suggestedcauses` are possible-cause hints, not a verdict.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class findings {
    /** @var string Cold-activity rule id (spec P2/Finding — Cold Activity). */
    public const TYPE_COLD_ACTIVITY = 'coldactivity';

    /** @var string Section-drop rule id (spec P2/Finding — Scope Drop by Section). */
    public const TYPE_SECTION_DROP = 'sectiondrop';

    /** @var string Cohort-gap rule id (spec P2/Finding — Cohort Gap in Time-on-Task). */
    public const TYPE_COHORT_GAP = 'cohortgap';

    /** @var string Low-scroll rule id (spec P2/Finding — Low Scroll Depth). */
    public const TYPE_SHALLOW_READ = 'shallowread';

    /** @var string High-frustration rule id (spec P2/Finding — High Frustration, P3 data). */
    public const TYPE_HIGH_FRUSTRATION = 'highfrustration';

    /** @var string Before/after trend rule id (spec P2/Finding — Before/After Trend). */
    public const TYPE_TREND = 'trend';

    /** @var string Submitted-without-material rule id (backlog #3). */
    public const TYPE_MATERIAL_SKIPPED = 'materialskipped';

    /**
     * @var int Rule catalogue version, bumped whenever a threshold or formula changes.
     *
     * Public (report-snapshots change): part of {@see snapshot}'s `settingshash`, so any future
     * rule/threshold change here automatically invalidates every persisted findings snapshot.
     * 2: adds {@see self::TYPE_MATERIAL_SKIPPED}; v1 rows are served stale while they rebuild.
     */
    public const RULE_VERSION = 2;

    /** @var string[] Course-module types treated as "expects full reading" (spec/Low Scroll Depth). */
    private const READING_MODNAMES = ['page', 'book'];

    /** @var string[] Course-module types treated as study material (materialskipped rule). */
    private const MATERIAL_MODNAMES = ['resource', 'page', 'url', 'book', 'folder'];

    /** @var string[] Course-module types whose first submission the materialskipped rule checks. */
    private const SUBMISSION_MODNAMES = ['assign', 'quiz'];

    /** @var float Materialskipped threshold: % of submitters with no prior material view. */
    private const MATERIAL_SKIPPED_PCT = 30.0;

    /** @var int Maximum ids per `IN (...)` list in the materialskipped rule's queries. */
    private const MATERIAL_CHUNK = 200;

    /** @var float Cold-activity threshold: at/below this % of the course median is flagged. */
    private const COLD_ACTIVITY_PCT = 25.0;

    /** @var float Section-drop threshold, in percentage points. */
    private const SECTION_DROP_PP = 40.0;

    /** @var float Cohort-gap threshold: at-risk average at/below this fraction of the high average. */
    private const COHORT_GAP_RATIO = 0.5;

    /** @var float Low-scroll threshold: median scroll depth below this % is flagged. */
    private const SHALLOW_READ_PCT = 40.0;

    /** @var float High-frustration threshold: average rage+dead events per active student. */
    private const HIGH_FRUSTRATION_AVG = 3.0;

    /** @var float Before/after trend threshold, in percentage points. */
    private const TREND_PP = 20.0;

    /**
     * Compute every within-period finding for a course (cold activity, section drop against the
     * automatic prior comparable period, cohort gap, low scroll depth, high frustration).
     * Before/after trend findings against a teacher-chosen second range are computed separately
     * by {@see self::trend()} (spec P2/Before/After Comparison is a distinct, opt-in UI feature).
     *
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Requested group ID; 0 = whole course.
     * @return array List of finding structs, see {@see self::build()}.
     */
    public static function compute(\stdClass $course, int $start, int $end, int $groupid = 0): array {
        global $DB;

        report::require_group_scope($course, $groupid);

        // report-snapshots change: once the snapshot layer is available, it replaces this method's
        // own MUC caching entirely -- {@see snapshot::fetch()} serves a persisted row without ever
        // touching $compute again. Before that (pre-bump on the live site, or the kill switch off),
        // this is the SAME MUC-cached path as before this change.
        if (snapshot::available() || snapshot::building()) {
            return snapshot::fetch('findings', $course, $start, $end, $groupid,
                fn() => self::compute_uncached($course, $start, $end, $groupid));
        }

        // Perf P0: {@see self::low_scroll()} previously bypassed every cache (it queries the daily
        // table directly, not via {@see report::matrix()}), so it re-ran its full per-(cmid,
        // userid) scan on every single page render. Wrapping the whole computed list -- not just
        // low_scroll() -- in the same MUC 'reportdata' cache {@see report::matrix()} already uses,
        // keyed the same way (course/range/group + aggrevision), means a warm render pays for this
        // once per (course, range, group) tuple, not once per render.
        if (!$DB->get_manager()->table_exists('local_datacurso_heatmap_daily')) {
            // Pre-upgrade fallback: no aggrevision to key a cache on, same convention as
            // report::get_data()/matrix()'s own table_exists() guard.
            return self::compute_uncached($course, $start, $end, $groupid);
        }

        $cache = \cache::make('local_datacurso_heatmap', 'reportdata');
        $cachekey = sha1(json_encode(['findings', $course->id, $start, $end, $groupid, state::get('aggrevision', 0)]));
        $cached = $cache->get($cachekey);
        if ($cached !== false) {
            return $cached;
        }

        $data = self::compute_uncached($course, $start, $end, $groupid);
        $cache->set($cachekey, $data);
        return $data;
    }

    /**
     * Uncached body of {@see self::compute()}: runs every within-period finding rule.
     *
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Requested group ID; 0 = whole course.
     * @return array List of finding structs, see {@see self::build()}.
     */
    private static function compute_uncached(\stdClass $course, int $start, int $end, int $groupid): array {
        return array_merge(
            self::cold_activity($course, $start, $end, $groupid),
            self::section_drop($course, $start, $end, $groupid),
            self::cohort_gap($course, $start, $end, $groupid),
            self::low_scroll($course, $start, $end, $groupid),
            self::high_frustration($course, $start, $end, $groupid),
            self::material_skipped($course, $start, $end, $groupid)
        );
    }

    /**
     * Finding — Cold Activity: an activity flagged when its views fall at/below
     * {@see self::COLD_ACTIVITY_PCT} of the course's median activity views for the same period,
     * with at least {@see config::min_cohort_size()} eligible (trackable) students.
     *
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Requested group ID.
     * @return array Finding structs.
     */
    private static function cold_activity(\stdClass $course, int $start, int $end, int $groupid): array {
        $matrix = report::matrix($course, $start, $end, $groupid);
        if ($matrix['suppressed'] || $matrix['population'] < config::min_cohort_size()) {
            return [];
        }
        $map = course_map::build($course);
        $views = [];
        foreach ($matrix['metrics'] as $cmid => $row) {
            if (!isset($map['cms'][$cmid]) || !$map['cms'][$cmid]['trackable']) {
                continue;
            }
            $views[$cmid] = (int) $row['views'];
        }
        $rule = self::cold_rule($views, (int) $matrix['population']);
        $median = $rule['median'];

        $out = [];
        foreach ($rule['cold'] as $cmid => $pct) {
            $value = $views[$cmid];
            $out[] = self::build(
                self::TYPE_COLD_ACTIVITY,
                $cmid,
                null,
                'alcance',
                round($pct, 1),
                $median,
                self::severity(self::COLD_ACTIVITY_PCT - $pct, self::COLD_ACTIVITY_PCT),
                ['notpromoted', 'duedatefar'],
                get_string('finding:coldactivity', 'local_datacurso_heatmap', (object) [
                    'pct' => round($pct), 'views' => $value, 'median' => round($median, 1),
                ])
            );
        }
        return $out;
    }

    /**
     * The cold-activity rule itself, shared by {@see self::cold_activity()} and the institutional
     * build so both flag the same cms with the same pct. Pure: it reads only its arguments and the
     * k floor ({@see config::min_cohort_size()}).
     *
     * A cm is cold when its views are at or below {@see self::COLD_ACTIVITY_PCT} of the median cm
     * views. The rule applies only when the population reaches k, there are at least 2 cms and the
     * median is above 0; otherwise nothing is cold.
     *
     * @param array<int,int> $views Views per trackable cmid, in the order the result should keep.
     * @param int $population Trackable population of the course for the same window.
     * @return array{median: float, cold: array<int,float>} The median (0.0 when the rule does not
     *      apply) and the cold cmids mapped to their unrounded pct of the median.
     */
    public static function cold_rule(array $views, int $population): array {
        $none = ['median' => 0.0, 'cold' => []];
        if ($population < config::min_cohort_size() || count($views) < 2) {
            return $none;
        }
        $median = self::median(array_values($views));
        if ($median <= 0) {
            return $none;
        }
        $cold = [];
        foreach ($views as $cmid => $value) {
            $pct = $value / $median * 100;
            if ($pct <= self::COLD_ACTIVITY_PCT) {
                $cold[$cmid] = $pct;
            }
        }
        return ['median' => $median, 'cold' => $cold];
    }

    /**
     * Finding — Scope Drop by Section: a section flagged when its aggregate reach share drops
     * {@see self::SECTION_DROP_PP} points or more versus the same section in the automatic prior
     * comparable period (same length, immediately before the requested range).
     *
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Requested group ID.
     * @return array Finding structs.
     */
    private static function section_drop(\stdClass $course, int $start, int $end, int $groupid): array {
        $current = report::matrix($course, $start, $end, $groupid);
        if ($current['suppressed'] || $current['population'] < config::min_cohort_size()) {
            return [];
        }
        $length = $end - $start;
        $prior = report::matrix($course, $start - $length, $start, $groupid);
        if ($prior['suppressed'] || $prior['population'] < config::min_cohort_size()) {
            return [];
        }

        $map = course_map::build($course);
        $out = [];
        foreach ($map['sections'] as $section) {
            $cmids = self::flatten_section_cmids($section);
            if (!$cmids) {
                continue;
            }
            $curpct = self::section_reach_pct($cmids, $current);
            $priorpct = self::section_reach_pct($cmids, $prior);
            if ($curpct === null || $priorpct === null) {
                continue;
            }
            $droppp = $priorpct - $curpct;
            if ($droppp < self::SECTION_DROP_PP) {
                continue;
            }
            $out[] = self::build(
                self::TYPE_SECTION_DROP,
                // Tech debt fix: a section-level finding is not tied to a single activity, same
                // convention {@see db/install.xml}'s own local_datacurso_heatmap_interventions.cmid
                // already uses ("0 = not tied to a single activity") -- never null, which this
                // struct still reserves for "no target at all" on OTHER finding types. The actual
                // target is `$sectionid` below; {@see \local_datacurso_heatmap\output\report_page}
                // must not read this 0 as the course-page sentinel it means for every other type.
                0,
                null,
                'alcance',
                round($curpct, 1),
                round($priorpct, 1),
                self::severity($droppp, self::SECTION_DROP_PP),
                ['contentchange', 'accessissue'],
                get_string('finding:sectiondrop', 'local_datacurso_heatmap', (object) [
                    'section' => $section['name'], 'droppp' => round($droppp),
                    'before' => round($priorpct), 'after' => round($curpct),
                ]),
                (int) $section['id']
            );
        }
        return $out;
    }

    /**
     * Finding — Cohort Gap in Time-on-Task: fires when the at-risk cohort's average seconds on a
     * cm is at/below {@see self::COHORT_GAP_RATIO} of the high cohort's average, both meeting
     * k-anonymity independently at the per-cm grain (a cohort can pass the whole-course k floor in
     * {@see cohorts::compute()} yet still have too few contributors on any one activity).
     *
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Requested group ID.
     * @return array Finding structs.
     */
    private static function cohort_gap(\stdClass $course, int $start, int $end, int $groupid): array {
        $high = report::matrix($course, $start, $end, $groupid, 'high');
        $risk = report::matrix($course, $start, $end, $groupid, 'risk');
        if ($high['suppressed'] || $risk['suppressed'] || !$high['metrics'] || !$risk['metrics']) {
            return [];
        }

        $out = [];
        foreach ($risk['metrics'] as $cmid => $riskrow) {
            if (!isset($high['metrics'][$cmid])) {
                continue;
            }
            $highrow = $high['metrics'][$cmid];
            if ($riskrow['reach'] < config::min_cohort_size() || $highrow['reach'] < config::min_cohort_size()) {
                continue;
            }
            $riskavg = $riskrow['seconds'] / $riskrow['reach'];
            $highavg = $highrow['seconds'] / $highrow['reach'];
            if ($highavg <= 0 || $riskavg > $highavg * self::COHORT_GAP_RATIO) {
                continue;
            }
            $out[] = self::build(
                self::TYPE_COHORT_GAP,
                $cmid,
                'risk',
                'tiempo',
                round($riskavg),
                round($highavg),
                self::severity($highavg - $riskavg, $highavg * self::COHORT_GAP_RATIO),
                ['cohortgap', 'readingdifficulty'],
                get_string('finding:cohortgap', 'local_datacurso_heatmap', (object) [
                    // B14 fix: format_time() returns "now" for 0 seconds (an elapsed-since-instant
                    // reading, not a duration), which misread as "…versus now for at-risk
                    // students" whenever a cohort's average rounded to zero -- a normal, real data
                    // point here, not the current moment. report::format_duration() is this
                    // plugin's own duration formatter and returns an explicit zero-duration string
                    // instead (see its docblock for why every duration call site must use it).
                    'riskavg' => report::format_duration((int) round($riskavg)),
                    'highavg' => report::format_duration((int) round($highavg)),
                ])
            );
        }
        return $out;
    }

    /**
     * Finding — Low Scroll Depth: a "full reading" activity (`mod_page`/`mod_book`) flagged when
     * the MEDIAN per-student maximum scroll depth is below {@see self::SHALLOW_READ_PCT}. Needs a
     * per-(cmid, userid) query directly over the daily table: {@see report::matrix()} only carries
     * the course-wide MAX per cm, which cannot answer a per-student median.
     *
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Requested group ID.
     * @return array Finding structs.
     */
    private static function low_scroll(\stdClass $course, int $start, int $end, int $groupid): array {
        global $DB;

        if (!$DB->get_manager()->table_exists('local_datacurso_heatmap_daily')) {
            return [];
        }
        $map = course_map::build($course);
        $targets = array_keys(array_filter(
            $map['cms'],
            fn(array $cm): bool => in_array($cm['modname'], self::READING_MODNAMES, true)
        ));
        if (!$targets) {
            return [];
        }
        $trackable = population::trackable_userids($course->id, $groupid);
        if (count($trackable) < config::min_cohort_size()) {
            return [];
        }

        // Perf P0: deliberately NO `userid IN (...)` (previously hundreds of ids) -- same reasoning
        // as {@see report::compute_matrix()}: MariaDB could pick the single-column userid
        // FK-support index over (courseid, day, cmid, userid) with a large IN-list, regardless of
        // its apparent selectivity. `cmid IN (...)` stays: targets is the small list of
        // page/book activities in the course (dozens at most, never "hundreds of ids"), so it is
        // never the query shape that caused the bad plan. The trackable-population intersection
        // moves to the PHP hash-set check below.
        [$cminsql, $cmparams] = $DB->get_in_or_equal($targets, SQL_PARAMS_NAMED, 'cm');
        $params = array_merge($cmparams, [
            'courseid' => $course->id,
            'end' => $end,
            'periodstart' => $start - DAYSECS,
        ]);
        $sql = "SELECT cmid, userid, MAX(maxscroll) AS maxscroll
                  FROM {local_datacurso_heatmap_daily}
                 WHERE courseid = :courseid AND day < :end AND day > :periodstart
                       AND cmid $cminsql
              GROUP BY cmid, userid";
        // get_recordset_sql(), not get_records_sql(): the latter keys its return array by the
        // first selected column ("cmid"), which is not unique here (grouped by cmid AND userid) --
        // get_records_sql() would silently keep only one user's row per cm.
        $rowset = $DB->get_recordset_sql($sql, $params);

        $trackableset = array_flip($trackable);
        $bycm = [];
        foreach ($rowset as $row) {
            if (!isset($trackableset[(int) $row->userid])) {
                continue;
            }
            $maxscroll = (float) $row->maxscroll;
            if ($maxscroll <= 0.0) {
                // B11 fix: amd/src/tracker.js's sample() only ever enqueues a 'scroll' event when
                // `peakdepth > sentdepth` (sentdepth starts at 0), so the tracker can NEVER send a
                // genuine scroll depth of 0 -- a stored maxscroll of exactly 0 here is always
                // merge_daily()'s own "no scroll event this day" SQL default (MAX(CASE WHEN
                // event_type = 'scroll' ...)), never a real recorded reading. Counting it as a
                // real 0% data point poisoned the median toward "low" (often firing a false
                // "high" severity finding) for any activity with no scroll tracking at all, e.g.
                // one browsed too briefly to ever cross the depth>0 threshold, or a modname the
                // tracker never measures scroll on. Skipping it here means only students with an
                // ACTUAL recorded scroll sample count toward this cm's median and toward the
                // k-anonymity floor below.
                continue;
            }
            $bycm[(int) $row->cmid][] = $maxscroll;
        }
        $rowset->close();

        $out = [];
        foreach ($bycm as $cmid => $values) {
            if (count($values) < config::min_cohort_size()) {
                continue;
            }
            $median = self::median($values);
            if ($median >= self::SHALLOW_READ_PCT) {
                continue;
            }
            $out[] = self::build(
                self::TYPE_SHALLOW_READ,
                $cmid,
                null,
                'scroll',
                round($median),
                self::SHALLOW_READ_PCT,
                self::severity(self::SHALLOW_READ_PCT - $median, self::SHALLOW_READ_PCT),
                ['readingdifficulty', 'contentlength'],
                get_string('finding:shallowread', 'local_datacurso_heatmap', round($median))
            );
        }
        return $out;
    }

    /**
     * Finding — High Frustration: fires when average rage+dead-click events per active student on
     * a cm reaches {@see self::HIGH_FRUSTRATION_AVG}, with at least {@see config::min_cohort_size()}
     * contributing students. Dormant until P3 lands the client-side capture (rageclicks/deadclicks
     * are 0 in every daily row until then), by design (spec P2/Finding — High Frustration is
     * specified now so the rule and its wording exist ahead of P3, not so it fires early).
     *
     * B14 fix: the denominator is `metrics[cmid]['frustrationreach']`
     * ({@see report::fold_matrix_rows()}), NOT the general `reach` (views/seconds/clicks only) used
     * by every other rule in this class — a student whose only signal on this cm is a rage/dead
     * click never had a view/second/click counted, so the old code (dividing by `reach`) silently
     * excluded them from the population entirely, understating "contributing students" and
     * skewing the average up. `frustrationreach` counts a student who contributed ANY signal,
     * including frustration alone, per spec P2's own wording ("per active student" /
     * "contributing students").
     *
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Requested group ID.
     * @return array Finding structs.
     */
    private static function high_frustration(\stdClass $course, int $start, int $end, int $groupid): array {
        $matrix = report::matrix($course, $start, $end, $groupid);
        if ($matrix['suppressed']) {
            return [];
        }
        $out = [];
        foreach ($matrix['metrics'] as $cmid => $row) {
            if ($row['frustrationreach'] < config::min_cohort_size() || $row['frustration'] <= 0) {
                continue;
            }
            $avg = $row['frustration'] / $row['frustrationreach'];
            if ($avg < self::HIGH_FRUSTRATION_AVG) {
                continue;
            }
            $out[] = self::build(
                self::TYPE_HIGH_FRUSTRATION,
                $cmid,
                null,
                'frustracion',
                round($avg, 1),
                self::HIGH_FRUSTRATION_AVG,
                self::severity($avg - self::HIGH_FRUSTRATION_AVG, self::HIGH_FRUSTRATION_AVG),
                ['frustrationux'],
                get_string('finding:highfrustration', 'local_datacurso_heatmap', (object) ['avg' => round($avg, 1)])
            );
        }
        return $out;
    }

    /**
     * Finding — Submitted Without Material (backlog #3): an assign/quiz flagged when at least
     * {@see self::MATERIAL_SKIPPED_PCT}% of its qualifying submitters had no view of any eligible
     * material that precedes it in its section, up to the UTC day of their FIRST submission.
     *
     * - Material: visible resource/page/url/book/folder cms before the target in the section's
     *   flattened course_map order, with no availability conditions, and added no later than the
     *   student's submission (eligibility is read from modinfo, never the viewer-dependent
     *   `restricted` flag). A student with no eligible material is left out of the denominator;
     *   a target with no eligible material at all is skipped.
     * - First submission: assign = earliest `submitted` timemodified (drafts excluded, team
     *   assignments out of scope); quiz = earliest `finished` timefinish with preview = 0.
     * - Qualifying submitter: in {@see population::trackable_userids()} (consent, group), first
     *   submission in [start, end) and on/after the course's earliest daily row (coverage floor).
     * - Seen: a daily row with views > 0 whose day is <= the submission's UTC day, so a same-day
     *   view counts as seen (the daily table has no time of day).
     *
     * k-anonymity applies to the submitter count. SQL is scoped by cmid in chunks of at most
     * {@see self::MATERIAL_CHUNK}; the population intersection happens in PHP (never `userid IN`).
     *
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Requested group ID.
     * @return array Finding structs.
     */
    private static function material_skipped(\stdClass $course, int $start, int $end, int $groupid): array {
        $context = self::material_context($course, $groupid);
        if ($context === null) {
            return [];
        }
        [$targets, $trackable, $coverage, $k] = $context;

        $submissions = self::first_submissions($course, $targets, max($start, $coverage), $end);
        [$submissions, $submitters, $materialcmids] = self::qualifying_submissions($submissions, $trackable, $targets, $k);
        if (!$submissions) {
            return [];
        }
        $views = self::first_view_days((int) $course->id, array_keys($materialcmids), $end, $submitters);

        $out = [];
        foreach ($submissions as $cmid => $users) {
            [$total, $skipped] = self::skipped_ratio($users, $targets[$cmid]['material'], $views);
            $finding = self::material_finding($cmid, $total, $skipped, $k);
            if ($finding !== null) {
                $out[] = $finding;
            }
        }
        return $out;
    }

    /**
     * Preconditions of the materialskipped rule: the course is available, the daily table
     * exists, the course is in sections mode, it has at least one target with material, the
     * trackable population meets k-anonymity, and tracking coverage has started.
     *
     * @param \stdClass $course Course record.
     * @param int $groupid Requested group ID.
     * @return ?array [targets, trackable userid-keyed set, coverage floor, k], or null when the
     *         rule cannot apply.
     */
    private static function material_context(\stdClass $course, int $groupid): ?array {
        global $DB;

        $categoryid = isset($course->category) ? (int) $course->category : null;
        if (!availability::is_enabled((int) $course->id, $categoryid)) {
            return null;
        }
        if (!$DB->get_manager()->table_exists('local_datacurso_heatmap_daily')) {
            return null;
        }
        $map = course_map::build($course);
        if ($map['mode'] !== 'sections') {
            return null;
        }
        $targets = self::material_targets($course, $map);
        if (!$targets) {
            return null;
        }
        $k = config::min_cohort_size();
        $trackable = array_flip(population::trackable_userids((int) $course->id, $groupid));
        if (count($trackable) < $k) {
            return null;
        }
        $coverage = $DB->get_field_sql(
            'SELECT MIN(day) FROM {local_datacurso_heatmap_daily} WHERE courseid = :courseid',
            ['courseid' => $course->id]
        );
        if (!is_numeric($coverage)) {
            return null;
        }
        return [$targets, $trackable, (int) $coverage, $k];
    }

    /**
     * Keep only trackable submitters, and only targets whose submitters meet k-anonymity.
     *
     * @param array<int,array<int,int>> $submissions Target cmid => userid => first submission time.
     * @param array<int,mixed> $trackable Userid-keyed trackable set.
     * @param array $targets {@see self::material_targets()} result.
     * @param int $k Minimum cohort size.
     * @return array [qualifying submissions, userid-keyed union of submitters, material cmid-keyed
     *         union of the kept targets' material].
     */
    private static function qualifying_submissions(array $submissions, array $trackable, array $targets, int $k): array {
        $kept = [];
        $submitters = [];
        $materialcmids = [];
        foreach ($submissions as $cmid => $users) {
            $users = array_intersect_key($users, $trackable);
            if (count($users) < $k) {
                continue;
            }
            $kept[$cmid] = $users;
            $submitters += $users;
            $materialcmids += $targets[$cmid]['material'];
        }
        return [$kept, $submitters, $materialcmids];
    }

    /**
     * Count one target's submitters, and how many of them had not viewed any eligible material
     * by the UTC day of their first submission. A submitter with no eligible material (all of it
     * added after the submission) is not counted at all.
     *
     * @param array<int,int> $users Userid => first submission time.
     * @param array<int,int> $material Material cmid => time added.
     * @param array<int,array<int,int>> $views Userid => material cmid => first viewed day.
     * @return int[] [total, skipped].
     */
    private static function skipped_ratio(array $users, array $material, array $views): array {
        $total = 0;
        $skipped = 0;
        foreach ($users as $userid => $firstts) {
            $eligible = array_filter($material, fn(int $added): bool => $added <= $firstts);
            if (!$eligible) {
                continue;
            }
            $total++;
            $subday = $firstts - ($firstts % DAYSECS);
            $seen = false;
            foreach (array_keys($eligible) as $materialcmid) {
                if (isset($views[$userid][$materialcmid]) && $views[$userid][$materialcmid] <= $subday) {
                    $seen = true;
                    break;
                }
            }
            if (!$seen) {
                $skipped++;
            }
        }
        return [$total, $skipped];
    }

    /**
     * Build the materialskipped finding for one target, or null below k-anonymity or below
     * {@see self::MATERIAL_SKIPPED_PCT}.
     *
     * @param int $cmid Target cmid.
     * @param int $total Qualifying submitters.
     * @param int $skipped Submitters with no prior material view.
     * @param int $k Minimum cohort size.
     * @return ?array Finding struct, or null.
     */
    private static function material_finding(int $cmid, int $total, int $skipped, int $k): ?array {
        if ($total < $k) {
            return null;
        }
        $pct = $skipped / $total * 100;
        if ($pct < self::MATERIAL_SKIPPED_PCT) {
            return null;
        }
        return self::build(
            self::TYPE_MATERIAL_SKIPPED,
            $cmid,
            null,
            'material',
            round($pct, 1),
            $total,
            self::severity($pct - self::MATERIAL_SKIPPED_PCT, self::MATERIAL_SKIPPED_PCT),
            ['materialnotlinked', 'materialoptional'],
            get_string('finding:materialskipped', 'local_datacurso_heatmap', (object) [
                'pct' => round($pct), 'submitters' => $total,
            ])
        );
    }

    /**
     * Assign/quiz targets of the materialskipped rule, each with the material that precedes it in
     * its top-level section (nested subsections flattened, course_map order).
     *
     * @param \stdClass $course Course record.
     * @param array $map A {@see course_map::build()} result in 'sections' mode.
     * @return array<int,array{modname:string,material:array<int,int>}> Target cmid => modname and
     *         eligible material cmid => time added.
     */
    private static function material_targets(\stdClass $course, array $map): array {
        $cms = get_fast_modinfo($course)->get_cms();
        $targets = [];
        foreach ($map['sections'] as $section) {
            $material = [];
            foreach (self::flatten_section_cmids($section) as $cmid) {
                $cm = $cms[$cmid] ?? null;
                if (!self::usable_cm($cm)) {
                    continue;
                }
                $added = self::material_added($cm);
                if ($added !== null) {
                    $material[$cmid] = $added;
                } else if ($material && in_array($cm->modname, self::SUBMISSION_MODNAMES, true)) {
                    $targets[$cmid] = ['modname' => $cm->modname, 'material' => $material];
                }
            }
        }
        return $targets;
    }

    /**
     * Whether a cm takes part in the materialskipped rule at all: it exists, is visible and is
     * not being deleted.
     *
     * @param ?\cm_info $cm Course module, or null when modinfo has no such cm.
     * @return bool
     */
    private static function usable_cm(?\cm_info $cm): bool {
        return $cm !== null && $cm->visible && !$cm->deletioninprogress;
    }

    /**
     * Time an eligible material cm was added, or null when the cm is not material or has
     * availability conditions (restricted material is excluded, never counted as unseen).
     *
     * @param \cm_info $cm Course module.
     * @return ?int Time added, or null.
     */
    private static function material_added(\cm_info $cm): ?int {
        if (!in_array($cm->modname, self::MATERIAL_MODNAMES, true) || !empty($cm->availability)) {
            return null;
        }
        return (int) $cm->added;
    }

    /**
     * Earliest submission per (target, user), kept only when it falls in [$floor, $end).
     *
     * @param \stdClass $course Course record.
     * @param array $targets {@see self::material_targets()} result.
     * @param int $floor Inclusive lower bound: max(window start, coverage floor).
     * @param int $end Exclusive upper bound.
     * @return array<int,array<int,int>> Target cmid => userid => first submission timestamp.
     */
    private static function first_submissions(\stdClass $course, array $targets, int $floor, int $end): array {
        global $DB;

        $bymodname = [];
        foreach ($targets as $cmid => $target) {
            $bymodname[$target['modname']][] = $cmid;
        }
        // Assign: status 'submitted' only (drafts and team submissions excluded). Quiz: state
        // 'finished' only (inprogress/overdue/abandoned excluded) and never a teacher preview.
        $queries = [
            'assign' => "SELECT cm.id AS cmid, s.userid, MIN(s.timemodified) AS firstts
                           FROM {assign_submission} s
                           JOIN {assign} a ON a.id = s.assignment AND a.teamsubmission = 0
                           JOIN {course_modules} cm ON cm.instance = a.id AND cm.course = :courseid
                           JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                          WHERE cm.id %s AND s.status = :status AND s.userid > 0 AND s.timemodified < :end
                       GROUP BY cm.id, s.userid
                         HAVING MIN(s.timemodified) >= :floor",
            'quiz' => "SELECT cm.id AS cmid, qa.userid, MIN(qa.timefinish) AS firstts
                         FROM {quiz_attempts} qa
                         JOIN {course_modules} cm ON cm.instance = qa.quiz AND cm.course = :courseid
                         JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                        WHERE cm.id %s AND qa.state = :status AND qa.preview = 0 AND qa.timefinish < :end
                     GROUP BY cm.id, qa.userid
                       HAVING MIN(qa.timefinish) >= :floor",
        ];
        $statuses = ['assign' => 'submitted', 'quiz' => 'finished'];

        $out = [];
        foreach ($bymodname as $modname => $cmids) {
            foreach (array_chunk($cmids, self::MATERIAL_CHUNK) as $chunk) {
                [$insql, $inparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'dchmtgt');
                $params = $inparams + [
                    'courseid' => $course->id, 'modname' => $modname, 'status' => $statuses[$modname],
                    'end' => $end, 'floor' => $floor,
                ];
                // Recordset: grouped by cmid AND userid, so the first column is not unique.
                $rowset = $DB->get_recordset_sql(sprintf($queries[$modname], $insql), $params);
                foreach ($rowset as $row) {
                    $out[(int) $row->cmid][(int) $row->userid] = (int) $row->firstts;
                }
                $rowset->close();
            }
        }
        return $out;
    }

    /**
     * Earliest viewed day per (user, material cm), read in cmid chunks of at most
     * {@see self::MATERIAL_CHUNK}; the user filter is applied in PHP, never as `userid IN`.
     *
     * @param int $courseid Course id.
     * @param int[] $cmids Material cmids.
     * @param int $end Exclusive upper bound for the day.
     * @param ?array $users Optional userid-keyed set to keep; null keeps every user.
     * @return array<int,array<int,int>> Userid => material cmid => first viewed day (midnight UTC).
     */
    private static function first_view_days(int $courseid, array $cmids, int $end, ?array $users = null): array {
        global $DB;

        $out = [];
        foreach (array_chunk(array_values($cmids), self::MATERIAL_CHUNK) as $chunk) {
            [$insql, $inparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'dchmmat');
            $rowset = $DB->get_recordset_sql(
                "SELECT cmid, userid, MIN(day) AS firstday
                   FROM {local_datacurso_heatmap_daily}
                  WHERE courseid = :courseid AND day < :end AND cmid $insql AND views > 0
               GROUP BY cmid, userid",
                $inparams + ['courseid' => $courseid, 'end' => $end]
            );
            foreach ($rowset as $row) {
                if ($users !== null && !isset($users[(int) $row->userid])) {
                    continue;
                }
                $out[(int) $row->userid][(int) $row->cmid] = (int) $row->firstday;
            }
            $rowset->close();
        }
        return $out;
    }

    /**
     * Finding — Before/After Trend (spec P2): fires when reach share or average time-on-task
     * changes {@see self::TREND_PP} percentage points or more between two teacher-chosen,
     * already-validated ranges (validation is the caller's responsibility, spec P2/Before-After
     * Comparison — Invalid or Overlapping Ranges — {@see report::date_filters()}-style checks
     * belong to the endpoint/UI layer, not this deterministic rule).
     *
     * @param \stdClass $course Course record.
     * @param array{start:int,end:int} $rangea Earlier range.
     * @param array{start:int,end:int} $rangeb Later range.
     * @param int $groupid Requested group ID.
     * @param string $cohort One of 'all', 'high', 'risk'.
     * @return array Finding structs.
     */
    public static function trend(\stdClass $course, array $rangea, array $rangeb, int $groupid = 0, string $cohort = 'all'): array {
        $matrixa = report::matrix($course, $rangea['start'], $rangea['end'], $groupid, $cohort);
        $matrixb = report::matrix($course, $rangeb['start'], $rangeb['end'], $groupid, $cohort);
        if ($matrixa['suppressed'] || $matrixb['suppressed']) {
            return [];
        }
        $popa = max(1, $matrixa['population']);
        $popb = max(1, $matrixb['population']);

        $out = [];
        $cmids = array_unique(array_merge(array_keys($matrixa['metrics']), array_keys($matrixb['metrics'])));
        foreach ($cmids as $cmid) {
            $rowa = $matrixa['metrics'][$cmid] ?? null;
            $rowb = $matrixb['metrics'][$cmid] ?? null;
            if (!$rowa || !$rowb || $rowa['reach'] < config::min_cohort_size() || $rowb['reach'] < config::min_cohort_size()) {
                continue;
            }
            $pcta = $rowa['reach'] / $popa * 100;
            $pctb = $rowb['reach'] / $popb * 100;
            $deltapp = $pctb - $pcta;
            if (abs($deltapp) >= self::TREND_PP) {
                $direction = $deltapp >= 0 ? 'up' : 'down';
                $out[] = self::build(
                    self::TYPE_TREND,
                    $cmid,
                    $cohort === 'all' ? null : $cohort,
                    'alcance',
                    round($pctb),
                    round($pcta),
                    self::severity(abs($deltapp), self::TREND_PP),
                    ['trendshift'],
                    get_string('finding:trend' . $direction, 'local_datacurso_heatmap', (object) [
                        'droppp' => round(abs($deltapp)), 'before' => round($pcta), 'after' => round($pctb),
                    ])
                );
            }
        }
        return $out;
    }

    /**
     * Flatten a course-map section (and its nested delegated subsections) into cmids.
     *
     * @param array $section Section node from {@see course_map::build()}.
     * @return int[] Cmids in this section, including nested subsections.
     */
    private static function flatten_section_cmids(array $section): array {
        $cmids = [];
        foreach ($section['children'] as $child) {
            if ($child['type'] === 'cm') {
                $cmids[] = (int) $child['cmid'];
            } else {
                $cmids = array_merge($cmids, self::flatten_section_cmids($child));
            }
        }
        return $cmids;
    }

    /**
     * Average reach-share percentage across a set of cmids for one matrix result, or null when
     * none of them have any data at all.
     *
     * @param int[] $cmids Course module ids in the section.
     * @param array $matrix A {@see report::matrix()} result.
     * @return ?float Average reach share (0-100), or null.
     */
    private static function section_reach_pct(array $cmids, array $matrix): ?float {
        $population = max(1, $matrix['population']);
        $shares = [];
        foreach ($cmids as $cmid) {
            if (isset($matrix['metrics'][$cmid])) {
                $shares[] = $matrix['metrics'][$cmid]['reach'] / $population * 100;
            }
        }
        if (!$shares) {
            return null;
        }
        return array_sum($shares) / count($shares);
    }

    /**
     * Median of a list of numeric values.
     *
     * @param float[] $values Non-empty list of values.
     * @return float Median.
     */
    private static function median(array $values): float {
        sort($values);
        $count = count($values);
        $mid = intdiv($count, 2);
        if ($count % 2) {
            return (float) $values[$mid];
        }
        return ((float) $values[$mid - 1] + (float) $values[$mid]) / 2.0;
    }

    /**
     * Map a magnitude (how far past the threshold) to a severity tier: 'info' just past the
     * threshold, 'warn' at 1.5x, 'high' at 2x or more.
     *
     * @param float $magnitude How far past the threshold this finding is, same unit as $threshold.
     * @param float $threshold The rule's own threshold value.
     * @return string One of 'info', 'warn', 'high'.
     */
    private static function severity(float $magnitude, float $threshold): string {
        if ($threshold <= 0) {
            return 'warn';
        }
        $ratio = $magnitude / $threshold;
        if ($ratio >= 1.0) {
            return 'high';
        }
        if ($ratio >= 0.5) {
            return 'warn';
        }
        return 'info';
    }

    /**
     * Build one finding struct (design/Hallazgos).
     *
     * @param string $type Rule id, one of the self::TYPE_* constants.
     * @param ?int $cmid Course module id, or null for a section/course-wide finding.
     * @param ?string $cohort One of 'high', 'risk', or null when not cohort-specific.
     * @param string $metric Metric name this finding is about.
     * @param float $value Measured value.
     * @param float $baseline Value being compared against.
     * @param string $severity One of 'info', 'warn', 'high'.
     * @param string[] $suggestedcauses Possible-cause hint ids (never a verdict).
     * @param string $text Rendered, non-accusatory, evidence-carrying finding text.
     * @param ?int $sectionid Section id this finding is about (tech debt fix), or null for every
     *                        finding type except {@see self::TYPE_SECTION_DROP} (or any future
     *                        section-level rule) -- never derived from `$text` by the caller.
     * @return array Finding struct.
     */
    private static function build(
        string $type,
        ?int $cmid,
        ?string $cohort,
        string $metric,
        float $value,
        float $baseline,
        string $severity,
        array $suggestedcauses,
        string $text,
        ?int $sectionid = null
    ): array {
        return [
            'type' => $type,
            'ruleversion' => self::RULE_VERSION,
            'cmid' => $cmid,
            'cohort' => $cohort,
            'metric' => $metric,
            'value' => $value,
            'baseline' => $baseline,
            'severity' => $severity,
            'suggestedcauses' => $suggestedcauses,
            'text' => $text,
            'sectionid' => $sectionid,
        ];
    }
}
