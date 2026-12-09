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
 * The change of a period of the report against another one, activity by activity.
 *
 * "Points" are the difference of two reach percentages, each over its own period's students. A
 * change of less than {@see self::MIN_POINTS} points reads as "no change". The change is only
 * given when both periods meet the minimum group size and have data: a period hidden for privacy
 * (see {@see report::matrix()}) gives no figures at all, never an approximate one.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class period_change {
    /** @var float Smallest change, in points, that is read as a change. */
    public const MIN_POINTS = 3.0;

    /** @var float Change, in points, from which a rise or a fall is a big one. */
    public const BIG_POINTS = 10.0;

    /** @var string Reach went up by {@see self::MIN_POINTS} or more. */
    public const UP = 'up';

    /** @var string Reach went down by {@see self::MIN_POINTS} or more. */
    public const DOWN = 'down';

    /** @var string Reach changed by less than {@see self::MIN_POINTS}. */
    public const SAME = 'same';

    /** @var string The activity has no figures in the earlier period. */
    public const NEW = 'new';

    /** @var string Both periods can be compared. */
    public const STATE_OK = 'ok';

    /** @var string A period is under the minimum group size. */
    public const STATE_NOTENOUGH = 'notenough';

    /** @var string A period has students but no activity figures. */
    public const STATE_NODATA = 'nodata';

    /**
     * Whether the two periods of a {@see report::compare()} result can be compared.
     *
     * @param array $compared Result of {@see report::compare()}.
     * @return string One of the STATE_* constants.
     */
    public static function state(array $compared): string {
        foreach (['before', 'after'] as $side) {
            if (!empty($compared[$side]['suppressed'])) {
                return self::STATE_NOTENOUGH;
            }
        }
        foreach (['before', 'after'] as $side) {
            if ((int) ($compared[$side]['population'] ?? 0) <= 0 || empty($compared[$side]['metrics'])) {
                return self::STATE_NODATA;
            }
        }
        return self::STATE_OK;
    }

    /**
     * The change of one activity.
     *
     * @param array $row One `rows[cmid]` entry of {@see report::compare()} (`before` / `after`, each
     *      an activity figures row or null).
     * @param int $beforepopulation Students of the earlier period.
     * @param int $afterpopulation Students of the later period.
     * @return array{status: string, points: int, delta: float, big: bool}
     */
    public static function activity(array $row, int $beforepopulation, int $afterpopulation): array {
        if (($row['before'] ?? null) === null) {
            return ['status' => self::NEW, 'points' => 0, 'delta' => 0.0, 'big' => false];
        }
        $delta = round(
            report::reach_share((int) ($row['after']['reach'] ?? 0), $afterpopulation)
                - report::reach_share((int) $row['before']['reach'], $beforepopulation),
            1
        );
        $status = self::SAME;
        if ($delta >= self::MIN_POINTS) {
            $status = self::UP;
        } else if ($delta <= -self::MIN_POINTS) {
            $status = self::DOWN;
        }
        return [
            'status' => $status,
            'points' => (int) round(abs($delta)),
            'delta' => $delta,
            'big' => abs($delta) >= self::BIG_POINTS,
        ];
    }

    /**
     * The change of every activity of a comparison, none unless the periods can be compared.
     *
     * @param array $compared Result of {@see report::compare()}.
     * @return array[] {@see self::activity()} by course module id.
     */
    public static function activities(array $compared): array {
        if (self::state($compared) !== self::STATE_OK) {
            return [];
        }
        $changes = [];
        foreach ($compared['rows'] as $cmid => $row) {
            $changes[$cmid] = self::activity(
                $row,
                (int) $compared['before']['population'],
                (int) $compared['after']['population']
            );
        }
        return $changes;
    }

    /**
     * The figures one summary card shows for a period.
     *
     * @param array $side One side of {@see report::compare()} (or a {@see report::matrix()} result).
     * @param int[] $cmids The course's activities that can be visited.
     * @return array{avgreach: ?int, students: int, notvisited: int} The average reach over the
     *      activities with figures (null without any), the students counted and the activities
     *      nobody visited, those without figures included.
     */
    public static function figures(array $side, array $cmids): array {
        $population = (int) ($side['population'] ?? 0);
        $sum = 0;
        $count = 0;
        $notvisited = 0;
        foreach ($cmids as $cmid) {
            $row = $side['metrics'][$cmid] ?? null;
            $reach = (int) ($row['reach'] ?? 0);
            if ($row !== null) {
                $sum += (int) round(report::reach_share($reach, $population));
                $count++;
            }
            if ($reach <= 0) {
                $notvisited++;
            }
        }
        return [
            'avgreach' => $count ? (int) round($sum / $count) : null,
            'students' => $population,
            'notvisited' => $notvisited,
        ];
    }

    /**
     * The activity that rose most and the one that fell most, only counting changes of
     * {@see self::MIN_POINTS} points or more (the lowest course module id wins a tie).
     *
     * @param array[] $changes {@see self::activities()}.
     * @return array{riser: ?int, faller: ?int} Course module ids.
     */
    public static function movers(array $changes): array {
        $riser = null;
        $faller = null;
        ksort($changes);
        foreach ($changes as $cmid => $change) {
            if ($change['status'] === self::UP && ($riser === null || $change['delta'] > $changes[$riser]['delta'])) {
                $riser = $cmid;
            }
            if ($change['status'] === self::DOWN && ($faller === null || $change['delta'] < $changes[$faller]['delta'])) {
                $faller = $cmid;
            }
        }
        return ['riser' => $riser, 'faller' => $faller];
    }
}
