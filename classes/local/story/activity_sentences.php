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

namespace local_datacurso_heatmap\local\story;

use local_datacurso_heatmap\local\report;
use local_datacurso_heatmap\local\percent;

/**
 * The sentences about single activities of the course story: the evidence of a star ("13 of 14
 * students opened it (93%) · 6 mins on average · they read down to 85% of the page") and the
 * reason a nudge needs attention.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class activity_sentences {
    /** @var string Language component. */
    private const COMPONENT = 'local_datacurso_heatmap';

    /** @var string Separator between the pieces of evidence. */
    private const SEPARATOR = ' · ';

    /** @var string[] Activity types read by scrolling, the only ones whose reading depth is told. */
    private const READING_TYPES = ['page', 'book', 'resource'];

    /**
     * The star activities: an introduction, then one sentence per star.
     *
     * @param array $story {@see builder::build()}.
     * @return string[]
     */
    public static function stars(array $story): array {
        $intro = get_string('story:stars:intro', self::COMPONENT);
        if (!$story['stars']) {
            return [$intro, get_string('story:stars:nodata', self::COMPONENT)];
        }
        $population = (int) $story['population'];
        $lines = array_map(fn(array $activity): string => self::line($activity, $population), $story['stars']);
        return array_merge([$intro], $lines);
    }

    /**
     * The activities that need a nudge: an introduction, then one sentence per activity with its
     * reason when a finding names it.
     *
     * @param array $story {@see builder::build()}.
     * @return string[]
     */
    public static function nudges(array $story): array {
        $intro = get_string('story:nudges:intro', self::COMPONENT);
        if (!$story['nudges']) {
            return [$intro, get_string('story:nudges:nodata', self::COMPONENT)];
        }
        $population = (int) $story['population'];
        $lines = array_map(fn(array $activity): string => self::nudge_line($activity, $population), $story['nudges']);
        return array_merge([$intro], $lines);
    }

    /**
     * "Name: evidence."
     *
     * @param array $activity Activity.
     * @param int $population Students the figures count.
     * @return string
     */
    private static function line(array $activity, int $population): string {
        $evidence = self::evidence($activity, $population);
        return get_string('story:activity:line', self::COMPONENT, (object) ['name' => $activity['name'], 'evidence' => $evidence]);
    }

    /**
     * "Name: evidence. Reason."
     *
     * @param array $activity Nudge.
     * @param int $population Students the figures count.
     * @return string
     */
    private static function nudge_line(array $activity, int $population): string {
        $line = self::line($activity, $population);
        $reason = self::reason($activity);
        if ($reason === '') {
            return $line;
        }
        return $line . ' ' . $reason;
    }

    /**
     * The evidence of one activity: reach, then average time and reading when measured.
     *
     * @param array $activity Activity.
     * @param int $population Students the figures count.
     * @return string
     */
    public static function evidence(array $activity, int $population): string {
        if ((int) $activity['reachcount'] === 0) {
            return get_string('story:activity:notopened', self::COMPONENT);
        }
        $pieces = [get_string('story:activity:reach', self::COMPONENT, (object) [
            'count' => $activity['reachcount'],
            'population' => $population,
            'pct' => percent::format((float) $activity['reachpct']),
        ])];
        if ($activity['avgtimeseconds'] !== null) {
            $duration = report::format_duration((int) $activity['avgtimeseconds']);
            $pieces[] = get_string('story:activity:time', self::COMPONENT, $duration);
        }
        $type = $activity['type'] ?? '';
        if (self::reads((string) $type) && $activity['scrollpct'] !== null) {
            $pieces[] = get_string('story:activity:scroll', self::COMPONENT, percent::format((float) $activity['scrollpct']));
        }
        return implode(self::SEPARATOR, $pieces);
    }

    /**
     * Whether an activity type is read by scrolling, the only kind whose reading depth is told.
     *
     * @param string $type Module name.
     * @return bool
     */
    public static function reads(string $type): bool {
        return in_array($type, self::READING_TYPES, true);
    }

    /**
     * Why a nudge needs attention, from the finding that names it; '' when none does.
     *
     * @param array $activity Nudge.
     * @return string
     */
    public static function reason(array $activity): string {
        $finding = $activity['finding'] ?? null;
        if ($finding === null) {
            return '';
        }
        return get_string('story:reason:' . $finding, self::COMPONENT);
    }
}
