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

use local_datacurso_heatmap\local\availability;

/**
 * A nosave "current effect" summary, cloning the {@see setting_health} pattern: it stores
 * nothing, and only ever does real work (here, {@see availability::describe()}) inside
 * {@see self::output_html()}, at actual render time.
 *
 * Renders the initial server-computed summary lines plus a static list of what disabling a
 * course/category does, and queues `local_datacurso_heatmap/availability_setting`'s `init()`, which
 * re-renders the SAME summary lines client-side (from the SAME localized templates, which the
 * module loads through core/str) whenever the admin changes either setting, without a page reload
 * (design: "Live summary parity").
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class setting_availability_summary extends \admin_setting {
    /** @var string[] Static "what disabling does" bullet keys. */
    private const EFFECT_KEYS = ['tracking', 'notice', 'history', 'override', 'skipped', 'lag'];

    /**
     * Constructor.
     *
     * @param string $name Setting name, e.g. 'local_datacurso_heatmap/availabilitysummary'.
     * @param string $visiblename Localized label used for admin search matching only.
     */
    public function __construct(string $name, string $visiblename) {
        parent::__construct($name, $visiblename, '', '');
        $this->nosave = true;
    }

    /**
     * Nothing is stored for this read-only setting.
     *
     * @return string Always '': nothing is ever stored under this key.
     */
    public function get_setting() {
        return '';
    }

    /**
     * Nothing is saved for this read-only setting.
     *
     * @param mixed $data Submitted value, ignored.
     * @return string Always '' (success): nothing is ever saved under this key.
     */
    public function write_setting($data) {
        return '';
    }

    /**
     * The only place {@see availability::describe()} (Batch 1) is called: lazily, at render time.
     *
     * @param mixed $data Ignored (this setting has no stored value).
     * @param string $query Admin search query, highlighted by core.
     * @return string HTML.
     */
    public function output_html($data, $query = '') {
        global $OUTPUT, $PAGE;

        $rules = availability::rules();
        $labels = $rules['kmode'] === 'all' ? [] : availability::category_labels($rules['kids']);
        $summarylines = availability::describe($rules, $labels);

        $effects = array_map(
            static fn(string $key): array => [
                'text' => get_string("setting:availability:effects:{$key}", 'local_datacurso_heatmap'),
            ],
            self::EFFECT_KEYS
        );

        $context = [
            'effectsheading' => get_string('setting:availability:effects:heading', 'local_datacurso_heatmap'),
            'summarylines' => $summarylines,
            'effects' => $effects,
        ];

        // Idempotent by root/dataset guard inside the module itself (see amd/src/availability_
        // setting.js) -- safe to queue unconditionally even though settings.php also renders the
        // two setting_availability() rows this same page load.
        $PAGE->requires->js_call_amd('local_datacurso_heatmap/availability_setting', 'init', []);

        $element = $OUTPUT->render_from_template('local_datacurso_heatmap/setting_availability_summary', $context);
        // A standard row with no field label: the lines are text, not an input.
        return format_admin_setting($this, $this->visiblename, $element, '', false, '', null, $query);
    }

    /**
     * Match admin search only by this setting's own name/visiblename (never {@see availability::
     * describe()}'s output) -- keeps this DB-free like {@see setting_health::is_related()}.
     *
     * @param string $query Lower-cased search term.
     * @return bool True if the query matches this setting's own name/label.
     */
    public function is_related($query) {
        if (strpos(strtolower($this->name), $query) !== false) {
            return true;
        }
        return strpos(\core_text::strtolower((string) $this->visiblename), $query) !== false;
    }
}
