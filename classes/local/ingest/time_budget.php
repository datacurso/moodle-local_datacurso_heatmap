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

namespace local_datacurso_heatmap\local\ingest;

/**
 * Trims reported time so a user's total never exceeds the real time that has elapsed.
 *
 * The browser only accrues time while its tab is visible and focused, so one person can never be
 * active for longer than the wall-clock time between two reports, across every course.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class time_budget {
    /**
     * @var int Tolerance, in seconds, when comparing reported time with real elapsed time.
     *
     * Covers network jitter between two sends: a send received a few seconds late makes the next
     * interval look shorter than the time the browser legitimately measured.
     */
    public const ELAPSED_GRACE_SECONDS = 10;

    /**
     * Trim the time of pending changes to the user's elapsed-time budget.
     *
     * The budget is the time since the latest of: the user's last accepted time report, the
     * current login, or one hour ago ({@see reading_validator::MAX_TIME_VALUE}), plus a small
     * grace for network jitter. Visits are trimmed in send order; a visit left with nothing new
     * is dropped.
     *
     * Must run under the per-user ingestion lock, after already applied segments were removed.
     *
     * @param array $changes Output of {@see visit_store::pending_changes()}.
     *      Shape: array<string,\stdClass>.
     * @param int $userid Authenticated user.
     * @param int $now Server receipt time.
     * @return array<string,\stdClass> Changes with their time trimmed to the budget.
     */
    public static function cap(array $changes, int $userid, int $now): array {
        if (!self::has_time($changes)) {
            return $changes;
        }

        $budget = self::budget($userid, $now);
        foreach ($changes as $visitid => $change) {
            if ($change->seconds <= 0) {
                continue;
            }
            $value = min($change->seconds, $budget);
            $value = round($value, 2);
            $change->seconds = $value;
            if ($value < 0.01) {
                $change->seconds = 0.0;
            }
            $budget -= $change->seconds;
            if (!$change->seconds && !$change->scroll && !$change->rageclicks && !$change->deadclicks) {
                // Only time was new, and none of it fits the budget.
                unset($changes[$visitid]);
            }
        }
        return $changes;
    }

    /**
     * Whether any pending change carries time.
     *
     * @param array $changes Pending changes.
     *      Shape: array<string,\stdClass>.
     * @return bool
     */
    private static function has_time(array $changes): bool {
        foreach ($changes as $change) {
            if ($change->seconds > 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Seconds the user may still report now.
     *
     * @param int $userid Authenticated user.
     * @param int $now Server receipt time.
     * @return int
     */
    private static function budget(int $userid, int $now): int {
        global $DB, $USER;

        // Newest first with a limit, rather than MAX(): the userid-timemodified index is read
        // backwards and stops at the first visit with time, instead of visiting all of them.
        $latest = $DB->get_records_sql(
            "SELECT id, timemodified
               FROM {local_datacurso_heatmap_logs}
              WHERE userid = :userid AND seconds > 0
           ORDER BY timemodified DESC, id DESC",
            ['userid' => $userid],
            0,
            1
        );
        $lastreport = 0;
        if ($latest) {
            $first = reset($latest);
            $lastreport = (int) $first->timemodified;
        }
        $currentlogin = $USER->currentlogin ?? 0;
        $since = max($lastreport, (int) $currentlogin, $now - reading_validator::MAX_TIME_VALUE);
        $elapsed = max(0, $now - $since);
        return $elapsed + self::ELAPSED_GRACE_SECONDS;
    }
}
