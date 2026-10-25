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

use local_datacurso_heatmap\local\config;
use local_datacurso_heatmap\local\institutional\builder;

/**
 * One "Disponibilidad por curso/categoría" card: a multi-key admin_setting storing a mode
 * (`all`|`hide`|`only`) plus a validated, capped id list, under `{kind}mode`/`{kind}ids`
 * (design: Course/category availability -- Classes / signatures, `setting_availability`).
 *
 * Reads and writes config ONLY through {@see config::parse_ids()}/{@see config::format_ids()} for
 * the CSV<->int[] conversion, so the storage format stays a single source of truth shared with
 * {@see \local_datacurso_heatmap\local\config} and, transitively, with
 * {@see \local_datacurso_heatmap\local\availability} (Batch 1).
 *
 * Constructed twice from settings.php (Batch 3), once per `$kind`:
 *   new setting_availability('local_datacurso_heatmap/courseavailability', ..., 'course');
 *   new setting_availability('local_datacurso_heatmap/categoryavailability', ..., 'category');
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class setting_availability extends \admin_setting {
    /** @var string[] Valid stored modes. */
    private const MODES = ['all', 'hide', 'only'];

    /** @var int Maximum number of ids accepted in one list (design: MAX_IDS). */
    private const MAX_IDS = 500;

    /** @var string 'course' or 'category': selects which config keys/table this instance owns. */
    private string $kind;

    /**
     * Constructor.
     *
     * @param string $name Full setting name, e.g. 'local_datacurso_heatmap/courseavailability'.
     * @param string $visiblename Localized card title (rendered as the card header's bold title).
     * @param string $description Localized card subtitle (rendered as the card header's grey text).
     * @param string $kind Either 'course' or 'category'.
     */
    public function __construct(string $name, string $visiblename, string $description, string $kind) {
        parent::__construct($name, $visiblename, $description, '');
        $this->kind = $kind;
    }

    /**
     * Read the stored mode and selected ids.
     *
     * @return array{mode:string,ids:int[]}|null Null before this setting is ever saved.
     */
    public function get_setting() {
        $mode = $this->config_read("{$this->kind}mode");
        if ($mode === null || $mode === false) {
            return null;
        }
        $rawids = $this->config_read("{$this->kind}ids");
        return [
            'mode' => (string) $mode,
            'ids' => config::parse_ids((string) ($rawids === false ? '' : $rawids)),
        ];
    }

    /**
     * Default value of this setting.
     *
     * @return array{mode:string,ids:int[]} The pre-feature-parity default: every course/category
     *         available, nothing selected.
     */
    public function get_defaultsetting() {
        return ['mode' => 'all', 'ids' => []];
    }

    /**
     * Validate then persist both config keys. Order of checks: mode, clean+dedupe+drop-SITEID, cap, drop
     * unknown/deleted ids, reject an empty
     * "only" list, THEN write both keys (each write leaves its own config_log row).
     *
     * @param mixed $data Posted `{fullname}[mode]`/`{fullname}[ids][]` shape.
     * @return string '' on success, otherwise a localized error message.
     */
    public function write_setting($data) {
        $mode = $this->parse_mode($data);
        $ids = $this->parse_ids($data);

        $error = $this->validate($mode, $ids);
        if ($error !== '') {
            return $error;
        }

        $ids = $this->existing_ids_only($ids);

        // The empty-"only"-list check must run again AFTER dropping ids that no longer exist, since
        // that drop can itself turn a non-empty posted list into an empty one.
        if ($mode === 'only' && !$ids) {
            return get_string('setting:availability:error:emptyonly', 'local_datacurso_heatmap');
        }

        return $this->persist($mode, $ids);
    }

    /**
     * Extract and validate the posted mode. Does not touch the database.
     *
     * @param mixed $data Posted `{fullname}[mode]`/`{fullname}[ids][]` shape.
     * @return string One of {@see self::MODES}, or '' when the posted value is not one of them.
     */
    private function parse_mode($data): string {
        $mode = is_array($data) ? (string) ($data['mode'] ?? '') : '';
        return in_array($mode, self::MODES, true) ? $mode : '';
    }

    /**
     * Clean, dedupe and drop SITEID (for the 'course' kind) from the posted id list. Does not
     * touch the database and does not cap or verify existence -- that is {@see self::validate()}
     * and {@see self::existing_ids_only()}'s job respectively.
     *
     * @param mixed $data Posted `{fullname}[mode]`/`{fullname}[ids][]` shape.
     * @return int[] Cleaned, deduped, reindexed ids.
     */
    private function parse_ids($data): array {
        $rawids = (is_array($data) && isset($data['ids'])) ? (array) $data['ids'] : [];
        $ids = [];
        foreach ($rawids as $rawid) {
            $id = (int) clean_param($rawid, PARAM_INT);
            if ($id <= 0) {
                continue;
            }
            if ($this->kind === 'course' && $id == SITEID) {
                // The site course can never be individually targeted.
                continue;
            }
            $ids[$id] = $id;
        }
        return array_values($ids);
    }

    /**
     * Validate the (mode, ids) pair BEFORE any database round trip. Order of checks: mode, then the id-list cap. The
     * "empty only-list" rule is checked
     * separately by the caller, both here (cheap pre-filter rejection) and again after
     * {@see self::existing_ids_only()} (since dropping nonexistent ids can itself empty the list).
     *
     * @param string $mode Result of {@see self::parse_mode()}.
     * @param int[] $ids Result of {@see self::parse_ids()}.
     * @return string '' when valid, otherwise a localized error message.
     */
    private function validate(string $mode, array $ids): string {
        if ($mode === '') {
            return get_string('setting:availability:error:mode', 'local_datacurso_heatmap');
        }
        if (count($ids) > self::MAX_IDS) {
            return get_string('setting:availability:error:toomany', 'local_datacurso_heatmap', self::MAX_IDS);
        }
        return '';
    }

    /**
     * Drop any id that no longer refers to an existing course/category, and sort what remains.
     *
     * @param int[] $ids Cleaned ids from {@see self::parse_ids()}.
     * @return int[] Sorted ids that still exist, or the input unchanged (empty) when there is
     *         nothing to look up.
     */
    private function existing_ids_only(array $ids): array {
        global $DB;

        if (!$ids) {
            return $ids;
        }
        $table = $this->kind === 'course' ? 'course' : 'course_categories';
        [$insql, $inparams] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED);
        $ids = array_map('intval', $DB->get_fieldset_select($table, 'id', "id $insql", $inparams));
        sort($ids);
        return $ids;
    }

    /**
     * Write both config keys. Each write leaves its own config_log row.
     *
     * @param string $mode Validated mode.
     * @param int[] $ids Validated, existence-checked ids.
     * @return string '' on success, otherwise a localized error message.
     */
    private function persist(string $mode, array $ids): string {
        $formatted = config::format_ids($ids);
        $changed = (string) $this->config_read("{$this->kind}mode") !== $mode
            || (string) $this->config_read("{$this->kind}ids") !== $formatted;
        $modeok = $this->config_write("{$this->kind}mode", $mode);
        $idsok = $this->config_write("{$this->kind}ids", $formatted);
        if (!$modeok || !$idsok) {
            return get_string('errorsetting', 'admin');
        }
        // The institutional view reflects the change on the next cron run, not the nightly build.
        if ($changed && builder::available()) {
            builder::queue(null);
        }
        return '';
    }

    /**
     * Render the card: header, the 3-option radio group (fieldset/legend), and the picker.
     *
     * $data is EITHER the posted array (redisplay after a failed {@see self::write_setting()}) or
     * whatever {@see self::get_setting()} / {@see self::get_defaultsetting()} returned (normal
     * page load) -- both normalized to the same {mode, ids} shape here before building context.
     *
     * @param mixed $data Current value, in either shape above.
     * @param string $query Ignored (this setting's own search matching is {@see self::is_related()}).
     * @return string The rendered `<div class="form-item">`.
     */
    public function output_html($data, $query = '') {
        global $DB, $OUTPUT;

        [$mode, $ids] = $this->normalize($data);

        $error = '';
        $errors = admin_get_root()->errors ?? [];
        if (isset($errors[$this->get_full_name()])) {
            $error = $errors[$this->get_full_name()]->error ?? (string) $errors[$this->get_full_name()];
        }

        $options = [];
        foreach (
            [
            'all' => 'ok',
            'hide' => 'hide',
            'only' => 'only',
            ] as $optionmode => $tone
        ) {
            $options[] = [
                'mode' => $optionmode,
                'tone' => $tone,
                'icon' => ['ok' => 'fa-earth-americas', 'hide' => 'fa-circle-minus', 'only' => 'fa-circle-check'][$tone],
                'checked' => $mode === $optionmode,
                'title' => get_string("setting:availability:{$this->kind}:{$optionmode}", 'local_datacurso_heatmap'),
                'desc' => get_string("setting:availability:{$this->kind}:{$optionmode}_desc", 'local_datacurso_heatmap'),
            ];
        }

        $fullname = $this->get_full_name();
        $iscourse = $this->kind === 'course';

        if ($iscourse) {
            $pickeroptions = [];
            if ($ids) {
                $courses = $DB->get_records_list('course', 'id', $ids, 'fullname', 'id,fullname');
                foreach ($ids as $id) {
                    if (isset($courses[$id])) {
                        $pickeroptions[] = ['value' => $id, 'label' => $courses[$id]->fullname, 'selected' => true];
                    }
                }
            }
            $this->queue_autocomplete($fullname . '_ids', true);
        } else {
            $categories = \core_course_category::make_categories_list('', 0, ' / ');
            $pickeroptions = [];
            foreach ($categories as $id => $label) {
                $pickeroptions[] = ['value' => $id, 'label' => $label, 'selected' => in_array((int) $id, $ids, true)];
            }
            $this->queue_autocomplete($fullname . '_ids', false);
        }

        $context = [
            'kind' => $this->kind,
            'fullname' => $fullname,
            'title' => $this->visiblename,
            'subtitle' => $this->description,
            'headericon' => $iscourse ? 'fa-graduation-cap' : 'fa-folder-tree',
            'error' => $error,
            'options' => $options,
            'pickerhidden' => $mode === 'all',
            'pickerlabel' => get_string("setting:availability:{$this->kind}:picker", 'local_datacurso_heatmap'),
            'pickerhelp' => get_string('setting:availability:pickerhelp', 'local_datacurso_heatmap'),
            'pickeroptions' => $pickeroptions,
            'iscourse' => $iscourse,
        ];

        return \html_writer::div(
            $OUTPUT->render_from_template('local_datacurso_heatmap/setting_availability', $context),
            'form-item local-datacurso-heatmap-availability-setting'
        );
    }

    /**
     * Match admin search only by this setting's own name/visiblename/description, never by the
     * stored id list (design: "never the id CSV") -- keeps this DB-free like {@see setting_health}.
     *
     * @param string $query Lower-cased search term.
     * @return bool True if the query matches this card's own name/label/description.
     */
    public function is_related($query) {
        if (strpos(strtolower($this->name), $query) !== false) {
            return true;
        }
        if (strpos(\core_text::strtolower((string) $this->visiblename), $query) !== false) {
            return true;
        }
        return strpos(\core_text::strtolower((string) $this->description), $query) !== false;
    }

    /**
     * Normalize whatever {@see self::output_html()} received into a plain {mode, ids} pair.
     *
     * @param mixed $data Posted array, stored/default array, or null.
     * @return array{0:string,1:int[]}
     */
    private function normalize($data): array {
        if (is_array($data)) {
            $mode = in_array($data['mode'] ?? '', self::MODES, true) ? $data['mode'] : 'all';
            $ids = array_values(array_filter(
                array_map('intval', (array) ($data['ids'] ?? [])),
                static fn(int $id): bool => $id > 0
            ));
            return [$mode, $ids];
        }
        $current = $this->get_setting() ?? $this->get_defaultsetting();
        return [$current['mode'], $current['ids']];
    }

    /**
     * Queue the `core/form-autocomplete` enhance() call for the picker select (design: "Autocomplete
     * wiring": PHP js_call_amd per select, since this plugin's own AMD build tool only ever emits
     * an empty dependency list, so THIS plugin's JS cannot import core/form-autocomplete itself).
     *
     * @param string $elementid The `<select>` element id (no leading '#').
     * @param bool $ajax True for the course picker (core/form-course-selector transport), false
     *        for the category picker (every option is already preloaded, filtered client-side).
     */
    private function queue_autocomplete(string $elementid, bool $ajax): void {
        global $PAGE;

        $noselectionstring = get_string('setting:availability:noselection', 'local_datacurso_heatmap');
        $searchstring = get_string("setting:availability:{$this->kind}:search", 'local_datacurso_heatmap');

        $PAGE->requires->js_call_amd('core/form-autocomplete', 'enhance', [
            '#' . $elementid,
            false,
            $ajax ? 'core/form-course-selector' : false,
            $searchstring,
            false,
            true,
            $noselectionstring,
            true,
        ]);
    }
}
