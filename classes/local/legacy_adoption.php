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

use database_manager;
use moodle_database;
use xmldb_field;
use xmldb_index;
use xmldb_table;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/ddllib.php');

/**
 * Install-time adoption of a site that ran this plugin under its legacy component name.
 *
 * Until 0.7.0 the plugin was `local_datcursoheatmap` (a typo). Installing the renamed component
 * on such a site must keep every table row, setting, permission, message preference and task
 * state. Moodle sees the new component as a brand-new plugin, so this runs from
 * `xmldb_local_datacurso_heatmap_install()` (and `_install_recovery()`), right after install.xml
 * created the 9 empty new tables, in this order:
 *
 * 0. Preflight guards, before any DDL (MySQL DDL implicitly commits, so nothing can be rolled
 *    back once a table is renamed): the legacy plugin directory must be gone, and no new table
 *    may hold rows while its legacy twin exists.
 * 1. Tables: each legacy table replaces its empty new twin (drop new, rename legacy), except the
 *    ones in {@see self::DROPPED}, whose legacy rows no longer fit the current schema.
 * 2. Replay the legacy upgrade steps the legacy install never reached (idempotent helpers), then
 *    bring the adopted tables to the current schema: drop the columns and redundant indexes the
 *    current db/install.xml no longer has, and add the daily book chapter column it gained.
 * 3. One DML transaction: config, capabilities, role capabilities, message provider, message
 *    preferences, scheduled/adhoc tasks. Retention defaults are evaluated right after the config
 *    move, against the migrated legacy values.
 * 4. Completion marker, last: the legacy config_plugins rows (version included) are deleted, which
 *    also unregisters the legacy plugin.
 *
 * Every step is idempotent, so a rerun, or install_recovery after a crash at any point, converges
 * to the same end state. Log history (logstore, task_log, config_log) is deliberately untouched.
 *
 * @package    local_datacurso_heatmap
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class legacy_adoption {
    /** @var string Legacy frankenstyle component. */
    public const LEGACY = 'local_datcursoheatmap';

    /** @var string Legacy plugin name within the local plugin type. */
    public const LEGACY_NAME = 'datcursoheatmap';

    /** @var string Current frankenstyle component. */
    public const COMPONENT = 'local_datacurso_heatmap';

    /** @var string[] Short names of the legacy plugin tables. */
    public const TABLES = ['logs', 'daily', 'hourly', 'state', 'frustkind', 'interventions', 'intrecip', 'snap', 'crev'];

    /**
     * @var string[] Legacy tables dropped instead of adopted.
     *
     * The legacy raw log holds one row per browser event, while the current table holds one row
     * per visit. Raw rows only live until they are aggregated (14 days by default) and the
     * adopted daily table already holds what was merged, so only events from the last few
     * minutes before the move are lost. The per-kind frustration table no longer exists: no
     * report ever read it.
     */
    public const DROPPED = ['logs', 'frustkind'];

    /** @var array<string,string[]> Columns of adopted legacy tables that the current schema dropped. */
    private const DROPPED_FIELDS = [
        'daily' => ['timemodified'],
        'hourly' => ['seconds'],
        'snap' => ['buildms'],
        'crev' => ['timemodified'],
    ];

    /**
     * @var array<string,string[]> Index fields of adopted legacy tables that the current schema
     * dropped as redundant: each was the supporting index of a foreign key already covered by a
     * longer index starting with the same column.
     */
    private const DROPPED_INDEXES = [
        'daily' => ['courseid'],
        'hourly' => ['courseid'],
        'snap' => ['courseid'],
        'interventions' => ['courseid'],
        'intrecip' => ['interventionid'],
    ];

    /** @var string Nothing legacy found, new plugin tables empty. */
    public const RESULT_FRESH = 'fresh';

    /** @var string A legacy install was adopted. */
    public const RESULT_ADOPTED = 'adopted';

    /** @var string Nothing legacy left, and the new tables already hold data (a rerun). */
    public const RESULT_NOOP = 'noop';

    /** @var string[] config_plugins rows of the legacy plugin that are never copied. */
    private const CONFIG_SKIP = ['version', 'installrunning'];

    /**
     * Adopt a legacy install if there is one.
     *
     * @return string One of the RESULT_* constants.
     * @throws \moodle_exception When a guard fails; the database is left untouched.
     */
    public static function run(): string {
        return self::adopt(\core_component::get_plugin_directory('local', self::LEGACY_NAME));
    }

    /**
     * Adopt a legacy install, given where (if anywhere) the legacy plugin directory is.
     * Test seam for the old-directory guard; production code calls {@see run()}.
     *
     * @param string|null $legacydirectory Legacy plugin directory on disk, null when absent.
     * @return string One of the RESULT_* constants.
     * @throws \moodle_exception When a guard fails; the database is left untouched.
     */
    public static function adopt(?string $legacydirectory): string {
        global $DB;
        $dbman = $DB->get_manager();

        // Step 0: preflight, before any DDL.
        if ($legacydirectory !== null) {
            throw self::guard_failure('the legacy plugin directory local/' . self::LEGACY_NAME . ' (' .
                $legacydirectory . ') is still present; remove it before installing ' . self::COMPONENT);
        }
        $legacyversion = self::legacy_version($DB, $dbman);
        if ($legacyversion === null) {
            return self::new_tables_empty($DB, $dbman) ? self::RESULT_FRESH : self::RESULT_NOOP;
        }
        foreach (self::TABLES as $short) {
            if (
                $dbman->table_exists(self::legacy_table($short)) && $dbman->table_exists(self::table($short))
                    && $DB->record_exists(self::table($short), [])
            ) {
                throw self::guard_failure('table ' . self::table($short) . ' already has rows while ' .
                    self::legacy_table($short) . ' exists; refusing to merge them');
            }
        }

        // Step 1: legacy tables replace their empty new twins.
        foreach (self::TABLES as $short) {
            $legacy = new xmldb_table(self::legacy_table($short));
            if (!$dbman->table_exists($legacy)) {
                continue;
            }
            if (in_array($short, self::DROPPED, true)) {
                $dbman->drop_table($legacy);
                continue;
            }
            $new = new xmldb_table(self::table($short));
            if ($dbman->table_exists($new)) {
                $dbman->drop_table($new);
            }
            $dbman->rename_table($legacy, self::table($short));
        }

        // Step 2: replay the legacy upgrade steps the legacy install never reached.
        if ($legacyversion < 2026092600) {
            self::create_daily_hourly_state_tables($dbman);
            self::seed_state_watermarks($DB);
        }
        if ($legacyversion < 2026092700) {
            self::add_frustration_and_intervention_schema($dbman);
        }
        if ($legacyversion < 2026092800) {
            self::reorder_daily_covering_index($dbman);
        }
        if ($legacyversion < 2026092900) {
            self::create_snapshot_tables($dbman);
        }
        self::converge_schema($dbman);

        // Step 3: every registration row, in one DML transaction.
        $transaction = $DB->start_delegated_transaction();
        self::migrate_config($DB);
        if ($legacyversion < 2026092600) {
            self::apply_retention_defaults($legacyversion);
        }
        self::migrate_capabilities($DB);
        self::migrate_role_capabilities($DB);
        self::migrate_message_provider($DB);
        self::migrate_message_preferences($DB);
        self::migrate_tasks($DB);
        $transaction->allow_commit();

        // Step 4: completion marker, last.
        $DB->delete_records('config_plugins', ['plugin' => self::LEGACY]);
        self::invalidate_config(self::LEGACY);

        return self::RESULT_ADOPTED;
    }

    /**
     * Detect a legacy install.
     *
     * @param moodle_database $db Active DB connection.
     * @param database_manager $dbman Manager bound to it.
     * @return int|null Legacy version; 0 when legacy tables exist without a version row; null when
     *      there is nothing legacy at all.
     */
    private static function legacy_version(moodle_database $db, database_manager $dbman): ?int {
        $version = $db->get_field('config_plugins', 'value', ['plugin' => self::LEGACY, 'name' => 'version']);
        if ($version !== false) {
            return (int) $version;
        }
        foreach (self::TABLES as $short) {
            if ($dbman->table_exists(self::legacy_table($short))) {
                return 0;
            }
        }
        return null;
    }

    /**
     * Whether every new plugin table is empty (or missing).
     *
     * @param moodle_database $db Active DB connection.
     * @param database_manager $dbman Manager bound to it.
     * @return bool
     */
    private static function new_tables_empty(moodle_database $db, database_manager $dbman): bool {
        foreach (self::TABLES as $short) {
            if ($dbman->table_exists(self::table($short)) && $db->record_exists(self::table($short), [])) {
                return false;
            }
        }
        return true;
    }

    /**
     * Copy the legacy plugin config under the new component; a value the new plugin already has wins.
     *
     * @param moodle_database $db Active DB connection.
     * @return void
     */
    private static function migrate_config(moodle_database $db): void {
        $existing = $db->get_records_menu('config_plugins', ['plugin' => self::COMPONENT], '', 'name, value');
        foreach ($db->get_records('config_plugins', ['plugin' => self::LEGACY], 'id') as $row) {
            if (in_array($row->name, self::CONFIG_SKIP, true) || array_key_exists($row->name, $existing)) {
                continue;
            }
            $db->insert_record('config_plugins', (object) ['plugin' => self::COMPONENT, 'name' => $row->name,
                'value' => $row->value]);
        }
        self::invalidate_config(self::COMPONENT);
    }

    /**
     * Rename the capability definitions in place, so update_capabilities() keeps them as they are.
     *
     * @param moodle_database $db Active DB connection.
     * @return void
     */
    private static function migrate_capabilities(moodle_database $db): void {
        foreach ($db->get_records('capabilities', ['component' => self::LEGACY], 'id') as $cap) {
            $newname = self::new_capability($cap->name);
            if ($db->record_exists('capabilities', ['name' => $newname])) {
                $db->delete_records('capabilities', ['id' => $cap->id]);
                continue;
            }
            $db->update_record('capabilities', (object) ['id' => $cap->id, 'name' => $newname,
                'component' => self::COMPONENT]);
        }
    }

    /**
     * Rename every role capability row, in every context, keeping its permission.
     *
     * @param moodle_database $db Active DB connection.
     * @return void
     */
    private static function migrate_role_capabilities(moodle_database $db): void {
        $select = $db->sql_like('capability', ':prefix');
        $params = ['prefix' => $db->sql_like_escape(self::legacy_capability_prefix()) . '%'];
        $rows = $db->get_recordset_select(
            'role_capabilities',
            $select,
            $params,
            'id',
            'id, contextid, roleid, capability'
        );
        foreach ($rows as $row) {
            $newname = self::new_capability($row->capability);
            if (
                $db->record_exists('role_capabilities', ['contextid' => $row->contextid, 'roleid' => $row->roleid,
                    'capability' => $newname])
            ) {
                $db->delete_records('role_capabilities', ['id' => $row->id]);
                continue;
            }
            $db->set_field('role_capabilities', 'capability', $newname, ['id' => $row->id]);
        }
        $rows->close();
    }

    /**
     * Move the message provider row, so message_update_providers() keeps its admin defaults.
     *
     * @param moodle_database $db Active DB connection.
     * @return void
     */
    private static function migrate_message_provider(moodle_database $db): void {
        foreach ($db->get_records('message_providers', ['component' => self::LEGACY], 'id') as $provider) {
            if ($db->record_exists('message_providers', ['component' => self::COMPONENT, 'name' => $provider->name])) {
                $db->delete_records('message_providers', ['id' => $provider->id]);
                continue;
            }
            $db->set_field('message_providers', 'component', self::COMPONENT, ['id' => $provider->id]);
        }
    }

    /**
     * Rename the message preferences: site defaults (config_plugins plugin=message) and per user.
     *
     * @param moodle_database $db Active DB connection.
     * @return void
     */
    private static function migrate_message_preferences(moodle_database $db): void {
        $legacy = '_provider_' . self::LEGACY . '_';
        $new = '_provider_' . self::COMPONENT . '_';
        $params = ['pattern' => '%' . $db->sql_like_escape($legacy) . '%'];

        $select = "plugin = 'message' AND " . $db->sql_like('name', ':pattern');
        foreach ($db->get_records_select('config_plugins', $select, $params, 'id') as $row) {
            $newname = str_replace($legacy, $new, $row->name);
            if ($db->record_exists('config_plugins', ['plugin' => 'message', 'name' => $newname])) {
                $db->delete_records('config_plugins', ['id' => $row->id]);
                continue;
            }
            $db->set_field('config_plugins', 'name', $newname, ['id' => $row->id]);
        }
        self::invalidate_config('message');

        $rows = $db->get_recordset_select(
            'user_preferences',
            $db->sql_like('name', ':pattern'),
            $params,
            'id',
            'id, userid, name'
        );
        foreach ($rows as $row) {
            $newname = str_replace($legacy, $new, $row->name);
            if ($db->record_exists('user_preferences', ['userid' => $row->userid, 'name' => $newname])) {
                $db->delete_records('user_preferences', ['id' => $row->id]);
                continue;
            }
            $db->set_field('user_preferences', 'name', $newname, ['id' => $row->id]);
        }
        $rows->close();
    }

    /**
     * Rename scheduled and adhoc task rows, keeping lastruntime, customisation and customdata.
     *
     * @param moodle_database $db Active DB connection.
     * @return void
     */
    private static function migrate_tasks(moodle_database $db): void {
        $select = 'component = :component OR ' . $db->sql_like('classname', ':pattern');
        $params = ['component' => self::LEGACY, 'pattern' => '%' . $db->sql_like_escape(self::LEGACY) . '%'];

        foreach ($db->get_records_select('task_scheduled', $select, $params, 'id') as $task) {
            $classname = self::new_classname($task->classname);
            if ($db->record_exists('task_scheduled', ['classname' => $classname])) {
                $db->delete_records('task_scheduled', ['id' => $task->id]);
                continue;
            }
            $db->update_record('task_scheduled', (object) ['id' => $task->id, 'classname' => $classname,
                'component' => self::COMPONENT]);
        }

        $rows = $db->get_recordset_select('task_adhoc', $select, $params, 'id', 'id, classname');
        foreach ($rows as $task) {
            $db->update_record('task_adhoc', (object) ['id' => $task->id,
                'classname' => self::new_classname($task->classname), 'component' => self::COMPONENT]);
        }
        $rows->close();
    }

    /**
     * Apply the 2026092600 retention-related config defaults, against the migrated config.
     *
     * A legacy install without a version row ($oldversion === 0) is not pinned to the old
     * retention default. Any other legacy install that never stored retentiondays gets the OLD
     * default (90) written explicitly, so its purge behaviour does not change without warning.
     * flushinterval moves off its old explicit default (20), and aggretentiondays is seeded.
     *
     * @param int $oldversion The legacy version being adopted.
     * @return void
     */
    private static function apply_retention_defaults(int $oldversion): void {
        if ($oldversion > 0 && get_config(self::COMPONENT, 'retentiondays') === false) {
            set_config('retentiondays', 90, self::COMPONENT);
        }

        $flushinterval = get_config(self::COMPONENT, 'flushinterval');
        if ($flushinterval !== false && (int) $flushinterval === 20) {
            set_config('flushinterval', 60, self::COMPONENT);
        }

        if (get_config(self::COMPONENT, 'aggretentiondays') === false) {
            set_config('aggretentiondays', 365, self::COMPONENT);
        }
    }

    /**
     * Legacy 2026092600: create the daily, hourly and state aggregate tables if they are missing.
     *
     * Kept exactly as the legacy step shipped it (including the pre-2026092800 index layout of the
     * daily table), so the later replayed steps transform it the same way the real upgrade did.
     *
     * @param database_manager $dbman Manager bound to the current DB connection.
     * @return void
     */
    private static function create_daily_hourly_state_tables(database_manager $dbman): void {
        $daily = new xmldb_table(self::table('daily'));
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
        // No separate userid index: the foreign key already gets one, and XMLDB rejects an index
        // with the same field set as an existing key.
        if (!$dbman->table_exists($daily)) {
            $dbman->create_table($daily);
        }

        $hourly = new xmldb_table(self::table('hourly'));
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

        $state = new xmldb_table(self::table('state'));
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
     * Legacy 2026092600: insert every watermark/bookkeeping row the aggregator expects, never
     * overwriting one that already exists.
     *
     * @param moodle_database $db Active DB connection.
     * @return void
     */
    private static function seed_state_watermarks(moodle_database $db): void {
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
            if (!$db->record_exists(self::table('state'), ['name' => $name])) {
                $db->insert_record(self::table('state'), ['name' => $name, 'value' => $value]);
            }
        }
    }

    /**
     * Legacy 2026092700: add the daily `day` purge index, and the interventions and intrecip
     * tables. Every addition is guarded. (The legacy step also added logs.element_kind and the
     * frustkind table; neither is adopted any more, see {@see self::DROPPED}.)
     *
     * @param database_manager $dbman Manager bound to the current DB connection.
     * @return void
     */
    private static function add_frustration_and_intervention_schema(database_manager $dbman): void {
        $daily = new xmldb_table(self::table('daily'));
        $dailydayindex = new xmldb_index('day', XMLDB_INDEX_NOTUNIQUE, ['day']);
        if (!$dbman->index_exists($daily, $dailydayindex)) {
            $dbman->add_index($daily, $dailydayindex);
        }

        $interventions = new xmldb_table(self::table('interventions'));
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

        $intrecip = new xmldb_table(self::table('intrecip'));
        $intrecip->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $intrecip->add_field('interventionid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $intrecip->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $intrecip->add_field('returnedat', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $intrecip->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $intrecip->add_key('interventionid', XMLDB_KEY_FOREIGN, ['interventionid'], self::table('interventions'), ['id']);
        $intrecip->add_key('userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
        $intrecip->add_index('interventionid-userid', XMLDB_INDEX_UNIQUE, ['interventionid', 'userid']);
        if (!$dbman->table_exists($intrecip)) {
            $dbman->create_table($intrecip);
        }
    }

    /**
     * Legacy 2026092800: replace the daily table's (courseid, cmid, userid, day) unique index and
     * its (courseid, day) index with one unique index ordered (courseid, day, cmid, userid).
     *
     * index_exists() compares field sets, not order or name, so every call is guarded and a rerun
     * is a no-op.
     *
     * @param database_manager $dbman Manager bound to the current DB connection.
     * @return void
     */
    private static function reorder_daily_covering_index(database_manager $dbman): void {
        $daily = new xmldb_table(self::table('daily'));

        $oldcombined = new xmldb_index(
            'courseid-cmid-userid-day',
            XMLDB_INDEX_UNIQUE,
            ['courseid', 'cmid', 'userid', 'day']
        );
        if ($dbman->index_exists($daily, $oldcombined)) {
            $dbman->drop_index($daily, $oldcombined);
        }

        $olddayonly = new xmldb_index('courseid-day', XMLDB_INDEX_NOTUNIQUE, ['courseid', 'day']);
        if ($dbman->index_exists($daily, $olddayonly)) {
            $dbman->drop_index($daily, $olddayonly);
        }

        $newcombined = new xmldb_index(
            'courseid-day-cmid-userid',
            XMLDB_INDEX_UNIQUE,
            ['courseid', 'day', 'cmid', 'userid']
        );
        if (!$dbman->index_exists($daily, $newcombined)) {
            $dbman->add_index($daily, $newcombined);
        }
    }

    /**
     * Legacy 2026092900: create the snap and crev tables if they are missing. The definitions
     * match db/install.xml field for field.
     *
     * @param database_manager $dbman Manager bound to the current DB connection.
     * @return void
     */
    private static function create_snapshot_tables(database_manager $dbman): void {
        $snap = new xmldb_table(self::table('snap'));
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
        $snap->add_index(
            'courseid-groupid-viewkey-variant',
            XMLDB_INDEX_UNIQUE,
            ['courseid', 'groupid', 'viewkey', 'variant']
        );
        $snap->add_index('builtat', XMLDB_INDEX_NOTUNIQUE, ['builtat']);
        if (!$dbman->table_exists($snap)) {
            $dbman->create_table($snap);
        }

        $crev = new xmldb_table(self::table('crev'));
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
     * Drop the columns and redundant indexes of adopted tables that db/install.xml no longer has,
     * and add the daily table's book chapter column.
     *
     * Every drop is guarded, so a rerun, or a table that never had them, is a no-op.
     *
     * @param database_manager $dbman Manager bound to the current DB connection.
     * @return void
     */
    private static function converge_schema(database_manager $dbman): void {
        self::add_daily_chapter($dbman);
        foreach (self::DROPPED_FIELDS as $short => $fields) {
            $table = new xmldb_table(self::table($short));
            foreach ($fields as $name) {
                $field = new xmldb_field($name);
                if ($dbman->field_exists($table, $field)) {
                    $dbman->drop_field($table, $field);
                }
            }
        }
        foreach (self::DROPPED_INDEXES as $short => $fields) {
            $table = new xmldb_table(self::table($short));
            $index = new xmldb_index(implode('-', $fields), XMLDB_INDEX_NOTUNIQUE, $fields);
            if ($dbman->index_exists($table, $index)) {
                $dbman->drop_index($table, $index);
            }
        }
    }

    /**
     * Give the adopted daily table its book chapter column (1.0.2), inside its unique key: the
     * legacy (courseid, day, cmid, userid) unique index is replaced by
     * (courseid, day, cmid, chapterid, userid). Every adopted row belongs to no chapter (0).
     *
     * Every step is guarded, so a rerun, or a table that already has the column, is a no-op.
     *
     * @param database_manager $dbman Manager bound to the current DB connection.
     * @return void
     */
    private static function add_daily_chapter(database_manager $dbman): void {
        $daily = new xmldb_table(self::table('daily'));
        $field = new xmldb_field('chapterid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'cmid');
        if (!$dbman->field_exists($daily, $field)) {
            $dbman->add_field($daily, $field);
        }
        $old = new xmldb_index('courseid-day-cmid-userid', XMLDB_INDEX_UNIQUE, ['courseid', 'day', 'cmid', 'userid']);
        if ($dbman->index_exists($daily, $old)) {
            $dbman->drop_index($daily, $old);
        }
        $new = new xmldb_index(
            'courseid-day-cmid-chapterid-userid',
            XMLDB_INDEX_UNIQUE,
            ['courseid', 'day', 'cmid', 'chapterid', 'userid']
        );
        if (!$dbman->index_exists($daily, $new)) {
            $dbman->add_index($daily, $new);
        }
    }

    /**
     * New table name.
     *
     * @param string $short Short table name.
     * @return string
     */
    private static function table(string $short): string {
        return self::COMPONENT . '_' . $short;
    }

    /**
     * Legacy table name.
     *
     * @param string $short Short table name.
     * @return string
     */
    private static function legacy_table(string $short): string {
        return self::LEGACY . '_' . $short;
    }

    /**
     * Legacy capability prefix, e.g. `local/<legacy name>:`.
     *
     * @return string
     */
    private static function legacy_capability_prefix(): string {
        return 'local/' . self::LEGACY_NAME . ':';
    }

    /**
     * Map a legacy capability name to its new name.
     *
     * @param string $name Legacy capability name.
     * @return string
     */
    private static function new_capability(string $name): string {
        return 'local/datacurso_heatmap:' . substr($name, strlen(self::legacy_capability_prefix()));
    }

    /**
     * Map a legacy task class name to its new name.
     *
     * @param string $classname Legacy class name, with or without the leading backslash.
     * @return string
     */
    private static function new_classname(string $classname): string {
        return str_replace(self::LEGACY . '\\', self::COMPONENT . '\\', $classname);
    }

    /**
     * Drop the cached config of one plugin after raw config_plugins writes.
     *
     * @param string $plugin config_plugins.plugin value.
     * @return void
     */
    private static function invalidate_config(string $plugin): void {
        \cache_helper::invalidate_by_definition('core', 'config', [], $plugin);
    }

    /**
     * Build the exception every guard throws.
     *
     * @param string $reason What is wrong.
     * @return \moodle_exception
     */
    private static function guard_failure(string $reason): \moodle_exception {
        return new \moodle_exception(
            'generalexceptionmessage',
            'error',
            '',
            self::COMPONENT . ' cannot adopt the legacy ' . self::LEGACY . ' install: ' . $reason
        );
    }
}
