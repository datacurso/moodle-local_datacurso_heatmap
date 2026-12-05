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
 * A core select setting whose description lists what each option does.
 *
 * Extends {@see \admin_setting_configselect}, so reading, validating and saving are core's. The
 * row is core's too (`core_admin/setting_configselect` inside {@see format_admin_setting()}):
 * name, technical name, select, description and "Default". Subclasses may add markup after the
 * select with {@see self::extra_html()}, rendered from a template.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class setting_choice extends \admin_setting_configselect {
    /** @var array<string, string> Value => one-line help shown in the description. */
    protected array $optionhelp;

    /**
     * Build the setting.
     *
     * @param string $name Full setting name, e.g. 'local_datacurso_heatmap/consentmode'.
     * @param string $visiblename Localized setting name.
     * @param string $description Localized description.
     * @param string $defaultsetting Default stored value, one of $choices.
     * @param array $choices Value => localized label, in display order. Shape: array<string, string>.
     * @param array $optionhelp Value => one-line localized help. Shape: array<string, string>.
     */
    public function __construct(
        string $name,
        string $visiblename,
        string $description,
        string $defaultsetting,
        array $choices,
        array $optionhelp = []
    ) {
        parent::__construct($name, $visiblename, $description, $defaultsetting, $choices);
        $this->optionhelp = $optionhelp;
    }

    /**
     * The core row with the option help in the description and {@see self::extra_html()} after the select.
     *
     * @param mixed $data Value to show as selected.
     * @param string $query Admin search query, highlighted by core.
     * @return string HTML.
     */
    public function output_html($data, $query = '') {
        global $OUTPUT;

        if (!$this->load_choices() || empty($this->choices)) {
            return '';
        }
        $current = $this->get_setting();
        $default = $this->get_defaultsetting();
        $warning = $this->invalid_value_warning($current);
        if ($warning !== '' && $data == $current) {
            $data = $default;
        }
        $selected = (string) (is_array($data) ? '' : $data);

        $element = $OUTPUT->render_from_template('core_admin/setting_configselect', [
            'id' => $this->get_id(),
            'name' => $this->get_full_name(),
            'options' => option_help::select_options($this->choices, $selected),
            'readonly' => $this->is_readonly(),
        ]);
        $element .= $this->extra_html($selected);

        $defaultinfo = $this->choices[$default] ?? null;
        $description = option_help::description((string) $this->description, $this->choices, $this->optionhelp);
        return format_admin_setting($this, $this->visiblename, $element, $description, true, $warning, $defaultinfo, $query);
    }

    /**
     * Core's "current value is not valid" warning, when the stored value is not an option.
     *
     * @param mixed $current Stored value, null before the first save.
     * @return string The warning, or ''.
     */
    private function invalid_value_warning($current): string {
        if ($current === null || array_key_exists($current, $this->choices)) {
            return '';
        }
        return get_string('warningcurrentsetting', 'admin', $current);
    }

    /**
     * Markup shown inside the row after the select. Empty by default.
     *
     * @param string $current The selected value.
     * @return string HTML rendered from a template, or ''.
     * @SuppressWarnings("PHPMD.UnusedFormalParameter") // phpcs:ignore moodle.Commenting.ValidTags.Invalid -- hook: subclasses use $current.
     */
    protected function extra_html(string $current): string {
        return '';
    }
}
