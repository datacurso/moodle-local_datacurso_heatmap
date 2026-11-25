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

namespace local_datacurso_heatmap\local\export;

/**
 * Builds the story of each course tab for its PDF from the context the tab already computed for
 * its table: no database query, no current user, no clock, no student names.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class tab_story {
    /** @var int Sentences listed one by one in "Point by point" before "and N more". */
    public const MAX_DETAILS = 12;

    /** @var string Component. */
    public const COMPONENT = 'local_datacurso_heatmap';

    /**
     * Course map tab.
     *
     * @param array $ctx {@see \local_datacurso_heatmap\output\report_page::map_context()} result.
     * @return story
     */
    public static function map(array $ctx): story {
        return map_story::build($ctx);
    }

    /**
     * Activity by hour tab.
     *
     * @param array $ctx {@see \local_datacurso_heatmap\output\report_page::calendar_context()} result.
     * @param ?array $rawgrid {@see \local_datacurso_heatmap\local\calendar::build()} result, or null.
     * @param ?array $rawtrend {@see \local_datacurso_heatmap\local\calendar::daily_trend()} result, or null.
     * @param bool $noaccess Whether the viewer may see no group data at all.
     * @return story
     */
    public static function calendar(array $ctx, ?array $rawgrid, ?array $rawtrend, bool $noaccess): story {
        return calendar_story::build($ctx, $rawgrid, $rawtrend, $noaccess);
    }

    /**
     * Before / after tab.
     *
     * @param ?array $ctx {@see \local_datacurso_heatmap\output\report_page::compare_context()} result,
     *      or null when not computed.
     * @param bool $noaccess Whether the viewer may see no group data at all.
     * @return story
     */
    public static function compare(?array $ctx, bool $noaccess): story {
        return compare_story::build($ctx, $noaccess);
    }

    /**
     * Findings tab.
     *
     * @param array $ctx {@see \local_datacurso_heatmap\output\report_page::findings_context()} result.
     * @param bool $noaccess Whether the viewer may see no group data at all.
     * @return story
     */
    public static function findings(array $ctx, bool $noaccess): story {
        return findings_story::build($ctx, $noaccess);
    }

    /**
     * The tab's name, the story heading.
     *
     * @param string $tab Tab key.
     * @return string
     */
    public static function heading(string $tab): string {
        return get_string('tab:' . $tab, self::COMPONENT);
    }

    /**
     * Keep the first {@see self::MAX_DETAILS} sentences and count the rest in one more sentence.
     *
     * @param story_point[] $points Point-by-point sentences.
     * @return story_point[]
     */
    public static function cap(array $points): array {
        $rest = count($points) - self::MAX_DETAILS;
        if ($rest <= 0) {
            return $points;
        }
        $kept = array_slice($points, 0, self::MAX_DETAILS);
        $kept[] = new story_point(get_string('export:story:more', self::COMPONENT, $rest));
        return $kept;
    }
}
