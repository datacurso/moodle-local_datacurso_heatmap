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

use local_datacurso_heatmap\local\export\story_figure;
use local_datacurso_heatmap\local\heat_scale;

/**
 * How a figure of a story reads: good, normal or worrying. Pure functions with fixed thresholds,
 * the only place every story PDF (course story, tabs, institutional view) takes its reading from,
 * so the same number never reads good in one file and worrying in another.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class verdict {
    /** @var float Participation (active / population, %) from which it reads good. */
    public const PARTICIPATION_GOOD = 80.0;

    /** @var float Participation (%) under which it reads worrying. */
    public const PARTICIPATION_WORRY = 50.0;

    /** @var float Fall of reach between the first and the last section (points) that worries. */
    public const DROP_WORRY = 25.0;

    /** @var float Fall of reach (points) from which the path goes down little by little. */
    public const DROP_SLOW = 10.0;

    /** @var float Change against the previous period (%) that counts as more or less. */
    public const CHANGE_STEP = 10.0;

    /** @var int Days in a row at zero at the end of a chart that make a quiet tail. */
    public const QUIET_DAYS = 3;

    /**
     * Participation: 80 % or more is good, under 50 % is worrying.
     *
     * @param float $pct Students who came in, in percent of the population.
     * @return string Tone.
     */
    public static function participation(float $pct): string {
        if ($pct >= self::PARTICIPATION_GOOD) {
            return story_figure::GOOD;
        }
        return $pct >= self::PARTICIPATION_WORRY ? story_figure::NEUTRAL : story_figure::WORRY;
    }

    /**
     * The fall of reach from the first section to the last: 25 points or more worries, 10 to 24
     * is normal, less (or a rise) is good.
     *
     * @param float $first Reach of the first section, %.
     * @param float $last Reach of the last section, %.
     * @return string Tone.
     */
    public static function drop(float $first, float $last): string {
        $fall = $first - $last;
        if ($fall >= self::DROP_WORRY) {
            return story_figure::WORRY;
        }
        return $fall >= self::DROP_SLOW ? story_figure::NEUTRAL : story_figure::GOOD;
    }

    /**
     * The shape of the path through the sections: 'drop' (falls 25 points or more), 'slow' (10 to
     * 24), 'steady' (less than 10 either way) or 'rise' (grows 10 points or more).
     *
     * @param float $first Reach of the first section, %.
     * @param float $last Reach of the last section, %.
     * @return string
     */
    public static function section_trend(float $first, float $last): string {
        $fall = $first - $last;
        if ($fall >= self::DROP_WORRY) {
            return 'drop';
        }
        if ($fall >= self::DROP_SLOW) {
            return 'slow';
        }
        return -$fall >= self::DROP_SLOW ? 'rise' : 'steady';
    }

    /**
     * Change against the previous period: +10 % or more is good, -10 % or less worries; null
     * (nothing to compare with) is normal.
     *
     * @param float|null $pct Change in percent.
     * @return string Tone.
     */
    public static function change(?float $pct): string {
        if ($pct === null) {
            return story_figure::NEUTRAL;
        }
        if ($pct >= self::CHANGE_STEP) {
            return story_figure::GOOD;
        }
        return $pct <= -self::CHANGE_STEP ? story_figure::WORRY : story_figure::NEUTRAL;
    }

    /**
     * The quiet stretch at the end of a daily chart: at least {@see self::QUIET_DAYS} days in a
     * row at zero, after a day with movement.
     *
     * @param array $days List of {date, count}, oldest first.
     * @return array{start: int, from: string, days: int}|null Index and date of its first day and
     *      its length; null when the chart does not end quiet or never moved.
     */
    public static function quiet_tail(array $days): ?array {
        $days = array_values($days);
        $start = count($days);
        while ($start > 0 && (int) $days[$start - 1]['count'] === 0) {
            $start--;
        }
        $length = count($days) - $start;
        if ($start === 0 || $length < self::QUIET_DAYS) {
            return null;
        }
        return ['start' => $start, 'from' => (string) $days[$start]['date'], 'days' => $length];
    }

    /**
     * A heat level of the map: levels 5-6 are good, 3-4 normal, 1-2 worrying.
     *
     * @param int $level Heat level, 1 to 6.
     * @return string Tone.
     */
    public static function level(int $level): string {
        if ($level >= 5) {
            return story_figure::GOOD;
        }
        return $level >= 3 ? story_figure::NEUTRAL : story_figure::WORRY;
    }

    /**
     * A reach percent, read with the same cuts as the map ({@see heat_scale::bucket()}).
     *
     * @param float $pct Reach, %.
     * @return string Tone.
     */
    public static function reach(float $pct): string {
        return self::level(heat_scale::bucket('alcance', $pct));
    }
}
