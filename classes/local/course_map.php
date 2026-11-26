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

namespace local_datacurso_heatmap\local;

/**
 * Builds the report's own, format-agnostic course map: a tree of sections and course modules
 * derived purely from {@see get_fast_modinfo()}, never from the course format's own HTML
 * renderer. This class only produces STRUCTURE (which cms exist, how they nest, whether they are
 * hidden/restricted) — heat metrics are attached separately by the report/matrix layer, so
 * every `cms` entry below carries a `metrics` key that is always `null` here.
 *
 * Two output modes:
 * - `sections`: `format_topics`, `format_weeks`, `format_tiles`, `format_onetopic` and any format
 *   with native delegated subsections ({@see \core_course\section_info::is_delegated()},
 *   `mod_subsection`) all resolve to the same shape — a flat or nested list of sections, because
 *   {@see \core_course\course_modinfo::get_listed_section_info_all()} already strips delegated
 *   sections out of the top level regardless of which course format owns them. A course
 *   format's own tabs/tiles/blocks are a rendering choice made later by the report's own
 *   templates over this same data, not something this class needs to know about.
 * - `single`: `format_singleactivity` and `format_social` have no meaningful section list for a
 *   teacher-facing heat report — every trackable cm in the course is flattened into `cms`
 *   with no section nesting, and `singlecmid` points at the first one found.
 *
 * Items without a page of their own (labels and the like, {@see \core_course\cm_info::has_view()}
 * false) are left out entirely: the plugin can never record a visit to them.
 *
 * A course module that itself delegates a section (currently only `mod_subsection`) never
 * appears as a `cms` entry: it has no view page of its own to hold heat data for
 * ({@see \core_course\cm_info::has_view()} is false), so it is replaced in the tree by a nested
 * `section` child built from {@see \core_course\cm_info::get_delegated_section_info()}.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class course_map {
    /** @var string[] Course formats with no meaningful section list for this report. */
    private const SINGLE_MODE_FORMATS = ['singleactivity', 'social'];

    /**
     * Build the course map for the given course.
     *
     * @param \stdClass $course Course record (must have at least id and format).
     * @return array{mode: string, sections: array, cms: array, singlecmid: ?int}
     */
    public static function build(\stdClass $course): array {
        $modinfo = get_fast_modinfo($course);
        $cms = [];

        if (in_array($course->format, self::SINGLE_MODE_FORMATS, true)) {
            $singlecmid = null;
            foreach ($modinfo->get_listed_section_info_all() as $section) {
                foreach ($section->get_sequence_cm_infos() as $cm) {
                    if ($cm->deletioninprogress || $cm->get_delegated_section_info() !== null || !$cm->has_view()) {
                        continue;
                    }
                    self::add_cm($cms, $cm);
                    if ($singlecmid === null) {
                        $singlecmid = (int) $cm->id;
                    }
                }
            }
            return [
                'mode' => 'single',
                'sections' => [],
                'cms' => $cms,
                'singlecmid' => $singlecmid,
            ];
        }

        $sections = [];
        $listed = $modinfo->get_listed_section_info_all();
        ksort($listed);
        foreach ($listed as $section) {
            $sections[] = self::build_section_node($course, $section, $cms);
        }
        return [
            'mode' => 'sections',
            'sections' => $sections,
            'cms' => $cms,
            'singlecmid' => null,
        ];
    }

    /**
     * Build one section node, recursing into any delegated (nested) subsections in place.
     *
     * @param \stdClass $course Course record.
     * @param \core_course\section_info $section Section to render.
     * @param array $cms Accumulator for the flat cms map, passed by reference.
     * @return array Section node: id, num, name, visible, children.
     */
    private static function build_section_node(\stdClass $course, $section, array &$cms): array {
        $children = [];
        foreach ($section->get_sequence_cm_infos() as $cm) {
            if ($cm->deletioninprogress) {
                continue;
            }
            $delegated = $cm->get_delegated_section_info();
            if ($delegated !== null) {
                $children[] = ['type' => 'section'] + self::build_section_node($course, $delegated, $cms);
                continue;
            }
            // Labels and other items without a page of their own never hold visits: not a card.
            if (!$cm->has_view()) {
                continue;
            }
            self::add_cm($cms, $cm);
            $children[] = ['type' => 'cm', 'cmid' => (int) $cm->id];
        }
        return [
            'id' => (int) $section->id,
            'num' => (int) $section->sectionnum,
            'name' => names::section($course, $section),
            'visible' => (bool) $section->visible,
            'children' => $children,
        ];
    }

    /**
     * Add one course module to the flat cms map, if not already present.
     *
     * `visible` reflects the plain hide/show toggle ({@see \core_course\cm_info::$visible}), not
     * the current viewer's own access: a teacher viewing the map must still see a marker for an
     * activity that is hidden or restricted from students, even though
     * `cm_info::$uservisible` would already be true for them personally.
     *
     * `sectionname` and `url` feed the detail panel's line under the title: the section the
     * activity sits in (a delegated subsection's own name for an activity inside one) and the
     * activity's own page, null when it has none.
     *
     * @param array $cms Accumulator, passed by reference.
     * @param \core_course\cm_info $cm Course module.
     * @return void
     */
    private static function add_cm(array &$cms, $cm): void {
        if (isset($cms[$cm->id])) {
            return;
        }
        $url = $cm->url;
        $cms[$cm->id] = [
            'name' => names::cm($cm),
            'sectionname' => names::section($cm->get_course(), $cm->get_section_info()),
            'url' => $url ? $url->out(false) : null,
            'modname' => $cm->modname,
            'iconurl' => (string) $cm->get_icon_url(),
            'visible' => (bool) $cm->visible,
            'restricted' => $cm->availableinfo !== '',
            'trackable' => $cm->has_view(),
            'metrics' => null,
        ];
    }
}
