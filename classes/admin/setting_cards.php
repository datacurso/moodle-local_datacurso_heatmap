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
 * A generic "radio cards" admin setting: extends
 * {@see \admin_setting_configselect} so get_setting()/write_setting()/is_related() (choice
 * validation, config read/write, DB-free construct) are all inherited unchanged -- only
 * {@see self::output_html()} is overridden, rendering each choice as one stacked card reusing the
 * `local-datacurso-heatmap-availability-*` look (same CSS, generalized selectors) instead of a
 * plain `<select>`.
 *
 * Concrete settings (setting_consent_switch, setting_consent_legacy) subclass this to add their
 * own write_setting() guards on top of the inherited validation.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class setting_cards extends \admin_setting_configselect {
    /** @var array<string, array{icon?: string, tone?: string, desc?: string}> Per-choice display metadata. */
    protected array $meta;

    /** @var string Font Awesome glyph (e.g. 'fa-shield-halved') for the card header. */
    protected string $headericon;

    /**
     * Build the setting, storing the per-choice metadata and header icon on top of the plain
     * configselect construct.
     *
     * @param string $name Full setting name, e.g. 'local_datacurso_heatmap/consentenabled'.
     * @param string $visiblename Localized card title.
     * @param string $description Localized card subtitle.
     * @param string $defaultsetting Default stored value. May be a value NOT present in $choices
     *        (e.g. 'pending'): the setting then simply renders with nothing pre-selected, forcing
     *        an explicit admin choice before any card is highlighted.
     * @param array $choices Value => localized label, in display order.
     *      Shape: array<string, string>.
     * @param array $meta Per-choice
     *        icon/tone/description, keyed by the SAME values as $choices.
     *      Shape: array<string, array{icon?: string, tone?: string, desc?: string}>.
     * @param string $headericon Font Awesome glyph for this card's own header icon.
     */
    public function __construct(
        string $name,
        string $visiblename,
        string $description,
        string $defaultsetting,
        array $choices,
        array $meta = [],
        string $headericon = 'fa-shield-halved'
    ) {
        parent::__construct($name, $visiblename, $description, $defaultsetting, $choices);
        $this->meta = $meta;
        $this->headericon = $headericon;
    }

    /**
     * Render the card: header, then one stacked radio option per choice (fieldset/legend), reusing
     * the availability cards' CSS classes so both features look identical.
     *
     * @param mixed $data Current value (posted array/string on redisplay, or whatever
     *        {@see self::get_setting()}/{@see self::get_defaultsetting()} returned).
     * @param string $query Ignored (own search matching is {@see \admin_setting_configselect::is_related()}).
     * @return string The rendered `<div class="form-item">`.
     * @SuppressWarnings("PHPMD.UnusedFormalParameter") // phpcs:ignore moodle.Commenting.ValidTags.Invalid -- firma impuesta por admin_setting::output_html() ($query no se usa).
     */
    public function output_html($data, $query = '') {
        global $OUTPUT;

        if (!is_array($this->choices)) {
            $this->load_choices();
        }

        $current = is_array($data) ? '' : (string) $data;

        $error = '';
        $errors = admin_get_root()->errors ?? [];
        if (isset($errors[$this->get_full_name()])) {
            $error = $errors[$this->get_full_name()]->error ?? (string) $errors[$this->get_full_name()];
        }

        $options = [];
        foreach ((array) $this->choices as $value => $label) {
            $value = (string) $value;
            $meta = $this->meta[$value] ?? [];
            $options[] = [
                'value' => $value,
                'tone' => $meta['tone'] ?? 'ok',
                'icon' => $meta['icon'] ?? 'fa-circle',
                'checked' => $current === $value,
                'title' => $label,
                'desc' => $meta['desc'] ?? '',
                'disabled' => !empty($meta['disabled']),
            ];
        }

        $context = [
            'fullname' => $this->get_full_name(),
            'title' => $this->visiblename,
            'subtitle' => $this->description,
            'headericon' => $this->headericon,
            'error' => $error,
            'options' => $options,
            'extrahtml' => $this->extra_html($current),
        ];

        return \html_writer::div(
            $OUTPUT->render_from_template('local_datacurso_heatmap/setting_cards', $context),
            'form-item local-datacurso-heatmap-cards-setting'
        );
    }

    /**
     * Hook for subclasses to inject extra markup (warnings, counts, a nested checkbox) right after
     * the option list, without overriding the whole render. Empty by default.
     *
     * @param string $current The currently selected value.
     * @return string Raw HTML, or ''.
     * @SuppressWarnings("PHPMD.UnusedFormalParameter") // phpcs:ignore moodle.Commenting.ValidTags.Invalid -- hook de plantilla: las subclases usan $current.
     */
    protected function extra_html(string $current): string {
        return '';
    }
}
