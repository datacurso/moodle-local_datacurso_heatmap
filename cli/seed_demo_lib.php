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

/**
 * Development only: functions behind cli/seed_demo.php, kept apart so they can be tested.
 *
 * Progress goes through mtrace(), which writes to the console from the command line and to the
 * output buffer under PHPUnit.
 *
 * @package    local_datacurso_heatmap
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

// Global: this file may be included from inside a function (the tests).
global $CFG;
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->dirroot . '/user/lib.php');
require_once($CFG->dirroot . '/group/lib.php');

/**
 * Whether this site is a development site: the script refuses to run anywhere else.
 *
 * Same rule as Moodle's own test course generator: developer debugging must be on.
 *
 * @return bool
 */
function heatmap_seed_is_development_site(): bool {
    global $CFG;
    return !empty($CFG->debugdeveloper);
}

/**
 * What one invocation does, from its options.
 *
 * @param array $options Parsed command line options.
 * @return string purge, partial (--grades-only/--views-only), scale, default, or none (only
 *      --aggregate: aggregate what is already there, seed nothing).
 */
function heatmap_seed_mode(array $options): string {
    if (!empty($options['purge'])) {
        return 'purge';
    }
    if (!empty($options['grades-only']) || !empty($options['views-only'])) {
        return 'partial';
    }
    if ((int) ($options['scale'] ?? 0) > 0 || (int) ($options['students'] ?? 0) > 0) {
        return 'scale';
    }
    return empty($options['aggregate']) ? 'default' : 'none';
}

/**
 * Remove everything this script generated in one course.
 *
 * Deletes the demo students' raw interactions, daily aggregates, standard log rows and follow-up
 * recipient rows in the course, unenrols them and deletes the demo groups. The hourly and
 * per-element-kind aggregates have no user column: they are deleted only when no other student
 * has data left in the course, otherwise a notice says they still include the demo activity.
 * Optionally deletes the demo accounts that are no longer enrolled anywhere.
 *
 * @param int $courseid Target course.
 * @param string $prefix Demo username prefix.
 * @param bool $deleteusers Also delete the demo accounts left without any enrolment.
 * @return void
 */
function heatmap_seed_purge(int $courseid, string $prefix, bool $deleteusers): void {
    global $DB;

    $demousers = $DB->get_records_select(
        'user',
        $DB->sql_like('username', ':p') . ' AND deleted = 0',
        ['p' => $prefix . '%'],
        'username',
        '*'
    );
    if (!$demousers) {
        mtrace('No demo users found.');
        return;
    }
    $userids = array_map('intval', array_keys($demousers));

    $deleted = [];
    foreach (array_chunk($userids, 500) as $chunk) {
        [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED);
        $params['courseid'] = $courseid;
        foreach (['local_datacurso_heatmap_logs', 'local_datacurso_heatmap_daily', 'logstore_standard_log'] as $table) {
            $where = "courseid = :courseid AND userid $insql";
            $deleted[$table] = ($deleted[$table] ?? 0) + $DB->count_records_select($table, $where, $params);
            $DB->delete_records_select($table, $where, $params);
        }
        $DB->delete_records_select(
            'local_datacurso_heatmap_intrecip',
            "userid $insql AND interventionid IN (
                SELECT id FROM {local_datacurso_heatmap_interventions} WHERE courseid = :courseid
            )",
            $params
        );
    }
    mtrace("Deleted {$deleted['local_datacurso_heatmap_logs']} visits, " .
        "{$deleted['local_datacurso_heatmap_daily']} daily rows and " .
        "{$deleted['logstore_standard_log']} standard log rows of demo users in course $courseid.");

    $othersleft = $DB->record_exists('local_datacurso_heatmap_logs', ['courseid' => $courseid]) ||
        $DB->record_exists('local_datacurso_heatmap_daily', ['courseid' => $courseid]);
    if ($othersleft) {
        mtrace('Notice: other students have data in this course, so the hourly aggregates ' .
            '(which have no user column) were kept and still include the demo activity.');
    } else {
        $DB->delete_records('local_datacurso_heatmap_hourly', ['courseid' => $courseid]);
    }
    // Cached report payloads are rebuilt from what is left.
    \local_datacurso_heatmap\local\course_revision::bump([$courseid]);

    $unenrolled = 0;
    foreach (enrol_get_instances($courseid, false) as $instance) {
        $plugin = enrol_get_plugin($instance->enrol);
        if (!$plugin) {
            continue;
        }
        [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $params['enrolid'] = $instance->id;
        $enrolled = $DB->get_fieldset_select('user_enrolments', 'userid', "enrolid = :enrolid AND userid $insql", $params);
        foreach ($enrolled as $userid) {
            $plugin->unenrol_user($instance, (int) $userid);
            $unenrolled++;
        }
    }
    $groups = $DB->get_records_select(
        'groups',
        'courseid = :courseid AND ' . $DB->sql_like('idnumber', ':g'),
        ['courseid' => $courseid, 'g' => 'hm_demo_group_%']
    );
    foreach ($groups as $group) {
        groups_delete_group($group);
    }
    mtrace("Unenrolled $unenrolled demo enrolment(s) and deleted " . count($groups) . ' demo group(s).');

    if (!$deleteusers) {
        return;
    }
    $removed = 0;
    $kept = 0;
    foreach ($demousers as $user) {
        if ($DB->record_exists('user_enrolments', ['userid' => $user->id])) {
            $kept++;
            continue;
        }
        delete_user($user);
        $removed++;
    }
    mtrace("Deleted $removed demo account(s)" . ($kept ? "; kept $kept still enrolled in other courses." : '.'));
}

/**
 * Run the incremental aggregator repeatedly until it makes no further progress, printing each
 * batch's duration. Mirrors what the scheduled task does over many cron ticks, compressed into
 * one CLI invocation for benchmarking (D14).
 *
 * @return void
 */
function heatmap_seed_run_aggregate_to_convergence(): void {
    $batch = 0;
    do {
        $started = microtime(true);
        $progressed = \local_datacurso_heatmap\local\aggregator::run(time() + 55);
        $duration = round(microtime(true) - $started, 2);
        $batch++;
        mtrace("  aggregate batch $batch: " . ($progressed ? 'merged data' : 'no progress') . " in {$duration}s");
    } while ($progressed);
    mtrace("Aggregation converged after $batch batch(es).");
}

/**
 * Deterministic behaviour-profile assignment by 1-based demo-user index, shared by the default
 * generator and `--grades-only` so both agree on who is muy_activo/promedio/bajo/abandono without
 * needing to persist that mapping anywhere.
 *
 * @param int $i 1-based demo user index (matches the `hm_demo_NN` username suffix).
 * @return string One of muy_activo|promedio|bajo|abandono.
 */
function heatmap_seed_profile_for_index(int $i): string {
    $slot = ($i - 1) % 20;
    return $slot < 5 ? 'muy_activo' : ($slot < 12 ? 'promedio' : ($slot < 17 ? 'bajo' : 'abandono'));
}

/**
 * Set (or clear) each demo user's course total grade via Moodle's gradebook API
 * ({@see grade_item::update_final_grade()} — never a raw insert into grade_grades), so
 * `cohorts::compute()` has a realistic, idempotent distribution to bucket (task 1.17).
 *
 * muy_activo ~90%, promedio ~70%, bajo ~55%, abandono ~30% of the course grade item's
 * grademin-grademax range. The two highest-numbered demo users are deliberately left/cleared
 * WITHOUT a grade, every run, to exercise "ungraded excluded from cohorts" (spec P1) regardless
 * of how many times this is rerun or how many demo students exist.
 *
 * @param int $courseid Target course.
 * @param array $users Map of 1-based index => ['id' => userid, 'profile' => string, ...].
 * @param int $total Highest demo-user index in $users (used to pick the "no grade" pair).
 * @return void
 */
function heatmap_seed_apply_course_grades(int $courseid, array $users, int $total): void {
    global $CFG;
    require_once($CFG->libdir . '/gradelib.php');

    $courseitem = \grade_item::fetch_course_item($courseid);
    if (!$courseitem) {
        mtrace('Warning: no course grade item found; skipping demo grade seeding.');
        return;
    }

    $percentbyprofile = [
        'muy_activo' => 90.0,
        'promedio' => 70.0,
        'bajo' => 55.0,
        'abandono' => 30.0,
    ];

    // Deterministic "no grade" pair: the two highest-numbered demo users, so cohorts::compute()
    // always has students excluded for lack of a grade, regardless of --users/population size.
    $nograde = $total >= 2 ? [$total, $total - 1] : [];

    $grademin = (float) $courseitem->grademin;
    $grademax = (float) $courseitem->grademax;
    $range = $grademax - $grademin;

    $graded = 0;
    $cleared = 0;
    foreach ($users as $i => $user) {
        $userid = $user['id'];
        if (in_array($i, $nograde, true)) {
            // Idempotent: clear any grade a previous run (with a different --users total, or
            // before this task existed) may have left on what must be an ungraded student.
            $courseitem->update_final_grade($userid, null, 'local_datacurso_heatmap');
            $cleared++;
            continue;
        }
        $pct = $percentbyprofile[$user['profile']] ?? null;
        if ($pct === null) {
            continue;
        }
        $finalgrade = $range > 0 ? round($grademin + ($pct / 100) * $range, 5) : $grademin;
        $courseitem->update_final_grade($userid, $finalgrade, 'local_datacurso_heatmap');
        $graded++;
    }
    mtrace("  course grades: $graded student(s) graded via gradebook API, " .
        "$cleared left/cleared without a grade.");
}

/**
 * `--grades-only`: (re)write course-total grades for hm_demo_* users ALREADY enrolled in the
 * course, without touching telemetry, users, enrolments or groups. Safe to run against a live
 * site's existing demo courses to backfill 1.17 without re-inserting duplicate events.
 *
 * @param int $courseid Target course.
 * @param string $prefix Demo username prefix.
 * @return void
 */
function heatmap_seed_grades_only(int $courseid, string $prefix): void {
    global $DB;

    $like = $DB->sql_like('u.username', ':p');
    $sql = "SELECT u.id, u.username
              FROM {user} u
              JOIN {user_enrolments} ue ON ue.userid = u.id
              JOIN {enrol} e ON e.id = ue.enrolid AND e.courseid = :courseid
             WHERE $like AND u.deleted = 0";
    $rows = $DB->get_records_sql($sql, ['courseid' => $courseid, 'p' => $prefix . '%']);

    if (!$rows) {
        mtrace("No {$prefix}* users enrolled in course $courseid; nothing to grade. " .
            "Run the default seeder (without --grades-only) first.");
        return;
    }

    $users = [];
    $maxi = 0;
    foreach ($rows as $row) {
        if (!preg_match('/^' . preg_quote($prefix, '/') . '0*(\d+)$/', $row->username, $m)) {
            continue; // Not one of this course's index-based demo users (e.g. a --scale user).
        }
        $i = (int) $m[1];
        $maxi = max($maxi, $i);
        $users[$i] = ['id' => (int) $row->id, 'profile' => heatmap_seed_profile_for_index($i)];
    }
    ksort($users);

    if (!$users) {
        mtrace("Enrolled {$prefix}* users in course $courseid don't match the indexed " .
            "username pattern (e.g. --scale users); nothing to grade.");
        return;
    }

    heatmap_seed_apply_course_grades($courseid, $users, $maxi);
    mtrace("Grades-only: processed " . count($users) . " demo user(s) in course $courseid.");
}

/**
 * `--views-only`: (re)write `\core\event\course_module_viewed` logstore rows for hm_demo_* users
 * already enrolled in the course, one per already-recorded activity visit (one row of
 * `local_datacurso_heatmap_logs` with an activity, see {@see heatmap_seed_default_demo()}), at
 * that visit's own start time so ages/retention still line up. This is what feeds
 * `report::matrix()`'s `views` column (DD21: alcance always comes from the logstore), which is
 * otherwise always 0 for demo courses since the tracker's own visits never touch the logstore.
 *
 * Idempotent and non-duplicating: first deletes only the rows THIS function previously inserted
 * for these users in this course (tagged `origin = 'cli'`), then recomputes them from current
 * telemetry — never touches a real student's logstore rows, and reruns converge to the same
 * state rather than piling up duplicates. Called automatically at the end of the default
 * generator, and available standalone to backfill views onto already-seeded live courses without
 * re-inserting telemetry (task 1.17).
 *
 * @param int $courseid Target course.
 * @param string $prefix Demo username prefix.
 * @return void
 */
function heatmap_seed_views_only(int $courseid, string $prefix): void {
    global $DB;

    $like = $DB->sql_like('u.username', ':p');
    $userssql = "SELECT u.id, u.username
                   FROM {user} u
                   JOIN {user_enrolments} ue ON ue.userid = u.id
                   JOIN {enrol} e ON e.id = ue.enrolid AND e.courseid = :courseid
                  WHERE $like AND u.deleted = 0";
    $users = $DB->get_records_sql($userssql, ['courseid' => $courseid, 'p' => $prefix . '%']);
    if (!$users) {
        mtrace("No {$prefix}* users enrolled in course $courseid; nothing to view-seed. " .
            "Run the default seeder (without --views-only) first.");
        return;
    }
    $userids = array_map('intval', array_keys($users));

    [$insql, $inparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');
    $DB->delete_records_select(
        'logstore_standard_log',
        "courseid = :courseid AND origin = 'cli' AND eventname = :eventname AND userid $insql",
        $inparams + ['courseid' => $courseid, 'eventname' => '\\core\\event\\course_module_viewed']
    );

    [$insql2, $inparams2] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');
    $sql = "SELECT id, userid, cmid, timecreated
              FROM {local_datacurso_heatmap_logs}
             WHERE courseid = :courseid AND cmid IS NOT NULL
                   AND userid $insql2";
    $visits = $DB->get_recordset_sql($sql, $inparams2 + ['courseid' => $courseid]);

    $course = get_course($courseid);
    $modinfo = get_fast_modinfo($course);
    $buffer = [];
    $total = 0;
    $flush = function () use (&$buffer, $DB) {
        if ($buffer) {
            $DB->insert_records('logstore_standard_log', $buffer);
            $buffer = [];
        }
    };
    foreach ($visits as $visit) {
        $cmid = (int) $visit->cmid;
        if (!isset($modinfo->cms[$cmid])) {
            continue; // Stale/deleted cm: no view to attribute it to.
        }
        $cm = $modinfo->cms[$cmid];
        $buffer[] = (object) [
            'eventname' => '\\core\\event\\course_module_viewed',
            'component' => 'mod_' . $cm->modname,
            'action' => 'viewed',
            'target' => 'course_module',
            'objecttable' => $cm->modname,
            'objectid' => (int) $cm->instance,
            'crud' => 'r',
            'edulevel' => 2,
            'contextid' => (int) $cm->context->id,
            'contextlevel' => CONTEXT_MODULE,
            'contextinstanceid' => $cmid,
            'userid' => (int) $visit->userid,
            'courseid' => $courseid,
            'relateduserid' => null,
            'anonymous' => 0,
            'other' => serialize([]),
            'timecreated' => (int) $visit->timecreated,
            'origin' => 'cli',
            'ip' => null,
            'realuserid' => null,
        ];
        $total++;
        if (count($buffer) >= 1000) {
            $flush();
        }
    }
    $visits->close();
    $flush();

    mtrace("  views: inserted $total course_module_viewed logstore row(s) for $courseid " .
        '(' . count($userids) . " demo user(s)).");
}

/**
 * Default demo generator: a small, profile-based population with realistic engagement spread.
 *
 * Rows have the shape the tracker produces: each visit to an activity is one visit row with its
 * active seconds (at most one hour) and its deepest scroll, on the activity's canonical selector.
 * Nothing is recorded on the course page itself, and there are no clicks: the current tracker
 * sends neither.
 *
 * @param int $courseid Target course.
 * @param \stdClass $course Course record.
 * @param \context_course $context Course context.
 * @param string $prefix Demo username prefix.
 * @param int $seedvalue Random seed for reproducibility.
 * @param int $requestedusers Requested demo student count (clamped to 1-99).
 * @return void
 */
function heatmap_seed_default_demo(
    int $courseid,
    \stdClass $course,
    \context_course $context,
    string $prefix,
    int $seedvalue,
    int $requestedusers
): void {
    global $DB, $CFG;

    mt_srand($seedvalue);
    $total = max(1, min(99, $requestedusers));

    $firstnames = ['Ana', 'Luis', 'Camila', 'Mateo', 'Valentina', 'Santiago', 'Lucía', 'Diego', 'Sofía', 'Martín',
    'Isabella', 'Tomás', 'Mariana', 'Joaquín', 'Paula', 'Nicolás', 'Daniela', 'Sebastián', 'Gabriela', 'Andrés'];
    $lastnames = ['Gómez', 'Rodríguez', 'López', 'Martínez', 'Pérez', 'García', 'Sánchez', 'Romero', 'Torres', 'Díaz',
    'Herrera', 'Castro', 'Vargas', 'Rojas', 'Morales', 'Ortiz', 'Silva', 'Medina', 'Ríos', 'Suárez'];

    // Profiles: [label, share of modules visited, visits per module, seconds per visit, scroll range, age buckets].
    // Age buckets (days ago): recent 0-29 (default report window), older 30-89, expired 90-120 (purged at retention 90).
    $profiles = [
    'muy_activo' => ['modules' => 0.9, 'visits' => [4, 9], 'secs' => [120, 900], 'scroll' => [75, 100],
        'ages' => ['recent' => 0.7, 'older' => 0.2, 'expired' => 0.1]],
    'promedio' => ['modules' => 0.55, 'visits' => [2, 5], 'secs' => [60, 420], 'scroll' => [40, 85],
        'ages' => ['recent' => 0.6, 'older' => 0.3, 'expired' => 0.1]],
    'bajo' => ['modules' => 0.25, 'visits' => [1, 2], 'secs' => [15, 120], 'scroll' => [10, 45],
        'ages' => ['recent' => 0.5, 'older' => 0.35, 'expired' => 0.15]],
    'abandono' => ['modules' => 0.4, 'visits' => [1, 4], 'secs' => [30, 300], 'scroll' => [20, 70],
        'ages' => ['recent' => 0.0, 'older' => 0.4, 'expired' => 0.6]],
    ];
    $plan = [];
    for ($i = 1; $i <= $total; $i++) {
        $plan[$i] = heatmap_seed_profile_for_index($i);
    }

    // Users, enrolment and two groups.
    $manual = enrol_get_plugin('manual');
    $instance = $DB->get_record('enrol', ['courseid' => $courseid, 'enrol' => 'manual'], '*', MUST_EXIST);
    $studentrole = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
    $groupids = [];
    foreach (['A' => 'Grupo Demo A', 'B' => 'Grupo Demo B'] as $key => $name) {
        $idnumber = 'hm_demo_group_' . $key;
        $groupids[$key] = $DB->get_field('groups', 'id', ['courseid' => $courseid, 'idnumber' => $idnumber]) ?:
        groups_create_group((object) ['courseid' => $courseid, 'name' => $name, 'idnumber' => $idnumber]);
    }

    $users = [];
    for ($i = 1; $i <= $total; $i++) {
        $username = $prefix . sprintf('%02d', $i);
        $userid = $DB->get_field('user', 'id', ['username' => $username, 'deleted' => 0]);
        if (!$userid) {
            $userid = user_create_user((object) [
            'username' => $username,
            'auth' => 'manual',
            'password' => random_string(24) . 'Aa1!',
            'firstname' => $firstnames[($i - 1) % 20],
            'lastname' => $lastnames[($i * 7) % 20] . ' (demo)',
            'email' => $username . '@example.invalid',
            'confirmed' => 1,
            'mnethostid' => $CFG->mnet_localhost_id,
            ]);
        }
        if (!is_enrolled($context, $userid)) {
            $manual->enrol_user($instance, $userid, $studentrole);
        }
        // Alternate so both groups mix every profile; only the section focus differs.
        $group = $i % 2 ? 'A' : 'B';
        groups_remove_member($groupids[$group === 'A' ? 'B' : 'A'], $userid);
        groups_add_member($groupids[$group], $userid);
        $users[$i] = ['id' => (int) $userid, 'profile' => $plan[$i], 'group' => $group];
    }

    // Task 1.17: course total grade per profile via the gradebook API (idempotent on rerun).
    heatmap_seed_apply_course_grades($courseid, $users, $total);

    // Module popularity: earlier sections hotter, a spike on exams, some deliberately cold modules.
    $cms = [];
    foreach (get_fast_modinfo($course)->get_cms() as $cm) {
        if (!$cm->visible || $cm->deletioninprogress) {
            continue;
        }
        $weight = max(0.15, 1.0 - 0.18 * $cm->sectionnum);
        if (preg_match('/examen|quiz/i', $cm->name)) {
            $weight = min(1.0, $weight + 0.45);
        }
        if (preg_match('/autoevaluaci|reflexi|presentaci/i', $cm->name)) {
            $weight = 0.0; // Cold on purpose: never visited.
        }
        // A book's visits are spread over its visible chapters, as the tracker reports them.
        $chapters = $cm->modname === 'book' ? array_map('intval', array_keys($DB->get_records(
            'book_chapters',
            ['bookid' => $cm->instance, 'hidden' => 0],
            'pagenum ASC',
            'id'
        ))) : [];
        $cms[$cm->id] = ['weight' => $weight, 'section' => (int) $cm->sectionnum, 'chapters' => $chapters];
    }

    $rand = fn(array $range): int => mt_rand($range[0], $range[1]);
    $pickage = function (array $ages) use ($rand): int {
        $r = mt_rand() / mt_getrandmax();
        if ($r < $ages['recent']) {
            return $rand([0, 29]);
        }
        return $r < $ages['recent'] + $ages['older'] ? $rand([30, 89]) : $rand([91, 120]);
    };
    $now = time();
    $records = [];
    $summary = ['recent' => 0, 'older' => 0, 'expired' => 0];
    $addvisit = function (
        int $userid,
        int $cmid,
        int $seconds,
        int $scroll,
        int $start,
        int $chapterid = 0
    ) use (
        $courseid,
        &$records,
        &$summary,
        $now
    ) {
        $age = ($now - $start) / DAYSECS;
        $summary[$age < 30 ? 'recent' : ($age < 90 ? 'older' : 'expired')]++;
        $records[] = (object) [
        'courseid' => $courseid,
        'userid' => $userid,
        'cmid' => $cmid,
        'chapterid' => $chapterid,
        'visitid' => \core\uuid::generate(),
        'lastseq' => 1,
        'element_selector' => '#module-' . $cmid,
        'seconds' => $seconds,
        'maxscroll' => $scroll,
        'timecreated' => $start,
        'timemodified' => $start + $seconds,
        ];
    };

    foreach ($users as $user) {
        $p = $profiles[$user['profile']];
        foreach ($cms as $cmid => $cm) {
            $weight = $cm['weight'];
            if ($user['group'] === 'B' && $cm['section'] === 3) {
                $weight = min(1.0, $weight + 0.5); // Group B focuses on the labs section.
            }
            if (mt_rand() / mt_getrandmax() > $weight * $p['modules']) {
                continue;
            }
            $visits = $rand($p['visits']);
            for ($v = 0; $v < $visits; $v++) {
                // One visit: its active seconds and its deepest scroll.
                $time = $now - $pickage($p['ages']) * DAYSECS - mt_rand(0, DAYSECS - 1);
                $chapterid = $cm['chapters'] ? $cm['chapters'][array_rand($cm['chapters'])] : 0;
                $addvisit($user['id'], $cmid, min(3600, $rand($p['secs'])), $rand($p['scroll']), $time, $chapterid);
            }
        }
    }

    $transaction = $DB->start_delegated_transaction();
    foreach (array_chunk($records, 1000) as $chunk) {
        $DB->insert_records('local_datacurso_heatmap_logs', $chunk);
    }
    $transaction->allow_commit();

    mtrace("Course $courseid ({$course->fullname}): " . count($users) . ' demo students, ' . count($records) . ' visits.');
    mtrace(sprintf(
        '  last 0-29 days: %d | 30-89 days: %d | 90-120 days (purged at retention 90): %d',
        $summary['recent'],
        $summary['older'],
        $summary['expired']
    ));
    $counts = array_count_values(array_column($users, 'profile'));
    foreach ($counts as $profile => $n) {
        mtrace("  profile $profile: $n");
    }
    mtrace("  groups: Grupo Demo A (id {$groupids['A']}), Grupo Demo B (id {$groupids['B']})");

    // Task 1.17 (coordinator finding #1): correlate "alcance" (logstore-only per DD21) with the
    // telemetry just seeded, so it isn't 0 on every activity for a freshly seeded demo course.
    heatmap_seed_views_only($courseid, $prefix);
}

/**
 * Bulk, bounded-memory demo generator for the P0 performance budget (D14).
 *
 * Generates ~5,000 activity visits and ~2,600 logstore views per student over 90 days (the
 * per-student daily rate stays constant), for 500 x `$scale` students unless `$students` asks for
 * another number, over `$days` days. Each visit row carries its active seconds and deepest scroll,
 * the shape the tracker produces. Both visit rows and logstore rows are generated and inserted one
 * day at a time, oldest day first, flushing every {@see SCALE_INSERT_BATCH} rows: this keeps
 * memory bounded (never more than one batch's worth of rows is held at once).
 *
 * @param int $courseid Target course.
 * @param \context_course $context Course context.
 * @param int $scale Scale factor N (1 = ~500 users / ~2.5M visits / ~1.3M logstore views).
 * @param int $seedvalue Random seed for reproducibility.
 * @param int $students Number of students instead of 500 x N; 0 keeps the reference size.
 * @param int $days Days of history to spread the rows over (1-365).
 * @return void
 */
function heatmap_seed_scale_demo(
    int $courseid,
    \context_course $context,
    int $scale,
    int $seedvalue,
    int $students = 0,
    int $days = 90
): void {
    global $DB, $CFG;

    // Local, not class/file constants: PHP does not allow `const` inside a function body.
    $scalebaseusers = 500;
    $referencedays = 90;
    $scaledays = max(1, min(365, $days));
    $scaleinsertbatch = 5000;
    $scalevisitsperuser = 5000;
    $scaleviewsperuser = 2600;

    mt_srand($seedvalue);
    $course = get_course($courseid);
    $totalusers = $students > 0 ? $students : $scalebaseusers * max(1, $scale);
    $prefix = 'hm_demo_';

    mtrace("Scale mode: creating/reusing $totalusers demo students in course $courseid...");
    $manual = enrol_get_plugin('manual');
    $instance = $DB->get_record('enrol', ['courseid' => $courseid, 'enrol' => 'manual'], '*', MUST_EXIST);
    $studentrole = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);

    $userids = [];
    for ($i = 1; $i <= $totalusers; $i++) {
        $username = $prefix . sprintf('%05d', $i);
        $userid = $DB->get_field('user', 'id', ['username' => $username, 'deleted' => 0]);
        if (!$userid) {
            $userid = user_create_user((object) [
                'username' => $username,
                'auth' => 'manual',
                'password' => random_string(24) . 'Aa1!',
                'firstname' => 'Demo',
                'lastname' => 'Scale ' . $i,
                'email' => $username . '@example.invalid',
                'confirmed' => 1,
                'mnethostid' => $CFG->mnet_localhost_id,
            ]);
        }
        if (!is_enrolled($context, $userid)) {
            $manual->enrol_user($instance, (int) $userid, $studentrole);
        }
        $userids[] = (int) $userid;
    }

    $cmids = [];
    $contextids = [];
    foreach (get_fast_modinfo($course)->get_cms() as $cm) {
        if ($cm->visible && !$cm->deletioninprogress) {
            $cmids[] = (int) $cm->id;
            $contextids[(int) $cm->id] = (int) $cm->context->id;
        }
    }
    if (!$cmids) {
        mtrace('Warning: course has no visible activities; no rows will be generated.');
    }

    $now = time();
    $rowsperday = (int) ceil(($scalevisitsperuser * count($userids)) / $referencedays);
    $viewsperday = (int) ceil(($scaleviewsperuser * count($userids)) / $referencedays);
    $totalrows = 0;
    $totalviews = 0;
    $rawbuffer = [];
    $logbuffer = [];

    $flushraw = function () use (&$rawbuffer, $DB) {
        if ($rawbuffer) {
            $DB->insert_records('local_datacurso_heatmap_logs', $rawbuffer);
            $rawbuffer = [];
        }
    };
    $flushlog = function () use (&$logbuffer, $DB) {
        if ($logbuffer) {
            $DB->insert_records('logstore_standard_log', $logbuffer);
            $logbuffer = [];
        }
    };

    // Oldest day first: rows are inserted in day-ascending order.
    for ($daysago = $scaledays - 1; $daysago >= 0; $daysago--) {
        $daystart = $now - ($daysago + 1) * DAYSECS;

        for ($n = 0; $n < $rowsperday && $cmids; $n++) {
            $userid = $userids[array_rand($userids)];
            $cmid = $cmids[array_rand($cmids)];
            $time = $daystart + mt_rand(0, DAYSECS - 1);
            $seconds = mt_rand(5, 900);
            $rawbuffer[] = (object) [
                'courseid' => $courseid,
                'userid' => $userid,
                'cmid' => $cmid,
                'visitid' => \core\uuid::generate(),
                'lastseq' => 1,
                'element_selector' => '#module-' . $cmid,
                'seconds' => $seconds,
                'maxscroll' => mt_rand(0, 100),
                'timecreated' => $time,
                'timemodified' => $time + $seconds,
            ];
            $totalrows++;
            if (count($rawbuffer) >= $scaleinsertbatch) {
                $flushraw();
            }
        }

        for ($n = 0; $n < $viewsperday && $cmids; $n++) {
            $userid = $userids[array_rand($userids)];
            $cmid = $cmids[array_rand($cmids)];
            $time = $daystart + mt_rand(0, DAYSECS - 1);
            $logbuffer[] = (object) [
                'eventname' => '\\core\\event\\course_module_viewed',
                'component' => 'core',
                'action' => 'viewed',
                'target' => 'course_module',
                'objecttable' => null,
                'objectid' => null,
                'crud' => 'r',
                'edulevel' => 2,
                'contextid' => $contextids[$cmid] ?? 0,
                'contextlevel' => CONTEXT_MODULE,
                'contextinstanceid' => $cmid,
                'userid' => $userid,
                'courseid' => $courseid,
                'relateduserid' => null,
                'anonymous' => 0,
                'other' => serialize([]),
                'timecreated' => $time,
                'origin' => 'cli',
                'ip' => null,
                'realuserid' => null,
            ];
            $totalviews++;
            if (count($logbuffer) >= $scaleinsertbatch) {
                $flushlog();
            }
        }
    }
    $flushraw();
    $flushlog();

    mtrace("Course $courseid ({$course->fullname}): " . count($userids) . " demo students, " .
        "$totalrows visits, $totalviews logstore views over $scaledays days.");
}
