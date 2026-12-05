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
 * Boost's tabbed settings page, opening the tab that holds a validation error.
 *
 * After a failed save, core re-renders the page without an `activetab` parameter, so boost opens
 * the first tab and the administrator sees only the notice at the top. This class opens the first
 * tab owning a setting in `admin_get_root()->errors` instead, then the requested tab, then the
 * first one. Only instantiated behind settings.php's `class_exists()` guard on the boost class.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class settingspage_tabs extends \theme_boost_admin_settingspage_tabs {
    /**
     * Name of the tab to open.
     *
     * @param \admin_settingpage[] $tabs The tabs, in display order.
     * @param string $requested The `activetab` request parameter, '' when absent.
     * @param array $errors Validation errors keyed by setting full name, as in admin_root::$errors.
     * @return string Tab name, '' when there are no tabs.
     */
    public static function active_tab(array $tabs, string $requested, array $errors): string {
        foreach ($tabs as $tab) {
            foreach ($tab->settings as $setting) {
                if (isset($errors[$setting->get_full_name()])) {
                    return $tab->name;
                }
            }
        }
        foreach ($tabs as $tab) {
            if ($tab->name === $requested) {
                return $tab->name;
            }
        }
        return $tabs ? reset($tabs)->name : '';
    }

    /**
     * Same markup as the boost class, with the active tab chosen by {@see self::active_tab()}.
     *
     * @return string HTML.
     */
    public function output_html() {
        global $OUTPUT;

        $tabs = $this->get_tabs();
        if (!$tabs) {
            return '';
        }
        $errors = admin_get_root()->errors ?? [];
        $active = self::active_tab($tabs, optional_param('activetab', '', PARAM_TEXT), (array) $errors);

        $context = ['tabs' => []];
        foreach ($tabs as $tab) {
            $context['tabs'][] = [
                'name' => $tab->name,
                'displayname' => $tab->visiblename,
                'html' => $tab->output_html(),
                'active' => $tab->name === $active,
            ];
        }
        return $OUTPUT->render_from_template('theme_boost/admin_setting_tabs', $context);
    }
}
