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
 * Plain-text names for courses, categories, activities, sections and groups.
 *
 * Every name this plugin hands to a template, a JSON island, a download or a plain-text message
 * is filtered but NOT HTML-escaped: the one place that renders it escapes it exactly once
 * (Mustache `{{name}}`, `textContent`, `s()`), and the places that never render HTML (xlsx, PDF
 * cells, plain-text messages) get the real characters. Escaping here as well produced
 * "I+D &amp;amp; Calidad".
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class names {
    /**
     * Filter a stored name for display without HTML-escaping it.
     *
     * @param string $text Stored name.
     * @param \context $context Context the name belongs to.
     * @return string Plain-text name.
     */
    public static function plain(string $text, \context $context): string {
        return format_string($text, true, ['context' => $context, 'escape' => false]);
    }

    /**
     * Plain-text name of a course.
     *
     * @param \stdClass $course Course record with id and fullname.
     * @return string
     */
    public static function course(\stdClass $course): string {
        return self::plain((string) $course->fullname, \context_course::instance((int) $course->id));
    }

    /**
     * Plain-text name of a course module.
     *
     * @param \cm_info $cm Course module.
     * @return string
     */
    public static function cm(\cm_info $cm): string {
        return $cm->get_formatted_name(['escape' => false]);
    }

    /**
     * Plain-text name of a course section: its own name when set, otherwise the format default.
     *
     * The default name comes from the course format's language strings, which carry no
     * user-entered text to escape.
     *
     * @param \stdClass $course Course record.
     * @param \section_info $section Section.
     * @return string
     */
    public static function section(\stdClass $course, \section_info $section): string {
        $name = (string) ($section->name ?? '');
        if ($name !== '') {
            return self::plain($name, \context_course::instance((int) $course->id));
        }
        return get_section_name($course, $section);
    }
}
