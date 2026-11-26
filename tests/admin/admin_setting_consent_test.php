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

namespace local_datacurso_heatmap\admin;

use local_datacurso_heatmap\local\consent;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/consent_fixtures.php');

/**
 * Tests for the student-consent admin settings (Phase 2 tasks 2.1-2.5).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\admin\setting_choice
 * @covers \local_datacurso_heatmap\admin\setting_consent_switch
 * @covers \local_datacurso_heatmap\admin\setting_consent_policy
 * @covers \local_datacurso_heatmap\admin\setting_consent_legacy
 * @covers \local_datacurso_heatmap\admin\setting_consent_status
 */
final class admin_setting_consent_test extends \advanced_testcase {
    use \local_datacurso_heatmap\consent_fixtures;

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

    public function test_setting_choice_renders_without_any_db_work_at_construct_time(): void {
        global $DB;
        $before = $DB->perf_get_reads();
        $setting = new setting_choice(
            'local_datacurso_heatmap/consentmode',
            'Modo',
            'desc',
            'required',
            ['required' => 'Requiere autorización', 'objection' => 'Aviso + oposición'],
            ['required' => 'd1']
        );
        $this->assertSame(0, $DB->perf_get_reads() - $before, 'construct must not touch the DB');

        $html = $setting->output_html('required');
        $this->assertStringContainsString('Requiere autorización', $html);
        $this->assertMatchesRegularExpression('/value="required"\s+selected/', $html);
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

    /**
     * Policy picker excludes compulsory and wrong audience and lists optional current.
     *
     * Case: MDL-INT-014.
     */
    public function test_policy_picker_excludes_compulsory_and_wrong_audience_and_lists_optional_current(): void {
        $optional = $this->create_consent_policy(true, 0);
        $compulsory = $this->create_consent_policy(false, 0);
        $guestsonly = $this->create_consent_policy(true, 2);

        $setting = new setting_consent_policy('local_datacurso_heatmap/consentpolicyid', 'Política', 'desc');
        $setting->load_choices();
        $choices = $setting->choices;

        $this->assertArrayHasKey((string) $optional->get('policyid'), $choices);
        $this->assertArrayNotHasKey((string) $compulsory->get('policyid'), $choices, 'compulsory policy must be hidden');
        $this->assertArrayNotHasKey((string) $guestsonly->get('policyid'), $choices, 'guests-only policy must be hidden');
    }

    /**
     * Policy picker keeps a stored but now unavailable id labelled.
     *
     * Case: MDL-INT-014.
     */
    public function test_policy_picker_keeps_a_stored_but_now_unavailable_id_labelled(): void {
        $optional = $this->create_consent_policy(true, 0);
        set_config('consentpolicyid', 999999, 'local_datacurso_heatmap');

        $setting = new setting_consent_policy('local_datacurso_heatmap/consentpolicyid', 'Política', 'desc');
        $setting->load_choices();
        $choices = $setting->choices;

        $this->assertArrayHasKey('999999', $choices);
        $this->assertSame(get_string('setting:consent:policy:unavailable', 'local_datacurso_heatmap'), $choices['999999']);
    }

    /**
     * Legacy delete rejected without confirm checkbox.
     *
     * Case: MDL-INT-016.
     */
    public function test_legacy_delete_rejected_without_confirm_checkbox(): void {
        $version = $this->create_consent_policy(true, 0);
        $this->enable_consent('required', (int) $version->get('policyid'));

        $setting = new setting_consent_legacy('local_datacurso_heatmap/consentlegacy', 'Datos existentes', 'desc');
        $error = $setting->write_setting('delete');

        $this->assertNotSame('', $error, 'delete without the confirmation checkbox must be rejected');
        $this->assertNotSame('delete', get_config('local_datacurso_heatmap', 'consentlegacy'));
    }

    /**
     * Legacy delete rejected when not ready.
     *
     * Case: MDL-INT-016.
     */
    public function test_legacy_delete_rejected_when_not_ready(): void {
        // Consent never enabled at all: policy_state() will not be 'ok'.
        $_POST['s_local_datacurso_heatmap_consentlegacy_confirm'] = '1';
        $setting = new setting_consent_legacy('local_datacurso_heatmap/consentlegacy', 'Datos existentes', 'desc');
        $error = $setting->write_setting('delete');
        $this->assertNotSame('', $error, 'delete must be refused while consent is not active/ready');
        unset($_POST['s_local_datacurso_heatmap_consentlegacy_confirm']);
    }

    /**
     * Legacy delete accepted with confirm and queues purge once.
     *
     * Case: MDL-INT-016.
     */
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
     *
     * Case: MDL-INT-016.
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

    /**
     * Legacy keep never queues a purge.
     *
     * Case: MDL-INT-016.
     */
    public function test_legacy_keep_never_queues_a_purge(): void {
        $setting = new setting_consent_legacy('local_datacurso_heatmap/consentlegacy', 'Datos existentes', 'desc');
        $error = $setting->write_setting('keep');
        $this->assertSame('', $error);
        $tasks = \core\task\manager::get_adhoc_tasks('local_datacurso_heatmap\\task\\consent_legacy_purge_adhoc');
        $this->assertCount(0, $tasks);
    }

    /**
     * Status panel shows policy state and handler mismatch warning.
     *
     * Case: MDL-INT-014.
     */
    public function test_status_panel_shows_policy_state_and_handler_mismatch_warning(): void {
        global $CFG;
        $CFG->sitepolicyhandler = 'somethingelse';

        $setting = new setting_consent_status('local_datacurso_heatmap/consentstatus', 'Estado');
        $html = $setting->output_html('');

        $this->assertStringContainsString('data-region="consentstatus-state"', $html);
        $this->assertStringContainsString('data-region="consentstatus-handlerwarning"', $html);
    }

    /**
     * Status panel no handler warning when tool policy is the handler.
     *
     * Case: MDL-INT-014.
     */
    public function test_status_panel_no_handler_warning_when_tool_policy_is_the_handler(): void {
        global $CFG;
        $CFG->sitepolicyhandler = 'tool_policy';

        $setting = new setting_consent_status('local_datacurso_heatmap/consentstatus', 'Estado');
        $html = $setting->output_html('');

        $this->assertStringNotContainsString('data-region="consentstatus-handlerwarning"', $html);
    }

    /**
     * Render the status panel and return its HTML.
     *
     * @return string Panel HTML.
     */
    private function status_html(): string {
        consent::reset_cache();
        $setting = new setting_consent_status('local_datacurso_heatmap/consentstatus', 'Status');
        return $setting->output_html('');
    }

    /**
     * The status says the consent is off while it is off, "Ready" with a valid policy, and that
     * the policy is no longer optional once it becomes compulsory.
     *
     * Case: MDL-INT-014.
     */
    public function test_status_panel_follows_the_policy_state(): void {
        set_config('sitepolicyhandler', 'tool_policy');
        set_config('consentenabled', 0, 'local_datacurso_heatmap');
        $this->assertStringContainsString(
            get_string('setting:consent:state:off', 'local_datacurso_heatmap'),
            $this->status_html()
        );

        $version = $this->create_consent_policy(true, 0);
        $this->enable_consent('required', (int) $version->get('policyid'));
        $this->assertStringContainsString(
            get_string('setting:consent:state:ok', 'local_datacurso_heatmap'),
            $this->status_html()
        );

        \core\di::get(\moodle_database::class)->set_field('tool_policy_versions', 'optional', 0, ['id' => $version->get('id')]);
        $this->assertStringContainsString(
            get_string('setting:consent:state:notoptional', 'local_datacurso_heatmap'),
            $this->status_html()
        );
    }

    /**
     * The tab shows the "not legal advice" notice and links both template documents.
     *
     * Case: MDL-INT-014.
     * Case: MDL-INT-043.
     */
    public function test_status_panel_shows_disclaimer_and_links_the_template_documents(): void {
        $html = $this->status_html();

        $this->assertStringContainsString(s(get_string('setting:consent:disclaimer', 'local_datacurso_heatmap')), $html);
        $this->assertStringContainsString('docs.php?doc=consent-notice', $html);
        $this->assertStringContainsString('docs.php?doc=dpia-template', $html);
    }

    /**
     * The policy picker offers "(none)" by default and a "Manage policies" link.
     *
     * Case: MDL-INT-014.
     */
    public function test_policy_picker_offers_none_and_links_manage_policies(): void {
        $setting = new setting_consent_policy('local_datacurso_heatmap/consentpolicyid', 'Policy', 'desc');
        $setting->load_choices();
        $this->assertArrayHasKey(0, $setting->choices);
        $this->assertEquals(0, $setting->get_defaultsetting());

        $html = $setting->output_html(0);
        $this->assertMatchesRegularExpression('#<a href="[^"]*/admin/tool/policy/managedocs.php"#', $html);
        $this->assertStringContainsString(get_string('setting:consent:policy:manage', 'local_datacurso_heatmap'), $html);
        // Rendering twice never repeats the link.
        $this->assertSame(1, substr_count($setting->output_html(0), 'managedocs.php'));
    }

    /**
     * The existing-data card shows how many students are affected and the current acceptance rate.
     *
     * Case: MDL-INT-016.
     */
    public function test_legacy_card_shows_affected_students_and_acceptance_rate(): void {
        $course = $this->getDataGenerator()->create_course();
        $accepted = $this->getDataGenerator()->create_user();
        $declined = $this->getDataGenerator()->create_user();
        $version = $this->create_consent_policy(true, 0);
        foreach ([$accepted, $declined] as $user) {
            $this->getDataGenerator()->enrol_user($user->id, $course->id, 'student');
            \core\di::get(\moodle_database::class)->insert_record('local_datacurso_heatmap_daily', (object) [
                'courseid' => $course->id, 'cmid' => 0, 'userid' => $user->id, 'day' => 86400,
                'seconds' => 1, 'maxscroll' => 0, 'views' => 1, 'rageclicks' => 0, 'deadclicks' => 0,
                'timemodified' => time(),
            ]);
        }
        $this->accept_policy((int) $version->get('id'), (int) $accepted->id);
        $this->decline_policy((int) $version->get('id'), (int) $declined->id);
        $this->enable_consent('required', (int) $version->get('policyid'));

        $setting = new setting_consent_legacy('local_datacurso_heatmap/consentlegacy', 'Existing data', 'desc');
        $html = $setting->output_html('pending');

        $this->assertStringContainsString(get_string('setting:consent:legacy:affected', 'local_datacurso_heatmap', 1), $html);
        $rate = get_string('setting:consent:legacy:acceptancerate', 'local_datacurso_heatmap', 50);
        $this->assertStringContainsString($rate, $html);
    }

    /**
     * "Keep existing data" is a one-time decision too: once saved it stays fixed and shows the date
     * it was applied, and a later Delete is ignored.
     *
     * Case: MDL-INT-016.
     */
    public function test_keep_choice_becomes_fixed_and_dated(): void {
        $version = $this->create_consent_policy(true, 0);
        $this->enable_consent('required', (int) $version->get('policyid'));
        $setting = new setting_consent_legacy('local_datacurso_heatmap/consentlegacy', 'Existing data', 'desc');
        $this->assertSame('', $setting->write_setting('keep'));

        $html = $setting->output_html('keep');
        $donetime = (int) get_config('local_datacurso_heatmap', 'consentlegacydone');
        $done = get_string('setting:consent:legacy:done', 'local_datacurso_heatmap', userdate($donetime));
        $this->assertStringContainsString($done, $html, 'Keep must show "Applied on [date]"');

        $_POST['s_local_datacurso_heatmap_consentlegacy_confirm'] = '1';
        $setting->write_setting('delete');
        unset($_POST['s_local_datacurso_heatmap_consentlegacy_confirm']);
        $this->assertSame('keep', get_config('local_datacurso_heatmap', 'consentlegacy'));
    }
}
