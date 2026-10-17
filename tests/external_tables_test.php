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

namespace local_datacurso_heatmap;

use local_datacurso_heatmap\local\aggregator;
use local_datacurso_heatmap\local\consent;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/consent_fixtures.php');

/**
 * Contract of the other components' tables the plugin queries directly: the standard log
 * (logstore_standard) and the site policies (tool_policy).
 *
 * Those schemas are internal to their components and may change between Moodle versions without
 * notice. This test fails on such a change: every column the plugin reads must exist in the
 * owning component's install.xml and in the live database, and rows written by the components'
 * own APIs (a real course module view event, a real policy acceptance) must be read back by the
 * plugin's queries.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\aggregator
 * @covers \local_datacurso_heatmap\local\consent
 * @covers \local_datacurso_heatmap\admin\setting_consent_policy
 * @covers \local_datacurso_heatmap\admin\setting_consent_legacy
 */
final class external_tables_test extends \advanced_testcase {
    use consent_fixtures;

    /** @var int Seconds the aggregator leaves the newest log rows alone. */
    private const SAFETY_MARGIN = 300;

    /**
     * Every foreign table and column the plugin's SQL reads, with its owning component.
     *
     * @return array<string, array{0: string, 1: string, 2: string[]}>
     */
    public static function foreign_columns_provider(): array {
        return [
            'standard log' => ['logstore_standard', 'logstore_standard_log', [
                'id', 'timecreated', 'courseid', 'userid', 'realuserid', 'anonymous',
                'contextlevel', 'contextinstanceid', 'crud', 'target', 'action',
            ]],
            'policies' => ['tool_policy', 'tool_policy', ['id', 'currentversionid', 'sortorder']],
            'policy versions' => ['tool_policy', 'tool_policy_versions', [
                'id', 'policyid', 'name', 'optional', 'audience',
            ]],
            'policy acceptances' => ['tool_policy', 'tool_policy_acceptances', [
                'id', 'userid', 'policyversionid', 'status',
            ]],
        ];
    }

    /**
     * The owning component still declares every column the plugin reads.
     *
     * @dataProvider foreign_columns_provider
     * @param string $component Owning component.
     * @param string $table Table name without prefix.
     * @param string[] $columns Columns read by the plugin.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('foreign_columns_provider')]
    public function test_owning_component_declares_columns(string $component, string $table, array $columns): void {
        global $CFG;
        require_once($CFG->libdir . '/xmldb/xmldb_file.php');
        $directory = \core_component::get_component_directory($component);
        $this->assertNotNull($directory, "$component is not installed");

        $file = new \xmldb_file($directory . '/db/install.xml');
        $this->assertTrue($file->loadXMLStructure(), "Cannot read $component install.xml");
        $xmltable = $file->getStructure()->getTable($table);
        $this->assertNotNull($xmltable, "$component no longer declares the table $table");
        foreach ($columns as $column) {
            $this->assertNotNull($xmltable->getField($column), "$component no longer declares $table.$column");
        }
    }

    /**
     * The live database has every column the plugin reads.
     *
     * @dataProvider foreign_columns_provider
     * @param string $component Owning component.
     * @param string $table Table name without prefix.
     * @param string[] $columns Columns read by the plugin.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('foreign_columns_provider')]
    public function test_database_has_columns(string $component, string $table, array $columns): void {
        global $DB;
        $live = $DB->get_columns($table, false);
        $this->assertNotEmpty($live, "Table $table ($component) does not exist");
        foreach ($columns as $column) {
            $this->assertArrayHasKey($column, $live, "Column $table.$column ($component) does not exist");
        }
    }

    /**
     * A real course module view, written by the standard logstore, is merged as one view.
     */
    public function test_logstore_view_event_is_merged(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        set_config('enabled_stores', 'logstore_standard', 'tool_log');
        set_config('buffersize', 0, 'logstore_standard');
        get_log_manager(true);

        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $this->setUser($student);

        $event = \mod_page\event\course_module_viewed::create([
            'objectid' => $page->id,
            'context' => \context_module::instance($page->cmid),
        ]);
        $event->add_record_snapshot('course', $course);
        $event->add_record_snapshot('page', $page);
        $event->trigger();
        get_log_manager()->dispose();

        $row = $DB->get_record('logstore_standard_log', [
            'eventname' => '\\mod_page\\event\\course_module_viewed',
            'userid' => $student->id,
        ], '*', MUST_EXIST);
        // The exact values the aggregator filters on.
        $this->assertSame('course_module', $row->target);
        $this->assertSame('viewed', $row->action);
        $this->assertSame('r', $row->crud);
        $this->assertEquals(CONTEXT_MODULE, $row->contextlevel);
        $this->assertEquals($page->cmid, $row->contextinstanceid);
        $this->assertEquals(0, $row->anonymous);
        $this->assertNull($row->realuserid);

        // Age the row past the aggregator's safety margin; its shape stays the logstore's own.
        $DB->set_field('logstore_standard_log', 'timecreated', time() - self::SAFETY_MARGIN - 1, ['id' => $row->id]);
        $this->setAdminUser();
        $this->assertTrue(aggregator::run(time() + 5));

        $this->assertSame(1, (int) $DB->get_field('local_datacurso_heatmap_daily', 'views', [
            'courseid' => $course->id,
            'cmid' => $page->cmid,
            'userid' => $student->id,
        ]));
    }

    /**
     * Acceptances written by tool_policy's API are read back by the consent queries.
     */
    public function test_policy_acceptances_are_read_by_consent(): void {
        $this->resetAfterTest();
        $version = $this->create_consent_policy();
        $accepted = $this->getDataGenerator()->create_user();
        $declined = $this->getDataGenerator()->create_user();
        $silent = $this->getDataGenerator()->create_user();
        $this->accept_policy($version->get('id'), (int) $accepted->id);
        $this->decline_policy($version->get('id'), (int) $declined->id);
        $this->enable_consent('required', (int) $version->get('policyid'));

        $this->assertSame((int) $version->get('id'), consent::current_versionid());
        $this->assertSame(1, consent::status((int) $accepted->id));
        $this->assertSame(0, consent::status((int) $declined->id));
        $this->assertNull(consent::status((int) $silent->id));
        $this->assertSame('ok', consent::policy_state());
    }

    /**
     * The consent SQL filter, built on tool_policy's tables, selects exactly the accepted user.
     */
    public function test_policy_sql_filter_runs_against_real_rows(): void {
        global $DB;
        $this->resetAfterTest();
        $version = $this->create_consent_policy();
        $accepted = $this->getDataGenerator()->create_user();
        $declined = $this->getDataGenerator()->create_user();
        $this->accept_policy($version->get('id'), (int) $accepted->id);
        $this->decline_policy($version->get('id'), (int) $declined->id);
        $this->enable_consent('required', (int) $version->get('policyid'));

        [$sql, $params] = consent::sql_filter('u.id');
        [$insql, $inparams] = $DB->get_in_or_equal([$accepted->id, $declined->id], SQL_PARAMS_NAMED);
        $ids = $DB->get_fieldset_sql("SELECT u.id FROM {user} u WHERE u.id $insql AND $sql", $inparams + $params);

        $this->assertEquals([$accepted->id], array_values($ids));
    }

    /**
     * The policy picker of the settings lists optional policies from tool_policy's tables.
     */
    public function test_policy_picker_lists_optional_policy(): void {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        $this->resetAfterTest();
        $version = $this->create_consent_policy();

        $setting = new \local_datacurso_heatmap\admin\setting_consent_policy(
            'local_datacurso_heatmap/consentpolicy',
            'Policy',
            ''
        );
        $setting->load_choices();

        $this->assertArrayHasKey((string) $version->get('policyid'), $setting->choices);
    }
}
