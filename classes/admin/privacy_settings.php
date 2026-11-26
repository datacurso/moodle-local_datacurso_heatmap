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
 * The settings of the "Privacy" tab (student consent), in order: status, master switch (off by
 * default), legal-basis mode, policy, scope, deletion on withdrawal and the one-time decision on
 * existing data.
 *
 * No DB read at parse time: every setting here defers its storage and DB work into its own
 * get_setting()/write_setting()/output_html().
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class privacy_settings {
    /** @var string Plugin component. */
    private const COMPONENT = 'local_datacurso_heatmap';

    /**
     * Add the privacy settings to a settings page (a tab, or the flat page without tabs).
     *
     * @param \admin_settingpage $page Page to add to.
     * @param bool $withheading Whether to add a heading first (the flat page has no tabs).
     * @return void
     */
    public static function add_to(\admin_settingpage $page, bool $withheading): void {
        if ($withheading) {
            $page->add(new \admin_setting_heading(
                self::COMPONENT . '/privacyheading',
                get_string('setting:tab:privacy', self::COMPONENT),
                ''
            ));
        }
        $page->add(new setting_consent_status(
            self::COMPONENT . '/consentstatus',
            get_string('setting:consent:status', self::COMPONENT)
        ));
        $page->add(new setting_consent_switch(
            self::COMPONENT . '/consentenabled',
            get_string('setting:consent:enabled', self::COMPONENT),
            get_string('setting:consent:enabled_desc', self::COMPONENT)
        ));
        $page->add(new setting_choice(
            self::COMPONENT . '/consentmode',
            get_string('setting:consent:mode', self::COMPONENT),
            get_string('setting:consent:mode_desc', self::COMPONENT),
            'required',
            [
                'required' => get_string('setting:consent:required', self::COMPONENT),
                'objection' => get_string('setting:consent:objection', self::COMPONENT),
            ],
            [
                'required' => get_string('setting:consent:required_desc', self::COMPONENT),
                'objection' => get_string('setting:consent:objection_desc', self::COMPONENT),
            ]
        ));
        $page->add(new setting_consent_policy(
            self::COMPONENT . '/consentpolicyid',
            get_string('setting:consent:policy', self::COMPONENT),
            get_string('setting:consent:policy_desc', self::COMPONENT)
        ));
        $page->add(new setting_consent_scope(
            self::COMPONENT . '/consentscope',
            get_string('setting:consent:scope', self::COMPONENT),
            get_string('setting:consent:scope_desc', self::COMPONENT)
        ));
        $page->add(new setting_choice(
            self::COMPONENT . '/consentdeleteonwithdrawal',
            get_string('setting:consent:deleteonwithdrawal', self::COMPONENT),
            get_string('setting:consent:deleteonwithdrawal_desc', self::COMPONENT),
            '1',
            [
                '1' => get_string('setting:consent:dow:delete', self::COMPONENT),
                '0' => get_string('setting:consent:dow:keep', self::COMPONENT),
            ],
            [
                '1' => get_string('setting:consent:dow:delete_desc', self::COMPONENT),
                '0' => get_string('setting:consent:dow:keep_desc', self::COMPONENT),
            ]
        ));
        $page->add(new setting_consent_legacy(
            self::COMPONENT . '/consentlegacy',
            get_string('setting:consent:legacy', self::COMPONENT),
            get_string('setting:consent:legacy_desc', self::COMPONENT)
        ));
    }
}
