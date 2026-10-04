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

defined('MOODLE_INTERNAL') || die();

/**
 * Per-course revision and dirty-tracking, backing {@see snapshot}'s freshness check.
 *
 * Every method is guarded by `table_exists('local_datacurso_heatmap_crev')`, since this schema lands
 * only with the 2026092900 upgrade savepoint: the tree is bind-mounted live before that bump, so
 * on a not-yet-upgraded site every method here is a clean no-op / safe default, exactly matching
 * this plugin's every other "new table" convention (see e.g.
 * {@see \local_datacurso_heatmap\local\aggregator::run()}'s own `wm_rawid` guard).
 *
 * `datarev` is bumped ({@see self::bump()}) whenever a merge actually changes this course's data
 * (raw/log/hourly stage, or a grade fingerprint flip) -- it is what {@see snapshot}'s freshness
 * check compares against a persisted row's own `datarev`. `dirty`/`mark_dirty()` is a SEPARATE,
 * weaker signal: "please rebuild soon" without necessarily meaning the data actually changed (e.g.
 * a manual "Actualizar ahora" click wants a fresher `builtat` label even when nothing changed).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class course_revision {
    /** @var string Table storing one row per course. */
    private const TABLE = 'local_datacurso_heatmap_crev';

    /** @var int Minimum seconds between two accepted `touch_viewed()` writes for the same course. */
    private const TOUCH_THROTTLE_SECONDS = HOURSECS;

    /** @var array<int,\stdClass> Per-request memoization of {@see self::get()}, keyed by courseid. */
    private static array $cache = [];

    /**
     * Clear the per-request memoization of {@see self::get()}. Tests call this the same way
     * {@see \local_datacurso_heatmap\local\population::reset_cache()} is called: a plain static, not
     * touched by {@see \advanced_testcase::resetAfterTest()}'s DB rollback.
     *
     * @return void
     */
    public static function reset_cache(): void {
        self::$cache = [];
    }

    /**
     * Whether the crev schema exists on this site yet.
     *
     * @return bool True once the 2026092900 upgrade savepoint has run.
     */
    private static function schema_ready(): bool {
        global $DB;
        return $DB->get_manager()->table_exists(self::TABLE);
    }

    /**
     * Read one course's revision row, memoized per request. Returns a synthetic, always-dirty
     * default when the schema does not exist yet or the course has no row of its own yet -- a
     * course with no row has never been merged/viewed, so it must never be treated as "fresh".
     *
     * @param int $courseid Course ID.
     * @return \stdClass Revision row with int courseid, datarev, dirty, lastviewed, lastbuilt and
     *      string gradefp.
     */
    public static function get(int $courseid): \stdClass {
        if (array_key_exists($courseid, self::$cache)) {
            return self::$cache[$courseid];
        }
        $default = (object) [
            'courseid' => $courseid, 'datarev' => 0, 'dirty' => 1,
            'gradefp' => '', 'lastviewed' => 0, 'lastbuilt' => 0,
        ];
        if (!self::schema_ready()) {
            return self::$cache[$courseid] = $default;
        }
        global $DB;
        $row = $DB->get_record(self::TABLE, ['courseid' => $courseid]);
        if (!$row) {
            return self::$cache[$courseid] = $default;
        }
        // $DB->get_record() returns every column as a string; cast the numeric ones back to int so
        // callers (and strict === comparisons in {@see snapshot}) get the types this docblock promises.
        $row->courseid = (int) $row->courseid;
        $row->datarev = (int) $row->datarev;
        $row->dirty = (int) $row->dirty;
        $row->lastviewed = (int) $row->lastviewed;
        $row->lastbuilt = (int) $row->lastbuilt;
        return self::$cache[$courseid] = $row;
    }

    /**
     * Bump one or more courses' data revision: insert a fresh row at datarev=1, or increment an
     * existing row's datarev, and mark it dirty either way. Called INSIDE the same transaction the
     * caller already uses to merge aggregate deltas for these courses.
     *
     * @param int[] $courseids Courses whose data actually changed.
     * @return void
     */
    public static function bump(array $courseids): void {
        if (!self::schema_ready() || !$courseids) {
            return;
        }
        global $DB;
        $now = time();
        foreach (array_unique($courseids) as $courseid) {
            $existing = $DB->get_record(self::TABLE, ['courseid' => $courseid], 'id, datarev');
            if ($existing) {
                $DB->update_record(self::TABLE, (object) [
                    'id' => $existing->id,
                    'datarev' => $existing->datarev + 1,
                    'dirty' => 1,
                    'timemodified' => $now,
                ]);
            } else {
                $DB->insert_record(self::TABLE, (object) [
                    'courseid' => $courseid, 'datarev' => 1, 'dirty' => 1,
                    'gradefp' => '', 'lastviewed' => 0, 'lastbuilt' => 0, 'timemodified' => $now,
                ]);
            }
            unset(self::$cache[$courseid]);
        }
    }

    /**
     * Bump EVERY course's datarev in one statement (purge_logs: deleting old daily/hourly rows
     * changes every course's long-window aggregates at once, e.g. findings' 360-day prior window).
     *
     * @return void
     */
    public static function bump_all(): void {
        if (!self::schema_ready()) {
            return;
        }
        global $DB;
        $DB->execute(
            'UPDATE {' . self::TABLE . '} SET datarev = datarev + 1, dirty = 1, timemodified = :now',
            ['now' => time()]
        );
        self::$cache = [];
    }

    /**
     * Delete a course's revision row (course deletion / whole-course privacy erasure).
     *
     * @param int $courseid Course ID.
     * @return void
     */
    public static function delete(int $courseid): void {
        if (!self::schema_ready()) {
            return;
        }
        global $DB;
        $DB->delete_records(self::TABLE, ['courseid' => $courseid]);
        unset(self::$cache[$courseid]);
    }

    /**
     * Flag a course dirty WITHOUT changing its datarev (e.g. "Actualizar ahora": the teacher wants
     * a fresh rebuild/`builtat` even if the underlying data has not changed since the last one).
     *
     * @param int $courseid Course ID.
     * @return void
     */
    public static function mark_dirty(int $courseid): void {
        if (!self::schema_ready()) {
            return;
        }
        global $DB;
        $existing = $DB->get_record(self::TABLE, ['courseid' => $courseid], 'id');
        if ($existing) {
            $DB->set_field(self::TABLE, 'dirty', 1, ['id' => $existing->id]);
        } else {
            self::insert_or_recover($courseid, (object) [
                'courseid' => $courseid, 'datarev' => 0, 'dirty' => 1,
                'gradefp' => '', 'lastviewed' => 0, 'lastbuilt' => 0, 'timemodified' => time(),
            ], 'dirty', 1);
        }
        unset(self::$cache[$courseid]);
    }

    /**
     * Insert a fresh revision row, recovering from a concurrent insert on the unique `courseid` key
     * instead of letting {@see \dml_write_exception} bubble up: {@see self::touch_viewed()} and
     * {@see self::mark_dirty()} both do a plain select-then-insert with no locking, so two requests
     * for a course with no row yet can both decide "insert a new one" and race each other. Whichever
     * insert loses the race falls back to updating the row the winner just created.
     *
     * @param int $courseid Course ID.
     * @param \stdClass $insertdata Full row to attempt inserting.
     * @param string $field Column to set on the winner's row if this insert lost the race.
     * @param int $value Value to set that column to.
     * @return void
     */
    private static function insert_or_recover(int $courseid, \stdClass $insertdata, string $field, int $value): void {
        global $DB;
        if ($DB->is_transaction_started()) {
            // Inside a transaction a failed insert would abort it on Postgres, so never rely on
            // catching one: check, then write.
            $existing = $DB->get_record(self::TABLE, ['courseid' => $courseid], 'id');
            if ($existing) {
                $DB->set_field(self::TABLE, $field, $value, ['id' => $existing->id]);
            } else {
                $DB->insert_record(self::TABLE, $insertdata);
            }
            return;
        }
        try {
            $DB->insert_record(self::TABLE, $insertdata);
        } catch (\dml_write_exception $exception) {
            $winner = $DB->get_record(self::TABLE, ['courseid' => $courseid], 'id');
            if ($winner) {
                $DB->set_field(self::TABLE, $field, $value, ['id' => $winner->id]);
            }
        }
    }

    /**
     * Record that a teacher just viewed this course's report, throttled to at most once per hour
     * (mirrors {@see \local_datacurso_heatmap\local\refresh}'s own per-course throttle convention) so
     * a busy course does not turn this into a write on every single page render.
     *
     * @param int $courseid Course ID.
     * @return void
     */
    public static function touch_viewed(int $courseid): void {
        if (!self::schema_ready()) {
            return;
        }
        global $DB;
        $now = time();
        $existing = $DB->get_record(self::TABLE, ['courseid' => $courseid], 'id, lastviewed');
        if ($existing) {
            if (($now - (int) $existing->lastviewed) < self::TOUCH_THROTTLE_SECONDS) {
                return;
            }
            $DB->set_field(self::TABLE, 'lastviewed', $now, ['id' => $existing->id]);
        } else {
            self::insert_or_recover($courseid, (object) [
                'courseid' => $courseid, 'datarev' => 0, 'dirty' => 1,
                'gradefp' => '', 'lastviewed' => $now, 'lastbuilt' => 0, 'timemodified' => $now,
            ], 'lastviewed', $now);
        }
        unset(self::$cache[$courseid]);
    }

    /**
     * Compare-and-clear: mark a course no longer dirty and record `lastbuilt`, but ONLY if its
     * datarev is still exactly what the builder read before it started computing -- if a concurrent
     * merge bumped it in the meantime, the dirty flag must survive so the next cron tick rebuilds
     * again against the newer data (avoids a lost-update race between a long-running builder and a
     * concurrent {@see self::bump()}).
     *
     * @param int $courseid Course ID.
     * @param int $datarev The datarev the builder read at the START of its build.
     * @return void
     */
    public static function clear_dirty_if(int $courseid, int $datarev): void {
        if (!self::schema_ready()) {
            return;
        }
        global $DB;
        $DB->execute(
            'UPDATE {' . self::TABLE . '} SET dirty = 0, lastbuilt = :now
              WHERE courseid = :courseid AND datarev = :datarev',
            ['now' => time(), 'courseid' => $courseid, 'datarev' => $datarev]
        );
        unset(self::$cache[$courseid]);
    }

    /**
     * Recompute and store each course's grade fingerprint, bumping any course whose fingerprint
     * changed since it was last stored -- a course grade change (or a gradebook recalculation)
     * invalidates cohort-derived snapshot content even when no new click/view/time event was ever
     * recorded.
     *
     * The fingerprint is `sha1(gi.timemodified, gi.needsupdate, MAX(gg.timemodified), COUNT(gg.id))`
     * over the course's own aggregate grade item, deliberately NOT a global `gg.timemodified > wm`
     * scan (`grade_grades` has no index that would make that cheap).
     *
     * @param int[] $courseids Candidate courses to check (never all courses site-wide).
     * @return void
     */
    public static function sync_grade_fingerprints(array $courseids): void {
        if (!self::schema_ready() || !$courseids) {
            return;
        }
        global $DB;
        foreach (array_unique($courseids) as $courseid) {
            $item = $DB->get_record('grade_items', ['courseid' => $courseid, 'itemtype' => 'course']);
            if (!$item) {
                continue;
            }
            $summary = $DB->get_record_sql(
                'SELECT MAX(timemodified) AS maxtm, COUNT(id) AS cnt FROM {grade_grades} WHERE itemid = :itemid',
                ['itemid' => $item->id]
            );
            $fingerprint = sha1(implode('|', [
                (int) $item->timemodified, (int) $item->needsupdate,
                (int) ($summary->maxtm ?? 0), (int) ($summary->cnt ?? 0),
            ]));
            $current = self::get($courseid);
            if ($fingerprint !== $current->gradefp) {
                self::bump([$courseid]);
                $row = $DB->get_record(self::TABLE, ['courseid' => $courseid], 'id');
                if ($row) {
                    $DB->set_field(self::TABLE, 'gradefp', $fingerprint, ['id' => $row->id]);
                }
                unset(self::$cache[$courseid]);
            }
        }
    }
}
