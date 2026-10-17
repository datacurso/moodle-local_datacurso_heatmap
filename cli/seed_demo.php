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
require_once(__DIR__ . '/seed_demo_lib.php');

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
