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

namespace local_datacurso_heatmap\local\institutional;

use local_datacurso_heatmap\local\names;
use local_datacurso_heatmap\local\snapshot;
use local_datacurso_heatmap\local\state;
use local_datacurso_heatmap\local\viewkey;

/**
 * Category rollup of the institutional view.
 *
 * A catsnap row holds ADDITIVE sums over the category's own courses only; a page adds up the
 * rows of the subtree the viewer may see, so a capability prohibit on a subcategory simply drops
 * that row (R6) without any per-viewer compute. Suppressed courses (every status but noactivity
 * and active) add to the status counts only, never to a number, so no total can be differenced
 * back into a hidden course (R3). There is no distinct-person figure anywhere (R4).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class rollup {
    /** @var string Rollup table. */
    public const TABLE = 'local_datacurso_heatmap_catsnap';

    /** @var string The single rollup window id (the trend reads prev30 from the same row). */
    public const VIEWKEY = 'last30';

    /** @var string Capability that gates each category of a subtree. */
    public const CAPABILITY = 'local/datacurso_heatmap:viewinstitutional';

    /** @var string State name recording the last site-level (categoryid 0) view. */
    public const SITE_STATE = 'instsiteviewed';

    /** @var int Minimum seconds between two accepted lastviewed writes for the same category. */
    private const TOUCH_THROTTLE = HOURSECS;

    /** @var string[] Numeric fields of a matched-set side. */
    private const MATCHED_FIELDS = ['pop', 'active', 'reachsum', 'n', 'cold', 'noactivity'];

    /**
     * Zero sums of one window.
     *
     * @return array
     */
    public static function empty_window(): array {
        return [
            'counts' => array_fill_keys(course_stats::STATUSES, 0),
            'pop' => 0, 'active' => 0, 'reachsum' => 0.0, 'nagg' => 0, 'cold' => 0, 'cms' => 0, 'bymod' => [],
        ];
    }

    /**
     * Sums of one course window: always its status count, numbers only when aggregable.
     *
     * @param array $payload One window payload of {@see course_stats::build()}.
     * @return array
     */
    public static function window_sums(array $payload): array {
        $sums = self::empty_window();
        $status = in_array($payload['status'] ?? '', course_stats::STATUSES, true) ? $payload['status'] : 'notracked';
        $sums['counts'][$status] = 1;
        if (!self::aggregable($payload)) {
            return $sums;
        }
        $sums['pop'] = (int) $payload['population'];
        $sums['active'] = (int) $payload['activeusers'];
        $sums['reachsum'] = (float) $payload['reachpct'];
        $sums['nagg'] = 1;
        $sums['cold'] = (int) $payload['coldcount'];
        $sums['cms'] = (int) $payload['trackablecms'];
        $sums['bymod'] = $payload['bymod'];
        return $sums;
    }

    /**
     * The catsnap contribution of one course: both windows, the matched-set sides and the
     * entering/leaving counts (R10).
     *
     * @param array $last last30 payload.
     * @param array $prev prev30 payload.
     * @return array
     */
    public static function course_sums(array $last, array $prev): array {
        $inlast = self::aggregable($last);
        $inprev = self::aggregable($prev);
        $matched = $inlast && $inprev;
        return [
            'last' => self::window_sums($last),
            'prev' => self::window_sums($prev),
            'matched' => [
                'last' => self::matched_side($matched ? $last : null),
                'prev' => self::matched_side($matched ? $prev : null),
            ],
            'entering' => ($inlast && !$inprev) ? 1 : 0,
            'leaving' => ($inprev && !$inlast) ? 1 : 0,
        ];
    }

    /**
     * Field-by-field sum of two sum structures (keys missing on one side count as 0).
     *
     * @param array $a Sums.
     * @param array $b Sums.
     * @return array
     */
    public static function add(array $a, array $b): array {
        foreach ($b as $key => $value) {
            if (is_array($value)) {
                $a[$key] = self::add(is_array($a[$key] ?? null) ? $a[$key] : [], $value);
            } else {
                $a[$key] = ($a[$key] ?? 0) + $value;
            }
        }
        ksort($a);
        return $a;
    }

    /**
     * The KPIs shown for a sum structure. Everything numeric is null under k ("pocos datos", R7).
     *
     * @param array $sums Output of {@see self::add()} / {@see self::course_sums()}.
     * @param int $k k-anonymity floor.
     * @return array
     */
    public static function kpis(array $sums, int $k): array {
        $last = $sums['last'];
        $fewdata = $last['pop'] < $k || $last['nagg'] < 1;
        return [
            'fewdata' => $fewdata,
            'counts' => $last['counts'],
            'aggregable' => (int) $last['nagg'],
            'participation' => $fewdata ? null : self::pct($last['active'], $last['pop']),
            'meanreach' => $fewdata ? null : round($last['reachsum'] / $last['nagg'], 1),
            'noactivity' => (int) $last['counts']['noactivity'],
            'cold' => (int) $last['cold'],
            'cms' => (int) $last['cms'],
            'coldpct' => $last['cms'] > 0 ? self::pct($last['cold'], $last['cms']) : null,
            'bymod' => self::bymod_list($last['bymod']),
            'trend' => self::trend($sums['matched'], $k),
            'entering' => (int) $sums['entering'],
            'leaving' => (int) $sums['leaving'],
        ];
    }

    /**
     * Rebuild the catsnap row of one category from its own courses' inst rows.
     *
     * @param int $categoryid Category id.
     * @param \DateTimeZone $tz Build timezone (the inst rows' variant).
     * @return void
     */
    public static function fold_category(int $categoryid, \DateTimeZone $tz): void {
        global $DB;
        $sql = "SELECT s.id, s.courseid, s.viewkey, s.payload
                  FROM {local_datacurso_heatmap_snap} s
                  JOIN {course} c ON c.id = s.courseid
                 WHERE c.category = :categoryid AND s.groupid = 0 AND s.variant = :variant
                       AND (s.viewkey = :lastkey OR s.viewkey = :prevkey)";
        $params = ['categoryid' => $categoryid, 'variant' => $tz->getName(),
            'lastkey' => 'inst:last30', 'prevkey' => 'inst:prev30'];
        $bycourse = [];
        $recordset = $DB->get_recordset_sql($sql, $params);
        foreach ($recordset as $row) {
            // A row built under other consent settings is left out: the course is then counted by its
            // cheap status only, never by numbers that may include students the gate leaves out.
            if (!snapshot::same_consent($row->payload)) {
                continue;
            }
            $bycourse[(int) $row->courseid][substr($row->viewkey, 5)] = json_decode($row->payload, true)['data'] ?? [];
        }
        $recordset->close();

        $sums = self::zero();
        foreach ($bycourse as $windows) {
            // A course missing one window (a refused persist) is left out rather than guessed.
            if (isset($windows['last30'], $windows['prev30'])) {
                $sums = self::add($sums, self::course_sums($windows['last30'], $windows['prev30']));
            }
        }
        // Courses the builder never computed (no data in the windows, or tracking off) have no
        // inst row: they enter the status counts through their cheap status, never a number.
        $courses = $DB->get_records_select(
            'course',
            'category = :categoryid AND id <> :siteid',
            ['categoryid' => $categoryid, 'siteid' => SITEID],
            '',
            'id, category, visible, startdate, enddate'
        );
        $uncomputed = array_diff_key($courses, $bycourse);
        // Whether a course has students does not depend on the window: one query for all of them.
        $withstudents = course_stats::with_students($uncomputed);
        foreach ($uncomputed as $course) {
            $sums = self::add($sums, self::course_sums(
                course_stats::quick_payload($course, viewkey::window($course, 'last30', $tz), $withstudents),
                course_stats::quick_payload($course, viewkey::window($course, 'prev30', $tz), $withstudents)
            ));
        }
        $window = viewkey::window((object) ['startdate' => 0], self::VIEWKEY, $tz);
        self::upsert($categoryid, $tz->getName(), $window, $sums);
    }

    /**
     * Refold the category of a course whose stored figures were just dropped, so the institutional
     * cards stop counting them until the next build. Only the course's own category row holds its
     * sums (subtrees are added up from those rows at read time), and only a category that already
     * has a rollup row is refolded: any other has nothing stale to correct.
     *
     * @param int $courseid Course id.
     * @param ?int $categoryid The course's category when the caller already knows it (a deleted
     *      course no longer has a row to read it from); null to read it from the course.
     * @return void
     */
    public static function refold_for_course(int $courseid, ?int $categoryid = null): void {
        global $DB;
        if (!builder::available()) {
            return;
        }
        $categoryid ??= (int) $DB->get_field('course', 'category', ['id' => $courseid]);
        $tz = builder::timezone();
        $conditions = ['categoryid' => $categoryid, 'viewkey' => self::VIEWKEY, 'variant' => $tz->getName()];
        if ($categoryid > 0 && $DB->record_exists(self::TABLE, $conditions)) {
            self::fold_category($categoryid, $tz);
        }
    }

    /**
     * The permitted sums of a category subtree for one viewer, plus its direct subcategory rows.
     *
     * @param \core_course_category $category Category (the top-level one, id 0, for the site).
     * @param int $userid Viewer.
     * @return ?array Null when the category has no rollup yet (the page shows pending), otherwise
     *      {total, own, children: [{id, name, sums}], builtat, categoryids}; `categoryids` are the
     *      permitted categories of the subtree (0 for the site row), the only ones whose courses
     *      the viewer may see.
     */
    public static function subtree(\core_course_category $category, int $userid): ?array {
        $rows = self::subtree_rows((int) $category->id);
        $rootid = (int) $category->id;
        if (!$rows || ($rootid && !isset($rows[$rootid]))) {
            return null;
        }
        // Rows built under other consent settings are never shown, not even while they are rebuilt:
        // the whole subtree is treated as missing (the minimum group size is applied again at
        // render time).
        foreach ($rows as $row) {
            if (!snapshot::same_consent($row->payload)) {
                return null;
            }
        }
        // Categoryid 0 (the front page course's pseudo-category) has no course_categories row, so
        // context_coursecat::instance(0) would throw; the site-wide row is checked at the system
        // context instead.
        $permitted = array_filter($rows, fn(\stdClass $row): bool => has_capability(
            self::CAPABILITY,
            (int) $row->categoryid === 0 ? \context_system::instance() : \context_coursecat::instance((int) $row->categoryid),
            $userid
        ));
        $total = self::zero();
        $builtat = 0;
        foreach ($permitted as $row) {
            $total = self::add($total, $row->data);
            $builtat = $builtat ? min($builtat, (int) $row->builtat) : (int) $row->builtat;
        }
        return [
            'total' => $total,
            'own' => isset($permitted[$rootid]) ? $permitted[$rootid]->data : null,
            'children' => self::children($rootid, $permitted),
            'builtat' => $builtat,
            'categoryids' => array_map('intval', array_keys($permitted)),
        ];
    }

    /**
     * Record an institutional page view of a category (throttled), which keeps it in the nightly
     * build gate. Category 0 (the site page) is recorded in the plugin state instead.
     *
     * @param int $categoryid Category id, or 0 for the site.
     * @return void
     */
    public static function touch_viewed(int $categoryid): void {
        global $DB;
        $now = time();
        if ($categoryid === 0) {
            if ($now - state::get(self::SITE_STATE) >= self::TOUCH_THROTTLE) {
                state::set(self::SITE_STATE, $now);
            }
            return;
        }
        $DB->set_field_select(
            self::TABLE,
            'lastviewed',
            $now,
            'categoryid = :categoryid AND lastviewed < :floor',
            ['categoryid' => $categoryid, 'floor' => $now - self::TOUCH_THROTTLE]
        );
    }

    /**
     * Zero sums of a whole catsnap payload.
     *
     * @return array
     */
    public static function zero(): array {
        return self::zeroed(self::course_sums(['status' => 'notracked'], ['status' => 'notracked']));
    }

    /**
     * A copy of a sum structure with every number set to 0.
     *
     * @param array $sums Sums.
     * @return array
     */
    private static function zeroed(array $sums): array {
        foreach ($sums as $key => $value) {
            $sums[$key] = is_array($value) ? self::zeroed($value) : (is_float($value) ? 0.0 : 0);
        }
        return $sums;
    }

    /**
     * Whether a window payload may enter numeric totals (R3). A cheap status payload
     * ({@see course_stats::quick_payload()}) carries no population and never does.
     *
     * @param array $payload Window payload.
     * @return bool
     */
    private static function aggregable(array $payload): bool {
        return in_array($payload['status'] ?? '', course_stats::AGGREGABLE, true) && isset($payload['population']);
    }

    /**
     * One matched-set side of a course (zeros when the course is not matched).
     *
     * @param ?array $payload Window payload, or null.
     * @return array
     */
    private static function matched_side(?array $payload): array {
        $side = array_fill_keys(self::MATCHED_FIELDS, 0);
        $side['reachsum'] = 0.0;
        if ($payload === null) {
            return $side;
        }
        $side['pop'] = (int) $payload['population'];
        $side['active'] = (int) $payload['activeusers'];
        $side['reachsum'] = (float) $payload['reachpct'];
        $side['n'] = 1;
        $side['cold'] = (int) $payload['coldcount'];
        $side['noactivity'] = $payload['status'] === 'noactivity' ? 1 : 0;
        return $side;
    }

    /**
     * The matched-set trend (last minus prev) with both values of the matched set, or null when
     * either side is under k.
     *
     * @param array $matched {last, prev} matched sides.
     * @param int $k k floor.
     * @return ?array
     */
    private static function trend(array $matched, int $k): ?array {
        $last = $matched['last'];
        $prev = $matched['prev'];
        if ($last['n'] < 1 || $last['pop'] < $k || $prev['pop'] < $k) {
            return null;
        }
        $participationlast = self::pct($last['active'], $last['pop']);
        $participationprev = self::pct($prev['active'], $prev['pop']);
        $meanreachlast = round($last['reachsum'] / $last['n'], 1);
        $meanreachprev = round($prev['reachsum'] / $prev['n'], 1);
        return [
            'participation' => round($participationlast - $participationprev, 1),
            'meanreach' => round($last['reachsum'] / $last['n'] - $prev['reachsum'] / $prev['n'], 1),
            'noactivity' => (int) ($last['noactivity'] - $prev['noactivity']),
            'cold' => (int) ($last['cold'] - $prev['cold']),
            'courses' => (int) $last['n'],
            'participationlast' => $participationlast,
            'participationprev' => $participationprev,
            'meanreachlast' => $meanreachlast,
            'meanreachprev' => $meanreachprev,
            'noactivitylast' => (int) $last['noactivity'],
            'noactivityprev' => (int) $prev['noactivity'],
            'coldlast' => (int) $last['cold'],
            'coldprev' => (int) $prev['cold'],
        ];
    }

    /**
     * Per-module cold figures, sorted by module name.
     *
     * @param array $bymod modname => {cms, cold}.
     * @return array[]
     */
    private static function bymod_list(array $bymod): array {
        ksort($bymod);
        $list = [];
        foreach ($bymod as $modname => $row) {
            $list[] = [
                'modname' => (string) $modname, 'cms' => (int) $row['cms'], 'cold' => (int) $row['cold'],
                'coldpct' => $row['cms'] > 0 ? self::pct($row['cold'], $row['cms']) : null,
            ];
        }
        return $list;
    }

    /**
     * A percentage rounded to one decimal.
     *
     * @param int|float $part Part.
     * @param int|float $whole Whole, > 0.
     * @return float
     */
    private static function pct($part, $whole): float {
        return round($part / $whole * 100, 1);
    }

    /**
     * Every catsnap row of a subtree (one query), with its category and a preloaded context.
     *
     * @param int $rootid Category id, 0 for the whole site.
     * @return array<int,\stdClass> Keyed by categoryid, each with decoded `data`.
     */
    private static function subtree_rows(int $rootid): array {
        global $DB;
        $ctxfields = \context_helper::get_preload_record_columns_sql('ctx');
        $params = ['viewkey' => self::VIEWKEY, 'variant' => \core_date::get_server_timezone_object()->getName(),
            'ctxlevel' => CONTEXT_COURSECAT];
        $where = '';
        if ($rootid) {
            $path = $DB->get_field('course_categories', 'path', ['id' => $rootid]);
            $where = ' AND (cc.id = :rootid OR ' . $DB->sql_like('cc.path', ':path') . ')';
            $params += ['rootid' => $rootid, 'path' => $path . '/%'];
        }
        $sql = "SELECT cs.categoryid, cs.payload, cs.builtat, cc.parent, cc.path, cc.name, $ctxfields
                  FROM {" . self::TABLE . "} cs
                  JOIN {course_categories} cc ON cc.id = cs.categoryid
                  JOIN {context} ctx ON ctx.instanceid = cc.id AND ctx.contextlevel = :ctxlevel
                 WHERE cs.viewkey = :viewkey AND cs.variant = :variant$where";
        $rows = [];
        foreach ($DB->get_records_sql($sql, $params) as $row) {
            \context_helper::preload_from_record($row);
            $row->data = json_decode($row->payload, true)['data'] ?? self::zero();
            $rows[(int) $row->categoryid] = $row;
        }
        if ($rootid === 0) {
            // Categoryid 0 (the front page course's pseudo-category) has no course_categories row,
            // so the JOIN above never returns it: fetch it separately when present.
            $siterow = $DB->get_record(self::TABLE, ['categoryid' => 0, 'viewkey' => self::VIEWKEY,
                'variant' => \core_date::get_server_timezone_object()->getName()]);
            if ($siterow) {
                $siterow->parent = -1; // Never a real category id: never listed as anyone's child.
                $siterow->path = '';
                $siterow->name = '';
                $siterow->data = json_decode($siterow->payload, true)['data'] ?? self::zero();
                $rows[0] = $siterow;
            }
        }
        return $rows;
    }

    /**
     * The direct subcategory rows of a subtree: each permitted child with its permitted-subtree sums.
     *
     * @param int $rootid Subtree root (0 for the site).
     * @param array $permitted Permitted rows keyed by categoryid.
     *      Shape: array<int,\stdClass>.
     * @return array[] Sorted by name.
     */
    private static function children(int $rootid, array $permitted): array {
        $children = [];
        foreach ($permitted as $id => $row) {
            if ((int) $row->parent !== $rootid || $id === $rootid) {
                continue;
            }
            $sums = self::zero();
            foreach ($permitted as $other) {
                if ((int) $other->categoryid === $id || str_starts_with($other->path, $row->path . '/')) {
                    $sums = self::add($sums, $other->data);
                }
            }
            $name = names::plain((string) $row->name, \context_coursecat::instance($id));
            $children[] = ['id' => $id, 'name' => $name, 'sums' => $sums];
        }
        \core_collator::asort_array_of_arrays_by_key($children, 'name');
        return array_values($children);
    }

    /**
     * Insert or update one catsnap row, keeping its lastviewed.
     *
     * @param int $categoryid Category id.
     * @param string $variant Timezone name.
     * @param array $window last30 window.
     *      Shape: array{start:int,end:int}.
     * @param array $sums Payload data.
     * @return void
     */
    private static function upsert(int $categoryid, string $variant, array $window, array $sums): void {
        global $DB;
        $conditions = ['categoryid' => $categoryid, 'viewkey' => self::VIEWKEY, 'variant' => $variant];
        $record = (object) ($conditions + [
            'windowstart' => $window['start'], 'windowend' => $window['end'],
            'settingshash' => snapshot::settings_hash(),
            'payload' => snapshot::encode($sums),
            'builtat' => time(),
        ]);
        $existing = $DB->get_record(self::TABLE, $conditions, 'id');
        if ($existing) {
            $record->id = $existing->id;
            $DB->update_record(self::TABLE, $record);
            return;
        }
        try {
            $DB->insert_record(self::TABLE, $record);
        } catch (\dml_exception $exception) {
            $existing = $DB->get_record(self::TABLE, $conditions, 'id');
            if ($existing) {
                $record->id = $existing->id;
                $DB->update_record(self::TABLE, $record);
            }
        }
    }
}
