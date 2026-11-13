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
 * The settings of the "AI analysis" tab: who may use the AI analysis and the prompt it suggests.
 *
 * Read through {@see \local_datacurso_heatmap\local\ai\ai_access}. Nothing here reads the
 * database: settings.php is parsed on almost every admin page.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class ai_settings {
    /** @var string Plugin component. */
    private const COMPONENT = 'local_datacurso_heatmap';

    /**
     * Add the AI analysis settings to a settings page (a tab, or the flat page without tabs).
     *
     * @param \admin_settingpage $page Page to add to.
     * @param bool $withheading Whether to add a heading first (the flat page has no tabs).
     * @return void
     */
    public static function add_to(\admin_settingpage $page, bool $withheading): void {
        if ($withheading) {
            $page->add(new \admin_setting_heading(
                self::COMPONENT . '/aiheading',
                get_string('setting:tab:ai', self::COMPONENT),
                ''
            ));
        }
        $page->add(new \admin_setting_configcheckbox(
            self::COMPONENT . '/aicourseenabled',
            get_string('setting:aicourseenabled', self::COMPONENT),
            get_string('setting:aicourseenabled_desc', self::COMPONENT),
            0
        ));
        $page->add(new \admin_setting_configcheckbox(
            self::COMPONENT . '/aiinstitutionalenabled',
            get_string('setting:aiinstitutionalenabled', self::COMPONENT),
            get_string('setting:aiinstitutionalenabled_desc', self::COMPONENT),
            0
        ));
        $page->add(new \admin_setting_configtextarea(
            self::COMPONENT . '/aiprompt',
            get_string('setting:aiprompt', self::COMPONENT),
            get_string('setting:aiprompt_desc', self::COMPONENT),
            get_string('setting:aiprompt_default', self::COMPONENT),
            PARAM_TEXT
        ));
    }
}
