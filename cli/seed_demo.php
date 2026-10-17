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
 * Development only: seed synthetic students and heatmap telemetry into one course.
 *
 * Default mode creates (or reuses) users hm_demo_01..NN, enrols them as students, splits them
 * into two alternating groups (B focuses on section 3) and inserts events honouring the same
 * invariants the ingestor enforces (click value 1 with a cmid, time chunks 0.01-60 s, scroll
 * 0-100, canonical selectors). Events are spread over 0-120 days so retention settings can be
 * exercised.
 *
 * `--scale=N` switches to a bulk, bounded-memory generator sized for the P0 performance budget
 * (D14): N=1 creates ~500 hm_demo_* students and ~5,000,000 raw interaction rows over 90 days,
 * inserted in chronological, ~5000-row batches so ids stay monotonic with timecreated (required
 * for the aggregator's PK-range batching to behave like it would on a real, growing site), plus
 * ~1,300,000 course_module_viewed rows in the standard logstore, restricted to hm_demo_* users
 * only. `--aggregate` runs the incremental aggregator to convergence afterwards (or on its own,
 * after the default generator), printing each batch's duration. Both flags require the P0
 * aggregation schema (`local_datacurso_heatmap_daily`/`_state`) to already exist; on a site that has
 * not gone through that upgrade yet they refuse to run with a clear message instead of fataling.
 *
 * Usage:
 *   php local/datacurso_heatmap/cli/seed_demo.php --courseid=15 --confirm
 *   php local/datacurso_heatmap/cli/seed_demo.php --courseid=15 --purge --confirm
 *   php local/datacurso_heatmap/cli/seed_demo.php --courseid=15 --scale=1 --aggregate --confirm
 *
 * @package    local_datacurso_heatmap
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->dirroot . '/user/lib.php');
require_once($CFG->dirroot . '/group/lib.php');

[$options, $unrecognised] = cli_get_params(
    ['courseid' => 0, 'users' => 20, 'purge' => false, 'confirm' => false, 'seed' => 2026, 'help' => false,
        'scale' => 0, 'aggregate' => false, 'grades-only' => false, 'views-only' => false],
    ['h' => 'help']
);

if ($options['help'] || !$options['courseid'] || !$options['confirm']) {
    cli_writeln("Seed synthetic heatmap data (DEVELOPMENT ONLY).
Options:
  --courseid=INT  Target course (required)
  --users=INT     Number of demo students (default 20, max 99), ignored when --scale is set
  --purge         Delete heatmap logs of hm_demo_* users in the course and exit
  --seed=INT      Random seed for reproducible data (default 2026)
  --scale=INT     Bulk generator instead of the default: N=1 is ~500 students / ~5M raw rows /
                  ~1.3M logstore views over 90 days. Requires the P0 aggregation schema.
  --aggregate     Run the incremental aggregator to convergence after seeding (or on its own).
                  Requires the P0 aggregation schema.
  --grades-only   Only (re)write course-total grades (via the gradebook API) for hm_demo_* users
                  already enrolled in the course; inserts no telemetry, creates no users/groups.
  --views-only    Only (re)write course_module_viewed logstore rows for hm_demo_* users already
                  enrolled in the course, derived from their existing telemetry (one view per
                  recorded visit); idempotent, never duplicates telemetry or touches real users.
  --confirm       Required, writes to the database");
    exit(0);
}

$courseid = (int) $options['courseid'];
$course = get_course($courseid);
$context = context_course::instance($courseid);
$prefix = 'hm_demo_';

$demousers = $DB->get_records_select('user', $DB->sql_like('username', ':p'), ['p' => $prefix . '%'], 'username', 'id, username');

if ($options['purge']) {
    if ($demousers) {
        [$insql, $params] = $DB->get_in_or_equal(array_keys($demousers), SQL_PARAMS_NAMED);
        $params['courseid'] = $courseid;
        $count = $DB->count_records_select('local_datacurso_heatmap_logs', "courseid = :courseid AND userid $insql", $params);
        $DB->delete_records_select('local_datacurso_heatmap_logs', "courseid = :courseid AND userid $insql", $params);
        cli_writeln("Deleted $count demo events from course $courseid.");
    } else {
        cli_writeln('No demo users found.');
    }
    exit(0);
}

$scale = max(0, (int) $options['scale']);
$aggregaterequested = (bool) $options['aggregate'];

if (($scale > 0 || $aggregaterequested) && !heatmap_seed_schema_ready()) {
    cli_writeln('Error: --scale and --aggregate require the P0 aggregation schema ' .
        '(local_datacurso_heatmap_daily/_state), which is not installed on this site yet. ' .
        'Run without these options until the plugin has been upgraded.');
    exit(1);
}

if ($options['grades-only'] || $options['views-only']) {
    if ($options['grades-only']) {
        heatmap_seed_grades_only($courseid, $prefix);
    }
    if ($options['views-only']) {
        heatmap_seed_views_only($courseid, $prefix);
    }
} else if ($scale > 0) {
    heatmap_seed_scale_demo($courseid, $context, $scale, (int) $options['seed']);
} else {
    heatmap_seed_default_demo($courseid, $course, $context, $prefix, (int) $options['seed'], (int) $options['users']);
}

if ($aggregaterequested) {
    heatmap_seed_run_aggregate_to_convergence();
}

exit(0);

/**
 * Whether the P0 aggregation schema this script's bulk/aggregate options depend on exists.
 *
 * @return bool True once `local_datacurso_heatmap_daily` and `local_datacurso_heatmap_state` exist.
 */
function heatmap_seed_schema_ready(): bool {
    global $DB;
    $dbman = $DB->get_manager();
    return $dbman->table_exists('local_datacurso_heatmap_daily') && $dbman->table_exists('local_datacurso_heatmap_state');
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
        cli_writeln("  aggregate batch $batch: " . ($progressed ? 'merged data' : 'no progress') . " in {$duration}s");
    } while ($progressed);
    cli_writeln("Aggregation converged after $batch batch(es).");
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
        cli_writeln('Warning: no course grade item found; skipping demo grade seeding.');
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
    cli_writeln("  course grades: $graded student(s) graded via gradebook API, " .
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
        cli_writeln("No {$prefix}* users enrolled in course $courseid; nothing to grade. " .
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
        cli_writeln("Enrolled {$prefix}* users in course $courseid don't match the indexed " .
            "username pattern (e.g. --scale users); nothing to grade.");
        return;
    }

    heatmap_seed_apply_course_grades($courseid, $users, $maxi);
    cli_writeln("Grades-only: processed " . count($users) . " demo user(s) in course $courseid.");
}

/**
 * `--views-only`: (re)write `\core\event\course_module_viewed` logstore rows for hm_demo_* users
 * already enrolled in the course, one per already-recorded telemetry "visit" (a visit is marked
 * by exactly one 'click' row per (user, cmid) in `local_datacurso_heatmap_logs`, see
 * {@see heatmap_seed_default_demo()}), at that visit's own timestamp so ages/retention still line
 * up. This is what feeds `report::matrix()`'s `views` column (DD21: alcance always comes from the
 * logstore), which is otherwise always 0 for demo courses since the tracker's own click/time/
 * scroll events never touch the logstore.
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
        cli_writeln("No {$prefix}* users enrolled in course $courseid; nothing to view-seed. " .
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
             WHERE courseid = :courseid AND cmid IS NOT NULL AND event_type = 'click' AND userid $insql2";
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

    cli_writeln("  views: inserted $total course_module_viewed logstore row(s) for $courseid " .
        '(' . count($userids) . " demo user(s)).");
}

/**
 * Default demo generator: a small, profile-based population with realistic engagement spread,
 * unchanged in behaviour from before `--scale`/`--aggregate` were added.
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

    // Profiles: [label, share of modules visited, clicks per visit, seconds per visit, scroll range, age buckets].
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
        $cms[$cm->id] = ['weight' => $weight, 'section' => (int) $cm->sectionnum];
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
    $event = function (int $userid, ?int $cmid, string $type, float $value, int $time) use ($courseid, &$records, &$summary, $now) {
        $age = ($now - $time) / DAYSECS;
        $summary[$age < 30 ? 'recent' : ($age < 90 ? 'older' : 'expired')]++;
        $records[] = (object) [
        'courseid' => $courseid,
        'userid' => $userid,
        'cmid' => $cmid,
        'eventid' => \core\uuid::generate(),
        'event_type' => $type,
        'element_selector' => $cmid === null ? '#region-main' : '#module-' . $cmid,
        'value' => round($value, 2),
        'timecreated' => $time,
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
                $time = $now - $pickage($p['ages']) * DAYSECS - mt_rand(0, DAYSECS - 1);
                $event($user['id'], $cmid, 'click', 1, $time);
                // Time is stored in chunks of at most 60 s, like the tracker samples it.
                $secs = $rand($p['secs']);
                for ($t = 0; $secs > 0; $t++) {
                    $chunk = min(60, $secs);
                    $event($user['id'], $cmid, 'time', $chunk, $time + 60 * ($t + 1));
                    $secs -= $chunk;
                }
            }
        }
        // Course page itself: scroll depth and some time on the course view.
        $sessions = $rand([2, 8]);
        for ($s = 0; $s < $sessions; $s++) {
            $time = $now - $pickage($p['ages']) * DAYSECS - mt_rand(0, DAYSECS - 1);
            $event($user['id'], null, 'scroll', $rand($p['scroll']), $time);
            $event($user['id'], null, 'time', $rand([10, 60]), $time + 30);
        }
    }

    $transaction = $DB->start_delegated_transaction();
    foreach (array_chunk($records, 1000) as $chunk) {
        $DB->insert_records('local_datacurso_heatmap_logs', $chunk);
    }
    $transaction->allow_commit();

    cli_writeln("Course $courseid ({$course->fullname}): " . count($users) . ' demo students, ' . count($records) . ' events.');
    cli_writeln(sprintf(
        '  last 0-29 days: %d | 30-89 days: %d | 90-120 days (purged at retention 90): %d',
        $summary['recent'],
        $summary['older'],
        $summary['expired']
    ));
    $counts = array_count_values(array_column($users, 'profile'));
    foreach ($counts as $profile => $n) {
        cli_writeln("  profile $profile: $n");
    }
    cli_writeln("  groups: Grupo Demo A (id {$groupids['A']}), Grupo Demo B (id {$groupids['B']})");

    // Task 1.17 (coordinator finding #1): correlate "alcance" (logstore-only per DD21) with the
    // telemetry just seeded, so it isn't 0 on every activity for a freshly seeded demo course.
    heatmap_seed_views_only($courseid, $prefix);
}

/**
 * Bulk, bounded-memory demo generator for the P0 performance budget (D14).
 *
 * Generates a fixed ~10,000 raw rows and ~2,600 logstore views per user regardless of `$scale`
 * (500 users and 5,000,000 rows both scale linearly with N, so the per-user rate stays constant),
 * spread evenly over the last {@see SCALE_DAYS} days. Both raw rows and logstore rows are
 * generated and inserted one day at a time, oldest day first, flushing every
 * {@see SCALE_INSERT_BATCH} rows: this keeps memory bounded (never more than one batch's worth of
 * rows is held at once) and keeps `local_datacurso_heatmap_logs` ids roughly monotonic with
 * `timecreated`, which is what the aggregator's PK-range batching assumes on a real site.
 *
 * @param int $courseid Target course.
 * @param \context_course $context Course context.
 * @param int $scale Scale factor N (1 = ~500 users / ~5M raw rows / ~1.3M logstore views).
 * @param int $seedvalue Random seed for reproducibility.
 * @return void
 */
function heatmap_seed_scale_demo(int $courseid, \context_course $context, int $scale, int $seedvalue): void {
    global $DB, $CFG;

    // Local, not class/file constants: PHP does not allow `const` inside a function body.
    $scalebaseusers = 500;
    $scaledays = 90;
    $scaleinsertbatch = 5000;
    $scalerawrowsperuser = 10000;
    $scaleviewsperuser = 2600;

    mt_srand($seedvalue);
    $course = get_course($courseid);
    $totalusers = $scalebaseusers * $scale;
    $prefix = 'hm_demo_';

    cli_writeln("Scale mode: creating/reusing $totalusers demo students in course $courseid...");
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
        cli_writeln('Warning: course has no visible activities; raw rows will only target the course page.');
    }

    $now = time();
    $rowsperday = (int) ceil(($scalerawrowsperuser * count($userids)) / $scaledays);
    $viewsperday = (int) ceil(($scaleviewsperuser * count($userids)) / $scaledays);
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

    // Oldest day first: rows are inserted in day-ascending order, keeping ids roughly monotonic
    // with timecreated across the whole run.
    for ($daysago = $scaledays - 1; $daysago >= 0; $daysago--) {
        $daystart = $now - ($daysago + 1) * DAYSECS;

        for ($n = 0; $n < $rowsperday && $cmids; $n++) {
            $userid = $userids[array_rand($userids)];
            $cmid = $cmids[array_rand($cmids)];
            $time = $daystart + mt_rand(0, DAYSECS - 1);
            $type = (mt_rand(0, 1) === 0) ? 'click' : 'time';
            $value = $type === 'click' ? 1 : mt_rand(1, 60);
            $rawbuffer[] = (object) [
                'courseid' => $courseid,
                'userid' => $userid,
                'cmid' => $cmid,
                'eventid' => \core\uuid::generate(),
                'event_type' => $type,
                'element_selector' => '#module-' . $cmid,
                'value' => $value,
                'timecreated' => $time,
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

    cli_writeln("Course $courseid ({$course->fullname}): " . count($userids) . " demo students, " .
        "$totalrows raw events, $totalviews logstore views over $scaledays days.");
}
