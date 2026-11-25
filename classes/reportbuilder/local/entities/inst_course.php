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

namespace local_datacurso_heatmap\reportbuilder\local\entities;

use core_reportbuilder\local\entities\base;
use core_reportbuilder\local\filters\select;
use core_reportbuilder\local\filters\text;
use core_reportbuilder\local\helpers\database;
use core_reportbuilder\local\report\column;
use core_reportbuilder\local\report\filter;
use lang_string;
use local_datacurso_heatmap\local\config;
use local_datacurso_heatmap\local\heat_scale;
use local_datacurso_heatmap\local\institutional\builder;
use local_datacurso_heatmap\local\institutional\course_list;
use local_datacurso_heatmap\local\institutional\course_stats;
use local_datacurso_heatmap\local\names;
use local_datacurso_heatmap\output\institutional_page;

/**
 * A course of the institutional view, with its last-30-days institutional row.
 *
 * The figures live in the row's JSON payload, so only the name can be sorted (which is also the
 * no-ranking rule, R8). Every figure column goes through {@see course_list::row()}: a course
 * without a usable row, or under the current minimum group size, shows its status alone.
 * While the table is downloaded the cells are plain text.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class inst_course extends base {
    /** @var string Shown in a figure cell without figures. */
    private const NOFIGURE = '—';

    /** @var bool Whether the table is being downloaded (cells as plain text). */
    private bool $downloading = false;

    /**
     * Database tables that this entity uses.
     *
     * @return string[]
     */
    protected function get_default_tables(): array {
        return ['course', 'local_datacurso_heatmap_snap', 'context'];
    }

    /**
     * The default title for this entity.
     *
     * @return lang_string
     */
    protected function get_default_entity_title(): lang_string {
        return new lang_string('inst:entity:course', 'local_datacurso_heatmap');
    }

    /**
     * Cells as plain text (a download) or as HTML (the page).
     *
     * @param bool $downloading Whether the table is being downloaded.
     * @return self
     */
    public function set_downloading(bool $downloading): self {
        $this->downloading = $downloading;
        return $this;
    }

    /**
     * The join to the course's last-30-days institutional row and to its context, to add to the
     * report (the course table is the main table).
     *
     * @return array{0: string, 1: array} [JOIN SQL, params].
     */
    public function get_snap_join(): array {
        $course = $this->get_table_alias('course');
        $snap = $this->get_table_alias('local_datacurso_heatmap_snap');
        $context = $this->get_table_alias('context');
        [$viewkey, $variant, $level] = database::generate_param_names(3);
        $sql = "LEFT JOIN {local_datacurso_heatmap_snap} {$snap}
                       ON {$snap}.courseid = {$course}.id AND {$snap}.groupid = 0
                      AND {$snap}.viewkey = :{$viewkey} AND {$snap}.variant = :{$variant}
                LEFT JOIN {context} {$context}
                       ON {$context}.instanceid = {$course}.id AND {$context}.contextlevel = :{$level}";
        return [$sql, [
            $viewkey => course_list::VIEWKEY,
            $variant => builder::timezone()->getName(),
            $level => CONTEXT_COURSE,
        ]];
    }

    /**
     * Initialise the entity.
     *
     * @return base
     */
    public function initialise(): base {
        foreach ($this->get_all_columns() as $column) {
            $this->add_column($column);
        }
        foreach ($this->get_all_filters() as $filter) {
            $this->add_filter($filter);
        }
        return $this;
    }

    /**
     * The columns: name (the only sortable one), status, students, reach and cold activities.
     *
     * @return column[]
     */
    private function get_all_columns(): array {
        $course = $this->get_table_alias('course');
        $snap = $this->get_table_alias('local_datacurso_heatmap_snap');
        $context = $this->get_table_alias('context');
        $ctxfields = \context_helper::get_preload_record_columns_sql($context);

        $name = (new column('name', new lang_string('inst:col:course', 'local_datacurso_heatmap'), $this->get_entity_name()))
            ->set_type(column::TYPE_TEXT)
            ->add_field("{$course}.fullname")
            ->add_field("{$course}.id", 'courseid')
            ->add_fields($ctxfields)
            ->set_is_sortable(true, ["{$course}.fullname"])
            ->add_callback(fn($value, \stdClass $row): string => $this->name_cell($row));

        [$casesql, $caseparams] = course_stats::status_case_sql(
            course_list::window(),
            $course,
            [database::class, 'generate_param_name']
        );
        $status = (new column('status', new lang_string('inst:col:status', 'local_datacurso_heatmap'), $this->get_entity_name()))
            ->set_type(column::TYPE_TEXT)
            ->add_field("{$snap}.payload")
            ->add_field($casesql, 'quickstatus', $caseparams)
            ->add_field("{$course}.id", 'courseid')
            ->set_is_sortable(false)
            ->add_callback(fn($value, \stdClass $row): string => $this->status_cell($row));

        $columns = [$name, $status];
        foreach (['population', 'reach', 'cold'] as $figure) {
            $columns[] = (new column(
                $figure,
                new lang_string('inst:col:' . $figure, 'local_datacurso_heatmap'),
                $this->get_entity_name()
            ))
                    ->set_type(column::TYPE_TEXT)
                ->add_field("{$snap}.payload")
                ->add_field("{$course}.id", 'courseid')
                ->set_is_sortable(false)
                ->add_callback(fn($value, \stdClass $row): string => $this->figure_cell($figure, $row));
        }
        return $columns;
    }

    /**
     * The filters: course name, and status (the same status the column shows).
     *
     * @return filter[]
     */
    private function get_all_filters(): array {
        $course = $this->get_table_alias('course');
        $name = (new filter(
            text::class,
            'name',
            new lang_string('inst:col:course', 'local_datacurso_heatmap'),
            $this->get_entity_name(),
            "{$course}.fullname"
        ));

        [$statussql, $statusparams] = $this->status_sql();
        $status = (new filter(
            select::class,
            'status',
            new lang_string('inst:col:status', 'local_datacurso_heatmap'),
            $this->get_entity_name(),
            $statussql,
            $statusparams
        ))
            ->set_options_callback(static fn(): array => self::status_options([]));
        return [$name, $status];
    }

    /**
     * The status options of the filter, each with its number of courses when known.
     *
     * @param array $counts status => courses ({@see \local_datacurso_heatmap\local\institutional\rollup}).
     * @return array<string, string>
     */
    public static function status_options(array $counts): array {
        $options = [];
        foreach (course_stats::STATUSES as $status) {
            $label = get_string('inst:status:' . $status, 'local_datacurso_heatmap');
            $options[$status] = array_key_exists($status, $counts)
                ? get_string('inst:filter:optioncount', 'local_datacurso_heatmap', (object) [
                    'label' => $label, 'count' => (int) $counts[$status],
                ])
                : $label;
        }
        return $options;
    }

    /**
     * The status of a course in SQL, as the column shows it: the status stored in its row, or
     * its cheap status when it has none. The stored status is matched with a LIKE on the JSON
     * `"status":"..."` marker, so no schema change is needed.
     *
     * @return array{0: string, 1: array}
     */
    private function status_sql(): array {
        global $DB;
        $course = $this->get_table_alias('course');
        $snap = $this->get_table_alias('local_datacurso_heatmap_snap');
        $params = [];
        $stored = 'CASE';
        foreach (course_stats::STATUSES as $status) {
            $param = database::generate_param_name();
            $stored .= ' WHEN ' . $DB->sql_like("{$snap}.payload", ":{$param}") . " THEN '{$status}'";
            $params[$param] = '%' . $DB->sql_like_escape('"status":"' . $status . '"') . '%';
        }
        $stored .= " ELSE 'notracked' END";
        [$quick, $quickparams] = course_stats::status_case_sql(
            course_list::window(),
            $course,
            [database::class, 'generate_param_name']
        );
        return ["CASE WHEN {$snap}.id IS NOT NULL THEN {$stored} ELSE {$quick} END", $params + $quickparams];
    }

    /**
     * The course name, with a link to its report for whoever may read it.
     *
     * @param \stdClass $row {fullname, courseid, ctx...}.
     * @return string
     */
    private function name_cell(\stdClass $row): string {
        global $OUTPUT;
        $record = clone $row;
        \context_helper::preload_from_record($record);
        $record->id = (int) $row->courseid;
        $name = names::course($record);
        if ($this->downloading) {
            return $name;
        }
        $context = \context_course::instance($record->id);
        $url = has_capability('local/datacurso_heatmap:viewreport', $context)
            ? (new \moodle_url('/local/datacurso_heatmap/view.php', ['courseid' => $record->id]))->out(false)
            : null;
        return $OUTPUT->render_from_template('local_datacurso_heatmap/inst_course_name_cell', [
            'name' => $name,
            'reporturl' => $url,
        ]);
    }

    /**
     * The status with its icon.
     *
     * @param \stdClass $row {payload, quickstatus, courseid}.
     * @return string
     */
    private function status_cell(\stdClass $row): string {
        global $OUTPUT;
        $course = $this->course_row($row, (string) $row->quickstatus);
        if ($this->downloading) {
            return $course['statuslabel'];
        }
        return $OUTPUT->render_from_template('local_datacurso_heatmap/inst_status_cell', [
            'status' => $course['status'],
            'icon' => institutional_page::STATUS_ICONS[$course['status']],
            'label' => $course['statuslabel'],
        ]);
    }

    /**
     * One figure of the course, or a dash without figures.
     *
     * @param string $figure 'population', 'reach' or 'cold'.
     * @param \stdClass $row {payload, courseid}.
     * @return string
     */
    private function figure_cell(string $figure, \stdClass $row): string {
        global $OUTPUT;
        $course = $this->course_row($row, null);
        if (!$course['aggregable']) {
            return self::NOFIGURE;
        }
        if ($figure === 'population') {
            return (string) $course['population'];
        }
        if ($figure === 'cold') {
            return (string) $course['coldcount'];
        }
        $text = get_string('inst:percent', 'local_datacurso_heatmap', format_float($course['reachpct'], 1));
        if ($this->downloading) {
            return $text;
        }
        return $OUTPUT->render_from_template('local_datacurso_heatmap/inst_reach_cell', [
            'text' => $text,
            'bucket' => heat_scale::bucket('alcance', $course['reachpct']),
        ]);
    }

    /**
     * The course row of {@see course_list::row()} at the current minimum group size.
     *
     * @param \stdClass $row {payload, courseid}.
     * @param ?string $quickstatus Cheap status, or null when only figures are needed.
     * @return array
     */
    private function course_row(\stdClass $row, ?string $quickstatus): array {
        $record = (object) ['id' => (int) $row->courseid, 'payload' => $row->payload];
        return course_list::row($record, config::min_cohort_size(), $quickstatus);
    }
}
