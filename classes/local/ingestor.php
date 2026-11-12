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
 * Validates and persists bounded, idempotent student event batches.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class ingestor {
    /** @var int Maximum events in one request of the event format sent by earlier tracker versions. */
    public const MAX_BATCH_SIZE = 100;

    /** @var int Maximum visit summaries in one request. The client keeps no more than this pending. */
    public const MAX_VISITS = 20;

    /** @var int Maximum frustration readings carried by one visit summary. */
    public const MAX_VISIT_FRUSTRATION = 20;

    /** @var string Pattern of a client-generated UUID. */
    private const UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i';

    /**
     * @var int Maximum accepted 'time' event value, in seconds.
     *
     * Was 60 when the tracker flushed one row every ~20s tick (accumulated time could never
     * exceed one short interval). Now that the tracker accumulates per-activity time client-side
     * and flushes once per {@see config::flush_interval()}, a single row can
     * legitimately represent up to one hour of continuous, uninterrupted activity on one cm — the
     * client itself caps accumulated seconds at this same value before enqueueing a row.
     */
    private const MAX_TIME_VALUE = 3600;

    /**
     * @var int Tolerance, in seconds, when comparing reported time with real elapsed time.
     *
     * Covers network jitter between two flushes: a flush received a few seconds late makes the
     * next interval look shorter than the time the browser legitimately measured.
     */
    public const ELAPSED_GRACE_SECONDS = 10;

    /**
     * @var int Minimum clicks in a rage-click burst.
     *
     * The tracker itself only ever sends a 'rageclick' once a burst crosses this threshold; this
     * is the server-side floor on the reported burst size, defense in depth against a modified or
     * malicious client.
     */
    private const MIN_RAGE_CLICKS = 3;

    /** @var int Sanity ceiling on a single reported rage-click burst size. */
    private const MAX_RAGE_CLICKS = 50;

    /**
     * @var array<string,string> Maps a raw `event_type` to the {@see config::VALID_TRACK_TYPES}
     * category an administrator actually toggles. 'rageclick' and 'deadclick' are both raw event
     * types belonging to the single 'frustration' category: there is no admin setting
     * to enable one without the other. 'click' is still validated, since cached scripts of earlier
     * tracker versions send it, but it is no longer a track type, so it is always dropped.
     */
    private const EVENT_CATEGORY = [
        'click' => 'click',
        'scroll' => 'scroll',
        'time' => 'time',
        'rageclick' => 'frustration',
        'deadclick' => 'frustration',
    ];

    /**
     * Require an actively enrolled student, excluding all report viewers and "Log in as" sessions.
     *
     * @param int $courseid Course being tracked.
     * @return \context_course Validated course context.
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
     * Save a batch of events in the format of earlier tracker versions.
     *
     * Still accepted so a browser with the previous script cached keeps working. The current
     * tracker sends {@see self::save_visits()}. Each event is stored as a one-segment visit keyed by
     * its own event id, so a retried event is stored once.
     *
     * Browser events are untrusted telemetry, not evidence of attendance. Identity and receipt
     * time are server-owned.
     *
     * @param int $courseid Course being tracked.
     * @param array $events JSON-decoded list of event arrays.
     * @return int Number of visit rows created or updated.
     */
    public static function save_batch(int $courseid, array $events): int {
        self::require_tracking_access($courseid);
        if (!array_is_list($events) || count($events) > self::MAX_BATCH_SIZE) {
            throw new \invalid_parameter_exception('Invalid event batch.');
        }
        foreach ($events as $index => $event) {
            if (is_array($event)) {
                // An event is the first and only segment of its own visit.
                $events[$index]['seq'] = 1;
                $events[$index]['slot'] = 'event';
            }
        }
        return self::store($courseid, $events);
    }

    /**
     * Save a list of per-visit summaries sent by the browser tracker.
     *
     * Each summary covers one segment of one page visit: the active seconds measured in that
     * segment, the deepest scroll reached so far (or null when it did not grow) and, only when
     * frustration capture is on, its rage and dead click readings. A visit is stored as one row:
     * its first segment creates the row and later segments update it in place. A segment at or
     * below the visit's last applied segment (a retry, or a beacon followed by the next visit's
     * resend) changes nothing.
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
        $events = [];
        foreach ($visits as $visit) {
            array_push($events, ...self::visit_events($visit));
        }
        return self::store($courseid, $events);
    }

    /**
     * Expand one untrusted visit summary into event arrays, validating its own structure.
     *
     * The returned events still go through {@see self::validate_event()} like any other event;
     * their `eventid` is the visit id and `seq` the segment number.
     *
     * @param mixed $visit Untrusted decoded summary.
     * @return array[] Event arrays, possibly empty.
     */
    private static function visit_events($visit): array {
        if (
            !is_array($visit) || !isset($visit['visitid'], $visit['seq']) ||
                !array_key_exists('seconds', $visit) || !array_key_exists('cmid', $visit) ||
                !is_string($visit['visitid']) || !preg_match(self::UUID_PATTERN, $visit['visitid']) ||
                !is_int($visit['seq']) || $visit['seq'] < 1 ||
                (!is_int($visit['seconds']) && !is_float($visit['seconds'])) ||
                $visit['seconds'] < 0 || $visit['seconds'] > self::MAX_TIME_VALUE ||
                (isset($visit['scroll']) && !is_int($visit['scroll']) && !is_float($visit['scroll'])) ||
                (isset($visit['chapterid']) && (!is_int($visit['chapterid']) || $visit['chapterid'] < 0)) ||
                (isset($visit['frustration']) && (!is_array($visit['frustration']) ||
                    !array_is_list($visit['frustration']) ||
                    count($visit['frustration']) > self::MAX_VISIT_FRUSTRATION))
        ) {
            throw new \invalid_parameter_exception('Invalid heatmap visit.');
        }

        $events = [];
        $add = function (string $slot, string $type, $value, ?string $kind = null) use (&$events, $visit): void {
            $event = [
                'eventid' => $visit['visitid'],
                'seq' => $visit['seq'],
                'slot' => $slot,
                'event_type' => $type,
                'cmid' => $visit['cmid'],
                'chapterid' => $visit['chapterid'] ?? 0,
                'value' => $value,
            ];
            if ($kind !== null) {
                $event['element_kind'] = $kind;
            }
            $events[] = $event;
        };
        if ($visit['seconds'] >= 0.01) {
            $add('time', 'time', $visit['seconds']);
        }
        if (isset($visit['scroll'])) {
            $add('scroll', 'scroll', $visit['scroll']);
        }
        foreach ($visit['frustration'] ?? [] as $index => $reading) {
            if (
                !is_array($reading) || !isset($reading['event_type'], $reading['value'], $reading['element_kind']) ||
                    !in_array($reading['event_type'], ['rageclick', 'deadclick'], true) ||
                    !is_string($reading['element_kind'])
            ) {
                throw new \invalid_parameter_exception('Invalid heatmap visit.');
            }
            $add('frustration-' . $index, $reading['event_type'], $reading['value'], $reading['element_kind']);
        }
        return $events;
    }

    /**
     * Validate a list of untrusted events and fold them into one row per visit for the current user.
     *
     * The caller has already checked tracking access and the list's shape and size. Each event
     * carries its visit (`eventid`), segment (`seq`) and slot within the segment.
     *
     * @param int $courseid Course being tracked.
     * @param array[] $events Untrusted event arrays.
     * @return int Number of visit rows created or updated.
     */
    private static function store(int $courseid, array $events): int {
        global $DB, $USER;

        if (!$events) {
            return 0;
        }
        if (!\local_datacurso_heatmap\local\config::is_enabled()) {
            // Ignored, not rejected: a client that has not reloaded its config yet is not abusive.
            // This global-off precedence check stays FIRST, ahead of the per-course availability
            // check below (a client is never told which of the two reasons applies).
            return 0;
        }
        // Availability first (errornotavailable), then the user's consent (errornoconsent).
        \local_datacurso_heatmap\local\trackable::require_trackable((int) $USER->id, $courseid);

        $now = time();
        $visits = self::fold_segments($courseid, $events);
        if (!$visits) {
            return 0;
        }
        $visits = self::resolve_chapters($courseid, $visits);

        $factory = \core\lock\lock_config::get_lock_factory('local_datacurso_heatmap');
        $lock = $factory->get_lock('ingest-user-' . $USER->id, 2);
        if (!$lock) {
            throw new \moodle_exception('errorbusy', 'local_datacurso_heatmap');
        }

        try {
            $changes = self::apply_to_stored($visits, (int) $USER->id);
            if (!$changes) {
                return 0;
            }

            $changes = self::cap_time_to_elapsed($changes, (int) $USER->id, $now);
            if (!$changes) {
                return 0;
            }

            // Per user across every course: enrolment in many courses must not multiply the limit.
            $recent = $DB->count_records_select(
                'local_datacurso_heatmap_logs',
                'userid = :userid AND timemodified >= :since',
                ['userid' => $USER->id, 'since' => $now - MINSECS]
            );
            if ($recent + count($changes) > \local_datacurso_heatmap\local\config::rate_limit()) {
                throw new \moodle_exception('errorratelimit', 'local_datacurso_heatmap');
            }

            $transaction = $DB->start_delegated_transaction();
            try {
                self::write_changes($changes, $courseid, (int) $USER->id, $now);
                $transaction->allow_commit();
            } catch (\Throwable $exception) {
                // Rollback rethrows, before the outer finally releases our ingestion lock.
                $transaction->rollback($exception);
            }
            return count($changes);
        } finally {
            $lock->release();
        }
    }

    /**
     * Validate every event and fold the tracked ones into per-visit segment totals.
     *
     * An event type the administrator disabled is dropped (cached client JS may still send it),
     * but its structure is still validated, so a malformed batch is never partially accepted. A
     * slot repeated within the request counts once.
     *
     * @param int $courseid Validated course.
     * @param array[] $events Untrusted event arrays carrying `seq` and `slot`.
     * @return array<string,array> Visit id => ['cmid' => ?int, 'chapterid' => int, 'segments' => [seq => totals]].
     */
    private static function fold_segments(int $courseid, array $events): array {
        global $USER;

        $modules = get_fast_modinfo($courseid, $USER->id)->get_cms();
        $trackedtypes = \local_datacurso_heatmap\local\config::track_types();
        $visits = [];
        $seen = [];
        foreach ($events as $event) {
            $record = self::validate_event($event, $modules);
            $category = self::EVENT_CATEGORY[$record->event_type];
            if (!in_array($category, $trackedtypes, true)) {
                // Dropped: a disabled type, or a click from a cached script.
                continue;
            }
            $key = $record->visitid . '|' . $event['seq'] . '|' . ($event['slot'] ?? 'event');
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            if (!isset($visits[$record->visitid])) {
                $visits[$record->visitid] = ['cmid' => $record->cmid, 'chapterid' => (int) ($event['chapterid'] ?? 0),
                    'segments' => []];
            } else if ($visits[$record->visitid]['cmid'] !== $record->cmid) {
                throw new \invalid_parameter_exception('Invalid heatmap visit.');
            }
            $seq = (int) $event['seq'];
            $segment = $visits[$record->visitid]['segments'][$seq] ??
                ['seconds' => 0.0, 'scroll' => 0, 'rageclicks' => 0, 'deadclicks' => 0];
            if ($record->event_type === 'time') {
                $segment['seconds'] += $record->value;
            } else if ($record->event_type === 'scroll') {
                $segment['scroll'] = max($segment['scroll'], (int) round($record->value));
            } else if ($record->event_type === 'rageclick') {
                $segment['rageclicks']++;
            } else {
                $segment['deadclicks']++;
            }
            $visits[$record->visitid]['segments'][$seq] = $segment;
        }
        return $visits;
    }

    /**
     * Keep a visit's book chapter only when it is a chapter of that visit's own book.
     *
     * The chapter comes from the browser, so it is untrusted: a chapter of another book, a deleted
     * chapter or a chapter on an activity that is not a book is dropped (the visit is still kept,
     * as time on the activity as a whole).
     *
     * @param int $courseid Validated course.
     * @param array $visits Output of {@see self::fold_segments()}.
     * @return array The same visits, each with a trusted chapter id (0 = none).
     */
    private static function resolve_chapters(int $courseid, array $visits): array {
        global $DB, $USER;

        $chapterids = array_values(array_unique(array_filter(array_column($visits, 'chapterid'))));
        if (!$chapterids) {
            return $visits;
        }
        $modules = get_fast_modinfo($courseid, $USER->id)->get_cms();
        $bookofchapter = $DB->get_records_list('book_chapters', 'id', $chapterids, '', 'id, bookid');
        foreach ($visits as $visitid => $visit) {
            $chapterid = $visit['chapterid'];
            if (!$chapterid) {
                continue;
            }
            $cm = $visit['cmid'] !== null ? ($modules[$visit['cmid']] ?? null) : null;
            $chapter = $bookofchapter[$chapterid] ?? null;
            if (!$cm || $cm->modname !== 'book' || !$chapter || (int) $chapter->bookid !== (int) $cm->instance) {
                $visits[$visitid]['chapterid'] = 0;
            }
        }
        return $visits;
    }

    /**
     * Compare folded visits with their stored rows and keep only what is new.
     *
     * Must run under the per-user ingestion lock.
     *
     * @param array $visits Output of {@see self::fold_segments()}.
     *      Shape: array<string,array>.
     * @param int $userid Authenticated user.
     * @return array<string,\stdClass> Visit id => change (existing row id or 0, cmid, increments, new lastseq).
     */
    private static function apply_to_stored(array $visits, int $userid): array {
        global $DB;

        [$insql, $params] = $DB->get_in_or_equal(array_keys($visits), SQL_PARAMS_NAMED, 'visit');
        $params['userid'] = $userid;
        $stored = [];
        $rows = $DB->get_records_select(
            'local_datacurso_heatmap_logs',
            "userid = :userid AND visitid $insql",
            $params,
            '',
            'id, visitid, cmid, lastseq, seconds, maxscroll, rageclicks, deadclicks'
        );
        foreach ($rows as $row) {
            $stored[$row->visitid] = $row;
        }

        $changes = [];
        foreach ($visits as $visitid => $visit) {
            $row = $stored[$visitid] ?? null;
            if ($row && ($row->cmid === null ? null : (int) $row->cmid) !== $visit['cmid']) {
                throw new \invalid_parameter_exception('Invalid heatmap visit.');
            }
            $lastseq = $row ? (int) $row->lastseq : 0;
            ksort($visit['segments']);
            $change = (object) ['row' => $row, 'cmid' => $visit['cmid'], 'chapterid' => $visit['chapterid'], 'seconds' => 0.0,
                'scroll' => 0,
                'rageclicks' => 0, 'deadclicks' => 0, 'lastseq' => $lastseq];
            foreach ($visit['segments'] as $seq => $segment) {
                if ($seq <= $lastseq) {
                    continue;
                }
                $change->seconds += $segment['seconds'];
                $change->scroll = max($change->scroll, $segment['scroll']);
                $change->rageclicks += $segment['rageclicks'];
                $change->deadclicks += $segment['deadclicks'];
                $change->lastseq = $seq;
            }
            if ($change->lastseq > $lastseq) {
                $changes[$visitid] = $change;
            }
        }
        return $changes;
    }

    /**
     * Insert the new visit rows and update the existing ones in place.
     *
     * Only the measured fields are written on an update, never the merged counters the
     * aggregation owns, so a concurrent aggregation run cannot lose either side's write.
     *
     * @param array $changes Output of {@see self::apply_to_stored()}, time already capped.
     *      Shape: array<string,\stdClass>.
     * @param int $courseid Course being tracked.
     * @param int $userid Authenticated user.
     * @param int $now Server receipt time.
     * @return void
     */
    private static function write_changes(array $changes, int $courseid, int $userid, int $now): void {
        global $DB;

        $inserts = [];
        foreach ($changes as $visitid => $change) {
            $row = $change->row;
            if ($row) {
                $DB->update_record('local_datacurso_heatmap_logs', (object) [
                    'id' => $row->id,
                    'lastseq' => $change->lastseq,
                    'seconds' => round((float) $row->seconds + $change->seconds, 2),
                    'maxscroll' => max((int) $row->maxscroll, $change->scroll),
                    'rageclicks' => (int) $row->rageclicks + $change->rageclicks,
                    'deadclicks' => (int) $row->deadclicks + $change->deadclicks,
                    'timemodified' => $now,
                ]);
                continue;
            }
            $inserts[] = (object) [
                'courseid' => $courseid,
                'userid' => $userid,
                'cmid' => $change->cmid,
                'chapterid' => $change->chapterid,
                'visitid' => $visitid,
                'lastseq' => $change->lastseq,
                'seconds' => round($change->seconds, 2),
                'maxscroll' => $change->scroll,
                'rageclicks' => $change->rageclicks,
                'deadclicks' => $change->deadclicks,
                'timecreated' => $now,
                'timemodified' => $now,
            ];
        }
        if ($inserts) {
            $DB->insert_records('local_datacurso_heatmap_logs', $inserts);
        }
    }

    /**
     * Trim reported time so a user's total never exceeds the real time that has elapsed.
     *
     * The browser only accrues time while its tab is visible and focused, so one person can never
     * be active for longer than the wall-clock time between two reports, across every course.
     * The budget is the time since the latest of: the user's last accepted time report, the
     * current login, or one hour ago ({@see self::MAX_TIME_VALUE}), plus a small grace for
     * network jitter. Visits are trimmed in request order; a visit left with nothing new is dropped.
     *
     * Must run under the per-user ingestion lock, after already applied segments were removed.
     *
     * @param array $changes Pending changes keyed by visit id.
     *      Shape: array<string,\stdClass>.
     * @param int $userid Authenticated user.
     * @param int $now Server receipt time.
     * @return array<string,\stdClass> Changes with their time trimmed to the budget.
     */
    private static function cap_time_to_elapsed(array $changes, int $userid, int $now): array {
        global $DB, $USER;

        $hastime = false;
        foreach ($changes as $change) {
            $hastime = $hastime || $change->seconds > 0;
        }
        if (!$hastime) {
            return $changes;
        }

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
        $lastreport = $latest ? (int) reset($latest)->timemodified : 0;
        $since = max($lastreport, (int) ($USER->currentlogin ?? 0), $now - self::MAX_TIME_VALUE);
        $budget = max(0, $now - $since) + self::ELAPSED_GRACE_SECONDS;

        foreach ($changes as $visitid => $change) {
            if ($change->seconds <= 0) {
                continue;
            }
            $value = round(min($change->seconds, $budget), 2);
            $change->seconds = $value < 0.01 ? 0.0 : $value;
            $budget -= $change->seconds;
            if (!$change->seconds && !$change->scroll && !$change->rageclicks && !$change->deadclicks) {
                // Only time was new, and none of it fits the budget.
                unset($changes[$visitid]);
            }
        }
        return $changes;
    }

    /**
     * Validate an event before writing anything, discarding arbitrary DOM data.
     *
     * @param mixed $event Untrusted decoded event.
     * @param \cm_info[] $modules Course module information for this student.
     * @return \stdClass Safe record: visitid, cmid, event_type and value.
     */
    private static function validate_event($event, array $modules): \stdClass {
        if (
            !is_array($event) || !isset($event['eventid'], $event['event_type'], $event['value']) ||
                !array_key_exists('cmid', $event) || !is_string($event['eventid']) ||
                !preg_match(self::UUID_PATTERN, $event['eventid']) ||
                !is_string($event['event_type']) || !array_key_exists($event['event_type'], self::EVENT_CATEGORY) ||
                (!is_int($event['value']) && !is_float($event['value'])) || !is_finite((float) $event['value'])
        ) {
            throw new \invalid_parameter_exception('Invalid heatmap event.');
        }

        // Earlier tracker versions sent a selector: it is still checked, then discarded. Nothing
        // from the page (selectors, text, URLs, form fields or coordinates) is ever stored.
        if (
            array_key_exists('element_selector', $event) &&
                (!is_string($event['element_selector']) || strlen($event['element_selector']) > 255)
        ) {
            throw new \invalid_parameter_exception('Invalid heatmap selector.');
        }

        $isfrustration = self::EVENT_CATEGORY[$event['event_type']] === 'frustration';

        $cmid = $event['cmid'];
        if ($isfrustration && $cmid === null) {
            // A frustration event is always about a specific activity's content; there
            // is no course-page equivalent the way scroll/time have one.
            throw new \invalid_parameter_exception('Invalid heatmap activity.');
        }
        if (
            $cmid !== null && (!is_int($cmid) || $cmid <= 0 || !isset($modules[$cmid]) ||
                !$modules[$cmid]->uservisible || $modules[$cmid]->deletioninprogress)
        ) {
            throw new \invalid_parameter_exception('Invalid heatmap activity.');
        }

        // Closed Vocabulary Enforcement: only for frustration events, and only this coarse
        // category -- never a selector, DOM path or text content -- is accepted. It is checked as
        // part of the input contract; a visit row stores only the counts.
        if ($isfrustration) {
            if (
                !isset($event['element_kind']) || !is_string($event['element_kind']) ||
                    !in_array($event['element_kind'], \local_datacurso_heatmap\local\config::VALID_ELEMENT_KINDS, true)
            ) {
                throw new \invalid_parameter_exception('Invalid heatmap element kind.');
            }
        } else if (array_key_exists('element_kind', $event) && $event['element_kind'] !== null) {
            // A non-frustration event carrying an element kind is malformed, not merely ignorable.
            throw new \invalid_parameter_exception('Invalid heatmap element kind.');
        }

        $value = (float) $event['value'];
        if (
            ($event['event_type'] === 'click' && ($cmid === null || $value !== 1.0)) ||
                ($event['event_type'] === 'scroll' && ($value < 0 || $value > 100)) ||
                ($event['event_type'] === 'time' && ($value < 0.01 || $value > self::MAX_TIME_VALUE)) ||
                ($event['event_type'] === 'rageclick' &&
                    ($value < self::MIN_RAGE_CLICKS || $value > self::MAX_RAGE_CLICKS)) ||
                ($event['event_type'] === 'deadclick' && $value !== 1.0)
        ) {
            throw new \invalid_parameter_exception('Invalid heatmap value.');
        }

        return (object) [
            'visitid' => strtolower($event['eventid']),
            'cmid' => $cmid,
            'event_type' => $event['event_type'],
            'value' => round($value, 2),
        ];
    }
}
