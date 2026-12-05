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

use local_datacurso_heatmap\local\config;

/**
 * Structure of the plugin settings page as the real admin tree builds it from settings.php.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\config
 * @covers \local_datacurso_heatmap\admin\setting_configtext_validated
 * @covers \local_datacurso_heatmap\admin\ai_settings
 */
final class settings_test extends \advanced_testcase {
    /**
     * The admin setting classes live in lib/adminlib.php, which the PHPUnit bootstrap does not load.
     */
    public static function setUpBeforeClass(): void {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        parent::setUpBeforeClass();
    }

    /**
     * Build the admin tree for the current user and return the plugin settings page.
     *
     * @return \part_of_admin_tree|null The settings page, or null when the user cannot see it.
     */
    private function settings_page(): ?\part_of_admin_tree {
        $root = admin_get_root(true, true);
        return $root->locate('local_datacurso_heatmap');
    }

    /**
     * Index the tabs of the settings page by their page name.
     *
     * @return \admin_settingpage[] Tabs keyed by name.
     */
    private function tabs(): array {
        $page = $this->settings_page();
        $this->assertInstanceOf(\theme_boost_admin_settingspage_tabs::class, $page);
        $tabs = [];
        foreach ($page->get_tabs() as $tab) {
            $tabs[$tab->name] = $tab;
        }
        return $tabs;
    }

    /**
     * Return the setting objects of one tab keyed by their config name.
     *
     * @param \admin_settingpage $tab The tab.
     * @return \admin_setting[] Settings keyed by config name.
     */
    private function settings_of(\admin_settingpage $tab): array {
        $settings = [];
        foreach ((array) $tab->settings as $setting) {
            $settings[$setting->name] = $setting;
        }
        return $settings;
    }

    /**
     * The page lives under the local plugins category and has the seven documented tabs, in order.
     *
     * Case: MDL-INT-002.
     */
    public function test_settings_page_has_the_seven_documented_tabs(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $root = admin_get_root(true, true);
        $localplugins = $root->locate('localplugins');
        $this->assertNotNull($localplugins);
        $children = array_map(fn($child) => $child->name, $localplugins->children);
        $this->assertContains('local_datacurso_heatmap', $children);

        $this->assertSame([
            'local_datacurso_heatmap_general',
            'local_datacurso_heatmap_availability',
            'local_datacurso_heatmap_privacy',
            'local_datacurso_heatmap_retention',
            'local_datacurso_heatmap_cohorts',
            'local_datacurso_heatmap_ai',
            'local_datacurso_heatmap_health',
        ], array_keys($this->tabs()));
    }

    /**
     * The AI analysis tab has the course and institutional switches, both off by default, and the
     * suggested prompt, whose default is a ready-to-use text the administrator can change.
     */
    public function test_ai_tab_has_two_switches_off_and_a_default_prompt(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $settings = $this->settings_of($this->tabs()['local_datacurso_heatmap_ai']);

        $this->assertSame(['aicourseenabled', 'aiinstitutionalenabled', 'aiprompt'], array_keys($settings));
        $this->assertInstanceOf(\admin_setting_configcheckbox::class, $settings['aicourseenabled']);
        $this->assertInstanceOf(\admin_setting_configcheckbox::class, $settings['aiinstitutionalenabled']);
        $this->assertEquals(0, $settings['aicourseenabled']->get_defaultsetting());
        $this->assertEquals(0, $settings['aiinstitutionalenabled']->get_defaultsetting());
        $this->assertInstanceOf(\admin_setting_configtextarea::class, $settings['aiprompt']);
        $this->assertSame(
            get_string('setting:aiprompt_default', 'local_datacurso_heatmap'),
            $settings['aiprompt']->get_defaultsetting()
        );
        $this->assertNotSame('', trim($settings['aiprompt']->get_defaultsetting()));

        // The administrator's own text is saved and becomes the suggestion.
        $this->assertSame('', $settings['aiprompt']->write_setting('Which activities should I review?'));
        $this->assertSame('Which activities should I review?', \local_datacurso_heatmap\local\ai\ai_access::suggested_prompt());
        $this->assertSame('', $settings['aicourseenabled']->write_setting('1'));
        $this->assertTrue(\local_datacurso_heatmap\local\ai\ai_access::course_enabled());
    }

    /**
     * General has 13 fields (the 10 of the scope plus the 3 follow-up message limits), Retention
     * and performance 8 and Grade levels 3.
     *
     * Case: MDL-INT-002.
     */
    public function test_general_retention_and_grade_level_tabs_have_their_fields(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $tabs = $this->tabs();

        $this->assertSame([
            'enabled', 'tracktypes', 'flushinterval', 'idletimeout', 'ratelimit',
            'digestenabled', 'digesttimelimit', 'interventionmaxrecipients', 'interventioncooldown',
            'interventionmaxperday', 'institutionalenabled', 'institutionalbatch', 'institutionaltimelimit',
        ], array_keys($this->settings_of($tabs['local_datacurso_heatmap_general'])));
        $this->assertSame([
            'retentiondays', 'aggretentiondays', 'purgetimelimit', 'aggregatebatch', 'aggregatetimelimit',
            'snapshotsenabled', 'computeslots', 'snapshotkeepdays',
        ], array_keys($this->settings_of($tabs['local_datacurso_heatmap_retention'])));
        $this->assertSame(
            ['cohorthighpct', 'cohortriskpct', 'mincohortsize'],
            array_keys($this->settings_of($tabs['local_datacurso_heatmap_cohorts']))
        );
    }

    /**
     * A manager who is not a site administrator never gets the settings page, nor its data health tab.
     *
     * Case: MDL-INT-002.
     * Case: MDL-INT-036.
     * Case: MDL-INT-038.
     */
    public function test_settings_page_is_only_for_site_administrators(): void {
        $this->resetAfterTest();
        $manager = $this->getDataGenerator()->create_user();
        $managerrole = (int) \core\di::get(\moodle_database::class)->get_field('role', 'id', ['shortname' => 'manager']);
        role_assign($managerrole, $manager->id, \context_system::instance());
        $this->setUser($manager);

        $this->assertNull($this->settings_page());

        $this->setAdminUser();
        $this->assertNotNull($this->settings_page());
    }

    /**
     * The defaults the settings page offers match the documented ones.
     *
     * Case: MDL-UNIT-001.
     * Case: MDL-UNIT-002.
     * Case: MDL-UNIT-003.
     * Case: MDL-UNIT-005.
     * Case: MDL-INT-001.
     */
    public function test_settings_page_defaults_match_the_scope(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $settings = [];
        foreach ($this->tabs() as $tab) {
            $settings += $this->settings_of($tab);
        }

        $expected = [
            'enabled' => 1, 'flushinterval' => 60, 'idletimeout' => 30, 'ratelimit' => 600,
            'digestenabled' => 1, 'digesttimelimit' => 60, 'institutionalenabled' => 1,
            'institutionalbatch' => 50, 'institutionaltimelimit' => 60, 'retentiondays' => 14,
            'aggretentiondays' => 365, 'purgetimelimit' => 300, 'aggregatebatch' => 50000, 'aggregatetimelimit' => 120,
            'snapshotsenabled' => 1, 'computeslots' => 2, 'snapshotkeepdays' => 14,
            'cohorthighpct' => 80, 'cohortriskpct' => 60, 'mincohortsize' => 5,
        ];
        foreach ($expected as $name => $default) {
            $value = $settings[$name]->get_defaultsetting();
            $value = is_array($value) ? $value['v'] * $value['u'] : $value;
            $this->assertEquals($default, $value, $name);
        }
        $types = $settings['tracktypes']->get_defaultsetting();
        $this->assertEquals(['scroll' => 1, 'time' => 1], array_filter($types));
    }

    /**
     * An out-of-range number or a value that is not a number is not saved and the setting reports
     * the allowed range; a value stored before this check existed still uses the nearest limit.
     *
     * Case: MDL-UNIT-001.
     * Case: MDL-UNIT-003.
     * Case: MDL-UNIT-005.
     * Case: MDL-E2E-002.
     */
    public function test_out_of_range_and_non_numeric_values_are_rejected(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $settings = [];
        foreach ($this->tabs() as $tab) {
            $settings += $this->settings_of($tab);
        }

        $numeric = [
            'flushinterval' => ['flush_interval', 300], 'idletimeout' => ['idle_timeout', 600],
            'ratelimit' => ['rate_limit', 10000], 'digesttimelimit' => ['digest_timelimit', 300],
            'institutionalbatch' => ['institutional_batch', 1000],
            'institutionaltimelimit' => ['institutional_timelimit', 300],
            'aggregatebatch' => ['aggregate_batch', 200000], 'aggregatetimelimit' => ['aggregate_timelimit', 300],
            'computeslots' => ['compute_slots', 8], 'snapshotkeepdays' => ['snapshot_keepdays', 365],
            'cohorthighpct' => ['cohort_high_pct', 100], 'cohortriskpct' => ['cohort_risk_pct', 100],
            'mincohortsize' => ['min_cohort_size', 1000],
        ];
        foreach ($numeric as $name => [$getter, $max]) {
            $setting = $settings[$name];
            $this->assertSame('', $setting->write_setting((string) $max), $name);
            $this->assertNotSame('', $setting->write_setting('999999'), $name);
            $this->assertNotSame('', $setting->write_setting('abc'), $name);
            $this->assertSame((string) $max, get_config('local_datacurso_heatmap', $name), $name);

            set_config($name, '999999', 'local_datacurso_heatmap');
            $this->assertSame($max, config::$getter(), $name);
        }
    }

    /**
     * The help of the grade level thresholds explains that students between the thresholds, or
     * without a course total, are in no level.
     *
     * Case: MDL-UNIT-005.
     */
    public function test_grade_level_help_mentions_students_without_course_total(): void {
        $patterns = [
            'en' => ['/between the two thresholds/i', '/without a course total/i'],
            'es' => ['/entre los dos umbrales/i', '/sin total del curso/i'],
        ];
        foreach ($patterns as $lang => $expected) {
            $string = [];
            include(__DIR__ . '/../lang/' . $lang . '/local_datacurso_heatmap.php');
            $help = $string['setting:cohorthighpct_desc'] . ' ' . $string['setting:cohortriskpct_desc'];
            foreach ($expected as $pattern) {
                $this->assertMatchesRegularExpression($pattern, $help, $lang);
            }
        }
    }

    /**
     * The three follow-up message limits can be changed from the plugin settings.
     *
     * Case: MDL-INT-028.
     */
    public function test_follow_up_message_limits_have_a_settings_screen(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $settings = $this->settings_of($this->tabs()['local_datacurso_heatmap_general']);
        $defaults = ['interventionmaxrecipients' => 200, 'interventioncooldown' => DAYSECS, 'interventionmaxperday' => 10];
        foreach ($defaults as $name => $default) {
            $this->assertArrayHasKey($name, $settings);
            $value = $settings[$name]->get_defaultsetting();
            $value = is_array($value) ? $value['v'] * $value['u'] : $value;
            $this->assertEquals($default, $value, $name);
        }

        // A saved value applies to the next messages.
        $this->assertSame('', $settings['interventionmaxrecipients']->write_setting('350'));
        $this->assertSame('', $settings['interventionmaxperday']->write_setting('3'));
        $this->assertSame('', $settings['interventioncooldown']->write_setting(['v' => '2', 'u' => HOURSECS]));
        $this->assertSame(350, config::intervention_max_recipients());
        $this->assertSame(3, config::intervention_max_per_day());
        $this->assertSame(2 * HOURSECS, config::intervention_cooldown_seconds());

        // An out-of-range value is refused; one stored before that check uses the nearest limit.
        $this->assertNotSame('', $settings['interventionmaxrecipients']->write_setting('0'));
        $this->assertNotSame('', $settings['interventionmaxperday']->write_setting('999999'));
        $this->assertNotSame('', $settings['interventioncooldown']->write_setting(['v' => '1', 'u' => MINSECS]));
        $this->assertSame(350, config::intervention_max_recipients());
        set_config('interventionmaxrecipients', '0', 'local_datacurso_heatmap');
        set_config('interventionmaxperday', '999999', 'local_datacurso_heatmap');
        $this->assertSame(1, config::intervention_max_recipients());
        $this->assertSame(500, config::intervention_max_per_day());

        // The help of each limit is in English and Spanish.
        foreach (['en', 'es'] as $lang) {
            $string = [];
            include(__DIR__ . "/../lang/$lang/local_datacurso_heatmap.php");
            foreach (array_keys($defaults) as $name) {
                $this->assertNotEmpty($string["setting:$name"] ?? '', "$lang $name");
                $this->assertNotEmpty($string["setting:{$name}_desc"] ?? '', "$lang {$name}_desc");
            }
        }
    }

    /**
     * Raising the raw retention above the stored aggregate retention shows the error on the
     * aggregate retention instead of leaving a forbidden combination stored.
     *
     * Case: MDL-INT-046.
     */
    public function test_raising_raw_retention_above_aggregate_retention_is_flagged(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('retentiondays', 20, 'local_datacurso_heatmap');
        set_config('aggretentiondays', 30, 'local_datacurso_heatmap');
        $retention = 's_local_datacurso_heatmap_retentiondays';
        $aggregate = 's_local_datacurso_heatmap_aggretentiondays';

        // The page posts both fields: only the retention period goes up.
        admin_write_settings([$retention => '60', $aggregate => '30']);

        $this->assertEquals(60, get_config('local_datacurso_heatmap', 'retentiondays'));
        $this->assertEquals(60, get_config('local_datacurso_heatmap', 'aggretentiondays'), 'Raised with it, never lower.');
        $errors = admin_get_root()->errors;
        $this->assertArrayHasKey($aggregate, $errors, 'The page says why the aggregate retention changed.');

        // Raising both at once keeps the chosen aggregate retention.
        admin_get_root()->errors = [];
        admin_write_settings([$retention => '90', $aggregate => '200']);
        $this->assertEquals(90, get_config('local_datacurso_heatmap', 'retentiondays'));
        $this->assertEquals(200, get_config('local_datacurso_heatmap', 'aggretentiondays'));
        $this->assertSame([], admin_get_root()->errors);
    }

    /**
     * Saving an aggregate retention lower than the raw retention through the real settings page is
     * refused; an equal or higher value is saved.
     *
     * Case: MDL-INT-046.
     * Case: MDL-E2E-002.
     */
    public function test_aggregate_retention_below_raw_retention_is_refused_on_the_page(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('retentiondays', 30, 'local_datacurso_heatmap');
        set_config('aggretentiondays', 365, 'local_datacurso_heatmap');
        $setting = $this->settings_of($this->tabs()['local_datacurso_heatmap_retention'])['aggretentiondays'];

        $this->assertNotSame('', $setting->write_setting('10'));
        $this->assertEquals(365, get_config('local_datacurso_heatmap', 'aggretentiondays'));
        $this->assertSame('', $setting->write_setting('30'));
        $this->assertEquals(30, get_config('local_datacurso_heatmap', 'aggretentiondays'));
        $this->assertSame('', $setting->write_setting('400'));
        $this->assertEquals(400, get_config('local_datacurso_heatmap', 'aggretentiondays'));
    }
}
