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
use core_reportbuilder\local\filters\text;
use core_reportbuilder\local\report\column;
use core_reportbuilder\local\report\filter;
use lang_string;
use local_datacurso_heatmap\local\heat_scale;
use local_datacurso_heatmap\local\names;

/**
 * A direct subcategory of the institutional view, with the figures of its permitted subtree.
 *
 * SQL cannot add up a subtree of JSON rollups, so the figures come from a map the report reads
 * once ({@see self::set_kpis()}): no query per row. Only the name can be sorted (R8).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class inst_category extends base {
    /** @var string Shown in a figure cell without figures. */
    private const NOFIGURE = '—';

    /** @var array<int, array> Subcategory id => {@see \local_datacurso_heatmap\local\institutional\rollup::kpis()}. */
    private array $kpis = [];

    /** @var bool Whether the table is being downloaded (cells as plain text). */
    private bool $downloading = false;

    /**
     * Database tables that this entity uses.
     *
     * @return string[]
     */
    protected function get_default_tables(): array {
        return ['course_categories'];
    }

    /**
     * The default title for this entity.
     *
     * @return lang_string
     */
    protected function get_default_entity_title(): lang_string {
        return new lang_string('inst:entity:category', 'local_datacurso_heatmap');
    }

    /**
     * The figures of each subcategory.
     *
     * @param array $kpis Subcategory id => KPIs of its permitted subtree.
     *      Shape: array<int, array>.
     * @return self
     */
    public function set_kpis(array $kpis): self {
        $this->kpis = $kpis;
        return $this;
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
     * Initialise the entity.
     *
     * @return base
     */
    public function initialise(): base {
        $category = $this->get_table_alias('course_categories');
        $title = new lang_string('inst:col:name', 'local_datacurso_heatmap');
        $this->add_column((new column('name', $title, $this->get_entity_name()))
            ->set_type(column::TYPE_TEXT)
            ->add_field("{$category}.name")
            ->add_field("{$category}.id", 'categoryid')
            ->set_is_sortable(true, ["{$category}.name"])
            ->add_callback(fn($value, \stdClass $row): string => $this->name_cell($row)));

        foreach (['participation', 'reach', 'noactivity', 'cold'] as $figure) {
            $this->add_column((new column(
                $figure,
                new lang_string('inst:col:' . $figure, 'local_datacurso_heatmap'),
                $this->get_entity_name()
            ))
                ->set_type(column::TYPE_TEXT)
                ->add_field("{$category}.id", 'categoryid')
                ->set_is_sortable(false)
                ->add_callback(fn($value, \stdClass $row): string => $this->figure_cell($figure, (int) $row->categoryid)));
        }

        $this->add_filter(new filter(
            text::class,
            'name',
            new lang_string('inst:col:name', 'local_datacurso_heatmap'),
            $this->get_entity_name(),
            "{$category}.name"
        ));
        return $this;
    }

    /**
     * The subcategory name, linked to its own institutional view.
     *
     * @param \stdClass $row {name, categoryid}.
     * @return string
     */
    private function name_cell(\stdClass $row): string {
        $id = (int) $row->categoryid;
        $name = names::plain((string) $row->name, \context_coursecat::instance($id));
        if ($this->downloading) {
            return $name;
        }
        $url = new \moodle_url('/local/datacurso_heatmap/institutional.php', ['categoryid' => $id]);
        return \html_writer::link($url, s($name), ['data-region' => 'institutional-child', 'data-categoryid' => $id]);
    }

    /**
     * One figure of the subcategory: "Too little data" for its participation under the minimum
     * group size, a dash for the others.
     *
     * @param string $figure 'participation', 'reach', 'noactivity' or 'cold'.
     * @param int $id Subcategory id.
     * @return string
     */
    private function figure_cell(string $figure, int $id): string {
        global $OUTPUT;
        $kpis = $this->kpis[$id] ?? null;
        if ($kpis === null || $kpis['fewdata']) {
            return $figure === 'participation' ? get_string('inst:fewdata', 'local_datacurso_heatmap') : self::NOFIGURE;
        }
        $percent = fn(float $value): string => get_string('inst:percent', 'local_datacurso_heatmap', format_float($value, 1));
        switch ($figure) {
            case 'participation':
                return $percent((float) $kpis['participation']);
            case 'noactivity':
                return (string) $kpis['noactivity'];
            case 'cold':
                return (string) $kpis['cold'];
        }
        $text = $percent((float) $kpis['meanreach']);
        if ($this->downloading) {
            return $text;
        }
        return $OUTPUT->render_from_template('local_datacurso_heatmap/inst_reach_cell', [
            'text' => $text,
            'bucket' => heat_scale::bucket('alcance', (float) $kpis['meanreach']),
        ]);
    }
}
