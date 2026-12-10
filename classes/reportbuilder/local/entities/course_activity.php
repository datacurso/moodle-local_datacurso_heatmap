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
use local_datacurso_heatmap\local\activity_rows;
use local_datacurso_heatmap\local\duration;
use local_datacurso_heatmap\local\percent;

/**
 * One activity of the course map's table: its section and type, how many students reached it, the
 * views, the average time per student and how far they read.
 *
 * The figures come from {@see activity_rows}' temporary table, already at the report's minimum
 * group size, so every column sorts. A time or reading nobody measured is empty in the table and
 * reads "No data" here, never "0 min". While the table is downloaded the cells are plain text.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class course_activity extends base {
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
        return [activity_rows::TABLE];
    }

    /**
     * The default title for this entity.
     *
     * @return lang_string
     */
    protected function get_default_entity_title(): lang_string {
        return new lang_string('activities:heading', self::COMPONENT);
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
        $t = $this->get_table_alias(activity_rows::TABLE);
        $make = fn(string $name, string $title, int $type = column::TYPE_TEXT): column => (new column(
            $name,
            new lang_string($title, self::COMPONENT),
            $this->get_entity_name()
        ))->set_type($type)->set_is_sortable(true);
        $nodata = static fn(): string => get_string('nodata', self::COMPONENT);

        // The section sorts by the place of the activity in the course, so the table opens in course order.
        $section = $make('section', 'compare:column:section')
            ->add_field("{$t}.sectionname")
            ->add_field("{$t}.position")
            ->set_is_sortable(true, ["{$t}.position"])
            ->add_callback(fn($value): string => $this->downloading ? (string) $value : s((string) $value));
        $activity = $make('activity', 'compare:column:activity')
            ->add_field("{$t}.name")
            ->add_field("{$t}.cmid")
            ->set_is_sortable(true, ["{$t}.name", "{$t}.cmid"])
            ->add_callback(fn($value, \stdClass $row): string => $this->activity_cell($row));
        $type = $make('type', 'activities:column:type')
            ->add_field("{$t}.typename")
            ->add_callback(static fn($value): string => (string) $value);
        $reached = $make('reached', 'activities:column:reached', column::TYPE_INTEGER)
            ->add_field("{$t}.reached")
            ->add_callback(static fn($value): string => (string) (int) $value);
        $reachpct = $make('reachpct', 'activities:column:reachpct', column::TYPE_INTEGER)
            ->add_field("{$t}.reachpct")
            ->add_callback(static fn($value): string => percent::format((float) $value));
        $views = $make('views', 'activities:column:views', column::TYPE_INTEGER)
            ->add_field("{$t}.views")
            ->add_callback(static fn($value): string => (string) (int) $value);
        $avgtime = $make('avgtime', 'activities:column:avgtime', column::TYPE_INTEGER)
            ->add_field("{$t}.avgseconds")
            ->add_callback(static fn($value): string => $value === null ? $nodata() : duration::short((int) $value));
        $reading = $make('reading', 'activities:column:reading', column::TYPE_INTEGER)
            ->add_field("{$t}.scroll")
            ->add_callback(static fn($value): string => $value === null ? $nodata() : percent::format((float) $value));
        return [$section, $activity, $type, $reached, $reachpct, $views, $avgtime, $reading];
    }

    /**
     * The filters: section, activity name and type.
     *
     * @return filter[]
     */
    private function get_all_filters(): array {
        $t = $this->get_table_alias(activity_rows::TABLE);
        return [
            new filter(
                text::class,
                'section',
                new lang_string('compare:column:section', self::COMPONENT),
                $this->get_entity_name(),
                "{$t}.sectionname"
            ),
            new filter(
                text::class,
                'activity',
                new lang_string('compare:column:activity', self::COMPONENT),
                $this->get_entity_name(),
                "{$t}.name"
            ),
            new filter(
                text::class,
                'type',
                new lang_string('activities:column:type', self::COMPONENT),
                $this->get_entity_name(),
                "{$t}.typename"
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
}
