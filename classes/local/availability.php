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
 * Single source of truth for admin-configurable per-course/per-category heatmap availability.
 *
 * A pure truth-table resolver: web paths call {@see self::is_enabled()} (in-memory, backed by a
 * per-request static memo keyed by the raw config string so it self-invalidates the moment
 * `set_config()` changes anything); cron/aggregation paths call {@see self::sql_filter()}, which is
 * built from the SAME truth table (see {@see self::evaluate()}), so both stay consistent by
 * construction rather than by convention.
 *
 * An empty id list always normalizes its own mode to 'all' (defensive fail-open), so a
 * course/category card left in 'hide' or 'only' with nothing selected never silently disables
 * everything -- the admin-setting validator ({@see \local_datacurso_heatmap\admin\setting_availability})
 * additionally refuses to ever save 'only' with an empty list in the first place.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class availability {
    /** @var string[] The three modes every card (course/category) supports. */
    public const MODES = ['all', 'hide', 'only'];

    /** @var int Maximum ids kept per card. */
    public const MAX_IDS = 500;

    /** @var ?array{key:string,rules:array} Per-request memo of the effective rules, keyed by the raw config string. */
    private static ?array $rulescache = null;

    /** @var array<string,bool> Per-request memo of is_enabled() decisions, keyed by "courseid:categoryid". */
    private static array $decisioncache = [];

    /**
     * Clear every per-request memo. Called at the start of {@see aggregator::run()} and
     * {@see \local_datacurso_heatmap\task\snapshot_build_adhoc::execute()} (one cron process runs many
     * tasks/courses, so a stale memo from an earlier one must never leak into the next).
     *
     * @return void
     */
    public static function reset_cache(): void {
        self::$rulescache = null;
        self::$decisioncache = [];
    }

    /**
     * The effective, normalized rules currently in force.
     *
     * @return array{cmode:string,cids:int[],kmode:string,kids:int[]}
     */
    public static function rules(): array {
        $cmode = config::availability_mode('course');
        $cids = config::availability_ids('course');
        $kmode = config::availability_mode('category');
        $kids = config::availability_ids('category');

        // Defensive fail-open: an empty list always behaves as 'all', regardless of what mode is
        // stored.
        if (!$cids) {
            $cmode = 'all';
        }
        if (!$kids) {
            $kmode = 'all';
        }

        $key = "$cmode|" . implode(',', $cids) . "|$kmode|" . implode(',', $kids);
        if (self::$rulescache !== null && self::$rulescache['key'] === $key) {
            return self::$rulescache['rules'];
        }

        $rules = ['cmode' => $cmode, 'cids' => $cids, 'kmode' => $kmode, 'kids' => $kids];
        self::$rulescache = ['key' => $key, 'rules' => $rules];
        // The rules changed since the last memo: any cached per-course decision is now stale.
        self::$decisioncache = [];
        return $rules;
    }

    /**
     * Fast path used at every enforcement point: whether any restriction is configured at all.
     *
     * @return bool True when both cards are 'all' (nothing to check, zero reads at every call site).
     */
    public static function is_restricted(): bool {
        $rules = self::rules();
        return $rules['cmode'] !== 'all' || $rules['kmode'] !== 'all';
    }

    /**
     * Pure truth-table evaluation shared by {@see self::is_enabled()} and {@see self::sql_filter()}.
     *
     * Course rule takes precedence over the category rule whenever the course is explicitly listed.
     *
     * @param bool $inc Whether the course id is in the course card's id list.
     * @param bool $ink Whether the course's category path intersects the category card's id list.
     * @param array $rules Effective rules.
     *      Shape: array{cmode:string,cids:int[],kmode:string,kids:int[]}.
     * @return bool True if the course is available.
     */
    public static function evaluate(bool $inc, bool $ink, array $rules): bool {
        if ($inc && $rules['cmode'] !== 'all') {
            return $rules['cmode'] === 'only';
        }
        if ($ink && $rules['kmode'] !== 'all') {
            return $rules['kmode'] === 'only';
        }
        return !($rules['cmode'] === 'only' || $rules['kmode'] === 'only');
    }

    /**
     * Whether the heatmap is available for a course.
     *
     * @param int $courseid Course id.
     * @param ?int $categoryid Category id; resolved from $COURSE or a fresh get_course() lookup when
     *      omitted.
     * @return bool True if available.
     */
    public static function is_enabled(int $courseid, ?int $categoryid = null): bool {
        if (!self::is_restricted()) {
            return true;
        }
        $rules = self::rules();

        if ($categoryid === null) {
            global $COURSE;
            if (!empty($COURSE->id) && (int) $COURSE->id === $courseid && isset($COURSE->category)) {
                $categoryid = (int) $COURSE->category;
            } else {
                $categoryid = (int) get_course($courseid)->category;
            }
        }

        $cachekey = $courseid . ':' . $categoryid;
        if (array_key_exists($cachekey, self::$decisioncache)) {
            return self::$decisioncache[$cachekey];
        }

        $inc = in_array($courseid, $rules['cids'], true);
        $ink = $rules['kids'] ? (bool) array_intersect(self::category_path_ids($categoryid), $rules['kids']) : false;
        $result = self::evaluate($inc, $ink, $rules);
        self::$decisioncache[$cachekey] = $result;
        return $result;
    }

    /**
     * Throw when a course is disabled.
     *
     * @param int $courseid Course id.
     * @param ?int $categoryid Category id, see {@see self::is_enabled()}.
     * @return void
     * @throws \moodle_exception If the course is disabled.
     */
    public static function require_enabled(int $courseid, ?int $categoryid = null): void {
        if (!self::is_enabled($courseid, $categoryid)) {
            throw new \moodle_exception('errornotavailable', 'local_datacurso_heatmap');
        }
    }

    /**
     * SQL fragment matching {@see self::is_enabled()} exactly, for use in aggregation/merge queries
     * (design: parity holds by construction, both come from the same truth table).
     *
     * @param string $field Fully-qualified courseid column, e.g. 'l.courseid'.
     * @param string $prefix Named-parameter prefix, unique per call site sharing a query.
     * @return array{0:string,1:array} [SQL fragment, params].
     */
    public static function sql_filter(string $field, string $prefix = 'dchmav'): array {
        if (!self::is_restricted()) {
            return ['1=1', []];
        }

        global $DB;
        $rules = self::rules();
        $cmode = $rules['cmode'];
        $kmode = $rules['kmode'];
        $dflag = !($cmode === 'only' || $kmode === 'only');
        $params = [];

        if ($kmode === 'all') {
            $g = $dflag ? '1=1' : '1=0';
        } else {
            [$inksql, $inkparams] = self::category_in_sql($field, $rules['kids'], $prefix);
            $params += $inkparams;
            $g = $kmode === 'only' ? $inksql : ($dflag ? "NOT ($inksql)" : '1=0');
        }

        if ($cmode === 'all') {
            return [$g, $params];
        }

        [$incsql, $incparams] = $DB->get_in_or_equal($rules['cids'], SQL_PARAMS_NAMED, $prefix . 'c');
        $params += $incparams;
        $inc = "$field $incsql";

        if ($cmode === 'only') {
            return ["($inc OR ($g))", $params];
        }
        return ["(NOT $inc AND ($g))", $params];
    }

    /**
     * Filter a list of course ids down to the ones currently available.
     *
     * @param int[] $ids Candidate course ids.
     * @return int[] The subset that is available, in no particular order.
     */
    public static function filter_courseids(array $ids): array {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids) {
            return [];
        }
        if (!self::is_restricted()) {
            return $ids;
        }

        global $DB;
        [$avsql, $avparams] = self::sql_filter('id');
        // Bound each IN clause so a large candidate list never approaches MSSQL's ~2100-parameter
        // limit or Oracle's 1000-item IN limit.
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            [$insql, $inparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'fcid');
            $sql = "SELECT id FROM {course} WHERE id $insql AND $avsql";
            $out = array_merge($out, $DB->get_fieldset_sql($sql, $inparams + $avparams));
        }
        return array_map('intval', $out);
    }

    /**
     * Ordered, localizable summary lines describing the current rules: the PHP-rendered initial
     * summary. The paired JS `describe()` (amd/src/availability_setting.js) MUST produce identical
     * text for the same state -- both are checked against the same
     * `tests/fixtures/availability_summary_cases.json` fixture.
     *
     * @param array|null $rules Rules to describe, or the
     *      current effective ones when omitted.
     *      Shape: array{cmode:string,cids:int[],kmode:string,kids:int[]}.
     * @param string[] $labels Category labels for the category card, in id order (used only when the
     *      category card is restricted).
     * @return array<array{key:string,a:?array}> Ordered summary line descriptors.
     */
    public static function summary_lines(?array $rules = null, array $labels = []): array {
        $rules = $rules ?? self::rules();
        $lines = [];

        if ($rules['cmode'] === 'all' && $rules['kmode'] === 'all') {
            $lines[] = ['key' => 'all', 'a' => null];
            return $lines;
        }

        if ($rules['cmode'] !== 'all') {
            $lines[] = ['key' => 'course_' . $rules['cmode'], 'a' => [count($rules['cids'])]];
        }

        if ($rules['kmode'] !== 'all') {
            $shown = array_slice($labels, 0, 5);
            $more = max(0, count($labels) - count($shown));
            $list = implode(', ', $shown);
            if ($more > 0) {
                $list .= ' ' . get_string('setting:availability:summary:andmore', 'local_datacurso_heatmap', $more);
            }
            $lines[] = ['key' => 'category_' . $rules['kmode'], 'a' => [$list]];
        }

        if ($rules['cmode'] !== 'all' && $rules['kmode'] !== 'all') {
            $lines[] = ['key' => 'override', 'a' => null];
        }

        // Mirrors evaluate(): unlisted courses are available unless either card is in "only" mode.
        $anyonly = $rules['cmode'] === 'only' || $rules['kmode'] === 'only';
        $lines[] = ['key' => $anyonly ? 'rest_off' : 'rest_on', 'a' => null];
        return $lines;
    }

    /**
     * Render {@see self::summary_lines()} into localized strings.
     *
     * @param ?array $rules Rules to describe, see {@see self::summary_lines()}.
     * @param string[] $labels Category labels, see {@see self::summary_lines()}.
     * @return string[] Localized summary lines, in order.
     */
    public static function describe(?array $rules = null, array $labels = []): array {
        $out = [];
        foreach (self::summary_lines($rules, $labels) as $line) {
            $key = 'setting:availability:summary:' . $line['key'];
            $out[] = get_string($key, 'local_datacurso_heatmap', $line['a'][0] ?? null);
        }
        return $out;
    }

    /**
     * Labels of the given categories as the category picker shows them ("Parent / Child"), in the
     * picker's order, so the server summary matches the one the page redraws from the picker.
     *
     * @param int[] $ids Category ids.
     * @return string[] Labels of the categories that still exist.
     */
    public static function category_labels(array $ids): array {
        if (!$ids) {
            return [];
        }
        $wanted = array_flip(array_map('intval', $ids));
        $labels = [];
        foreach (\core_course_category::make_categories_list('', 0, ' / ') as $id => $label) {
            if (isset($wanted[(int) $id])) {
                $labels[] = $label;
            }
        }
        return $labels;
    }

    /**
     * Recursive category ids on a course's category path, including the category itself.
     *
     * @param int $categoryid Course's own category id.
     * @return int[] Every ancestor (and self) category id on the path, as ints.
     */
    private static function category_path_ids(int $categoryid): array {
        if ($categoryid <= 0) {
            return [];
        }
        try {
            $category = \core_course_category::get($categoryid, IGNORE_MISSING, true);
        } catch (\Throwable $exception) {
            return [];
        }
        if (!$category) {
            return [];
        }
        $ids = array_filter(explode('/', $category->path), fn($segment) => $segment !== '');
        return array_map('intval', $ids);
    }

    /**
     * Build the "course is under one of these categories, recursively" SQL fragment: one LIKE per
     * selected category id against `cc.path`, so the parameter count stays bounded by the number of
     * SELECTED categories, never by subtree size.
     *
     * @param string $field Fully-qualified courseid column.
     * @param int[] $kids Selected category ids.
     * @param string $prefix Named-parameter prefix.
     * @return array{0:string,1:array} [SQL fragment, params].
     */
    private static function category_in_sql(string $field, array $kids, string $prefix): array {
        global $DB;
        $params = [];
        $likes = [];
        foreach (array_values($kids) as $index => $kid) {
            $pname = $prefix . 'k' . $index;
            $likes[] = $DB->sql_like($DB->sql_concat('cc.path', "'/'"), ":$pname");
            $params[$pname] = '%/' . $kid . '/%';
        }
        $sql = "$field IN (SELECT c.id FROM {course} c JOIN {course_categories} cc ON cc.id = c.category "
            . 'WHERE (' . implode(' OR ', $likes) . '))';
        return [$sql, $params];
    }
}
