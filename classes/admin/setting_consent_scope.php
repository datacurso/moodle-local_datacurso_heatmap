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
use local_datacurso_heatmap\local\config;
use local_datacurso_heatmap\local\consent;
use local_datacurso_heatmap\local\consent_scope_sync;
use local_datacurso_heatmap\local\course_selector;

/**
 * Where the consent policy applies: the whole site, or only selected courses and categories.
 *
 * One setting storing three keys together (`consentscope`, `consentcourseids`, `consentcategoryids`),
 * so "selected" can never be saved with nothing chosen. It uses the course and category pickers of
 * the availability settings ({@see setting_availability}) and their page script, which shows the
 * pickers only while "selected" is chosen.
 *
 * When the save brings more courses under the gate (back to the whole site, or a selection that
 * covers a course it did not cover before), the decision on existing data is asked again
 * ({@see consent::reopen_legacy_decision()}). Courses that leave the scope keep their data.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class setting_consent_scope extends \admin_setting {
    /**
     * Constructor.
     *
     * @param string $name Full setting name ('local_datacurso_heatmap/consentscope').
     * @param string $visiblename Localized setting name.
     * @param string $description Localized description.
     */
    public function __construct(string $name, string $visiblename, string $description) {
        parent::__construct($name, $visiblename, $description, '');
    }

    /**
     * Read the stored scope and selections.
     *
     * @return array{scope:string,courseids:int[],categoryids:int[]}|null Null before the first save.
     */
    public function get_setting() {
        $scope = $this->config_read('consentscope');
        if ($scope === null || $scope === false) {
            return null;
        }
        return [
            'scope' => in_array($scope, consent::SCOPES, true) ? (string) $scope : 'site',
            'courseids' => config::consent_course_ids(),
            'categoryids' => config::consent_category_ids(),
        ];
    }

    /**
     * Default: the whole site, nothing selected (the behaviour before scopes existed).
     *
     * @return array{scope:string,courseids:int[],categoryids:int[]}
     */
    public function get_defaultsetting() {
        return ['scope' => 'site', 'courseids' => [], 'categoryids' => []];
    }

    /**
     * Validate, then store the three keys and reopen the existing-data decision when the scope widens.
     *
     * @param mixed $data Posted `{fullname}[scope]`, `{fullname}[courseids][]`, `{fullname}[categoryids][]`.
     * @return string '' on success, otherwise a localized error message.
     */
    public function write_setting($data) {
        $data = is_array($data) ? $data : [];
        $scope = (string) ($data['scope'] ?? '');
        if (!in_array($scope, consent::SCOPES, true)) {
            return get_string('setting:consent:scope:error:scope', 'local_datacurso_heatmap');
        }
        $courseids = $this->posted_ids($data['courseids'] ?? [], 'course');
        $categoryids = $this->posted_ids($data['categoryids'] ?? [], 'course_categories');
        if (count($courseids) > availability::MAX_IDS || count($categoryids) > availability::MAX_IDS) {
            return get_string('setting:availability:error:toomany', 'local_datacurso_heatmap', availability::MAX_IDS);
        }
        if ($scope === 'selected' && !$courseids && !$categoryids) {
            return get_string('setting:consent:scope:error:empty', 'local_datacurso_heatmap');
        }

        $widens = $this->widens($scope, $courseids, $categoryids);
        $ok = $this->config_write('consentscope', $scope)
            && $this->config_write('consentcourseids', config::format_ids($courseids))
            && $this->config_write('consentcategoryids', config::format_ids($categoryids));
        if (!$ok) {
            return get_string('errorsetting', 'admin');
        }
        consent::reset_cache();
        consent_scope_sync::sync_coverage();
        if ($widens) {
            consent::reopen_legacy_decision();
        }
        return '';
    }

    /**
     * Whether the new scope covers a course the stored one did not.
     *
     * @param string $scope New scope.
     * @param int[] $courseids New selected course ids.
     * @param int[] $categoryids New selected category ids.
     * @return bool
     */
    private function widens(string $scope, array $courseids, array $categoryids): bool {
        global $DB;
        $oldscope = consent::scope();
        if ($scope === 'site') {
            return $oldscope !== 'site';
        }
        if ($oldscope === 'site') {
            return false;
        }
        [$newsql, $newparams] = course_selector::sql_match('c.id', $courseids, $categoryids, 'dchmscnew');
        [$oldsql, $oldparams] = course_selector::sql_match(
            'c.id',
            config::consent_course_ids(),
            config::consent_category_ids(),
            'dchmscold'
        );
        return $DB->record_exists_sql(
            "SELECT 1 FROM {course} c WHERE c.id <> :siteid AND $newsql AND NOT $oldsql",
            ['siteid' => SITEID] + $newparams + $oldparams
        );
    }

    /**
     * Clean a posted id list: positive, unique, not the site course, and still existing.
     *
     * @param mixed $raw Posted ids.
     * @param string $table 'course' or 'course_categories'.
     * @return int[] Sorted ids.
     */
    private function posted_ids($raw, string $table): array {
        global $DB;
        $ids = [];
        foreach ((array) $raw as $value) {
            $id = (int) clean_param($value, PARAM_INT);
            if ($id > 0 && !($table === 'course' && $id == SITEID)) {
                $ids[$id] = $id;
            }
        }
        if (!$ids || count($ids) > availability::MAX_IDS) {
            return array_values($ids);
        }
        [$insql, $params] = $DB->get_in_or_equal(array_values($ids), SQL_PARAMS_NAMED);
        $ids = array_map('intval', $DB->get_fieldset_select($table, 'id', "id $insql", $params));
        sort($ids);
        return $ids;
    }

    /**
     * Render the standard admin row: the scope select (core template) and the two pickers below it.
     * A failed save's error is shown by {@see format_admin_setting()} itself.
     *
     * @param mixed $data Posted value after a failed save, or the stored/default value.
     * @param string $query Admin search query, highlighted by core.
     * @return string HTML.
     */
    public function output_html($data, $query = '') {
        global $OUTPUT, $PAGE;

        $current = $data;
        if (!is_array($current)) {
            $current = $this->get_setting() ?? $this->get_defaultsetting();
        }
        $scope = 'site';
        if (in_array($current['scope'] ?? '', consent::SCOPES, true)) {
            $scope = $current['scope'];
        }
        $courseids = self::clean_ids($current['courseids'] ?? []);
        $categoryids = self::clean_ids($current['categoryids'] ?? []);

        $fullname = $this->get_full_name();
        $this->queue_autocomplete($fullname . '_courseids', 'course');
        $this->queue_autocomplete($fullname . '_categoryids', 'category');
        $PAGE->requires->js_call_amd('local_datacurso_heatmap/availability_setting', 'init', []);

        $choices = [];
        $help = [];
        foreach (consent::SCOPES as $value) {
            $choices[$value] = get_string("setting:consent:scope:$value", 'local_datacurso_heatmap');
            $help[$value] = get_string("setting:consent:scope:{$value}_desc", 'local_datacurso_heatmap');
        }
        $context = [
            'fullname' => $fullname,
            'select' => [
                'id' => $this->get_id(),
                'name' => $fullname . '[scope]',
                'options' => option_help::select_options($choices, $scope),
                'readonly' => $this->is_readonly(),
            ],
            'pickerhidden' => $scope === 'site',
            'courseoptions' => $this->course_options($courseids),
            'categoryoptions' => $this->category_options($categoryids),
        ];
        $element = $OUTPUT->render_from_template('local_datacurso_heatmap/setting_consent_scope', $context);
        $description = option_help::description((string) $this->description, $choices, $help);
        return format_admin_setting($this, $this->visiblename, $element, $description, true, '', $choices['site'], $query);
    }

    /**
     * Positive integer ids from a posted or stored list.
     *
     * @param mixed $raw Ids.
     * @return int[]
     */
    private static function clean_ids($raw): array {
        $ids = array_map('intval', (array) $raw);
        return array_values(array_filter($ids));
    }

    /**
     * The selected courses as picker options (the rest are searched on the server).
     *
     * @param int[] $courseids Selected course ids.
     * @return array<int, array{value: int, label: string, selected: bool}>
     */
    private function course_options(array $courseids): array {
        global $DB;

        if (!$courseids) {
            return [];
        }
        $courses = $DB->get_records_list('course', 'id', $courseids, 'fullname', 'id, fullname');
        $options = [];
        foreach ($courseids as $id) {
            if (!isset($courses[$id])) {
                continue;
            }
            // Unescaped here: the template escapes the label itself.
            $label = format_string($courses[$id]->fullname, true, ['escape' => false]);
            $options[] = ['value' => $id, 'label' => $label, 'selected' => true];
        }
        return $options;
    }

    /**
     * Every category as a picker option, the selected ones marked.
     *
     * @param int[] $categoryids Selected category ids.
     * @return array<int, array{value: int, label: string, selected: bool}>
     */
    private function category_options(array $categoryids): array {
        $categories = \core_course_category::make_categories_list('', 0, ' / ');
        $options = [];
        foreach ($categories as $id => $label) {
            $options[] = ['value' => $id, 'label' => $label, 'selected' => in_array((int) $id, $categoryids, true)];
        }
        return $options;
    }

    /**
     * Enhance a picker with core/form-autocomplete, as the availability settings do.
     *
     * @param string $elementid The select element id.
     * @param string $kind 'course' (searched on the server) or 'category' (every option preloaded).
     * @return void
     */
    private function queue_autocomplete(string $elementid, string $kind): void {
        global $PAGE;
        $PAGE->requires->js_call_amd('core/form-autocomplete', 'enhance', [
            '#' . $elementid,
            false,
            $kind === 'course' ? 'core/form-course-selector' : false,
            get_string("setting:availability:{$kind}:search", 'local_datacurso_heatmap'),
            false,
            true,
            get_string('setting:availability:noselection', 'local_datacurso_heatmap'),
            true,
        ]);
    }
}
