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

use local_datacurso_heatmap\local\availability;
use local_datacurso_heatmap\local\config;

/**
 * What a fresh installation leaves in place: compatibility, tables, scheduled tasks, capabilities
 * and the initial settings.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\config
 * @covers \local_datacurso_heatmap\local\availability
 */
final class install_test extends \advanced_testcase {
    /**
     * Load version.php into a plain object.
     *
     * @return \stdClass The $plugin object version.php fills.
     */
    private function plugin(): \stdClass {
        $plugin = new \stdClass();
        require(\core_component::get_component_directory('local_datacurso_heatmap') . '/version.php');
        return $plugin;
    }

    /**
     * The plugin declares Moodle 4.5 to 5.1 and depends on no other plugin.
     *
     * Case: MDL-INT-001.
     */
    public function test_declares_moodle_45_to_51_without_dependencies(): void {
        $plugin = $this->plugin();

        $this->assertSame(2024100700, $plugin->requires);
        $this->assertSame([405, 501], $plugin->supported);
        $this->assertEmpty($plugin->dependencies ?? []);
    }

    /**
     * The installation creates every table of install.xml and asks for no API key or external
     * service.
     *
     * Case: MDL-INT-001.
     */
    public function test_installation_creates_its_tables_without_external_services(): void {
        global $CFG, $DB;
        $manager = $DB->get_manager();
        $xml = simplexml_load_file($CFG->dirroot . '/local/datacurso_heatmap/db/install.xml');
        $tables = [];
        foreach ($xml->TABLES->TABLE as $table) {
            $tables[] = (string) $table['NAME'];
        }

        $this->assertNotEmpty($tables);
        foreach ($tables as $table) {
            $this->assertTrue($manager->table_exists($table), $table);
        }
        $settings = file_get_contents($CFG->dirroot . '/local/datacurso_heatmap/settings.php');
        $this->assertDoesNotMatchRegularExpression('/apikey|api_key|apitoken|secret/i', $settings);
    }

    /**
     * Right after installing, tracking is enabled and the plugin is available in every course.
     *
     * Case: MDL-INT-001.
     */
    public function test_tracking_is_enabled_in_every_course_after_install(): void {
        $this->resetAfterTest();
        foreach (['enabled', 'coursemode', 'courseids', 'categorymode', 'categoryids'] as $name) {
            unset_config($name, 'local_datacurso_heatmap');
        }
        availability::reset_cache();
        $course = $this->getDataGenerator()->create_course();

        $this->assertTrue(config::is_enabled());
        $this->assertFalse(availability::is_restricted());
        $this->assertTrue(availability::is_enabled((int) $course->id, (int) $course->category));
    }

    /**
     * The four scheduled tasks are registered with their documented default schedules:
     * aggregation every 15 minutes, purge daily between 03:00 and 04:00, institutional view daily at
     * 03:15 and weekly digest on Mondays between 06:00 and 07:00.
     *
     * Case: MDL-INT-001.
     * Case: MDL-INT-037.
     */
    public function test_four_scheduled_tasks_have_their_default_schedules(): void {
        $tasks = \core\task\manager::load_default_scheduled_tasks_for_component('local_datacurso_heatmap');
        $byclass = [];
        foreach ($tasks as $task) {
            $byclass[get_class($task)] = $task;
        }

        $this->assertCount(4, $byclass);
        $aggregate = $byclass[task\aggregate_task::class];
        $this->assertSame('*/15', $aggregate->get_minute());
        $this->assertSame('*', $aggregate->get_hour());

        $purge = $byclass[task\purge_logs::class];
        $this->assertSame('3', $purge->get_hour());
        $this->assertSame('*', $purge->get_day_of_week());

        $institutional = $byclass[task\institutional_build_task::class];
        $this->assertSame('15', $institutional->get_minute());
        $this->assertSame('3', $institutional->get_hour());

        $digest = $byclass[task\weekly_digest_task::class];
        $this->assertSame('6', $digest->get_hour());
        $this->assertSame('1', $digest->get_day_of_week());

        foreach ($byclass as $class => $task) {
            $this->assertNotNull(\core\task\manager::get_scheduled_task($class), $class);
        }
    }

    /**
     * Each capability belongs to the documented roles by default.
     *
     * Case: MDL-INT-038.
     */
    public function test_capabilities_belong_to_the_documented_roles(): void {
        $expected = [
            'local/datacurso_heatmap:track' => ['student'],
            'local/datacurso_heatmap:viewreport' => ['teacher', 'editingteacher', 'manager'],
            'local/datacurso_heatmap:intervene' => ['editingteacher', 'manager'],
            'local/datacurso_heatmap:viewinstitutional' => ['manager'],
        ];
        foreach ($expected as $capability => $archetypes) {
            $info = get_capability_info($capability);
            $this->assertNotEmpty($info, $capability);
            $allowed = [];
            foreach (get_role_archetypes() as $archetype) {
                $caps = get_default_capabilities($archetype);
                if (($caps[$capability] ?? null) === CAP_ALLOW) {
                    $allowed[] = $archetype;
                }
            }
            $this->assertEqualsCanonicalizing($archetypes, $allowed, $capability);
        }
    }
}
