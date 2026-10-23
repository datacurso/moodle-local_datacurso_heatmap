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
 * Refuses to run unless the site has developer debugging on. The cli/ folder is left out of
 * release archives (see .gitattributes).
 *
 * Default mode creates (or reuses) users hm_demo_01..NN, enrols them as students, splits them
 * into two alternating groups (B focuses on section 3) and inserts the rows the tracker produces:
 * per activity visit, one 'time' row (active seconds) and one 'scroll' row (deepest scroll), on
 * the activity's canonical selector, never on the course page. Events are spread over 0-120 days
 * so retention settings can be exercised, and each visit also gets its course_module_viewed row
 * in the standard log.
 *
 * `--scale=N` or `--students=N` switches to a bulk, bounded-memory generator sized for the
 * performance budget: N=1 is ~500 hm_demo_* students and ~5,000,000 raw rows over 90 days, plus
 * ~1,300,000 course_module_viewed rows in the standard log; `--students` and `--days` choose a
 * smaller (or larger) load at the same per-student daily rate. `--aggregate` runs the incremental
 * aggregator to convergence after seeding, or on its own without seeding anything.
 *
 * `--purge` removes everything the script generated in the course; add `--delete-users` to also
 * delete the demo accounts that are no longer enrolled anywhere.
 *
 * Usage (the plugin lives in public/local/datacurso_heatmap on Moodle 5.1 and later):
 *   php local/datacurso_heatmap/cli/seed_demo.php --courseid=15 --confirm
 *   php local/datacurso_heatmap/cli/seed_demo.php --courseid=15 --students=50 --days=30 --confirm
 *   php local/datacurso_heatmap/cli/seed_demo.php --courseid=15 --scale=1 --aggregate --confirm
 *   php local/datacurso_heatmap/cli/seed_demo.php --courseid=15 --purge --delete-users --confirm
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
    ['courseid' => 0, 'users' => 20, 'purge' => false, 'delete-users' => false, 'confirm' => false, 'seed' => 2026,
        'help' => false, 'scale' => 0, 'students' => 0, 'days' => 90, 'aggregate' => false, 'grades-only' => false,
        'views-only' => false],
    ['h' => 'help']
);

if ($options['help'] || !$options['courseid'] || !$options['confirm']) {
    cli_writeln("Seed synthetic heatmap data (DEVELOPMENT ONLY: requires developer debugging).
Options:
  --courseid=INT  Target course (required)
  --users=INT     Number of demo students of the default generator (default 20, max 99)
  --seed=INT      Random seed for reproducible data (default 2026)
  --scale=INT     Bulk generator instead of the default: N=1 is ~500 students / ~5M raw rows /
                  ~1.3M standard log views over 90 days.
  --students=INT  Bulk generator with this many students instead of 500 x N.
  --days=INT      Days of history for the bulk generator (default 90, max 365).
  --aggregate     Run the incremental aggregator to convergence. On its own it seeds nothing.
  --grades-only   Only (re)write course-total grades (via the gradebook API) for hm_demo_* users
                  already enrolled in the course; inserts no telemetry, creates no users/groups.
  --views-only    Only (re)write course_module_viewed standard log rows for hm_demo_* users
                  already enrolled in the course, one per recorded visit; idempotent.
  --purge         Remove everything this script generated in the course: raw events, daily
                  aggregates, standard log rows, enrolments and demo groups.
  --delete-users  With --purge, also delete the demo accounts left without any enrolment.
  --confirm       Required, writes to the database");
    exit(0);
}

if (!heatmap_seed_is_development_site()) {
    cli_error('This script is for development sites only: enable developer debugging first.');
}

$courseid = (int) $options['courseid'];
$course = get_course($courseid);
$context = context_course::instance($courseid);
$prefix = 'hm_demo_';

switch (heatmap_seed_mode($options)) {
    case 'purge':
        heatmap_seed_purge($courseid, $prefix, (bool) $options['delete-users']);
        exit(0);
    case 'partial':
        if ($options['grades-only']) {
            heatmap_seed_grades_only($courseid, $prefix);
        }
        if ($options['views-only']) {
            heatmap_seed_views_only($courseid, $prefix);
        }
        break;
    case 'scale':
        heatmap_seed_scale_demo(
            $courseid,
            $context,
            (int) $options['scale'],
            (int) $options['seed'],
            max(0, (int) $options['students']),
            (int) $options['days']
        );
        break;
    case 'default':
        heatmap_seed_default_demo($courseid, $course, $context, $prefix, (int) $options['seed'], (int) $options['users']);
        break;
}

if ($options['aggregate']) {
    heatmap_seed_run_aggregate_to_convergence();
}

exit(0);
