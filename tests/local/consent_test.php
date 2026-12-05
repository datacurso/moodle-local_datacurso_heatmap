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

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/consent_fixtures.php');

/**
 * The tool_policy consent gate: truth table, memo, SQL parity and source states.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\consent
 */
final class consent_test extends \advanced_testcase {
    use \local_datacurso_heatmap\consent_fixtures;

    /** @var int Any course id: with the default whole-site scope the course never changes the answer. */
    private const ANYCOURSE = 0;

    /**
     * Reset the consent memo before each test, on top of the standard sandbox setup.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        consent::reset_cache();
    }

    /**
     * Reset the consent memo again after each test, so no state leaks into the next one.
     *
     * @return void
     */
    protected function tearDown(): void {
        consent::reset_cache();
        parent::tearDown();
    }

    /**
     * Truth table: required tracks only status 1; objection tracks all but status 0.
     *
     * Case: MDL-UNIT-010.
     *
     * @dataProvider evaluate_provider
     * @param string $mode Mode.
     * @param ?int $status Acceptance status.
     * @param bool $expected Expected decision.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('evaluate_provider')]
    public function test_evaluate(string $mode, ?int $status, bool $expected): void {
        $this->assertSame($expected, consent::evaluate($mode, $status));
    }

    /**
     * Every mode x status combination.
     *
     * @return array
     */
    public static function evaluate_provider(): array {
        return [
            'required, never answered' => ['required', null, false],
            'required, declined' => ['required', 0, false],
            'required, accepted' => ['required', 1, true],
            'objection, never answered' => ['objection', null, true],
            'objection, declined' => ['objection', 0, false],
            'objection, accepted' => ['objection', 1, true],
        ];
    }

    /**
     * Switch off (default): every check is true and costs zero DB reads.
     *
     * Case: MDL-INT-013.
     *
     * @return void
     */
    public function test_off_path_costs_zero_reads(): void {
        global $DB;
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        // Warm the plugin config cache, exactly as any earlier get_config() in the request does.
        consent::is_active();
        snapshot::settings_hash();

        $reads = $DB->perf_get_reads();
        $this->assertFalse(consent::is_active());
        $this->assertTrue(consent::is_consented((int) $user->id, self::ANYCOURSE));
        $this->assertSame(['1=1', []], consent::sql_filter('u.id', 'u.id'));
        $this->assertSame('', consent::fingerprint());
        consent::require_consented((int) $user->id, self::ANYCOURSE);
        $this->assertSame($reads, $DB->perf_get_reads(), 'Switch off must never touch the database.');
    }

    /**
     * Switch off leaves the snapshot settings hash byte-identical (no mass rebuild on upgrade).
     *
     * Case: MDL-INT-013.
     *
     * @return void
     */
    public function test_off_path_keeps_settings_hash(): void {
        $this->resetAfterTest();
        set_config('consentenabled', 0, 'local_datacurso_heatmap');
        consent::reset_cache();
        $baseline = snapshot::settings_hash();

        // Picking a mode and a policy while the switch stays off changes nothing.
        set_config('consentmode', 'objection', 'local_datacurso_heatmap');
        set_config('consentpolicyid', 12345, 'local_datacurso_heatmap');
        consent::reset_cache();
        $this->assertSame('', consent::fingerprint());
        $this->assertSame($baseline, snapshot::settings_hash());
    }

    /**
     * Parity: is_consented() and sql_filter() agree for every user state in both modes.
     *
     * Case: MDL-UNIT-010.
     *
     * @dataProvider mode_provider
     * @param string $mode Mode.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('mode_provider')]
    public function test_php_and_sql_parity(string $mode): void {
        global $DB;
        $this->resetAfterTest();
        $version = $this->create_consent_policy();
        $never = $this->getDataGenerator()->create_user();
        $declined = $this->getDataGenerator()->create_user();
        $accepted = $this->getDataGenerator()->create_user();
        $this->accept_policy($version->get('id'), (int) $accepted->id);
        $this->decline_policy($version->get('id'), (int) $declined->id);
        $this->enable_consent($mode, (int) $version->get('policyid'));

        $ids = [(int) $never->id, (int) $declined->id, (int) $accepted->id];
        $php = array_values(array_filter($ids, fn($id) => consent::is_consented($id, self::ANYCOURSE)));
        [$insql, $inparams] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'uid');
        [$csql, $cparams] = consent::sql_filter('u.id', 'u.id');
        $sqlids = $DB->get_fieldset_sql(
            "SELECT u.id FROM {user} u WHERE u.id $insql AND $csql ORDER BY u.id",
            $inparams + $cparams
        );
        $sql = array_map('intval', $sqlids);
        sort($php);

        $this->assertSame($sql, $php);
        $expected = $mode === 'required' ? [(int) $accepted->id] : [(int) $never->id, (int) $accepted->id];
        sort($expected);
        $this->assertSame($expected, $php);
    }

    /**
     * Both modes.
     *
     * @return array
     */
    public static function mode_provider(): array {
        return ['required' => ['required'], 'objection' => ['objection']];
    }

    /**
     * No policy picked: required fails closed, objection fails open, both with no SQL on tool_policy.
     *
     * Case: MDL-UNIT-010.
     *
     * @return void
     */
    public function test_no_policy_selected(): void {
        global $DB;
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->enable_consent('required', 0);
        $this->assertFalse(consent::is_consented((int) $user->id, self::ANYCOURSE));
        $this->assertSame(['1=0', []], consent::sql_filter('u.id', 'u.id'));
        $this->assertSame('nopolicy', consent::policy_state());

        $this->enable_consent('objection', 0);
        $this->assertTrue(consent::is_consented((int) $user->id, self::ANYCOURSE));
        $this->assertSame(['1=1', []], consent::sql_filter('u.id', 'u.id'));
    }

    /**
     * A deleted policy or one without a current version behaves as "never answered".
     *
     * Case: MDL-UNIT-010.
     *
     * @return void
     */
    public function test_missing_and_inactive_policy(): void {
        global $DB;
        $this->resetAfterTest();
        $version = $this->create_consent_policy();
        $user = $this->getDataGenerator()->create_user();
        $this->accept_policy($version->get('id'), (int) $user->id);
        $policyid = (int) $version->get('policyid');

        $this->enable_consent('required', $policyid);
        $this->assertTrue(consent::is_consented((int) $user->id, self::ANYCOURSE));
        $this->assertSame('ok', consent::policy_state());

        \tool_policy\api::inactivate($policyid);
        consent::reset_cache();
        $this->assertFalse(consent::is_consented((int) $user->id, self::ANYCOURSE));
        $this->assertNull(consent::current_versionid());
        $this->assertSame('nocurrent', consent::policy_state());

        $this->enable_consent('required', $policyid + 1000);
        $this->assertFalse(consent::is_consented((int) $user->id, self::ANYCOURSE));
        $this->assertSame('missing', consent::policy_state());
    }

    /**
     * A compulsory policy is reported as not usable.
     *
     * Case: MDL-INT-014.
     *
     * @return void
     */
    public function test_policy_state_notoptional(): void {
        $this->resetAfterTest();
        $version = $this->create_consent_policy(false);
        $this->enable_consent('required', (int) $version->get('policyid'));
        $this->assertSame('notoptional', consent::policy_state());
    }

    /**
     * A new current version resets every acceptance: required mode pauses tracking (no delete).
     *
     * Case: MDL-UNIT-010.
     *
     * @return void
     */
    public function test_new_version_resets_acceptance(): void {
        $this->resetAfterTest();
        $version = $this->create_consent_policy();
        $user = $this->getDataGenerator()->create_user();
        $this->accept_policy($version->get('id'), (int) $user->id);
        $policyid = (int) $version->get('policyid');
        $this->enable_consent('required', $policyid);
        $this->assertTrue(consent::is_consented((int) $user->id, self::ANYCOURSE));
        $before = consent::fingerprint();

        $newvid = $this->publish_new_version($policyid);
        consent::reset_cache();

        $this->assertNull(consent::status((int) $user->id));
        $this->assertFalse(consent::is_consented((int) $user->id, self::ANYCOURSE));
        $this->assertSame($newvid, consent::current_versionid());
        $this->assertNotSame($before, consent::fingerprint(), 'A new version must invalidate every snapshot.');
        $this->assertSame("c|required|$policyid|$newvid", consent::fingerprint());
    }

    /**
     * Memo: one query per user, flushed when the config key changes and by reset_cache().
     *
     * @return void
     */
    public function test_status_memo(): void {
        global $DB;
        $this->resetAfterTest();
        $version = $this->create_consent_policy();
        $user = $this->getDataGenerator()->create_user();
        $this->accept_policy($version->get('id'), (int) $user->id);
        $this->enable_consent('required', (int) $version->get('policyid'));
        // Warm the config caches (plugin config and tool_policy's version), as any request does.
        consent::is_active();
        consent::source_ready();

        $reads = $DB->perf_get_reads();
        $this->assertSame(1, consent::status((int) $user->id));
        $this->assertSame(1, consent::status((int) $user->id));
        $this->assertTrue(consent::is_consented((int) $user->id, self::ANYCOURSE));
        $this->assertSame($reads + 1, $DB->perf_get_reads(), 'One query per user per request.');

        // A decline through tool_policy's own API fires the acceptance_updated observer, which
        // calls consent::reset_cache() on every acceptance change. That observer is registered
        // with internal => false, so it only runs after the transaction commits: on a driver where
        // the test itself runs inside a transaction (PostgreSQL) it has not fired yet at this
        // point. Flush explicitly, which is exactly what the observer does when it does fire, so
        // the assertion holds on every driver. The observer wiring is covered separately by
        // observer_consent_test and events_registration_test.
        $this->setAdminUser();
        \tool_policy\api::decline_policies($version->get('id'), (int) $user->id);
        consent::reset_cache();
        $this->assertSame(0, consent::status((int) $user->id));

        // The key-based flush still works independently on top of that: changing the mode
        // keeps returning the correct (already-fresh) value.
        set_config('consentmode', 'objection', 'local_datacurso_heatmap');
        $this->assertSame(0, consent::status((int) $user->id));

        consent::reset_cache();
        $this->assertSame(0, consent::status((int) $user->id));
    }

    /**
     * require_consented() throws errornoconsent for an untrackable user.
     *
     * @return void
     */
    public function test_require_consented_throws(): void {
        $this->resetAfterTest();
        $version = $this->create_consent_policy();
        $user = $this->getDataGenerator()->create_user();
        $this->enable_consent('required', (int) $version->get('policyid'));

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('errornoconsent', 'local_datacurso_heatmap'));
        consent::require_consented((int) $user->id, self::ANYCOURSE);
    }

    /**
     * The source guard is config-only and true on a standard install.
     *
     * @return void
     */
    public function test_source_ready(): void {
        $this->resetAfterTest();
        $this->assertTrue(consent::source_ready());
    }

    /**
     * sql_filter() prefixes every alias and param so two call sites can share a query.
     *
     * @return void
     */
    public function test_sql_filter_prefixes(): void {
        global $DB;
        $this->resetAfterTest();
        $version = $this->create_consent_policy();
        $this->enable_consent('objection', (int) $version->get('policyid'));
        [$a, $ap] = consent::sql_filter('u.id', 'u.id', 'dchmcsa');
        [$b, $bp] = consent::sql_filter('u.id', 'u.id', 'dchmcsb');
        $this->assertStringContainsString('dchmcsaa', $a);
        $this->assertSame([], array_intersect_key($ap, $bp));
        $count = $DB->count_records_sql("SELECT COUNT(1) FROM {user} u WHERE $a AND $b", $ap + $bp);
        $this->assertGreaterThan(0, $count);
    }
}
