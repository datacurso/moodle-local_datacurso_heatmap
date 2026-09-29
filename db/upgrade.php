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

/**
 * Upgrade steps for DataCurso Heatmap.
 *
 * @package    local_datacurso_heatmap
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Run every pending upgrade step for this plugin.
 *
 * @param int $oldversion The version the site is upgrading from; 0 for a genuinely fresh install.
 * @return bool Always true; Moodle aborts the whole upgrade if an exception is thrown instead.
 */
function xmldb_local_datacurso_heatmap_upgrade(int $oldversion): bool {
    global $DB;
    $dbman = $DB->get_manager();

    if ($oldversion < 2026092600) {
        create_daily_hourly_state_tables($dbman);
        seed_state_watermarks($DB);
        apply_retention_defaults($DB, $oldversion);

        upgrade_plugin_savepoint(true, 2026092600, 'local', 'datacurso_heatmap');
    }

    if ($oldversion < 2026092700) {
        add_frustration_and_intervention_schema($dbman);

        upgrade_plugin_savepoint(true, 2026092700, 'local', 'datacurso_heatmap');
    }

    if ($oldversion < 2026092800) {
        reorder_daily_covering_index($dbman);

        upgrade_plugin_savepoint(true, 2026092800, 'local', 'datacurso_heatmap');
    }

    if ($oldversion < 2026092900) {
        create_snapshot_tables($dbman);

        upgrade_plugin_savepoint(true, 2026092900, 'local', 'datacurso_heatmap');
    }

    return true;
}

/**
 * Report snapshots (2026092900): create `local_datacurso_heatmap_snap` (prebuilt report payloads) and
 * `local_datacurso_heatmap_crev` (per-course data revision / dirty / view bookkeeping).
 *
 * The code that reads and writes both tables ({@see \local_datacurso_heatmap\local\snapshot},
 * {@see \local_datacurso_heatmap\local\course_revision}) is live-mounted before this step runs and
 * guards every access on `table_exists()`, so the site behaves exactly as before until this step
 * creates them. The definitions MUST match db/install.xml field for field.
 *
 * `crev.courseid` is one row per course: it is declared as a single foreign-unique KEY rather than
 * a foreign KEY plus a separate UNIQUE index on the same column, because XMLDB rejects an index
 * whose field set equals an existing key's (same gotcha as the daily table's userid key above).
 *
 * Idempotent: each table is created only if it does not exist yet, so a retried CLI upgrade is a
 * no-op the second time.
 *
 * @param \database_manager $dbman Manager bound to the current DB connection.
 * @return void
 */
function create_snapshot_tables(\database_manager $dbman): void {
    $snap = new xmldb_table('local_datacurso_heatmap_snap');
    $snap->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
    $snap->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $snap->add_field('groupid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
    $snap->add_field('viewkey', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL, null, null);
    $snap->add_field('variant', XMLDB_TYPE_CHAR, '100', null, XMLDB_NOTNULL, null, null);
    $snap->add_field('windowstart', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $snap->add_field('windowend', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $snap->add_field('datarev', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $snap->add_field('cacherev', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $snap->add_field('settingshash', XMLDB_TYPE_CHAR, '40', null, XMLDB_NOTNULL, null, null);
    $snap->add_field('payload', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL, null, null);
    $snap->add_field('builtat', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $snap->add_field('buildms', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
    $snap->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
    $snap->add_key('courseid', XMLDB_KEY_FOREIGN, ['courseid'], 'course', ['id']);
    $snap->add_index('courseid-groupid-viewkey-variant', XMLDB_INDEX_UNIQUE,
        ['courseid', 'groupid', 'viewkey', 'variant']);
    $snap->add_index('builtat', XMLDB_INDEX_NOTUNIQUE, ['builtat']);
    if (!$dbman->table_exists($snap)) {
        $dbman->create_table($snap);
    }

    $crev = new xmldb_table('local_datacurso_heatmap_crev');
    $crev->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
    $crev->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $crev->add_field('datarev', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
    $crev->add_field('dirty', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '1');
    $crev->add_field('gradefp', XMLDB_TYPE_CHAR, '40', null, XMLDB_NOTNULL, null, null);
    $crev->add_field('lastviewed', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
    $crev->add_field('lastbuilt', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
    $crev->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $crev->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
    $crev->add_key('courseid', XMLDB_KEY_FOREIGN_UNIQUE, ['courseid'], 'course', ['id']);
    $crev->add_index('lastviewed', XMLDB_INDEX_NOTUNIQUE, ['lastviewed']);
    if (!$dbman->table_exists($crev)) {
        $dbman->create_table($crev);
    }
}

/**
 * Perf P0 (2026092800): replace the daily table's `courseid-cmid-userid-day` unique index and its
 * separate `courseid-day` index with a single unique index over the SAME 4 columns as the first one
 * -- (courseid, cmid, userid, day) -- reordered to (courseid, day, cmid, userid): equality column
 * first, the range column ({@see \local_datacurso_heatmap\local\report}'s queries always filter
 * `day` as a range, never an equality) second, then the two grouping columns.
 *
 * This is the fix for the perf-benchmark FAIL (memory topic `heatmap/perf-benchmark`): with the old
 * column order, {@see \local_datacurso_heatmap\local\report::compute_matrix()} and friends' `courseid
 * + day-range` query could not use that index past its first column, and MariaDB sometimes chose the
 * single-column `userid` FK-support index instead (22+ seconds per call at benchmark scale). Once
 * `courseid, day` lead this index, the same query becomes the obviously cheap plan -- combined with
 * the matching code change (this batch) that stops filtering by `userid IN (...)` in SQL at all, so
 * there is no longer a userid predicate to tempt the optimizer away from it in the first place.
 *
 * Uniqueness is preserved (same 4 columns, so this is still the merge-lookup/idempotency guard
 * {@see \local_datacurso_heatmap\local\aggregator::merge_daily()} relies on via `$DB->get_record()`
 * on the same 4-column condition), and the old standalone `courseid-day` NOTUNIQUE index is dropped
 * because it is now a strict, redundant prefix of this one -- keeping it would only cost extra
 * write-time index maintenance during aggregation with no read benefit.
 *
 * Both drops/add are guarded by `index_exists()`/`!index_exists()` so a retried CLI upgrade is a
 * no-op the second time, same convention as every other step in this file. `index_exists()`
 * compares field SETS, not order or name (see the `courseid-cmid-userid-day` gotcha comment in
 * install.xml/this file's history), so both the old-order and new-order index defs below correctly
 * resolve to the SAME on-disk index until the drop actually runs, and to nothing afterwards.
 *
 * @param \database_manager $dbman Manager bound to the current DB connection.
 * @return void
 */
function reorder_daily_covering_index(\database_manager $dbman): void {
    $daily = new xmldb_table('local_datacurso_heatmap_daily');

    $oldcombined = new xmldb_index('courseid-cmid-userid-day', XMLDB_INDEX_UNIQUE,
        ['courseid', 'cmid', 'userid', 'day']);
    if ($dbman->index_exists($daily, $oldcombined)) {
        $dbman->drop_index($daily, $oldcombined);
    }

    $olddayonly = new xmldb_index('courseid-day', XMLDB_INDEX_NOTUNIQUE, ['courseid', 'day']);
    if ($dbman->index_exists($daily, $olddayonly)) {
        $dbman->drop_index($daily, $olddayonly);
    }

    $newcombined = new xmldb_index('courseid-day-cmid-userid', XMLDB_INDEX_UNIQUE,
        ['courseid', 'day', 'cmid', 'userid']);
    if (!$dbman->index_exists($daily, $newcombined)) {
        $dbman->add_index($daily, $newcombined);
    }
}

/**
 * Create the three P0 aggregate tables if they do not already exist.
 *
 * Idempotent: safe to run again (e.g. a retried CLI upgrade) without erroring on tables that a
 * previous, interrupted run already created.
 *
 * @param \database_manager $dbman Manager bound to the current DB connection.
 * @return void
 */
function create_daily_hourly_state_tables(\database_manager $dbman): void {
    $daily = new xmldb_table('local_datacurso_heatmap_daily');
    $daily->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
    $daily->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $daily->add_field('cmid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
    $daily->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $daily->add_field('day', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $daily->add_field('clicks', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
    $daily->add_field('seconds', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
    $daily->add_field('maxscroll', XMLDB_TYPE_INTEGER, '3', null, XMLDB_NOTNULL, null, '0');
    $daily->add_field('views', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
    $daily->add_field('rageclicks', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
    $daily->add_field('deadclicks', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
    $daily->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $daily->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
    $daily->add_key('courseid', XMLDB_KEY_FOREIGN, ['courseid'], 'course', ['id']);
    $daily->add_key('userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
    $daily->add_index('courseid-cmid-userid-day', XMLDB_INDEX_UNIQUE, ['courseid', 'cmid', 'userid', 'day']);
    $daily->add_index('courseid-day', XMLDB_INDEX_NOTUNIQUE, ['courseid', 'day']);
    // No separate index on userid alone: the foreign key above already gets a supporting index on
    // that column from the DB layer, and an XMLDB index with the exact same field set as an
    // existing key is rejected as a coding_exception ("Key X collides with index Y") regardless
    // of the two names being different — the check is by field-set equality, not by name.
    if (!$dbman->table_exists($daily)) {
        $dbman->create_table($daily);
    }

    $hourly = new xmldb_table('local_datacurso_heatmap_hourly');
    $hourly->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
    $hourly->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $hourly->add_field('groupid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
    $hourly->add_field('hourstart', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $hourly->add_field('activeusers', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
    $hourly->add_field('seconds', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
    $hourly->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
    $hourly->add_key('courseid', XMLDB_KEY_FOREIGN, ['courseid'], 'course', ['id']);
    $hourly->add_index('courseid-groupid-hourstart', XMLDB_INDEX_UNIQUE, ['courseid', 'groupid', 'hourstart']);
    $hourly->add_index('hourstart', XMLDB_INDEX_NOTUNIQUE, ['hourstart']);
    if (!$dbman->table_exists($hourly)) {
        $dbman->create_table($hourly);
    }

    $state = new xmldb_table('local_datacurso_heatmap_state');
    $state->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
    $state->add_field('name', XMLDB_TYPE_CHAR, '40', null, XMLDB_NOTNULL, null, null);
    $state->add_field('value', XMLDB_TYPE_INTEGER, '18', null, XMLDB_NOTNULL, null, '0');
    $state->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
    $state->add_index('name', XMLDB_INDEX_UNIQUE, ['name']);
    if (!$dbman->table_exists($state)) {
        $dbman->create_table($state);
    }
}

/**
 * Insert every watermark/bookkeeping row the aggregator expects to already exist.
 *
 * Never overwrites a row a previous (possibly retried) upgrade run already inserted.
 *
 * @param \moodle_database $db Active DB connection.
 * @return void
 */
function seed_state_watermarks(\moodle_database $db): void {
    $now = time();
    $defaults = [
        'wm_rawid' => 0,
        'wm_logid' => 0,
        'wm_hour' => $now - ($now % HOURSECS),
        'wm_rawts' => 0,
        'wm_logts' => 0,
        'aggrevision' => 0,
        'lastrun' => 0,
        'lastrunduration' => 0,
        'lastpurge' => 0,
        'lastpurgerows' => 0,
        'backfilldone' => 0,
    ];
    foreach ($defaults as $name => $value) {
        if (!$db->record_exists('local_datacurso_heatmap_state', ['name' => $name])) {
            $db->insert_record('local_datacurso_heatmap_state', ['name' => $name, 'value' => $value]);
        }
    }
}

/**
 * Apply the retention-related config defaults for this step, per design decision DD10.
 *
 * A genuinely fresh install ($oldversion === 0) is left alone: {@see \local_datacurso_heatmap\local\config}
 * already defaults retentiondays to 14 when nothing is stored, so no explicit write is needed and
 * none is made. A site that already had this plugin installed before this step ($oldversion > 0)
 * must NOT silently start behaving as if retentiondays were 14 just because the new default
 * changed underneath it: if it never explicitly stored a value, that value is now written
 * explicitly as the OLD default (90), so its purge behaviour does not change without warning.
 * flushinterval follows the same idea, but keyed off its own old explicit default (20).
 *
 * @param \moodle_database $db Active DB connection.
 * @param int $oldversion The version the site is upgrading from.
 * @return void
 */
function apply_retention_defaults(\moodle_database $db, int $oldversion): void {
    if ($oldversion > 0 && get_config('local_datacurso_heatmap', 'retentiondays') === false) {
        set_config('retentiondays', 90, 'local_datacurso_heatmap');
    }

    $flushinterval = get_config('local_datacurso_heatmap', 'flushinterval');
    if ($flushinterval !== false && (int) $flushinterval === 20) {
        set_config('flushinterval', 60, 'local_datacurso_heatmap');
    }

    if (get_config('local_datacurso_heatmap', 'aggretentiondays') === false) {
        set_config('aggretentiondays', 365, 'local_datacurso_heatmap');
    }
}

/**
 * P3 schema (design DD8/DD9): add `element_kind` to the raw logs table, create the
 * `frustkind`/`interventions`/`intrecip` tables, and add the standalone `day` purge index the
 * design calls out as missing from the daily table. The intervention tables and their capability
 * are inert until P4 (B15) ships the code that reads/writes them; nothing in this step depends on
 * that code existing.
 *
 * Idempotent throughout: every field/table/index addition is guarded, so a retried CLI upgrade
 * (or PHPUnit's own repeated init against a shared schema) never errors on something a previous,
 * interrupted run already created.
 *
 * @param \database_manager $dbman Manager bound to the current DB connection.
 * @return void
 */
function add_frustration_and_intervention_schema(\database_manager $dbman): void {
    $logs = new xmldb_table('local_datacurso_heatmap_logs');
    $elementkind = new xmldb_field('element_kind', XMLDB_TYPE_CHAR, '20', null, null, null, null);
    if (!$dbman->field_exists($logs, $elementkind)) {
        $dbman->add_field($logs, $elementkind);
    }

    $daily = new xmldb_table('local_datacurso_heatmap_daily');
    $dailydayindex = new xmldb_index('day', XMLDB_INDEX_NOTUNIQUE, ['day']);
    if (!$dbman->index_exists($daily, $dailydayindex)) {
        $dbman->add_index($daily, $dailydayindex);
    }

    $frustkind = new xmldb_table('local_datacurso_heatmap_frustkind');
    $frustkind->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
    $frustkind->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $frustkind->add_field('cmid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $frustkind->add_field('day', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $frustkind->add_field('elementkind', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, null);
    $frustkind->add_field('rage', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
    $frustkind->add_field('dead', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
    $frustkind->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
    $frustkind->add_key('courseid', XMLDB_KEY_FOREIGN, ['courseid'], 'course', ['id']);
    $frustkind->add_key('cmid', XMLDB_KEY_FOREIGN, ['cmid'], 'course_modules', ['id']);
    $frustkind->add_index('courseid-cmid-day-elementkind', XMLDB_INDEX_UNIQUE,
        ['courseid', 'cmid', 'day', 'elementkind']);
    $frustkind->add_index('day', XMLDB_INDEX_NOTUNIQUE, ['day']);
    if (!$dbman->table_exists($frustkind)) {
        $dbman->create_table($frustkind);
    }

    $interventions = new xmldb_table('local_datacurso_heatmap_interventions');
    $interventions->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
    $interventions->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $interventions->add_field('cmid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
    $interventions->add_field('criterion', XMLDB_TYPE_CHAR, '40', null, XMLDB_NOTNULL, null, null);
    $interventions->add_field('criteriondata', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL, null, null);
    $interventions->add_field('senderid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $interventions->add_field('recipientcount', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
    $interventions->add_field('returnedcount', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
    $interventions->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $interventions->add_field('closedat', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
    $interventions->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
    $interventions->add_key('courseid', XMLDB_KEY_FOREIGN, ['courseid'], 'course', ['id']);
    $interventions->add_key('senderid', XMLDB_KEY_FOREIGN, ['senderid'], 'user', ['id']);
    $interventions->add_index('courseid-timecreated', XMLDB_INDEX_NOTUNIQUE, ['courseid', 'timecreated']);
    $interventions->add_index('closedat', XMLDB_INDEX_NOTUNIQUE, ['closedat']);
    if (!$dbman->table_exists($interventions)) {
        $dbman->create_table($interventions);
    }

    $intrecip = new xmldb_table('local_datacurso_heatmap_intrecip');
    $intrecip->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
    $intrecip->add_field('interventionid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $intrecip->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $intrecip->add_field('returnedat', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
    $intrecip->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
    $intrecip->add_key('interventionid', XMLDB_KEY_FOREIGN, ['interventionid'],
        'local_datacurso_heatmap_interventions', ['id']);
    $intrecip->add_key('userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
    // No separate index on userid alone: see the matching comment in install.xml -- the KEY
    // userid foreign key above already gets a supporting index on that column from the DB layer,
    // and an XMLDB index with the exact same field set as an existing key is rejected as a
    // coding_exception regardless of the two names being different.
    $intrecip->add_index('interventionid-userid', XMLDB_INDEX_UNIQUE, ['interventionid', 'userid']);
    if (!$dbman->table_exists($intrecip)) {
        $dbman->create_table($intrecip);
    }
}
