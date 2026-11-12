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
 * Keep the consent scope in step with courses and categories that move or disappear without
 * anyone saving the scope card.
 *
 * Core's course_updated event names the new category of a moved course but not the old one, and
 * keeping a per-course record of the previous scope would need a schema change. So a move is
 * handled conservatively from what is known after it:
 * - the course's prepared views are always rebuilt (the gate may now count other students; a move
 *   between two categories on the same side of the selection costs one needless rebuild);
 * - the existing-data decision is reopened when the course is now under the gate through a
 *   selected category (a course selected by itself was under it wherever it sat), even if it
 *   already was through another selected category: asking again is the protective side.
 *
 * A category moved to another parent has the same problem, and its course_category_updated event
 * carries no data at all (a rename fires the same event). So the plugin keeps a light record of
 * which categories the selection covers: one `consentcov_<categoryid>` row in the state table per covered
 * category, rewritten whenever the selection or the category tree changes
 * ({@see self::sync_coverage()}). An update whose category changed side moves its whole subtree:
 * those courses' prepared views are rebuilt, and the decision is reopened when the subtree now sits
 * under a selected category and holds a course. A rename leaves the record unchanged and does
 * nothing. Without a record yet (a selection saved before it existed), the update is treated as a
 * move into, or out of, wherever the category now sits.
 *
 * A deleted course or category leaves the selection; when that empties it, the stored scope goes
 * back to the whole site, which brings every course under the gate and reopens the decision.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class consent_scope_sync {
    /** @var string Plugin component. */
    private const COMPONENT = 'local_datacurso_heatmap';

    /** @var string State table holding the coverage record. */
    private const STATE_TABLE = 'local_datacurso_heatmap_state';

    /** @var string Name prefix of the coverage rows, followed by the category id. */
    private const COVERAGE_PREFIX = 'consentcov_';

    /**
     * A course changed category.
     *
     * @param int $courseid Course id.
     * @return void
     */
    public static function course_moved(int $courseid): void {
        consent::reset_cache();
        if (!consent::is_active() || consent::scope() !== 'selected') {
            return;
        }
        population::reset_cache();
        snapshot::invalidate_course($courseid);
        if (consent::applies_to($courseid) && !in_array($courseid, config::consent_course_ids(), true)) {
            consent::reopen_legacy_decision();
        }
    }

    /**
     * A course was deleted: drop it from the selection.
     *
     * @param int $courseid Course id.
     * @return void
     */
    public static function course_deleted(int $courseid): void {
        self::forget('consentcourseids', config::consent_course_ids(), $courseid);
    }

    /**
     * A category was deleted: drop it from the selection.
     *
     * @param int $categoryid Category id.
     * @return void
     */
    public static function category_deleted(int $categoryid): void {
        self::forget('consentcategoryids', config::consent_category_ids(), $categoryid);
        self::sync_coverage();
    }

    /**
     * A category was updated: moved to another parent, renamed, hidden or shown.
     *
     * @param int $categoryid Category id.
     * @return void
     */
    public static function category_updated(int $categoryid): void {
        global $DB;
        consent::reset_cache();
        $recorded = self::recorded_coverage();
        $covered = self::covered_categories();
        self::sync_coverage();
        if (!consent::is_active() || consent::scope() !== 'selected' || !config::consent_category_ids()) {
            return;
        }
        $now = in_array($categoryid, $covered, true);
        if ($recorded !== null && in_array($categoryid, $recorded, true) === $now) {
            return;
        }
        $courseids = array_map('intval', $DB->get_fieldset_sql(
            "SELECT c.id
               FROM {course} c
               JOIN {course_categories} cc ON cc.id = c.category
              WHERE cc.id = :id OR " . $DB->sql_like('cc.path', ':path'),
            ['id' => $categoryid, 'path' => '%/' . $categoryid . '/%']
        ));
        population::reset_cache();
        foreach ($courseids as $courseid) {
            snapshot::invalidate_course($courseid);
        }
        if ($now && $courseids) {
            consent::reopen_legacy_decision();
        }
    }

    /**
     * Rewrite the record of which categories the selection covers (see the class comment). Called
     * when the scope card is saved and whenever the category tree changes.
     *
     * @return void
     */
    public static function sync_coverage(): void {
        global $DB;
        $covered = self::covered_categories();
        $recorded = self::recorded_coverage() ?? [];
        $stale = array_diff($recorded, $covered);
        foreach (array_chunk(array_values($stale), 500) as $chunk) {
            $names = array_map(fn($id) => self::COVERAGE_PREFIX . $id, $chunk);
            $DB->delete_records_list(self::STATE_TABLE, 'name', $names);
        }
        $missing = array_diff($covered, $recorded);
        $rows = array_map(fn($id) => (object) ['name' => self::COVERAGE_PREFIX . $id, 'value' => 1], $missing);
        if ($rows) {
            $DB->insert_records(self::STATE_TABLE, $rows);
        }
    }

    /**
     * Categories the stored selection covers: the selected categories and everything below them.
     * Empty with the whole-site scope.
     *
     * @return int[]
     */
    private static function covered_categories(): array {
        global $DB;
        $categoryids = config::consent_category_ids();
        if (consent::scope() !== 'selected' || !$categoryids) {
            return [];
        }
        $likes = [];
        $params = [];
        foreach (array_values($categoryids) as $index => $categoryid) {
            $likes[] = $DB->sql_like($DB->sql_concat('path', "'/'"), ':k' . $index);
            $params['k' . $index] = '%/' . $categoryid . '/%';
        }
        return array_map('intval', $DB->get_fieldset_select('course_categories', 'id', implode(' OR ', $likes), $params));
    }

    /**
     * Categories the record says the selection covered.
     *
     * @return ?int[] Null when nothing is recorded yet.
     */
    private static function recorded_coverage(): ?array {
        global $DB;
        $names = $DB->get_fieldset_select(
            self::STATE_TABLE,
            'name',
            $DB->sql_like('name', ':prefix'),
            ['prefix' => self::COVERAGE_PREFIX . '%']
        );
        if (!$names) {
            return null;
        }
        return array_map(fn($name) => (int) substr($name, strlen(self::COVERAGE_PREFIX)), $names);
    }

    /**
     * Remove one id from a stored selection list; when the selection ends up empty, store the
     * whole-site scope and reopen the existing-data decision.
     *
     * @param string $name Config key of the list.
     * @param int[] $ids Its current ids.
     * @param int $id Id to remove.
     * @return void
     */
    private static function forget(string $name, array $ids, int $id): void {
        if (!in_array($id, $ids, true)) {
            return;
        }
        set_config($name, config::format_ids(array_diff($ids, [$id])), self::COMPONENT);
        consent::reset_cache();
        self::sync_coverage();
        $empty = !config::consent_course_ids() && !config::consent_category_ids();
        if ($empty && config::consent_scope() === 'selected') {
            set_config('consentscope', 'site', self::COMPONENT);
            consent::reset_cache();
            consent::reopen_legacy_decision();
        }
    }
}
