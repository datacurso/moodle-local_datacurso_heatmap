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

use local_datacurso_heatmap\local\calendar;
use local_datacurso_heatmap\local\config;
use local_datacurso_heatmap\local\findings;
use local_datacurso_heatmap\local\names;
use local_datacurso_heatmap\local\population;
use local_datacurso_heatmap\local\report;
use local_datacurso_heatmap\local\snapshot_pending;
use local_datacurso_heatmap\output\report_page;

/**
 * The data of the course story, from the general to the detail: who came in, how much they moved
 * against the previous period, when, through which sections, and the activities that worked best
 * and the ones that need a nudge.
 *
 * Every figure comes from the views the report screens read ({@see report::matrix()},
 * {@see findings::compute()}, {@see calendar::daily_trend()}), so the story never says something
 * different from the map for the same period and group. Only aggregates and names of the course,
 * its sections and activities are returned: nothing identifies a student. Under the minimum group
 * size the story carries no figure at all.
 *
 * In serve-only mode every view that is not prepared yet is queued before the story says it is
 * pending, so one retry is enough once the builds finish.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class builder {
    /**
     * Build the story of one period.
     *
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Group id; 0 = whole course.
     * @return array The story; see the keys set by {@see self::header()} and {@see self::figures()}.
     * @throws snapshot_pending While a view of the period is being prepared.
     * @throws \moodle_exception When the user may not see the group.
     */
    public static function build(\stdClass $course, int $start, int $end, int $groupid): array {
        report::require_group_scope($course, $groupid);
        $pending = [];
        $matrix = self::attempt(fn() => report::matrix($course, $start, $end, $groupid), $pending);
        $story = self::header($course, $start, $end, $groupid);
        if ($matrix !== null && $matrix['suppressed']) {
            return self::suppressed($story, (int) $matrix['population']);
        }
        $previousperiod = report::previous_period($start, $end);
        $previous = self::attempt(
            fn() => report::matrix($course, $previousperiod['start'], $previousperiod['end'], $groupid),
            $pending
        );
        $found = self::attempt(fn() => findings::compute($course, $start, $end, $groupid), $pending);
        $trend = self::attempt(fn() => calendar::daily_trend($course, $start, $end, $groupid), $pending);
        if ($pending) {
            $keys = array_unique($pending);
            throw new snapshot_pending(array_values($keys));
        }
        $active = active_students::count($course, $start, $end, $groupid);
        if ($active === null && (int) $matrix['population'] > 0) {
            // A stored matrix still counts the students of its day, but today's population is under
            // the minimum group size: no figure may be told.
            $live = population::trackable_userids((int) $course->id, $groupid);
            return self::suppressed($story, count($live));
        }
        $matrix = self::with_today_population($matrix, $course, $groupid);
        // An empty population is never suppressed by the matrix, while the count is null for it.
        $views = ['matrix' => $matrix, 'previous' => $previous, 'findings' => $found, 'trend' => $trend];
        $story = array_merge($story, self::figures($course, $start, $end, $views, $active ?? 0));
        $story['previous'] += self::period_dates($previousperiod['start'], $previousperiod['end']);
        $story['freshness'] = report_page::freshness_text();
        return $story;
    }

    /**
     * The matrix with today's population in place of the stored one when they differ.
     *
     * A stored matrix counts the students of the day it was built, while the active count is of
     * today. Enrolment events refresh the stored views, but an enrolment that ends by its end date
     * fires none, so the two could disagree: "no students" over active ones, or more active
     * students than students. Today's trackable population is the one the active count uses.
     *
     * @param array $matrix The matrix of the period.
     * @param \stdClass $course Course record.
     * @param int $groupid Group id; 0 = whole course.
     * @return array The matrix, with its population as of today.
     */
    private static function with_today_population(array $matrix, \stdClass $course, int $groupid): array {
        $today = count(population::trackable_userids((int) $course->id, $groupid));
        if ((int) $matrix['population'] !== $today) {
            $matrix['population'] = $today;
        }
        return $matrix;
    }

    /**
     * Run one view, collecting its keys when it is still being prepared.
     *
     * @param callable $view Zero-argument callable that reads one view.
     * @param string[] $pending Pending view keys so far, passed by reference.
     * @return array|null The view, or null when it is pending.
     */
    private static function attempt(callable $view, array &$pending): ?array {
        try {
            return $view();
        } catch (snapshot_pending $exception) {
            $pending = array_merge($pending, $exception->keys);
            return null;
        }
    }

    /**
     * What the story is about: course, period, group and privacy rules.
     *
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Group id.
     * @return array
     */
    private static function header(\stdClass $course, int $start, int $end, int $groupid): array {
        $groupname = '';
        if ($groupid > 0) {
            $groupname = (string) groups_get_group_name($groupid);
        }
        $note = report_page::privacy_note((int) $course->id, $groupid);
        $privacynote = '';
        if ($note !== null) {
            $privacynote = (string) $note['text'];
        }
        $header = [
            'courseid' => (int) $course->id,
            'coursename' => names::course($course),
            'start' => $start,
            'end' => $end,
        ];
        $dates = self::period_dates($start, $end);
        return $header + $dates + [
            'groupid' => $groupid,
            'groupname' => $groupname,
            'minsize' => config::min_cohort_size(),
            'privacynote' => $privacynote,
            'freshness' => '',
        ];
    }

    /**
     * First and last day (inclusive, viewer's time zone) and length of a period.
     *
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @return array{from: string, to: string, days: int}
     */
    private static function period_dates(int $start, int $end): array {
        $from = userdate($start, '%Y-%m-%d', 99, false);
        $to = userdate($end - 1, '%Y-%m-%d', 99, false);
        $days = (int) round(($end - $start) / DAYSECS);
        return ['from' => $from, 'to' => $to, 'days' => max(1, $days)];
    }

    /**
     * The story of a population under the minimum group size: no figure at all.
     *
     * @param array $story Header of the story.
     * @param int $population True population size.
     * @return array
     */
    private static function suppressed(array $story, int $population): array {
        return $story + [
            'population' => $population,
            'suppressed' => true,
            'movement' => ['active' => null, 'views' => null, 'seconds' => null],
            'previous' => null,
            'trend' => ['days' => [], 'truncated' => false, 'busiest' => null, 'windowfrom' => '', 'windowto' => '',
                'quiet' => null],
            'sections' => [],
            'activities' => [],
            'stars' => [],
            'nudges' => [],
            'suggestions' => [],
            'emptyreason' => '',
        ];
    }

    /**
     * Why the period has no figures to tell: no students, or no activity at all; '' otherwise.
     *
     * @param int $population Students the figures count.
     * @param int $active Students who came into the course.
     * @param int $views Visits to the activities.
     * @return string '', 'nostudents' or 'noactivity'.
     */
    private static function empty_reason(int $population, int $active, int $views): string {
        if ($population === 0) {
            return 'nostudents';
        }
        if ($active === 0 && $views === 0) {
            return 'noactivity';
        }
        return '';
    }

    /**
     * Every figure of the story.
     *
     * @param \stdClass $course Course record.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param array $views The matrix, previous matrix, findings and daily trend of the period.
     * @param int $active Students who came into the course in the period.
     * @return array
     */
    private static function figures(\stdClass $course, int $start, int $end, array $views, int $active): array {
        $population = (int) $views['matrix']['population'];
        $activities = ranking::activities($course, $views['matrix']);
        $totals = ranking::totals($views['matrix']['metrics'], $activities);
        $previoustotals = ranking::totals($views['previous']['metrics'], $activities);
        $stars = ranking::stars($activities);
        $nudges = ranking::nudges($activities, $stars, $views['findings']);
        return [
            'population' => $population,
            'suppressed' => false,
            'movement' => ['active' => $active] + $totals,
            'previous' => $previoustotals + ['change' => self::change($totals['views'], $previoustotals['views'])],
            'trend' => self::trend($views['trend'], $end - $start),
            'sections' => ranking::sections($course, $activities, $population),
            'activities' => $activities,
            'stars' => $stars,
            'nudges' => $nudges,
            'suggestions' => ranking::suggestions($views['findings'], $activities, ranking::section_labels($course)),
            'emptyreason' => self::empty_reason($population, $active, $totals['views']),
        ];
    }

    /**
     * Change of the views against the previous period, in percent.
     *
     * @param int $views Views of the period.
     * @param int $previous Views of the previous period.
     * @return int|null Null when the previous period had no views to compare with.
     */
    private static function change(int $views, int $previous): ?int {
        if ($previous <= 0) {
            return null;
        }
        return (int) round(($views - $previous) / $previous * 100);
    }

    /**
     * The daily trend of active students (at most the last 31 days), its busiest day, the first
     * and last day it shows and the quiet stretch at its end ({@see verdict::quiet_tail()}).
     *
     * @param array $trend {@see calendar::daily_trend()}.
     * @param int $span Length of the period in seconds.
     * @return array{days: array, truncated: bool, busiest: ?array, windowfrom: string, windowto: string, quiet: ?array}
     */
    private static function trend(array $trend, int $span): array {
        $days = [];
        if (!empty($trend['available']) && empty($trend['suppressed'])) {
            $days = array_values($trend['days']);
        }
        $last = $days ? $days[count($days) - 1] : null;
        return [
            'days' => $days,
            'truncated' => $span > calendar::MAX_RANGE_DAYS * DAYSECS,
            'busiest' => self::busiest($days),
            'windowfrom' => $days ? (string) $days[0]['date'] : '',
            'windowto' => $last !== null ? (string) $last['date'] : '',
            'quiet' => verdict::quiet_tail($days),
        ];
    }

    /**
     * The day with the most active students (the first one on a tie), or null when nobody came.
     *
     * @param array $days List of {date, count}.
     * @return array{date: string, count: int}|null
     */
    private static function busiest(array $days): ?array {
        $best = null;
        foreach ($days as $day) {
            $count = (int) $day['count'];
            if ($count > 0 && ($best === null || $count > $best['count'])) {
                $best = ['date' => (string) $day['date'], 'count' => $count];
            }
        }
        return $best;
    }
}
