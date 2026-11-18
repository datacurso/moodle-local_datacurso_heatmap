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

use local_datacurso_heatmap\local\ingest\chapter_resolver;
use local_datacurso_heatmap\local\ingest\rate_limit;
use local_datacurso_heatmap\local\ingest\segment_folder;
use local_datacurso_heatmap\local\ingest\time_budget;
use local_datacurso_heatmap\local\ingest\visit_store;
use local_datacurso_heatmap\local\ingest\visit_summary;

/**
 * Entry point that stores the visit summaries of the browser tracker for the current user.
 *
 * Browser summaries are untrusted telemetry, not evidence of attendance: identity and receipt
 * time are server-owned. The steps live in {@see \local_datacurso_heatmap\local\ingest}:
 * structure checks, reading validation, folding, chapter checks, merging with the stored rows,
 * the elapsed-time budget and the rate limit.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class ingestor {
    /** @var int Maximum visit summaries in one request. The client keeps no more than this pending. */
    public const MAX_VISITS = 20;

    /** @var int Seconds to wait for the per-user ingestion lock. */
    private const LOCK_TIMEOUT = 2;

    /**
     * Require an actively enrolled student, excluding all report viewers and "Log in as" sessions.
     *
     * @param int $courseid Course being tracked.
     * @return \context_course Validated course context.
     * @throws \required_capability_exception When the user is not a tracked student of the course.
     */
    public static function require_tracking_access(int $courseid): \context_course {
        global $USER;

        $context = \context_course::instance($courseid);
        if (
            $courseid == SITEID || !isloggedin() || isguestuser() || \core\session\manager::is_loggedinas() ||
                is_role_switched($courseid) || !empty($USER->suspended) ||
                !empty($USER->deleted) || !is_enrolled($context, $USER, '', true) ||
                !has_capability('local/datacurso_heatmap:track', $context) ||
                has_capability('local/datacurso_heatmap:viewreport', $context)
        ) {
            throw new \required_capability_exception($context, 'local/datacurso_heatmap:track', 'nopermissions', '');
        }
        return $context;
    }

    /**
     * Save a list of per-visit summaries sent by the browser tracker.
     *
     * A visit is stored as one row: its first segment creates the row and later segments update
     * it in place. A segment at or below the visit's last applied segment (a retry, or a beacon
     * followed by the next visit's resend) changes nothing.
     *
     * @param int $courseid Course being tracked.
     * @param array $visits JSON-decoded list of visit summaries.
     * @return int Number of visit rows created or updated.
     */
    public static function save_visits(int $courseid, array $visits): int {
        self::require_tracking_access($courseid);
        if (!array_is_list($visits) || count($visits) > self::MAX_VISITS) {
            throw new \invalid_parameter_exception('Invalid visit list.');
        }
        $readings = [];
        foreach ($visits as $visit) {
            $expanded = visit_summary::expand($visit);
            array_push($readings, ...$expanded);
        }
        return self::store($courseid, $readings);
    }

    /**
     * Validate the readings and fold them into one row per visit for the current user.
     *
     * The caller has already checked tracking access and the list's shape and size.
     *
     * @param int $courseid Course being tracked.
     * @param array[] $readings Untrusted readings from {@see visit_summary::expand()}.
     * @return int Number of visit rows created or updated.
     */
    private static function store(int $courseid, array $readings): int {
        global $USER;

        if (!$readings) {
            return 0;
        }
        if (!config::is_enabled()) {
            // Ignored, not rejected: a page that has not reloaded its config yet is not abusive.
            // This global-off check stays first, ahead of the per-course availability check
            // below (a client is never told which of the two reasons applies).
            return 0;
        }
        $userid = (int) $USER->id;
        // Availability first (errornotavailable), then the user's consent (errornoconsent).
        trackable::require_trackable($userid, $courseid);

        $now = time();
        $visits = segment_folder::fold($courseid, $readings);
        if (!$visits) {
            return 0;
        }
        $visits = chapter_resolver::resolve($courseid, $visits);

        $factory = \core\lock\lock_config::get_lock_factory('local_datacurso_heatmap');
        $lock = $factory->get_lock('ingest-user-' . $userid, self::LOCK_TIMEOUT);
        if (!$lock) {
            throw new \moodle_exception('errorbusy', 'local_datacurso_heatmap');
        }
        try {
            $changes = visit_store::pending_changes($visits, $userid);
            $changes = time_budget::cap($changes, $userid, $now);
            if (!$changes) {
                return 0;
            }
            $count = count($changes);
            rate_limit::require_within($userid, $count, $now);
            self::write_in_transaction($changes, $courseid, $userid, $now);
            return $count;
        } finally {
            $lock->release();
        }
    }

    /**
     * Write the changes in one delegated transaction.
     *
     * @param array $changes Changes with their time already capped.
     *      Shape: array<string,\stdClass>.
     * @param int $courseid Course being tracked.
     * @param int $userid Authenticated user.
     * @param int $now Server receipt time.
     * @return void
     */
    private static function write_in_transaction(array $changes, int $courseid, int $userid, int $now): void {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        try {
            visit_store::write($changes, $courseid, $userid, $now);
            $transaction->allow_commit();
        } catch (\Throwable $exception) {
            // Rollback rethrows, before the caller releases the ingestion lock.
            $transaction->rollback($exception);
        }
    }
}
