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
 * Install-time adoption of a legacy local_datcursoheatmap install (sdd/component-rename).
 *
 * PHPUnit's own init installs this plugin fresh, so every test first turns that fresh install
 * back into a legacy one: the new tables are renamed to their legacy names (with seeded rows),
 * empty new tables are recreated from db/install.xml, and the registration rows (capabilities,
 * role overrides, message provider and preferences, tasks, config) are moved under the legacy
 * component. {@see legacy_adoption::run()} must then turn it back. DDL implicitly commits on
 * MySQL, so tearDown() always restores the table names regardless of the outcome.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\legacy_adoption
 */
final class legacy_adoption_test extends \advanced_testcase {
    /** @var string Legacy component. */
    private const LEGACY = 'local_datcursoheatmap';

    /** @var string New component. */
    private const CURRENT = 'local_datacurso_heatmap';

    /** @var string[] Short names of the current plugin tables. */
    private const TABLES = ['logs', 'daily', 'hourly', 'state', 'interventions', 'intrecip', 'snap', 'crev'];

    /** @var string Adhoc task customdata used to prove the payload is kept. */
    private const ADHOC_DATA = '{"courseid":7,"groupid":0,"tz":"UTC","lang":"en","mode":"full","viewkey":"abc"}';

    /**
     * Load the install entry points once per process.
     */
    public static function setUpBeforeClass(): void {
        global $CFG;
        require_once($CFG->dirroot . '/local/datacurso_heatmap/db/install.php');
        require_once($CFG->libdir . '/ddllib.php');
        parent::setUpBeforeClass();
    }

    /**
     * Always put the table names back, even when a test failed half way.
     */
    protected function tearDown(): void {
        $this->restore_tables();
        parent::tearDown();
    }

    /**
     * Spike (task 2.1): a plugin table can be renamed to its legacy name inside a test.
     */
    public function test_spike_table_can_be_renamed_to_legacy_name(): void {
        global $DB;
        $this->resetAfterTest();
        $this->make_legacy_tables(['logs'], 2);

        $dbman = $DB->get_manager();
        $this->assertTrue($dbman->table_exists(self::LEGACY . '_logs'));
        $this->assertTrue($dbman->table_exists(self::CURRENT . '_logs'));
        $this->assertSame(2, $DB->count_records(self::LEGACY . '_logs'));
        $this->assertSame(0, $DB->count_records(self::CURRENT . '_logs'));
    }

    /**
     * Spike (task 2.1): the previous test's rename does not leak into the next test.
     */
    public function test_spike_state_is_clean_after_a_rename(): void {
        global $DB;
        $this->resetAfterTest();
        $dbman = $DB->get_manager();
        foreach (self::TABLES as $short) {
            $this->assertTrue($dbman->table_exists(self::CURRENT . '_' . $short), "new $short must exist");
            $this->assertFalse($dbman->table_exists(self::LEGACY . '_' . $short), "legacy $short must be gone");
        }
        $this->assertSame(0, $DB->count_records(self::CURRENT . '_logs'));
        $this->assertSame([], $this->schema_errors());
    }

    /**
     * A site that never had the legacy plugin: nothing to adopt, nothing touched.
     *
     * Case: MDL-INT-044.
     */
    public function test_fresh_install_is_a_noop(): void {
        global $DB;
        $this->resetAfterTest();
        $configbefore = (array) get_config(self::CURRENT);
        $capsbefore = $DB->count_records('capabilities', ['component' => self::CURRENT]);

        $this->assertSame(legacy_adoption::RESULT_FRESH, legacy_adoption::run());
        $this->assertTrue(\xmldb_local_datacurso_heatmap_install());

        $this->assertSame($configbefore, (array) get_config(self::CURRENT));
        $this->assertSame(4, $capsbefore);
        $this->assertSame($capsbefore, $DB->count_records('capabilities', ['component' => self::CURRENT]));
        $this->assertSame([], $this->legacy_tables());
        $this->assertSame([], $this->schema_errors());
    }

    /**
     * 0.6.0: every table adopted with its rows except the raw log, which is dropped (its legacy
     * one-row-per-event format does not fit the current one-row-per-visit table); every
     * registration row moved, no replay.
     *
     * Case: MDL-INT-044.
     */
    public function test_adopts_060_install(): void {
        global $DB;
        $this->resetAfterTest();
        $newversion = get_config(self::CURRENT, 'version');
        $this->make_legacy_tables(self::TABLES, 3);
        $this->make_legacy_frustkind();
        $fixture = $this->make_legacy_registration(2026092900, ['flushinterval' => 45, 'retentiondays' => 30]);
        $this->assertCount(9, $this->legacy_tables());

        $this->assertSame(legacy_adoption::RESULT_ADOPTED, legacy_adoption::run());

        foreach (self::TABLES as $short) {
            $expected = in_array($short, legacy_adoption::DROPPED, true) ? 0 : 3;
            $this->assertSame($expected, $DB->count_records(self::CURRENT . '_' . $short), "rows of $short");
        }
        $this->assertSame([], $this->legacy_tables());
        $this->assertFalse($DB->get_manager()->table_exists(self::CURRENT . '_frustkind'));
        $this->assertSame([], $this->schema_errors());

        // Config moved (admin values kept), version/installrunning of the new plugin untouched.
        $this->assertSame('45', get_config(self::CURRENT, 'flushinterval'));
        $this->assertSame('30', get_config(self::CURRENT, 'retentiondays'));
        $this->assertSame($newversion, get_config(self::CURRENT, 'version'));
        $this->assertSame('1', get_config(self::CURRENT, 'installrunning'));
        // No retention replay for 0.6.0: aggretentiondays stays unset.
        $this->assertFalse(get_config(self::CURRENT, 'aggretentiondays'));
        $this->assertSame(0, $DB->count_records('config_plugins', ['plugin' => self::LEGACY]));

        $this->assert_registration_adopted($fixture);
    }

    /**
     * 0.5.0: 7 tables adopted, snap and crev stay the fresh install.xml tables.
     *
     * Case: MDL-INT-044.
     */
    public function test_adopts_050_install(): void {
        global $DB;
        $this->resetAfterTest();
        $seven = array_values(array_diff(self::TABLES, ['snap', 'crev']));
        $this->make_legacy_tables($seven, 2);
        $fixture = $this->make_legacy_registration(2026092800, ['flushinterval' => 20]);

        $this->assertSame(legacy_adoption::RESULT_ADOPTED, legacy_adoption::run());

        foreach ($seven as $short) {
            $expected = in_array($short, legacy_adoption::DROPPED, true) ? 0 : 2;
            $this->assertSame($expected, $DB->count_records(self::CURRENT . '_' . $short), "rows of $short");
        }
        $this->assertSame(0, $DB->count_records(self::CURRENT . '_snap'));
        $this->assertSame(0, $DB->count_records(self::CURRENT . '_crev'));
        // 0.5.0 is past the retention step: an explicit 20 is not moved to 60.
        $this->assertSame('20', get_config(self::CURRENT, 'flushinterval'));
        $this->assertSame([], $this->legacy_tables());
        $this->assertSame([], $this->schema_errors());
        $this->assertSame(0, $DB->count_records('config_plugins', ['plugin' => self::LEGACY]));
        $this->assert_registration_adopted($fixture);
    }

    /**
     * Pre-0.5.0 (2026092500): only the raw log, which is dropped; every legacy helper is replayed.
     *
     * Case: MDL-INT-044.
     */
    public function test_adopts_pre_050_install(): void {
        global $DB;
        $this->resetAfterTest();
        $this->make_legacy_tables(['logs'], 4);
        $fixture = $this->make_legacy_registration(2026092500, ['flushinterval' => 20]);

        $this->assertSame(legacy_adoption::RESULT_ADOPTED, legacy_adoption::run());

        $this->assertSame(0, $DB->count_records(self::CURRENT . '_logs'));
        // Watermarks seeded by the replayed seeding helper.
        $this->assertTrue($DB->record_exists(self::CURRENT . '_state', ['name' => 'wm_rawid']));
        $this->assertSame(11, $DB->count_records(self::CURRENT . '_state'));
        // Retention defaults evaluated against the MIGRATED legacy config.
        $this->assertSame('60', get_config(self::CURRENT, 'flushinterval'));
        $this->assertSame('90', get_config(self::CURRENT, 'retentiondays'));
        $this->assertSame('365', get_config(self::CURRENT, 'aggretentiondays'));
        $this->assertSame([], $this->legacy_tables());
        $this->assertSame([], $this->schema_errors());
        $this->assert_registration_adopted($fixture);
    }

    /**
     * Legacy tables but no legacy version row: treated as version 0, replayed, not pinned to 90.
     */
    public function test_adopts_tables_without_version_row(): void {
        global $DB;
        $this->resetAfterTest();
        $this->make_legacy_tables(['logs', 'daily'], 2);
        $this->reset_new_config();

        $this->assertSame(legacy_adoption::RESULT_ADOPTED, legacy_adoption::run());

        $this->assertSame(0, $DB->count_records(self::CURRENT . '_logs'));
        $this->assertSame(2, $DB->count_records(self::CURRENT . '_daily'));
        $this->assertSame(11, $DB->count_records(self::CURRENT . '_state'));
        $this->assertFalse(get_config(self::CURRENT, 'retentiondays'));
        $this->assertSame('365', get_config(self::CURRENT, 'aggretentiondays'));
        $this->assertSame([], $this->legacy_tables());
        $this->assertSame([], $this->schema_errors());
    }

    /**
     * A second run after a finished adoption changes nothing.
     *
     * Case: MDL-INT-044.
     */
    public function test_rerun_is_a_noop(): void {
        global $DB;
        $this->resetAfterTest();
        $this->make_legacy_tables(self::TABLES, 2);
        $fixture = $this->make_legacy_registration(2026092900, ['flushinterval' => 45]);
        $this->assertSame(legacy_adoption::RESULT_ADOPTED, legacy_adoption::run());
        $snapshot = $this->registration_snapshot();

        $this->assertSame(legacy_adoption::RESULT_NOOP, legacy_adoption::run());
        $this->assertTrue(\xmldb_local_datacurso_heatmap_install());

        $this->assertSame($snapshot, $this->registration_snapshot());
        foreach (self::TABLES as $short) {
            $expected = in_array($short, legacy_adoption::DROPPED, true) ? 0 : 2;
            $this->assertSame($expected, $DB->count_records(self::CURRENT . '_' . $short), "rows of $short");
        }
        $this->assert_registration_adopted($fixture);
    }

    /**
     * Crash after the table renames, before the DML: install_recovery finishes the job.
     */
    public function test_install_recovery_completes_after_crash_following_ddl(): void {
        global $DB;
        $this->resetAfterTest();
        // Tables already renamed (step 1 done): they sit under the new names, with data.
        $this->fill_table(self::CURRENT . '_logs', 'logs', 2);
        $fixture = $this->make_legacy_registration(2026092900, ['flushinterval' => 45]);
        $this->assertSame([], $this->legacy_tables());

        $this->assertTrue(\xmldb_local_datacurso_heatmap_install_recovery());

        $this->assertSame(2, $DB->count_records(self::CURRENT . '_logs'));
        $this->assertSame('45', get_config(self::CURRENT, 'flushinterval'));
        $this->assertSame(0, $DB->count_records('config_plugins', ['plugin' => self::LEGACY]));
        $this->assert_registration_adopted($fixture);
    }

    /**
     * A non-empty new table next to its legacy twin aborts before ANY table is touched.
     *
     * Case: MDL-INT-044.
     */
    public function test_guard_non_empty_new_table_throws_and_leaves_db_untouched(): void {
        global $DB;
        $this->resetAfterTest();
        $this->make_legacy_tables(self::TABLES, 2);
        $this->make_legacy_registration(2026092900, ['flushinterval' => 45]);
        $this->fill_table(self::CURRENT . '_crev', 'crev', 1);

        try {
            legacy_adoption::run();
            $this->fail('A non-empty new table must abort the adoption');
        } catch (\moodle_exception $e) {
            $this->assertStringContainsString(self::CURRENT . '_crev', $e->getMessage());
        }
        $this->assert_untouched_legacy_site(2);
        $this->assertSame(1, $DB->count_records(self::CURRENT . '_crev'));
    }

    /**
     * The legacy plugin directory still on disk aborts before ANY table is touched.
     *
     * Case: MDL-INT-044.
     */
    public function test_guard_old_directory_present_throws_and_leaves_db_untouched(): void {
        $this->resetAfterTest();
        $this->make_legacy_tables(self::TABLES, 2);
        $this->make_legacy_registration(2026092900, ['flushinterval' => 45]);

        try {
            legacy_adoption::adopt('/var/www/html/moodle/public/local/datcursoheatmap');
            $this->fail('The old plugin directory must abort the adoption');
        } catch (\moodle_exception $e) {
            $this->assertStringContainsString('local/datcursoheatmap', $e->getMessage());
        }
        $this->assert_untouched_legacy_site(2);
    }

    /**
     * The old-directory guard fires even when there is nothing to adopt.
     */
    public function test_guard_old_directory_throws_on_fresh_site(): void {
        $this->resetAfterTest();
        $this->expectException(\moodle_exception::class);
        legacy_adoption::adopt('/var/www/html/moodle/public/local/datcursoheatmap');
    }

    /**
     * Adopted tables in the legacy layout end up exactly as db/install.xml defines them: the
     * columns and redundant foreign-key indexes the current schema dropped are dropped too, and
     * the daily table gains its book chapter column inside its unique key.
     *
     * Case: MDL-INT-044.
     */
    public function test_adopted_tables_converge_to_the_current_schema(): void {
        global $DB;
        $this->resetAfterTest();
        $dbman = $DB->get_manager();
        $this->make_legacy_tables(['daily', 'hourly', 'snap', 'crev', 'interventions', 'intrecip'], 1);
        $legacy = [
            'daily' => ['timemodified', 'courseid'],
            'hourly' => ['seconds', 'courseid'],
            'snap' => ['buildms', 'courseid'],
            'crev' => ['timemodified', null],
            'interventions' => [null, 'courseid'],
            'intrecip' => [null, 'interventionid'],
        ];
        foreach ($legacy as $short => [$field, $indexfield]) {
            $table = new \xmldb_table(self::LEGACY . '_' . $short);
            if ($field !== null) {
                $dbman->add_field($table, new \xmldb_field($field, XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0'));
            }
            if ($indexfield !== null) {
                $dbman->add_index($table, new \xmldb_index($indexfield, XMLDB_INDEX_NOTUNIQUE, [$indexfield]));
            }
        }
        // The legacy daily table has no book chapter column, and its unique key leaves it out.
        $legacydaily = new \xmldb_table(self::LEGACY . '_daily');
        $dbman->drop_index($legacydaily, new \xmldb_index(
            'courseid-day-cmid-chapterid-userid',
            XMLDB_INDEX_UNIQUE,
            ['courseid', 'day', 'cmid', 'chapterid', 'userid']
        ));
        $dbman->drop_field($legacydaily, new \xmldb_field('chapterid'));
        $dbman->add_index($legacydaily, new \xmldb_index(
            'courseid-day-cmid-userid',
            XMLDB_INDEX_UNIQUE,
            ['courseid', 'day', 'cmid', 'userid']
        ));
        $this->make_legacy_registration(2026092900, ['flushinterval' => 45]);

        $this->assertSame(legacy_adoption::RESULT_ADOPTED, legacy_adoption::run());

        $this->assertSame([], $this->legacy_tables());
        $this->assertSame([], $this->schema_errors());
        $this->assertSame(0, (int) $DB->get_field(self::CURRENT . '_daily', 'chapterid', []));
        $this->assertFalse($dbman->index_exists(
            new \xmldb_table(self::CURRENT . '_daily'),
            new \xmldb_index('courseid', XMLDB_INDEX_NOTUNIQUE, ['courseid'])
        ));
        $this->assertSame(1, $DB->count_records(self::CURRENT . '_daily'));
    }

    /**
     * Create the legacy per-kind frustration table, which has no current twin.
     */
    private function make_legacy_frustkind(): void {
        global $DB;
        $table = new \xmldb_table(self::LEGACY . '_frustkind');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $DB->get_manager()->create_table($table);
        $DB->insert_record(self::LEGACY . '_frustkind', (object) ['courseid' => 1]);
    }

    /**
     * Assert that every registration row of the fixture now lives under the new component.
     *
     * @param array $fixture What {@see make_legacy_registration()} created.
     */
    private function assert_registration_adopted(array $fixture): void {
        global $DB;
        // Capabilities: same rows, renamed; none left under the legacy name.
        $this->assertSame(0, $DB->count_records('capabilities', ['component' => self::LEGACY]));
        $this->assertSame(4, $DB->count_records('capabilities', ['component' => self::CURRENT]));
        foreach ($fixture['capids'] as $id => $newname) {
            $this->assertSame($newname, $DB->get_field('capabilities', 'name', ['id' => $id]));
        }
        // Role capabilities, including the category and course overrides, keep their permission.
        $legacylike = $DB->sql_like('capability', ':p');
        $this->assertSame(0, $DB->count_records_select(
            'role_capabilities',
            $legacylike,
            ['p' => 'local/datcursoheatmap:%']
        ));
        $this->assertSame($fixture['rolecapcount'], $DB->count_records_select(
            'role_capabilities',
            $legacylike,
            ['p' => 'local/datacurso_heatmap:%']
        ));
        $this->assertEquals(CAP_PROHIBIT, $DB->get_field('role_capabilities', 'permission', [
            'contextid' => $fixture['catcontextid'], 'roleid' => $fixture['teacherrole'],
            'capability' => 'local/datacurso_heatmap:viewreport']));
        $this->assertEquals(CAP_PREVENT, $DB->get_field('role_capabilities', 'permission', [
            'contextid' => $fixture['coursecontextid'], 'roleid' => $fixture['studentrole'],
            'capability' => 'local/datacurso_heatmap:track']));

        // Message provider row kept (same id), message preferences renamed.
        $this->assertSame(0, $DB->count_records('message_providers', ['component' => self::LEGACY]));
        $this->assertEquals($fixture['providerid'], $DB->get_field(
            'message_providers',
            'id',
            ['component' => self::CURRENT, 'name' => 'intervention']
        ));
        $this->assertSame('popup,email', get_config(
            'message',
            'message_provider_local_datacurso_heatmap_intervention_enabled'
        ));
        $this->assertSame('1', get_config('message', 'email_provider_local_datacurso_heatmap_intervention_locked'));
        $this->assertFalse(get_config('message', 'message_provider_local_datcursoheatmap_intervention_enabled'));
        $this->assertSame('popup', $DB->get_field('user_preferences', 'value', ['userid' => $fixture['userid'],
            'name' => 'message_provider_local_datacurso_heatmap_intervention_enabled']));
        $this->assertFalse($DB->record_exists(
            'user_preferences',
            ['name' => 'message_provider_local_datcursoheatmap_intervention_enabled']
        ));

        // Tasks: classname and component renamed, schedule customisation and last run kept.
        $purge = $DB->get_record(
            'task_scheduled',
            ['classname' => '\\local_datacurso_heatmap\\task\\purge_logs'],
            '*',
            MUST_EXIST
        );
        $this->assertSame(self::CURRENT, $purge->component);
        $this->assertEquals(1, $purge->customised);
        $this->assertSame('7', $purge->minute);
        $this->assertEquals(12345, $purge->lastruntime);
        // Every task the current db/tasks.php declares, once: the two migrated legacy rows plus any
        // task added after the rename (0.9.0: weekly_digest_task), which the new install registered.
        $tasks = [];
        include(__DIR__ . '/../../db/tasks.php');
        $this->assertSame(count($tasks), $DB->count_records('task_scheduled', ['component' => self::CURRENT]));
        $this->assertSame(0, $DB->count_records('task_scheduled', ['component' => self::LEGACY]));
        $adhoc = $DB->get_record('task_adhoc', ['id' => $fixture['adhocid']], '*', MUST_EXIST);
        $this->assertSame('\\local_datacurso_heatmap\\task\\snapshot_build_adhoc', $adhoc->classname);
        $this->assertSame(self::CURRENT, $adhoc->component);
        $this->assertSame(self::ADHOC_DATA, $adhoc->customdata);

        // History is left alone.
        $this->assertSame(self::LEGACY, $DB->get_field(
            'logstore_standard_log',
            'component',
            ['id' => $fixture['logid']]
        ));
    }

    /**
     * Assert a guard aborted before touching anything: all legacy tables and rows still there.
     *
     * @param int $rows Rows seeded per legacy table.
     */
    private function assert_untouched_legacy_site(int $rows): void {
        global $DB;
        $this->assertCount(count(self::TABLES), $this->legacy_tables());
        foreach (self::TABLES as $short) {
            $this->assertSame($rows, $DB->count_records(self::LEGACY . '_' . $short), "legacy rows of $short");
        }
        $this->assertSame('2026092900', $DB->get_field(
            'config_plugins',
            'value',
            ['plugin' => self::LEGACY, 'name' => 'version']
        ));
        $this->assertSame('45', $DB->get_field(
            'config_plugins',
            'value',
            ['plugin' => self::LEGACY, 'name' => 'flushinterval']
        ));
        $this->assertSame(4, $DB->count_records('capabilities', ['component' => self::LEGACY]));
        $this->assertSame(0, $DB->count_records('capabilities', ['component' => self::CURRENT]));
    }

    /**
     * Rename the given new tables to their legacy names, seed rows, and recreate empty new ones.
     *
     * @param string[] $shorts Short table names.
     * @param int $rows Rows to seed in each legacy table.
     */
    private function make_legacy_tables(array $shorts, int $rows): void {
        global $DB;
        $dbman = $DB->get_manager();
        $structure = $this->install_structure();
        foreach ($shorts as $short) {
            $dbman->rename_table(new \xmldb_table(self::CURRENT . '_' . $short), self::LEGACY . '_' . $short);
            $dbman->create_table($structure->getTable(self::CURRENT . '_' . $short));
            $this->fill_table(self::LEGACY . '_' . $short, $short, $rows);
        }
    }

    /**
     * Insert distinct rows into a plugin table, derived from its install.xml definition.
     *
     * @param string $tablename Real table name (legacy or new).
     * @param string $short Short name, used to look up the install.xml definition.
     * @param int $rows Number of rows.
     */
    private function fill_table(string $tablename, string $short, int $rows): void {
        global $DB;
        $columns = $DB->get_columns($tablename);
        $definition = $this->install_structure()->getTable(self::CURRENT . '_' . $short);
        for ($i = 1; $i <= $rows; $i++) {
            $record = [];
            foreach ($definition->getFields() as $field) {
                $name = $field->getName();
                if ($name === 'id' || !isset($columns[$name])) {
                    continue;
                }
                $record[$name] = match ($field->getType()) {
                    XMLDB_TYPE_CHAR => 'k' . $i,
                    XMLDB_TYPE_TEXT => '{}',
                    default => $i,
                };
            }
            $DB->insert_record($tablename, (object) $record);
        }
    }

    /**
     * Drop every config row of the new plugin except its version, as a real install has.
     */
    private function reset_new_config(): void {
        foreach (array_keys((array) get_config(self::CURRENT)) as $name) {
            if ($name !== 'version') {
                unset_config($name, self::CURRENT);
            }
        }
        set_config('installrunning', 1, self::CURRENT);
    }

    /**
     * Turn the fresh install's registration rows into a legacy install's ones.
     *
     * @param int $version Legacy version row.
     * @param array $config Legacy plugin config.
     * @return array Ids and counts the assertions need.
     */
    private function make_legacy_registration(int $version, array $config): array {
        global $DB;
        $this->reset_new_config();
        set_config('version', $version, self::LEGACY);
        foreach ($config as $name => $value) {
            set_config($name, $value, self::LEGACY);
        }

        // Capabilities and archetype role_capabilities, moved under the legacy name.
        $capids = [];
        foreach ($DB->get_records('capabilities', ['component' => self::CURRENT]) as $cap) {
            $legacyname = str_replace('local/datacurso_heatmap:', 'local/datcursoheatmap:', $cap->name);
            $DB->update_record('capabilities', (object) ['id' => $cap->id, 'name' => $legacyname,
                'component' => self::LEGACY]);
            $DB->set_field('role_capabilities', 'capability', $legacyname, ['capability' => $cap->name]);
            $capids[$cap->id] = $cap->name;
        }
        $this->assertCount(4, $capids);

        // A category override and a course override.
        $category = $this->getDataGenerator()->create_category();
        $course = $this->getDataGenerator()->create_course(['category' => $category->id]);
        $catcontext = \context_coursecat::instance($category->id);
        $coursecontext = \context_course::instance($course->id);
        $teacherrole = (int) $DB->get_field('role', 'id', ['shortname' => 'teacher']);
        $studentrole = (int) $DB->get_field('role', 'id', ['shortname' => 'student']);
        $DB->insert_record('role_capabilities', (object) ['contextid' => $catcontext->id, 'roleid' => $teacherrole,
            'capability' => 'local/datcursoheatmap:viewreport', 'permission' => CAP_PROHIBIT,
            'timemodified' => time(), 'modifierid' => 2]);
        $DB->insert_record('role_capabilities', (object) ['contextid' => $coursecontext->id, 'roleid' => $studentrole,
            'capability' => 'local/datcursoheatmap:track', 'permission' => CAP_PREVENT,
            'timemodified' => time(), 'modifierid' => 2]);
        $rolecapcount = $DB->count_records_select(
            'role_capabilities',
            $DB->sql_like('capability', ':p'),
            ['p' => 'local/datcursoheatmap:%']
        );

        // Message provider and preferences.
        $providerid = $DB->get_field(
            'message_providers',
            'id',
            ['component' => self::CURRENT, 'name' => 'intervention'],
            MUST_EXIST
        );
        $DB->set_field('message_providers', 'component', self::LEGACY, ['id' => $providerid]);
        $DB->delete_records_select(
            'config_plugins',
            "plugin = 'message' AND " . $DB->sql_like('name', ':p'),
            ['p' => '%' . $DB->sql_like_escape('provider_' . self::CURRENT . '_') . '%']
        );
        \cache_helper::invalidate_by_definition('core', 'config', [], 'message');
        set_config('message_provider_local_datcursoheatmap_intervention_enabled', 'popup,email', 'message');
        set_config('email_provider_local_datcursoheatmap_intervention_locked', '1', 'message');
        $user = $this->getDataGenerator()->create_user();
        set_user_preference('message_provider_local_datcursoheatmap_intervention_enabled', 'popup', $user);

        // Scheduled tasks (one customised) and a queued adhoc task. Only the two tasks a legacy
        // install ever had are relabelled; a task added after the rename stays as installed.
        foreach ($DB->get_records('task_scheduled', ['component' => self::CURRENT]) as $task) {
            if (!str_ends_with($task->classname, '\\purge_logs') && !str_ends_with($task->classname, '\\aggregate_task')) {
                continue;
            }
            $update = ['id' => $task->id, 'component' => self::LEGACY,
                'classname' => str_replace('\\' . self::CURRENT . '\\', '\\' . self::LEGACY . '\\', $task->classname)];
            if (str_ends_with($task->classname, '\\purge_logs')) {
                $update += ['customised' => 1, 'minute' => '7', 'lastruntime' => 12345];
            }
            $DB->update_record('task_scheduled', (object) $update);
        }
        $this->assertSame(2, $DB->count_records('task_scheduled', ['component' => self::LEGACY]));
        $adhocid = $DB->insert_record('task_adhoc', (object) [
            'component' => self::LEGACY, 'classname' => '\\local_datcursoheatmap\\task\\snapshot_build_adhoc',
            'nextruntime' => time(), 'faildelay' => 0, 'customdata' => self::ADHOC_DATA, 'blocking' => 0,
            'timecreated' => time(), 'attemptsavailable' => 12]);

        // A historical log row that must stay as it is.
        $logid = $DB->insert_record('logstore_standard_log', (object) [
            'eventname' => '\\local_datcursoheatmap\\event\\intervention_sent', 'component' => self::LEGACY,
            'action' => 'sent', 'target' => 'intervention', 'crud' => 'c', 'edulevel' => 1,
            'contextid' => $coursecontext->id, 'contextlevel' => CONTEXT_COURSE, 'contextinstanceid' => $course->id,
            'userid' => 2, 'courseid' => $course->id, 'anonymous' => 0, 'timecreated' => time()]);

        return [
            'capids' => $capids, 'rolecapcount' => $rolecapcount, 'catcontextid' => $catcontext->id,
            'coursecontextid' => $coursecontext->id, 'teacherrole' => $teacherrole, 'studentrole' => $studentrole,
            'providerid' => $providerid, 'userid' => $user->id, 'adhocid' => $adhocid, 'logid' => $logid,
        ];
    }

    /**
     * Read every registration row a rerun could touch.
     *
     * @return array Every registration row a rerun could touch, for a before/after comparison.
     */
    private function registration_snapshot(): array {
        global $DB;
        return [
            'config' => $DB->get_records_menu('config_plugins', ['plugin' => self::CURRENT], 'name', 'name, value'),
            'caps' => $DB->get_records_menu('capabilities', null, 'id', 'id, name'),
            'rolecaps' => $DB->count_records('role_capabilities'),
            'providers' => $DB->get_records_menu('message_providers', null, 'id', 'id, component'),
            'tasks' => $DB->get_records_menu('task_scheduled', null, 'id', 'id, classname'),
            'adhoc' => $DB->get_records_menu('task_adhoc', null, 'id', 'id, classname'),
        ];
    }

    /**
     * List legacy plugin tables that still exist.
     *
     * @return string[] Legacy plugin tables that still exist.
     */
    private function legacy_tables(): array {
        global $DB;
        return array_values(array_filter(
            $DB->get_tables(false),
            fn(string $t): bool => str_starts_with($t, self::LEGACY . '_')
        ));
    }

    /**
     * Compare the plugin tables against install.xml.
     *
     * @return array check_database_schema() errors of the plugin tables against install.xml.
     */
    private function schema_errors(): array {
        global $DB;
        return $DB->get_manager()->check_database_schema($this->install_structure(), ['extratables' => false]);
    }

    /**
     * Load the parsed db/install.xml.
     *
     * @return \xmldb_structure Parsed db/install.xml.
     */
    private function install_structure(): \xmldb_structure {
        $file = new \xmldb_file(\core_component::get_component_directory(self::CURRENT) . '/db/install.xml');
        $file->loadXMLStructure();
        return $file->getStructure();
    }

    /**
     * Put every plugin table back under its new name with the install.xml schema.
     */
    private function restore_tables(): void {
        global $DB;
        $dbman = $DB->get_manager();
        $structure = $this->install_structure();
        foreach (self::TABLES as $short) {
            $new = new \xmldb_table(self::CURRENT . '_' . $short);
            $legacy = new \xmldb_table(self::LEGACY . '_' . $short);
            if ($dbman->table_exists($legacy)) {
                if ($dbman->table_exists($new)) {
                    $dbman->drop_table($new);
                }
                $dbman->rename_table($legacy, $new->getName());
            }
            if (!$dbman->table_exists($new)) {
                $dbman->create_table($structure->getTable($new->getName()));
            }
        }
        $frustkind = new \xmldb_table(self::LEGACY . '_frustkind');
        if ($dbman->table_exists($frustkind)) {
            $dbman->drop_table($frustkind);
        }
    }
}
