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

use local_datacurso_heatmap\local\cohorts;
use local_datacurso_heatmap\local\population;
use local_datacurso_heatmap\local\report;
use local_datacurso_heatmap\local\snapshot_pending;
use local_datacurso_heatmap\local\story\active_students;

/**
 * What the AI needs before asking for figures: the resolved period, the groups the user may
 * choose, how many students the report counts (or that they are fewer than the minimum), how many
 * of them had any activity in the period and what percentage that is (the answer to "what share of
 * the group took part"), whether the grade levels can be used and the longest period of each tab.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class overview_tool {
    /**
     * Build the overview answer.
     *
     * @param int $courseid Course id.
     * @param array $filters Unprefixed filters (from, to, groupid).
     * @return array
     */
    public static function run(int $courseid, array $filters): array {
        unset($filters['cohort'], $filters['metric']);
        $request = course_request::open($courseid, 'map', $filters);
        $response = $request->response();
        $levels = self::no_levels();
        $participation = self::no_participation();
        if (!$request->noaccess()) {
            $trackable = population::trackable_userids($courseid, $request->groupid());
            $response->set_population(count($trackable), false);
            if (!$response->mark_empty_population()) {
                $levels = self::levels($request);
                $participation = self::participation($request, count($trackable));
            }
        }
        return [
            'meta' => $response->export(),
            'studentscounted' => $response->suppressed() ? 0 : $participation['students'],
            'activestudents' => $participation['active'],
            'activepercent' => $participation['percent'],
            'groups' => self::groups($request),
            'separategroups' => (bool) $request->tab()['group']['restricted'],
            'levels' => $levels,
            'maxdays' => [
                'map' => report::MAX_STANDARD_RANGE_DAYS,
                'findings' => report::MAX_STANDARD_RANGE_DAYS,
                'compare' => report::MAX_COMPARE_RANGE_DAYS,
                'calendar' => report::MAX_CALENDAR_RANGE_DAYS,
            ],
        ];
    }

    /**
     * Students the report counts, those with any activity in the period and their percentage.
     *
     * The count is the one of the course story ("active students: 11 of 14") and the percentage is
     * rounded as the report rounds its shares. Nothing is given for a population under the minimum
     * group size.
     *
     * @param course_request $request Request.
     * @param int $students Students the report counts.
     * @return array{students: int, active: ?int, percent: ?int}
     */
    private static function participation(course_request $request, int $students): array {
        $dates = $request->tab()['dates'];
        $active = active_students::count($request->course(), (int) $dates['start'], (int) $dates['end'], $request->groupid());
        if ($active === null || $students === 0) {
            return self::no_participation();
        }
        return [
            'students' => $students,
            'active' => $active,
            'percent' => (int) round(report::reach_share($active, $students)),
        ];
    }

    /**
     * Participation when nothing may be told: no students, no access or fewer than the minimum group size.
     *
     * @return array{students: int, active: ?int, percent: ?int}
     */
    private static function no_participation(): array {
        return ['students' => 0, 'active' => null, 'percent' => null];
    }

    /**
     * The groups the user may choose (all of them, or only theirs with separate groups).
     *
     * @param course_request $request Request.
     * @return array[] {id, name}.
     */
    private static function groups(course_request $request): array {
        $groups = $request->tab()['group']['groups'];
        $rows = [];
        foreach ($groups as $group) {
            $name = format_string($group->name, true, ['escape' => false]);
            $rows[] = ['id' => (int) $group->id, 'name' => $name];
        }
        return $rows;
    }

    /**
     * Whether each grade level can be used: available only when the course has a total and the
     * level reaches the minimum group size. Never how many students it has.
     *
     * @param course_request $request Request.
     * @return array
     */
    private static function levels(course_request $request): array {
        if ($request->response()->suppressed()) {
            return self::no_levels();
        }
        try {
            $meta = cohorts::meta((int) $request->course()->id, $request->groupid());
        } catch (snapshot_pending $exception) {
            $request->response()->mark_pending();
            return self::no_levels();
        }
        return [
            'gradebook' => (bool) $meta['available'],
            'high' => $meta['available'] && !$meta['high']['suppressed'] && $meta['high']['count'] > 0,
            'risk' => $meta['available'] && !$meta['risk']['suppressed'] && $meta['risk']['count'] > 0,
        ];
    }

    /**
     * Levels when nothing is known.
     *
     * @return array
     */
    private static function no_levels(): array {
        return ['gradebook' => false, 'high' => false, 'risk' => false];
    }
}
