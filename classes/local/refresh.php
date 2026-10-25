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
 * "Actualizar ahora": queues the same global incremental aggregation the scheduled task
 * runs, throttled to once per {@see self::THROTTLE_SECONDS} per course.
 *
 * The throttle is intentionally per-course even though the queued aggregation itself is always
 * global. Backed by
 * the `refreshthrottle` MUC application cache (db/caches.php, ttl 300 matching
 * {@see self::THROTTLE_SECONDS}): if the cache entry is evicted early, the worst case is one extra
 * refresh being allowed through, never a false throttle.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class refresh {
    /** @var int Minimum seconds between two accepted refresh requests for the same course. */
    private const THROTTLE_SECONDS = 300;

    /**
     * Request an on-demand aggregation run for a course, gated by capability and rate limit.
     *
     * @param int $courseid Course the teacher is viewing (used only for the throttle key; the
     *      aggregation itself is always global, never scoped to one course).
     * @return array{queued: bool, retryafter: int} Whether a task was queued, and if not, how many
     *      seconds remain before the next request will be accepted.
     */
    public static function request(int $courseid): array {
        $context = \context_course::instance($courseid);
        require_capability('local/datacurso_heatmap:viewreport', $context);
        availability::require_enabled($courseid);

        $cache = \cache::make('local_datacurso_heatmap', 'refreshthrottle');
        $key = 'course_' . $courseid;
        $now = time();
        $last = $cache->get($key);
        if ($last !== false && ($now - (int) $last) < self::THROTTLE_SECONDS) {
            return ['queued' => false, 'retryafter' => self::THROTTLE_SECONDS - ($now - (int) $last)];
        }

        $cache->set($key, $now);
        // Report-snapshots: flag the course for rebuild (without faking a data change) so the
        // queued run's prebuild stage picks it first (dirty DESC) and the "Datos de hace X" label
        // refreshes. Behind the SAME throttle above; a clean no-op before the crev schema exists.
        course_revision::mark_dirty($courseid);
        \core\task\manager::queue_adhoc_task(new \local_datacurso_heatmap\task\aggregate_now_adhoc(), true);
        return ['queued' => true, 'retryafter' => 0];
    }

    /**
     * A token of the data the report of a course shows: the last aggregation run, the last time
     * the course's views were prepared and, for the groups the page shows, the last time one of
     * their views was rebuilt (a group's views are only ever prepared by queued rebuilds, never by
     * the course-wide build). The report reloads itself when it changes.
     *
     * @param int $courseid Course id.
     * @param int[] $groupids Groups the page shows; 0 (the whole course) is covered anyway.
     * @return string Opaque token.
     * @throws \moodle_exception errornogroupaccess for a group outside the user's scope.
     */
    public static function data_token(int $courseid, array $groupids = []): string {
        global $DB;
        require_capability('local/datacurso_heatmap:viewreport', \context_course::instance($courseid));
        $token = state::get('lastrun', 0) . '-' . (int) course_revision::get($courseid)->lastbuilt;
        $groupids = array_values(array_filter(array_unique(array_map('intval', $groupids))));
        if (!$groupids) {
            return $token;
        }
        foreach ($groupids as $groupid) {
            report::require_group_scope($courseid, $groupid);
        }
        [$insql, $params] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, 'tokgroup');
        $groupbuilt = $DB->get_field_select(
            'local_datacurso_heatmap_snap',
            'MAX(builtat)',
            "courseid = :courseid AND groupid $insql",
            $params + ['courseid' => $courseid]
        );
        return $token . '-' . (int) $groupbuilt;
    }
}
