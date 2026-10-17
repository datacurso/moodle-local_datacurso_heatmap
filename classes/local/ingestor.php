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
     * to enable one without the other.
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
     * Save a fully validated batch. Identity and receipt time are server-owned.
     *
     * Browser events are untrusted telemetry, not evidence of attendance.
     * A shared Moodle lock plus a unique key makes beacon/fetch retries safe.
     *
     * This is the event format of earlier tracker versions, still accepted so a browser with the
     * previous script cached keeps working. The current tracker sends {@see self::save_visits()}.
     *
     * @param int $courseid Course being tracked.
     * @param array $events JSON-decoded list of event arrays.
     * @return int Number of newly inserted events, excluding duplicates.
     */
    public static function save_batch(int $courseid, array $events): int {
        self::require_tracking_access($courseid);
        if (!array_is_list($events) || count($events) > self::MAX_BATCH_SIZE) {
            throw new \invalid_parameter_exception('Invalid event batch.');
        }
        return self::store($courseid, $events);
    }

    /**
     * Save a list of per-visit summaries sent by the browser tracker.
     *
     * Each summary covers one segment of one page visit: the active seconds measured in that
     * segment, the deepest scroll reached so far (or null when it did not grow) and, only when
     * frustration capture is on, its rage and dead click readings. A summary is stored as the
     * same 'time', 'scroll', 'rageclick' and 'deadclick' rows the event format produces, so stored
     * data and aggregation stay unchanged. Row identifiers derive from the visit and segment, so a
     * resent segment (a retry, or a beacon followed by the next visit's resend) is stored once.
     *
     * @param int $courseid Course being tracked.
     * @param array $visits JSON-decoded list of visit summaries.
     * @return int Number of newly inserted rows, excluding duplicates.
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
     * The returned events still go through {@see self::validate_event()} like any other event.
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
                (isset($visit['frustration']) && (!is_array($visit['frustration']) ||
                    !array_is_list($visit['frustration']) ||
                    count($visit['frustration']) > self::MAX_VISIT_FRUSTRATION))
        ) {
            throw new \invalid_parameter_exception('Invalid heatmap visit.');
        }

        $events = [];
        $add = function (string $slot, string $type, $value, ?string $kind = null) use (&$events, $visit): void {
            $event = [
                'eventid' => self::visit_eventid($visit['visitid'], $visit['seq'], $slot),
                'event_type' => $type,
                'cmid' => $visit['cmid'],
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
     * Derive a stable, per-visit row identifier in UUID form (version 5 layout).
     *
     * @param string $visitid Client visit UUID.
     * @param int $seq Segment number within the visit.
     * @param string $slot Row slot within the segment ('time', 'scroll', 'frustration-N').
     * @return string Lowercase UUID string.
     */
    private static function visit_eventid(string $visitid, int $seq, string $slot): string {
        $hash = sha1(strtolower($visitid) . '|' . $seq . '|' . $slot);
        $variant = dechex((hexdec($hash[16]) & 0x3) | 0x8);
        return substr($hash, 0, 8) . '-' . substr($hash, 8, 4) . '-5' . substr($hash, 13, 3) . '-' .
            $variant . substr($hash, 17, 3) . '-' . substr($hash, 20, 12);
    }

    /**
     * Validate and persist a list of untrusted event arrays for the current user.
     *
     * The caller has already checked tracking access and the list's shape and size.
     *
     * @param int $courseid Course being tracked.
     * @param array[] $events Untrusted event arrays.
     * @return int Number of newly inserted events, excluding duplicates.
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
        $modules = get_fast_modinfo($courseid, $USER->id)->get_cms();
        $trackedtypes = \local_datacurso_heatmap\local\config::track_types();
        // The element_kind column does not exist yet on a site not upgraded to the
        // schema that adds it -- gate whether we even attempt to set that property on the
        // record, so a frustration event never fails a live insert against a column that is not
        // there. See config::frustration_schema_ready().
        $schemaready = \local_datacurso_heatmap\local\config::frustration_schema_ready();
        $records = [];
        foreach ($events as $event) {
            // Validate structure even for a disabled type, so a malformed batch is never
            // partially accepted just because one of its events is currently untracked.
            $record = self::validate_event($event, $courseid, (int) $USER->id, $now, $modules);
            $category = self::EVENT_CATEGORY[$record->event_type] ?? $record->event_type;
            if (!in_array($category, $trackedtypes, true)) {
                // Dropped: cached client JS may still send a type an administrator disabled.
                continue;
            }
            if ($category === 'frustration' && !$schemaready) {
                // Defense in depth: config::track_types() already excludes 'frustration' from
                // $trackedtypes until the schema exists, so this should be unreachable in
                // practice -- but frustration data must never depend on a single gate to stay
                // off a column that literally is not there yet (the live tracker runs for real
                // students right now).
                continue;
            }
            if ($schemaready) {
                $record->element_kind = $record->elementkind;
            }
            unset($record->elementkind);
            $records[$record->eventid] = $record;
        }
        if (!$records) {
            return 0;
        }

        $factory = \core\lock\lock_config::get_lock_factory('local_datacurso_heatmap');
        $lock = $factory->get_lock('ingest-user-' . $USER->id, 2);
        if (!$lock) {
            throw new \moodle_exception('errorbusy', 'local_datacurso_heatmap');
        }

        try {
            [$insql, $params] = $DB->get_in_or_equal(array_keys($records), SQL_PARAMS_NAMED, 'event');
            $params['userid'] = $USER->id;
            $existing = $DB->get_fieldset_select(
                'local_datacurso_heatmap_logs',
                'eventid',
                "userid = :userid AND eventid $insql",
                $params
            );
            foreach ($existing as $eventid) {
                unset($records[$eventid]);
            }
            if (!$records) {
                return 0;
            }

            $records = self::cap_time_to_elapsed($records, (int) $USER->id, $now);
            if (!$records) {
                return 0;
            }

            $recent = $DB->count_records_select(
                'local_datacurso_heatmap_logs',
                'courseid = :courseid AND userid = :userid AND timecreated >= :since',
                ['courseid' => $courseid, 'userid' => $USER->id, 'since' => $now - MINSECS]
            );
            if ($recent + count($records) > \local_datacurso_heatmap\local\config::rate_limit()) {
                throw new \moodle_exception('errorratelimit', 'local_datacurso_heatmap');
            }

            $transaction = $DB->start_delegated_transaction();
            try {
                $DB->insert_records('local_datacurso_heatmap_logs', array_values($records));
                $transaction->allow_commit();
            } catch (\Throwable $exception) {
                // Rollback rethrows, before the outer finally releases our ingestion lock.
                $transaction->rollback($exception);
            }
            return count($records);
        } finally {
            $lock->release();
        }
    }

    /**
     * Trim reported 'time' so a user's total never exceeds the real time that has elapsed.
     *
     * The browser only accrues time while its tab is visible and focused, so one person can never
     * be active for longer than the wall-clock time between two reports, across every course.
     * The budget is the time since the latest of: the user's last accepted 'time' report, the
     * current login, or one hour ago ({@see self::MAX_TIME_VALUE}), plus a small grace for
     * network jitter. Rows are trimmed in batch order; a row left with nothing is dropped.
     *
     * Must run under the per-user ingestion lock, after duplicate events were removed.
     *
     * @param \stdClass[] $records Validated records keyed by eventid.
     * @param int $userid Authenticated user.
     * @param int $now Server receipt time.
     * @return \stdClass[] Records with 'time' values trimmed to the budget.
     */
    private static function cap_time_to_elapsed(array $records, int $userid, int $now): array {
        global $DB, $USER;

        $hastime = false;
        foreach ($records as $record) {
            $hastime = $hastime || $record->event_type === 'time';
        }
        if (!$hastime) {
            return $records;
        }

        $lastreport = (int) $DB->get_field_sql(
            "SELECT MAX(timecreated)
               FROM {local_datacurso_heatmap_logs}
              WHERE userid = :userid AND event_type = :eventtype",
            ['userid' => $userid, 'eventtype' => 'time']
        );
        $since = max($lastreport, (int) ($USER->currentlogin ?? 0), $now - self::MAX_TIME_VALUE);
        $budget = max(0, $now - $since) + self::ELAPSED_GRACE_SECONDS;

        foreach ($records as $eventid => $record) {
            if ($record->event_type !== 'time') {
                continue;
            }
            $value = round(min((float) $record->value, $budget), 2);
            if ($value < 0.01) {
                unset($records[$eventid]);
                continue;
            }
            $record->value = $value;
            $budget -= $value;
        }
        return $records;
    }

    /**
     * Validate an event before writing anything, discarding arbitrary DOM data.
     *
     * @param mixed $event Untrusted decoded event.
     * @param int $courseid Validated course.
     * @param int $userid Authenticated user.
     * @param int $now Server receipt time.
     * @param \cm_info[] $modules Course module information for this student.
     * @return \stdClass Safe record.
     */
    private static function validate_event($event, int $courseid, int $userid, int $now, array $modules): \stdClass {
        if (
            !is_array($event) || !isset($event['eventid'], $event['event_type'], $event['value']) ||
                !array_key_exists('cmid', $event) || !is_string($event['eventid']) ||
                !preg_match(self::UUID_PATTERN, $event['eventid']) ||
                !is_string($event['event_type']) || !array_key_exists($event['event_type'], self::EVENT_CATEGORY) ||
                (!is_int($event['value']) && !is_float($event['value'])) || !is_finite((float) $event['value'])
        ) {
            throw new \invalid_parameter_exception('Invalid heatmap event.');
        }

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

        // Closed Vocabulary Enforcement: only for frustration events, and only this
        // coarse category -- never a selector, DOM path or text content -- is ever accepted.
        $elementkind = null;
        if ($isfrustration) {
            if (
                !isset($event['element_kind']) || !is_string($event['element_kind']) ||
                    !in_array($event['element_kind'], \local_datacurso_heatmap\local\config::VALID_ELEMENT_KINDS, true)
            ) {
                throw new \invalid_parameter_exception('Invalid heatmap element kind.');
            }
            $elementkind = $event['element_kind'];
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
            'courseid' => $courseid,
            'userid' => $userid,
            'cmid' => $cmid,
            'eventid' => strtolower($event['eventid']),
            'event_type' => $event['event_type'],
            // Never persist arbitrary selectors, text, URLs, form fields or coordinates.
            'element_selector' => $cmid === null ? '#region-main' : '#module-' . $cmid,
            'value' => round($value, 2),
            'timecreated' => $now,
            // Not a DB column: a temporary carrier for the (possibly null) validated element
            // kind. save_batch() promotes it to the real `element_kind` column, or strips it
            // entirely, depending on config::frustration_schema_ready() -- never both.
            'elementkind' => $elementkind,
        ];
    }
}
