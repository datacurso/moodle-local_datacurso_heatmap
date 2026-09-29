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
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle. If not, see <http://www.gnu.org/licenses/>.

namespace local_datacurso_heatmap\task;

use local_datacurso_heatmap\local\availability;
use local_datacurso_heatmap\local\calendar;
use local_datacurso_heatmap\local\cohorts;
use local_datacurso_heatmap\local\compute_guard;
use local_datacurso_heatmap\local\consent;
use local_datacurso_heatmap\local\course_revision;
use local_datacurso_heatmap\local\findings;
use local_datacurso_heatmap\local\report;
use local_datacurso_heatmap\local\snapshot;
use local_datacurso_heatmap\local\snapshot_builder;
use local_datacurso_heatmap\local\viewkey;

/**
 * Off-request snapshot rebuild, queued by {@see \local_datacurso_heatmap\local\snapshot::fetch()} for
 * a stale row (dedupe: `queue_adhoc_task($task, true)`) or a missing one that could not be computed
 * inline (all compute slots busy, or a custom range over 31 days).
 *
 * Customdata: `{courseid, groupid, tz, lang, mode: 'bundle'|'custom', viewkey?}`. `'bundle'` rebuilds
 * the whole groupid=0 standard bundle via {@see snapshot_builder::build_course()}; `'custom'`
 * recomputes and persists exactly ONE full viewkey (any group, standard id or custom range alike).
 * Deliberately does NOT take the aggregate lock (design/New classes): it is a lightweight, per-key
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
        // (a stale crev memo would persist rows under an outdated datarev).
        snapshot::reset_request_state();
        course_revision::reset_cache();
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
        // Availability (design/Enforcement #8): a queued build for a course disabled after it was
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
     * Recompute and persist exactly one full viewkey, under one compute slot + its single-flight
     * key lock (same bound as an inline web compute, {@see compute_guard::run()}).
     *
     * @param \stdClass $course Course record.
     * @param int $groupid Group ID.
     * @param \DateTimeZone $timezone Explicit build timezone.
     * @param ?string $fullkey Full "kind:id" viewkey; a no-op if malformed or missing.
     * @param string $lang Language for the findings variant (its `text` is localized).
     * @return void
     */
    private function build_single_key(\stdClass $course, int $groupid, \DateTimeZone $timezone, ?string $fullkey, string $lang): void {
        if (!$fullkey || !str_contains($fullkey, ':')) {
            return;
        }
        [$kind, $id] = explode(':', $fullkey, 2);

        if ($kind === 'cohortmeta') {
            $window = ['start' => 0, 'end' => 0];
        } else {
            try {
                $window = viewkey::window($course, $id, $timezone);
            } catch (\moodle_exception $exception) {
                return;
            }
        }

        // Read datarev BEFORE computing (same rule as snapshot_builder::build_course()): a merge
        // that lands mid-compute must leave this row stale, never mislabelled fresh.
        course_revision::reset_cache();
        $crev = course_revision::get($course->id);
        $variant = snapshot::variant($kind, $timezone, $lang);
        $started = microtime(true);

        $result = compute_guard::run($course->id . ':' . $groupid . ':' . $fullkey . ':' . $variant,
            function () use ($kind, $course, $window, $groupid, $lang) {
                $previouslang = force_current_language($lang);
                snapshot::set_building(true);
                try {
                    return $this->compute_one($kind, $course, $window, $groupid) ?? false;
                } finally {
                    snapshot::set_building(false);
                    force_current_language($previouslang);
                }
            });
        if ($result === null) {
            // Every slot busy (or this exact key is already being computed elsewhere).
            $this->requeue();
            return;
        }
        if ($result === false) {
            return;
        }

        snapshot::persist($course->id, $groupid, $fullkey, $variant,
            $window['start'], $window['end'], (int) $crev->datarev, (int) $course->cacherev,
            snapshot::settings_hash(), $result, (int) round((microtime(true) - $started) * 1000));
    }

    /**
     * Compute one kind's PERSISTED payload over an already-resolved window: the same shape
     * {@see snapshot::fetch()} stores for that kind (matrix = the whole {all,high,risk} bundle,
     * calgrid = the raw hourly payload), never a view-time rendering of it.
     *
     * @param string $kind One of 'matrix', 'findings', 'calgrid', 'caltrend', 'cohortmeta'.
     * @param \stdClass $course Course record.
     * @param array{start:int,end:int} $window Resolved window.
     * @param int $groupid Group ID.
     * @return ?array The computed data, or null for an unrecognized kind.
     */
    private function compute_one(string $kind, \stdClass $course, array $window, int $groupid): ?array {
        switch ($kind) {
            case 'matrix':
                return report::matrix_bundle($course, $window['start'], $window['end'], $groupid);
            case 'findings':
                return findings::compute($course, $window['start'], $window['end'], $groupid);
            case 'calgrid':
                return calendar::grid_payload($course, $window['start'], $window['end'], $groupid);
            case 'caltrend':
                return calendar::daily_trend($course, $window['start'], $window['end'], $groupid);
            case 'cohortmeta':
                return cohorts::meta($course->id, $groupid);
            default:
                return null;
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
