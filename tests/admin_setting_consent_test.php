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

use local_datacurso_heatmap\admin\setting_cards;
use local_datacurso_heatmap\admin\setting_consent_legacy;
use local_datacurso_heatmap\admin\setting_consent_policy;
use local_datacurso_heatmap\admin\setting_consent_status;
use local_datacurso_heatmap\admin\setting_consent_switch;
use local_datacurso_heatmap\local\consent;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/consent_fixtures.php');

/**
 * Tests for the student-consent admin settings (Phase 2 tasks 2.1-2.5).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\admin\setting_cards
 * @covers \local_datacurso_heatmap\admin\setting_consent_switch
 * @covers \local_datacurso_heatmap\admin\setting_consent_policy
 * @covers \local_datacurso_heatmap\admin\setting_consent_legacy
 * @covers \local_datacurso_heatmap\admin\setting_consent_status
 */
final class admin_setting_consent_test extends \advanced_testcase {
    use consent_fixtures;

    /**
     * `\admin_setting`/`\admin_setting_configselect` only exist once `lib/adminlib.php` is
     * included, which is NOT part of Moodle's normal PHPUnit bootstrap (same convention
     * as {@see \local_datacurso_heatmap\admin\admin_setting_availability_test}).
     */
    public static function setUpBeforeClass(): void {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        parent::setUpBeforeClass();
    }

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    public function test_setting_cards_renders_without_any_db_work_at_construct_time(): void {
        global $DB;
        $before = $DB->perf_get_reads();
        $setting = new setting_cards(
            'local_datacurso_heatmap/consentmode',
            'Modo',
            'desc',
            'required',
            ['required' => 'Requiere autorización', 'objection' => 'Aviso + oposición'],
            ['required' => ['tone' => 'ok', 'icon' => 'fa-circle-check', 'desc' => 'd1']],
            'fa-scale-balanced'
        );
        $this->assertSame(0, $DB->perf_get_reads() - $before, 'construct must not touch the DB');

        $html = $setting->output_html('required');
        $this->assertStringContainsString('Requiere autorización', $html);
        $this->assertStringContainsString('is-selected', $html);
    }

    public function test_switch_write_refuses_below_required_version(): void {
        global $CFG;
        $setting = new setting_consent_switch(
            'local_datacurso_heatmap/consentenabled',
            'Habilitar',
            'desc'
        );

        set_config('version', consent::REQUIRED_VERSION - 1, 'local_datacurso_heatmap');
        $error = $setting->write_setting('1');
        $this->assertNotSame('', $error, 'enabling below REQUIRED_VERSION must be refused');
        $this->assertSame(0, (int) get_config('local_datacurso_heatmap', 'consentenabled'));

        set_config('version', consent::REQUIRED_VERSION, 'local_datacurso_heatmap');
        $error = $setting->write_setting('1');
        $this->assertSame('', $error, 'enabling at/above REQUIRED_VERSION must succeed');
        $this->assertSame(1, (int) get_config('local_datacurso_heatmap', 'consentenabled'));
    }

    public function test_switch_write_off_is_never_blocked_by_version(): void {
        set_config('version', consent::REQUIRED_VERSION - 1, 'local_datacurso_heatmap');
        $setting = new setting_consent_switch('local_datacurso_heatmap/consentenabled', 'Habilitar', 'desc');
        $this->assertSame('', $setting->write_setting('0'));
    }

    public function test_policy_picker_excludes_compulsory_and_wrong_audience_and_lists_optional_current(): void {
        $optional = $this->create_consent_policy(true, 0);
        $compulsory = $this->create_consent_policy(false, 0);
        $guestsonly = $this->create_consent_policy(true, 2);

        $setting = new setting_consent_policy('local_datacurso_heatmap/consentpolicyid', 'Política', 'desc');
        $method = new \ReflectionMethod($setting, 'load_choices');
        $method->invoke($setting);
        $choices = (new \ReflectionProperty($setting, 'choices'))->getValue($setting);

        $this->assertArrayHasKey((string) $optional->get('policyid'), $choices);
        $this->assertArrayNotHasKey((string) $compulsory->get('policyid'), $choices, 'compulsory policy must be hidden');
        $this->assertArrayNotHasKey((string) $guestsonly->get('policyid'), $choices, 'guests-only policy must be hidden');
    }

    public function test_policy_picker_keeps_a_stored_but_now_unavailable_id_labelled(): void {
        $optional = $this->create_consent_policy(true, 0);
        set_config('consentpolicyid', 999999, 'local_datacurso_heatmap');

        $setting = new setting_consent_policy('local_datacurso_heatmap/consentpolicyid', 'Política', 'desc');
        $method = new \ReflectionMethod($setting, 'load_choices');
        $method->invoke($setting);
        $choices = (new \ReflectionProperty($setting, 'choices'))->getValue($setting);

        $this->assertArrayHasKey('999999', $choices);
        $this->assertSame(get_string('setting:consent:policy:unavailable', 'local_datacurso_heatmap'), $choices['999999']);
    }

    public function test_legacy_delete_rejected_without_confirm_checkbox(): void {
        $version = $this->create_consent_policy(true, 0);
        $this->enable_consent('required', (int) $version->get('policyid'));

        $setting = new setting_consent_legacy('local_datacurso_heatmap/consentlegacy', 'Datos existentes', 'desc');
        $error = $setting->write_setting('delete');

        $this->assertNotSame('', $error, 'delete without the confirmation checkbox must be rejected');
        $this->assertNotSame('delete', get_config('local_datacurso_heatmap', 'consentlegacy'));
    }

    public function test_legacy_delete_rejected_when_not_ready(): void {
        // Consent never enabled at all: policy_state() will not be 'ok'.
        $_POST['s_local_datacurso_heatmap_consentlegacy_confirm'] = '1';
        $setting = new setting_consent_legacy('local_datacurso_heatmap/consentlegacy', 'Datos existentes', 'desc');
        $error = $setting->write_setting('delete');
        $this->assertNotSame('', $error, 'delete must be refused while consent is not active/ready');
        unset($_POST['s_local_datacurso_heatmap_consentlegacy_confirm']);
    }

    public function test_legacy_delete_accepted_with_confirm_and_queues_purge_once(): void {
        $version = $this->create_consent_policy(true, 0);
        $this->enable_consent('required', (int) $version->get('policyid'));

        $setting = new setting_consent_legacy('local_datacurso_heatmap/consentlegacy', 'Datos existentes', 'desc');
        $_POST['s_local_datacurso_heatmap_consentlegacy_confirm'] = '1';
        $error = $setting->write_setting('delete');
        unset($_POST['s_local_datacurso_heatmap_consentlegacy_confirm']);

        $this->assertSame('', $error);
        $this->assertSame('delete', get_config('local_datacurso_heatmap', 'consentlegacy'));

        $tasks = \core\task\manager::get_adhoc_tasks('local_datacurso_heatmap\\task\\consent_legacy_purge_adhoc');
        $this->assertCount(1, $tasks, 'exactly one purge task must be queued on the delete transition');
    }

    /**
     * Once the purge finished (consentlegacydone set) the choice is final: a later write is ignored
     * and never queues another purge (R29: the old guard compared against a value never stored).
     */
    public function test_legacy_choice_is_frozen_once_the_purge_is_done(): void {
        set_config('consentlegacy', 'delete', 'local_datacurso_heatmap');
        set_config('consentlegacydone', time(), 'local_datacurso_heatmap');

        $setting = new setting_consent_legacy('local_datacurso_heatmap/consentlegacy', 'Datos existentes', 'desc');
        $this->assertSame('', $setting->write_setting('keep'));

        $this->assertSame('delete', get_config('local_datacurso_heatmap', 'consentlegacy'));
        $tasks = \core\task\manager::get_adhoc_tasks('local_datacurso_heatmap\\task\\consent_legacy_purge_adhoc');
        $this->assertCount(0, $tasks);
    }

    public function test_legacy_keep_never_queues_a_purge(): void {
        $setting = new setting_consent_legacy('local_datacurso_heatmap/consentlegacy', 'Datos existentes', 'desc');
        $error = $setting->write_setting('keep');
        $this->assertSame('', $error);
        $tasks = \core\task\manager::get_adhoc_tasks('local_datacurso_heatmap\\task\\consent_legacy_purge_adhoc');
        $this->assertCount(0, $tasks);
    }

    public function test_status_panel_shows_policy_state_and_handler_mismatch_warning(): void {
        global $CFG;
        $CFG->sitepolicyhandler = 'somethingelse';

        $setting = new setting_consent_status('local_datacurso_heatmap/consentstatus', 'Estado');
        $html = $setting->output_html('');

        $this->assertStringContainsString('data-region="consentstatus-state"', $html);
        $this->assertStringContainsString('data-region="consentstatus-handlerwarning"', $html);
    }

    public function test_status_panel_no_handler_warning_when_tool_policy_is_the_handler(): void {
        global $CFG;
        $CFG->sitepolicyhandler = 'tool_policy';

        $setting = new setting_consent_status('local_datacurso_heatmap/consentstatus', 'Estado');
        $html = $setting->output_html('');

        $this->assertStringNotContainsString('data-region="consentstatus-handlerwarning"', $html);
    }
}
