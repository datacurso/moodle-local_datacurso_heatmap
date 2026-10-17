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

use local_datacurso_heatmap\local\health;
use local_datacurso_heatmap\output\health_panel;

/**
 * A read-only, lazily-rendered "Data health" panel embedded as a tab of the
 * `local_datacurso_heatmap` admin settings page.
 *
 * `settings.php` is parsed on almost every admin page to build the admin tree and to answer admin
 * search, so anything this class does at construct time, or via {@see self::get_setting()} /
 * {@see self::write_setting()} / {@see self::is_related()}, MUST stay free of database work.
 * {@see health::summary()} (three `count_records()` calls plus MIN/MAX aggregates) only ever runs
 * inside {@see self::output_html()}, which core calls once per setting only when THIS
 * settingpage is actually being rendered (`admin_settingpage::output_html()`), never while
 * building or searching the tree.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class setting_health extends \admin_setting {
    /**
     * Constructor.
     *
     * @param string $name Setting name (e.g. 'local_datacurso_heatmap/healthpanel').
     * @param string $visiblename Localized tab/section label used for admin search matching.
     */
    public function __construct(string $name, string $visiblename) {
        // No description text and no default: this setting stores nothing, it only renders.
        parent::__construct($name, $visiblename, '', '');
        $this->nosave = true;
    }

    /**
     * Nothing is ever stored under this key: cheap no-op, matches {@see \admin_setting}'s
     * "current value, NULL means not set" contract with the emptiest non-null value.
     *
     * @return string Always ''.
     */
    public function get_setting() {
        return '';
    }

    /**
     * Nothing is ever saved under this key: cheap no-op that always reports success.
     *
     * @param mixed $data Ignored.
     * @return string Always '' (success).
     */
    public function write_setting($data) {
        return '';
    }

    /**
     * The only place {@see health::summary()} is called: lazily, at actual render time.
     *
     * @param mixed $data Ignored (this setting has no stored value).
     * @param string $query Ignored.
     * @return string Panel HTML.
     */
    public function output_html($data, $query = '') {
        global $PAGE;

        $summary = health::summary();
        $panel = new health_panel($summary);
        $renderer = $PAGE->get_renderer('local_datacurso_heatmap');

        return \html_writer::div($renderer->health_panel($panel), 'form-item local-datacurso-heatmap-health-setting');
    }

    /**
     * Match admin search only by this setting's own name/visible label.
     *
     * The default {@see \admin_setting::is_related()} additionally falls through to
     * `$this->description` (harmlessly empty here), then to {@see self::get_setting()} and
     * {@see self::get_defaultsetting()} (both harmlessly '' here too) -- but never to
     * {@see self::output_html()}. Overriding it anyway documents that guarantee explicitly and
     * protects this class if a future edit ever gives it a non-trivial description or default.
     *
     * @param string $query Lower-cased search term.
     * @return bool True if the query matches this panel's own name or label.
     */
    public function is_related($query) {
        if (strpos(strtolower($this->name), $query) !== false) {
            return true;
        }
        return strpos(\core_text::strtolower((string) $this->visiblename), $query) !== false;
    }
}
