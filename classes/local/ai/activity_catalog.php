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

namespace local_datacurso_heatmap\local\ai;

use local_datacurso_heatmap\local\course_map;

/**
 * The activities the course map shows, in course order, each with the name of its section.
 *
 * Built from {@see course_map::build()}, so it lists exactly the cards of the map: activities
 * with a page of their own, hidden ones included (flagged), labels left out.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class activity_catalog {
    /**
     * The activities of a course.
     *
     * @param \stdClass $course Course record.
     * @return array<int, array{cmid: int, name: string, type: string, section: string, visible: bool}>
     *      Keyed by cmid, in course order.
     */
    public static function build(\stdClass $course): array {
        $map = course_map::build($course);
        $sections = self::section_names($map['sections']);
        $activities = [];
        foreach ($map['cms'] as $cmid => $cm) {
            $activities[(int) $cmid] = [
                'cmid' => (int) $cmid,
                'name' => (string) $cm['name'],
                'type' => (string) $cm['modname'],
                'section' => $sections[(int) $cmid] ?? '',
                'visible' => (bool) $cm['visible'],
            ];
        }
        return $activities;
    }

    /**
     * The section name of every activity of a section list, nested sections included.
     *
     * @param array $sections Section nodes from {@see course_map::build()}.
     * @return array<int, string> cmid => section name.
     */
    private static function section_names(array $sections): array {
        $names = [];
        foreach ($sections as $section) {
            $names += self::section_children($section);
        }
        return $names;
    }

    /**
     * The section name of every activity of one section, nested sections included.
     *
     * @param array $section Section node.
     * @return array<int, string> cmid => section name.
     */
    private static function section_children(array $section): array {
        $names = [];
        foreach ($section['children'] as $child) {
            if ($child['type'] === 'section') {
                $names += self::section_children($child);
                continue;
            }
            $names[(int) $child['cmid']] = (string) $section['name'];
        }
        return $names;
    }
}
