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

namespace local_datacurso_heatmap\task;

use local_datacurso_heatmap\local\availability;
use local_datacurso_heatmap\local\consent;
use local_datacurso_heatmap\local\course_revision;
use local_datacurso_heatmap\local\population;
use local_datacurso_heatmap\local\snapshot;
use local_datacurso_heatmap\local\snapshot_builder;

/**
 * Off-request snapshot rebuild, queued by {@see \local_datacurso_heatmap\local\snapshot::fetch()} for
 * a stale row (dedupe: `queue_adhoc_task($task, true)`) or a missing one that could not be computed
 * inline (all compute slots busy, or a custom range over 31 days).
 *
 * Customdata: `{courseid, groupid, tz, lang, mode: 'bundle'|'custom', viewkey?}`. `'bundle'` rebuilds
 * the whole groupid=0 standard bundle via {@see snapshot_builder::build_course()}; `'custom'`
 * recomputes and persists exactly ONE full viewkey (any group, standard id or custom range alike).
 * Deliberately does NOT take the aggregate lock: it is a lightweight, per-key
 * rebuild, never a full re-aggregation.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class snapshot_build_adhoc extends \core\task\adhoc_task {
    /** @var int Maximum times a build that found every compute slot busy re-queues itself. */
    private const MAX_ATTEMPTS = 5;

    /** @var int Base delay, in seconds, before a re-queued attempt runs (multiplied by attempt). */
    private const RETRY_DELAY_SECONDS = 30;

    /**
     * Dispatch on the queued customdata; a no-op if the course no longer exists or the snapshot
     * layer is unavailable (kill switch flipped after this task was queued, or no schema yet).
     *
     * @return void
     */
    public function execute(): void {
        global $DB;

        // One cron process runs many tasks: never trust per-request statics from an earlier one
        // (a stale crev memo would persist rows under an outdated datarev, a stale population
        // memo would count a group's old members).
        snapshot::reset_request_state();
        course_revision::reset_cache();
        population::reset_cache();
        availability::reset_cache();
        consent::reset_cache();
        if (!snapshot::available()) {
            return;
        }
        $data = (object) $this->get_custom_data();
        $courseid = (int) ($data->courseid ?? 0);
        $course = $DB->get_record('course', ['id' => $courseid]);
        if (!$course) {
            return;
        }
        // Availability: a queued build for a course disabled after it was
        // queued simply no-ops; it is never re-queued (there is nothing to retry).
        if (!availability::is_enabled((int) $course->id, (int) $course->category)) {
            return;
        }

        $groupid = (int) ($data->groupid ?? 0);
        try {
            $timezone = new \DateTimeZone((string) ($data->tz ?? 'UTC'));
        } catch (\Exception $exception) {
            $timezone = \core_date::get_server_timezone_object();
        }
        $mode = $data->mode ?? 'bundle';
        $lang = (string) ($data->lang ?? '');
        if ($lang === '' || !get_string_manager()->translation_exists($lang, false)) {
            $lang = current_language();
        }

        if ($mode === 'bundle') {
            // Build in the requesting viewer's language, so the findings rows land on the exact
            // `tz|lang` variant that viewer's next fetch() looks for.
            $previouslang = force_current_language($lang);
            try {
                $built = snapshot_builder::build_course($course, $timezone);
            } finally {
                force_current_language($previouslang);
            }
            if (!$built) {
                $this->requeue();
            }
            return;
        }

        $this->build_single_key($course, $groupid, $timezone, $data->viewkey ?? null, $lang);
    }

    /**
     * Recompute and persist exactly one full viewkey via the shared single-key rebuild
     * (fix/pending-inline: {@see snapshot::status()} now reuses the exact same
     * {@see snapshot_builder::build_single_key()} for its own inline-on-poll attempt).
     *
     * @param \stdClass $course Course record.
     * @param int $groupid Group ID.
     * @param \DateTimeZone $timezone Explicit build timezone.
     * @param ?string $fullkey Full "kind:id" viewkey; a no-op if malformed or missing.
     * @param string $lang Language for the findings variant (its `text` is localized).
     * @return void
     */
    private function build_single_key(
        \stdClass $course,
        int $groupid,
        \DateTimeZone $timezone,
        ?string $fullkey,
        string $lang,
    ): void {
        $result = snapshot_builder::build_single_key($course, $groupid, $timezone, $fullkey, $lang);
        if ($result === null) {
            // Every slot busy (or this exact key is already being computed elsewhere).
            $this->requeue();
        }
    }

    /**
     * Re-queue this same build a little later when it could not get a compute slot, up to
     * {@see self::MAX_ATTEMPTS} times -- otherwise a "Calculando..." tab would poll until its own
     * timeout for a build that silently never happened.
     *
     * @return void
     */
    private function requeue(): void {
        $data = (array) $this->get_custom_data();
        $attempt = (int) ($data['attempt'] ?? 0) + 1;
        if ($attempt > self::MAX_ATTEMPTS) {
            return;
        }
        $data['attempt'] = $attempt;
        $task = new self();
        $task->set_custom_data($data);
        $task->set_next_run_time(time() + self::RETRY_DELAY_SECONDS * $attempt);
        \core\task\manager::queue_adhoc_task($task, true);
    }
}
