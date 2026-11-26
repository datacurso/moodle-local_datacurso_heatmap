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
 * The optional-policy picker (design: "Policy picker scope"): a plain
 * {@see \admin_setting_configselect} whose {@see self::load_choices()} is the ONLY place that ever
 * touches the database -- core calls it lazily from output_html()/write_setting()/is_related(),
 * never at settings.php parse time.
 *
 * Only CURRENT-version, optional (non-compulsory) policies whose audience includes logged-in users
 * are offered (spec: "Compulsory policy hidden"), ordered by {@see \tool_policy}'s own sortorder.
 * The stored value is a policy id (`tool_policy.id`), never a version id, so a later version bump
 * of the SAME policy keeps working without a settings change. If the currently stored id no longer
 * matches any listed choice (deleted, archived, or turned compulsory), it is still shown -- labelled
 * "(no disponible)" -- so the admin sees what is actually saved instead of a silently different
 * option.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class setting_consent_policy extends \admin_setting_configselect {
    /**
     * Build the picker with an empty choice list; {@see self::load_choices()} fills it lazily.
     *
     * @param string $name Full setting name (expects 'local_datacurso_heatmap/consentpolicyid').
     * @param string $visiblename Localized label.
     * @param string $description Localized description.
     */
    public function __construct(string $name, string $visiblename, string $description) {
        // Passing null (not an array/callable) keeps $this->choices null until load_choices() runs.
        parent::__construct($name, $visiblename, $description, '0', null);
    }

    /**
     * Lazily build the choice list: 'none' plus every optional, all/loggedin-audience policy with
     * a current version, plus (only if not already listed) the stored value as "(no disponible)".
     *
     * @return bool Always true (this plugin never fails to render the picker outright).
     */
    public function load_choices() {
        if (is_array($this->choices)) {
            return true;
        }
        global $DB;

        $this->choices = ['0' => get_string('setting:consent:policy:none', 'local_datacurso_heatmap')];

        if (\core_component::get_component_directory('tool_policy') === null) {
            return true;
        }

        $records = $DB->get_records_sql(
            "SELECT p.id, v.name
               FROM {tool_policy} p
               JOIN {tool_policy_versions} v ON v.id = p.currentversionid
              WHERE v.optional = 1
                AND v.audience IN (0, 1)
           ORDER BY p.sortorder ASC, p.id ASC"
        );
        foreach ($records as $record) {
            $this->choices[(string) $record->id] = format_string($record->name, true, ['escape' => false]);
        }

        $current = $this->config_read($this->name);
        $current = ($current === false || $current === null) ? '' : (string) $current;
        if ($current !== '' && $current !== '0' && !array_key_exists($current, $this->choices)) {
            $this->choices[$current] = get_string('setting:consent:policy:unavailable', 'local_datacurso_heatmap');
        }

        return true;
    }

    /**
     * The picker with a "Manage policies" link to Moodle's policy administration under it, so a
     * missing policy can be created without leaving the plugin settings by hand.
     *
     * @param mixed $data Current value.
     * @param string $query Admin search query.
     * @return string HTML.
     */
    public function output_html($data, $query = '') {
        $description = $this->description;
        if (\core_component::get_component_directory('tool_policy') !== null) {
            $link = \html_writer::link(
                new \moodle_url('/admin/tool/policy/managedocs.php'),
                get_string('setting:consent:policy:manage', 'local_datacurso_heatmap')
            );
            $this->description = trim($description . ' ' . \html_writer::div($link, 'mt-1 mb-3'));
        }
        $html = parent::output_html($data, $query);
        $this->description = $description;
        return $html;
    }
}
