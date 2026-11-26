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
 * The settings of the "Availability" tab: availability by course and by category, and the current
 * effect of both.
 *
 * No DB read at parse time: {@see setting_availability} and {@see setting_availability_summary}
 * defer all storage and DB work into their own get_setting()/output_html().
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class availability_settings {
    /** @var string Plugin component. */
    private const COMPONENT = 'local_datacurso_heatmap';

    /**
     * Add the availability settings to a settings page (a tab, or the flat page without tabs).
     *
     * @param \admin_settingpage $page Page to add to.
     * @param bool $withheading Whether to add a heading first (the flat page has no tabs).
     * @return void
     */
    public static function add_to(\admin_settingpage $page, bool $withheading): void {
        if ($withheading) {
            $page->add(new \admin_setting_heading(
                self::COMPONENT . '/availabilityheading',
                get_string('setting:tab:availability', self::COMPONENT),
                ''
            ));
        }
        $page->add(new setting_availability(
            self::COMPONENT . '/courseavailability',
            get_string('setting:courseavailability', self::COMPONENT),
            get_string('setting:courseavailability_desc', self::COMPONENT),
            'course'
        ));
        $page->add(new setting_availability(
            self::COMPONENT . '/categoryavailability',
            get_string('setting:categoryavailability', self::COMPONENT),
            get_string('setting:categoryavailability_desc', self::COMPONENT),
            'category'
        ));
        $page->add(new setting_availability_summary(
            self::COMPONENT . '/availabilitysummary',
            get_string('setting:availabilitysummary', self::COMPONENT)
        ));
    }
}
