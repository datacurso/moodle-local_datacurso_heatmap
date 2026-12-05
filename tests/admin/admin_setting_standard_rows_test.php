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

/**
 * The Availability and Privacy settings render as standard Moodle admin rows: name, technical
 * name, a core select, the description with one line per option and "Default: ...", with no
 * option cards, coloured icons or custom boxes.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\admin\setting_choice
 * @covers \local_datacurso_heatmap\admin\setting_consent_switch
 * @covers \local_datacurso_heatmap\admin\setting_consent_legacy
 * @covers \local_datacurso_heatmap\admin\setting_availability
 * @covers \local_datacurso_heatmap\admin\setting_consent_scope
 * @covers \local_datacurso_heatmap\admin\setting_availability_summary
 */
final class admin_setting_standard_rows_test extends \advanced_testcase {
    /** @var string[] Markup of the removed option cards that must never come back. */
    private const CARD_MARKUP = ['type="radio"', 'data-tone', 'is-selected', 'fa-', 'availability-option',
        'availability-header', 'summarycard'];

    public static function setUpBeforeClass(): void {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        parent::setUpBeforeClass();
    }

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * A choice renders the core row: technical name, a select with the stored option selected,
     * the option help in the description and the default.
     */
    public function test_choice_renders_the_core_row_with_option_help_and_default(): void {
        $setting = new setting_choice(
            'local_datacurso_heatmap/consentmode',
            'Legal basis mode',
            'How consent decides who is tracked.',
            'required',
            ['required' => 'Requires authorization', 'objection' => 'Notice + objection'],
            ['required' => 'Only students who accepted.', 'objection' => 'Everybody until they object.']
        );

        $html = $setting->output_html('objection');

        $this->assertStringContainsString('id="admin-consentmode"', $html);
        $this->assertStringContainsString('local_datacurso_heatmap | consentmode', $html);
        $this->assertMatchesRegularExpression(
            '/<select[^>]*id="id_s_local_datacurso_heatmap_consentmode"[^>]*name="s_local_datacurso_heatmap_consentmode"/',
            $html
        );
        $this->assertMatchesRegularExpression('/value="objection"\s+selected/', $html);
        $this->assertStringContainsString('Requires authorization</strong>: Only students who accepted.', $html);
        $this->assertStringContainsString('Notice + objection</strong>: Everybody until they object.', $html);
        $this->assertStringContainsString(get_string('defaultsettinginfo', 'admin', 'Requires authorization'), $html);
        $this->assert_no_card_markup($html);
    }

    /**
     * Option help comes out escaped, even though it ends up in the description.
     */
    public function test_choice_escapes_the_option_help(): void {
        $setting = new setting_choice(
            'local_datacurso_heatmap/consentmode',
            'Mode',
            'Description.',
            'a',
            ['a' => '<b>A</b>'],
            ['a' => '<script>alert(1)</script>']
        );

        $html = $setting->output_html('a');

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringNotContainsString('<b>A</b>', $html);
    }

    /**
     * The consent switch offers Off and On, with Off as the default.
     */
    public function test_switch_is_a_standard_select(): void {
        $setting = new setting_consent_switch('local_datacurso_heatmap/consentenabled', 'Enable', 'Description.');

        $html = $setting->output_html('1');

        $this->assertMatchesRegularExpression('/value="1"\s+selected/', $html);
        $this->assertStringContainsString(get_string('setting:consent:off_desc', 'local_datacurso_heatmap'), $html);
        $default = get_string('setting:consent:off', 'local_datacurso_heatmap');
        $this->assertStringContainsString(get_string('defaultsettinginfo', 'admin', $default), $html);
        $this->assertStringNotContainsString('(default)', $html);
        $this->assert_no_card_markup($html);
    }

    /**
     * "Not decided yet" is an option, so the stored default is never flagged as invalid.
     */
    public function test_legacy_offers_pending_without_an_invalid_value_warning(): void {
        set_config('consentlegacy', 'pending', 'local_datacurso_heatmap');
        unset_config('consentlegacydone', 'local_datacurso_heatmap');
        $setting = new setting_consent_legacy('local_datacurso_heatmap/consentlegacy', 'Existing data', 'Description.');

        $html = $setting->output_html('pending');

        $this->assertMatchesRegularExpression('/value="pending"\s+selected/', $html);
        $pending = get_string('setting:consent:legacy:pending', 'local_datacurso_heatmap');
        $this->assertStringContainsString(get_string('defaultsettinginfo', 'admin', $pending), $html);
        $this->assertStringNotContainsString('alert-warning', $html);
        $this->assertStringContainsString('name="s_local_datacurso_heatmap_consentlegacy_confirm"', $html);
        $this->assertDoesNotMatchRegularExpression('/<select[^>]*disabled/', $html);
        $this->assertSame('', $setting->write_setting('pending'));
        $this->assertSame('pending', get_config('local_datacurso_heatmap', 'consentlegacy'));
        $this->assert_no_card_markup($html);
    }

    /**
     * Once the decision is applied the select is disabled and says when; no confirmation box.
     */
    public function test_legacy_is_read_only_once_done(): void {
        set_config('consentlegacy', 'keep', 'local_datacurso_heatmap');
        set_config('consentlegacydone', 1700000000, 'local_datacurso_heatmap');
        $setting = new setting_consent_legacy('local_datacurso_heatmap/consentlegacy', 'Existing data', 'Description.');

        $html = $setting->output_html('keep');

        $this->assertTrue($setting->is_readonly());
        $this->assertMatchesRegularExpression('/<select[^>]*disabled/', $html);
        $done = get_string('setting:consent:legacy:done', 'local_datacurso_heatmap', userdate(1700000000));
        $this->assertStringContainsString($done, $html);
        $this->assertStringNotContainsString('_confirm"', $html);
    }

    /**
     * The availability mode is a core select inside the standard row; the picker hides under "all".
     */
    public function test_availability_renders_a_select_in_the_standard_row(): void {
        $setting = new setting_availability(
            'local_datacurso_heatmap/courseavailability',
            get_string('setting:courseavailability', 'local_datacurso_heatmap'),
            get_string('setting:courseavailability_desc', 'local_datacurso_heatmap'),
            'course'
        );

        $html = $setting->output_html(['mode' => 'all', 'ids' => []]);

        $this->assertStringContainsString('id="admin-courseavailability"', $html);
        $this->assertStringContainsString('local_datacurso_heatmap | courseavailability', $html);
        $this->assertMatchesRegularExpression(
            '/<select[^>]*id="id_s_local_datacurso_heatmap_courseavailability"[^>]*'
                . 'name="s_local_datacurso_heatmap_courseavailability\[mode\]"/',
            $html
        );
        $this->assertSame(3, preg_match_all('/<option value="(all|hide|only)"/', $html));
        $this->assertMatchesRegularExpression('/value="all"\s+selected/', $html);
        $this->assertStringContainsString(get_string('defaultsettinginfo', 'admin', 'All courses'), $html);
        $this->assertStringContainsString(get_string('setting:availability:course:only_desc', 'local_datacurso_heatmap'), $html);
        $this->assertMatchesRegularExpression('/data-region="dchm-availability-picker"[^>]*hidden/', $html);
        $this->assert_no_card_markup($html);

        $html = $setting->output_html(['mode' => 'only', 'ids' => []]);
        $this->assertMatchesRegularExpression('/value="only"\s+selected/', $html);
        $this->assertDoesNotMatchRegularExpression('/data-region="dchm-availability-picker"[^>]*hidden/', $html);
    }

    /**
     * A failed save shows the error in the standard row.
     */
    public function test_availability_error_shows_in_the_standard_row(): void {
        $setting = new setting_availability('local_datacurso_heatmap/courseavailability', 'Course', 'Description.', 'course');
        $message = get_string('setting:availability:error:emptyonly', 'local_datacurso_heatmap');
        admin_get_root(true)->errors[$setting->get_full_name()] = (object) ['error' => $message, 'data' => [], 'id' => ''];

        $html = $setting->output_html(['mode' => 'only', 'ids' => []]);

        $this->assertMatchesRegularExpression('/<span class="error">[^<]*' . preg_quote(s($message), '/') . '/', $html);
        admin_get_root(true);
    }

    /**
     * The consent scope is a core select with both pickers in the standard row.
     */
    public function test_scope_renders_a_select_in_the_standard_row(): void {
        $course = $this->getDataGenerator()->create_course(['fullname' => 'Selected course']);
        $setting = new setting_consent_scope('local_datacurso_heatmap/consentscope', 'Where', 'Description.');

        $html = $setting->output_html(['scope' => 'selected', 'courseids' => [$course->id], 'categoryids' => []]);

        $this->assertStringContainsString('id="admin-consentscope"', $html);
        $this->assertMatchesRegularExpression(
            '/<select[^>]*id="id_s_local_datacurso_heatmap_consentscope"[^>]*'
                . 'name="s_local_datacurso_heatmap_consentscope\[scope\]"/',
            $html
        );
        $this->assertMatchesRegularExpression('/value="selected"\s+selected/', $html);
        $this->assertStringContainsString('Selected course', $html);
        $this->assertStringContainsString('name="s_local_datacurso_heatmap_consentscope[categoryids][]"', $html);
        $default = get_string('setting:consent:scope:site', 'local_datacurso_heatmap');
        $this->assertStringContainsString(get_string('defaultsettinginfo', 'admin', $default), $html);
        $this->assert_no_card_markup($html);
    }

    /**
     * The current effect is a plain list in a standard row.
     */
    public function test_summary_is_a_plain_list_in_the_standard_row(): void {
        $setting = new setting_availability_summary('local_datacurso_heatmap/availabilitysummary', 'Current effect');

        $html = $setting->output_html(null);

        $this->assertStringContainsString('id="admin-availabilitysummary"', $html);
        $this->assertStringContainsString('data-region="dchm-availability-summary"', $html);
        $this->assertStringContainsString(get_string('setting:availability:summary:all', 'local_datacurso_heatmap'), $html);
        $this->assert_no_card_markup($html);
    }

    /**
     * Assert none of the removed card markup is present.
     *
     * @param string $html Rendered setting.
     * @return void
     */
    private function assert_no_card_markup(string $html): void {
        foreach (self::CARD_MARKUP as $needle) {
            $this->assertStringNotContainsString($needle, $html, "Unexpected card markup: $needle");
        }
    }
}
