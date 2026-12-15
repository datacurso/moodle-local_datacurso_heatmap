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
use local_datacurso_heatmap\local\compare_rows;
use local_datacurso_heatmap\local\duration;
use local_datacurso_heatmap\local\percent;

/**
 * One activity of the Before / after table: the two periods in their own columns (reach, views,
 * average time per student), the change in points and what it means.
 *
 * The figures come from {@see compare_rows}' temporary table, already at the report's minimum
 * group size, so every column sorts. A time nobody measured, and every figure of a period without
 * data, is empty in the table and reads "No data" here, never "0 min" or "0%". While the table is
 * downloaded the cells are plain text.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class compare_row extends base {
    /** @var string Component. */
    private const COMPONENT = 'local_datacurso_heatmap';

    /** @var bool Whether the table is being downloaded (cells as plain text). */
    private bool $downloading = false;

    /**
     * Database tables that this entity uses.
     *
     * @return string[]
     */
    protected function get_default_tables(): array {
        return [compare_rows::TABLE];
    }

    /**
     * The default title for this entity.
     *
     * @return lang_string
     */
    protected function get_default_entity_title(): lang_string {
        return new lang_string('compare:heading', self::COMPONENT);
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
        foreach ($this->get_all_columns() as $column) {
            $this->add_column($column);
        }
        foreach ($this->get_all_filters() as $filter) {
            $this->add_filter($filter);
        }
        return $this;
    }

    /**
     * The columns, in the order the table shows them.
     *
     * @return column[]
     */
    private function get_all_columns(): array {
        $t = $this->get_table_alias(compare_rows::TABLE);
        $make = fn(string $name, string $title, int $type = column::TYPE_TEXT): column => (new column(
            $name,
            new lang_string($title, self::COMPONENT),
            $this->get_entity_name()
        ))->set_type($type)->set_is_sortable(true);

        $activity = $make('activity', 'compare:column:activity')
            ->add_field("{$t}.name")
            ->add_field("{$t}.cmid")
            ->set_is_sortable(true, ["{$t}.name", "{$t}.cmid"])
            ->add_callback(fn($value, \stdClass $row): string => $this->activity_cell($row));
        $section = $make('section', 'compare:column:section')
            ->add_field("{$t}.sectionname")
            ->add_callback(fn($value): string => $this->downloading ? (string) $value : s((string) $value));
        $columns = [$activity, $section];
        foreach (['reachbefore' => 'compare:column:reachbefore', 'reachafter' => 'compare:column:reachafter'] as $name => $title) {
            $columns[] = $make($name, $title, column::TYPE_INTEGER)
                ->add_field("{$t}.{$name}")
                ->add_callback(static fn($value): string => $value === null
                    ? get_string('nodata', self::COMPONENT) : percent::format((float) $value));
        }
        $columns[] = $make('change', 'change:column:change', column::TYPE_FLOAT)
            ->add_field("{$t}.deltareachpp")
            ->add_field("{$t}.changetext")
            ->add_field("{$t}.changestatus")
            // The tie-break must be a field of the column: Moodle 5.1 sorts the wrapped query by the column aliases.
            ->add_field("{$t}.cmid")
            ->set_is_sortable(true, ["{$t}.deltareachpp", "{$t}.cmid"])
            ->add_callback(fn($value, \stdClass $row): string => $this->change_cell($row));
        foreach (['viewsbefore' => 'compare:column:viewsbefore', 'viewsafter' => 'compare:column:viewsafter'] as $name => $title) {
            $columns[] = $make($name, $title, column::TYPE_INTEGER)
                ->add_field("{$t}.{$name}")
                ->add_callback(static fn($value): string => $value === null
                    ? get_string('nodata', self::COMPONENT) : (string) (int) $value);
        }
        foreach (['timebefore' => 'compare:column:timebefore', 'timeafter' => 'compare:column:timeafter'] as $name => $title) {
            $columns[] = $make($name, $title, column::TYPE_INTEGER)
                ->add_field("{$t}.{$name}")
                ->add_callback(static fn($value): string => $value === null
                    ? get_string('nodata', self::COMPONENT) : duration::short((int) $value));
        }
        $columns[] = $make('meaning', 'change:column:meaning')
            ->add_field("{$t}.changemeaning")
            ->add_callback(static fn($value): string => (string) $value);
        return $columns;
    }

    /**
     * The filters: activity name and section.
     *
     * @return filter[]
     */
    private function get_all_filters(): array {
        $t = $this->get_table_alias(compare_rows::TABLE);
        return [
            new filter(
                text::class,
                'activity',
                new lang_string('compare:column:activity', self::COMPONENT),
                $this->get_entity_name(),
                "{$t}.name"
            ),
            new filter(
                text::class,
                'section',
                new lang_string('compare:column:section', self::COMPONENT),
                $this->get_entity_name(),
                "{$t}.sectionname"
            ),
        ];
    }

    /**
     * The activity name: a button that opens its detail panel, or the plain name in a download.
     *
     * @param \stdClass $row {name, cmid}.
     * @return string
     */
    private function activity_cell(\stdClass $row): string {
        if ($this->downloading) {
            return (string) $row->name;
        }
        return \html_writer::tag('button', s($row->name), [
            'type' => 'button',
            'class' => 'btn btn-link p-0 local-datacurso-heatmap-compare-open',
            'data-action' => 'compare-open-activity',
            'data-cmid' => (int) $row->cmid,
        ]);
    }

    /**
     * The change in points in words, green for a gain and red for a drop.
     *
     * @param \stdClass $row {changetext, changestatus}.
     * @return string
     */
    private function change_cell(\stdClass $row): string {
        if ($this->downloading) {
            return (string) $row->changetext;
        }
        $class = match ($row->changestatus) {
            'up' => 'text-success',
            'down' => 'text-danger',
            default => '',
        };
        return \html_writer::span(s($row->changetext), $class);
    }
}
