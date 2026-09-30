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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace local_datacurso_heatmap\admin;

use local_datacurso_heatmap\local\config;
use local_datacurso_heatmap\local\consent;

/**
 * A nosave "current state" status panel for the Privacidad tab, cloning the {@see setting_health}
 * pattern: it stores nothing, and only ever calls {@see consent::policy_state()} (and the plain
 * `$CFG->sitepolicyhandler` check) inside {@see self::output_html()}, at actual render time.
 *
 * Shown, always in plain language:
 *  - the resolved state line ({@see consent::policy_state()}: off/ok/nosource/nopolicy/missing/
 *    nocurrent/notoptional/nohandler);
 *  - a day-1 warning specific to "required" mode (nobody is trackable until students start
 *    accepting);
 *  - the "not legal advice" disclaimer, with links to the model notice and DPIA template docs.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class setting_consent_status extends \admin_setting {
    /**
     * Build the nosave panel: nothing is stored under $name, it exists only to be rendered.
     *
     * @param string $name Setting name (e.g. 'local_datacurso_heatmap/consentstatus').
     * @param string $visiblename Localized label used for admin search matching only.
     */
    public function __construct(string $name, string $visiblename) {
        parent::__construct($name, $visiblename, '', '');
        $this->nosave = true;
    }

    /**
     * Nothing is ever stored under this key.
     *
     * @return string Always ''.
     */
    public function get_setting() {
        return '';
    }

    /**
     * Nothing is ever saved under this key: always succeeds without writing.
     *
     * @param mixed $data Ignored (this setting has no stored value).
     * @return string Always '' (success).
     * @SuppressWarnings("PHPMD.UnusedFormalParameter") // phpcs:ignore moodle.Commenting.ValidTags.Invalid -- firma impuesta por admin_setting::write_setting() ($data no se usa).
     */
    public function write_setting($data) {
        return '';
    }

    /**
     * Render the current consent policy state as plain-language status text plus disclaimers/links.
     *
     * @param mixed $data Ignored (this setting has no stored value).
     * @param string $query Ignored.
     * @return string The rendered `<div class="form-item">`.
     */
    // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- $data/$query are required by the
    // admin_setting::output_html() signature this overrides, but this setting has no stored value.
    public function output_html($data, $query = '') {
        global $CFG, $OUTPUT;

        $state = class_exists(consent::class) ? consent::policy_state() : 'off';
        $active = class_exists(consent::class) ? consent::is_active() : false;
        $mode = class_exists(config::class) && method_exists(config::class, 'consent_mode')
            ? config::consent_mode() : 'required';

        $context = [
            'statetext' => get_string("setting:consent:state:{$state}", 'local_datacurso_heatmap'),
            'stateok' => $state === 'ok',
            'handlerwarning' => isset($CFG->sitepolicyhandler) && $CFG->sitepolicyhandler !== 'tool_policy',
            'requiredwarning' => $active && $mode === 'required' && $state === 'ok',
            'disclaimer' => get_string('setting:consent:disclaimer', 'local_datacurso_heatmap'),
            // Task 2: these used to be plain repo-relative paths (unopenable on a hosting with no
            // filesystem access). They now link to docs.php, which renders the doc for the admin's
            // language (falling back to English) and offers a raw ".md" download.
            'noticeurl' => (new \moodle_url('/local/datacurso_heatmap/docs.php', ['doc' => 'consent-notice']))->out(false),
            'noticetitle' => get_string('docs:title:consentnotice', 'local_datacurso_heatmap'),
            'dpiaurl' => (new \moodle_url('/local/datacurso_heatmap/docs.php', ['doc' => 'dpia-template']))->out(false),
            'dpiatitle' => get_string('docs:title:dpiatemplate', 'local_datacurso_heatmap'),
        ];

        return \html_writer::div(
            $OUTPUT->render_from_template('local_datacurso_heatmap/setting_consent_status', $context),
            'form-item local-datacurso-heatmap-consentstatus-setting'
        );
    }

    /**
     * Match admin search only by this setting's own name/visible label.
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
