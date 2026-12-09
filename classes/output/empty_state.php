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

namespace local_datacurso_heatmap\output;

use local_datacurso_heatmap\local\config;
use local_datacurso_heatmap\local\empty_state as cause;

/**
 * The welcome a tab shows when it has no data yet, in place of a loose sentence.
 *
 * One component for the four tabs of the course report and the institutional view
 * (templates/empty_state.mustache): an example drawing of the tab, a headline, and three numbered
 * points, what the tab will show, why it is empty now and what to do meanwhile. The first point and the
 * headline belong to the tab; the other two to the cause ({@see cause}), which the page detects.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class empty_state implements \renderable, \templatable {
    /** @var string[] The tabs this component is shown in. */
    public const TABS = ['map', 'calendar', 'compare', 'findings', 'institutional'];

    /** @var string Component of every string. */
    private const COMPONENT = 'local_datacurso_heatmap';

    /** @var string Tab. */
    private string $tab;

    /** @var string Cause, one of {@see cause::CAUSES}. */
    private string $cause;

    /**
     * Constructor.
     *
     * @param string $tab One of {@see self::TABS}.
     * @param string $cause One of {@see cause::CAUSES}.
     * @throws \coding_exception For an unknown tab or cause.
     */
    public function __construct(string $tab, string $cause) {
        if (!in_array($tab, self::TABS, true) || !in_array($cause, cause::CAUSES, true)) {
            throw new \coding_exception("Unknown empty state: $tab / $cause");
        }
        $this->tab = $tab;
        $this->cause = $cause;
    }

    /**
     * The template context of a tab, or null when the tab has no cause (it has data).
     *
     * @param string $tab One of {@see self::TABS}.
     * @param ?string $cause One of {@see cause::CAUSES}, or null.
     * @return ?array Context of templates/empty_state.mustache, or null.
     */
    public static function context(string $tab, ?string $cause): ?array {
        if ($cause === null) {
            return null;
        }
        global $PAGE;
        return (new self($tab, $cause))->export_for_template($PAGE->get_renderer(self::COMPONENT));
    }

    /**
     * Export the context for templates/empty_state.mustache.
     *
     * @param \renderer_base $output Renderer (unused, kept for the {@see \templatable} contract).
     * @return array Template context.
     * @SuppressWarnings("PHPMD.UnusedFormalParameter") // phpcs:ignore moodle.Commenting.ValidTags.Invalid -- signature imposed by \templatable::export_for_template().
     */
    public function export_for_template(\renderer_base $output): array {
        $minsize = config::min_cohort_size();
        // The institutional view counts a whole category, so its why and what to do speak of its courses.
        $scope = $this->tab === 'institutional' ? 'inst:' : '';
        $text = fn(string $key): string => get_string($key, self::COMPONENT, $minsize);
        $points = [
            ['title' => $text('empty:point:see'), 'text' => $text('empty:' . $this->tab . ':see')],
            ['title' => $text('empty:point:why'), 'text' => $text('empty:' . $scope . 'why:' . $this->cause)],
            ['title' => $text('empty:point:todo'), 'text' => $text('empty:' . $scope . 'todo:' . $this->cause)],
        ];
        foreach ($points as $index => $point) {
            $points[$index] = ['number' => $index + 1] + $point;
        }
        $context = [
            'tab' => $this->tab,
            'cause' => $this->cause,
            'headline' => $text('empty:' . $this->tab . ':headline'),
            'examplelabel' => $text('empty:example'),
            'points' => $points,
        ];
        foreach (self::TABS as $tab) {
            $context['is' . $tab] = $tab === $this->tab;
        }
        return $context;
    }
}
