<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_datcursoheatmap\local;

/**
 * Validates and persists bounded, idempotent student event batches.
 *
 * @package local_datcursoheatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class ingestor {
    /** @var int Maximum events in one request. */
    public const MAX_BATCH_SIZE = 100;

    /** @var int Generous ceiling for multiple tabs and delayed batches. */
    public const MAX_EVENTS_PER_MINUTE = 600;

    /**
     * Require an actively enrolled student, excluding all report viewers.
     *
     * @param int $courseid Course being tracked.
     * @return \context_course Validated course context.
     */
    public static function require_tracking_access(int $courseid): \context_course {
        global $USER;

        $context = \context_course::instance($courseid);
        if ($courseid == SITEID || !isloggedin() || isguestuser() || is_role_switched($courseid) || !empty($USER->suspended) ||
                !empty($USER->deleted) || !is_enrolled($context, $USER, '', true) ||
                !has_capability('local/datcursoheatmap:track', $context) ||
                has_capability('local/datcursoheatmap:viewreport', $context)) {
            throw new \required_capability_exception($context, 'local/datcursoheatmap:track', 'nopermissions', '');
        }
        return $context;
    }

    /**
     * Save a fully validated batch. Identity and receipt time are server-owned.
     *
     * Browser events are untrusted telemetry, not evidence of attendance.
     * A shared Moodle lock plus a unique key makes beacon/fetch retries safe.
     *
     * @param int $courseid Course being tracked.
     * @param array $events JSON-decoded list of event arrays.
     * @return int Number of newly inserted events, excluding duplicates.
     */
    public static function save_batch(int $courseid, array $events): int {
        global $DB, $USER;

        self::require_tracking_access($courseid);
        if (!array_is_list($events) || count($events) > self::MAX_BATCH_SIZE) {
            throw new \invalid_parameter_exception('Invalid event batch.');
        }
        if (!$events) {
            return 0;
        }

        $now = time();
        $modules = get_fast_modinfo($courseid, $USER->id)->get_cms();
        $records = [];
        foreach ($events as $event) {
            $record = self::validate_event($event, $courseid, (int) $USER->id, $now, $modules);
            // Validate even duplicate entries so invalid batches never partially succeed.
            $records[$record->eventid] = $record;
        }

        $factory = \core\lock\lock_config::get_lock_factory('local_datcursoheatmap');
        $lock = $factory->get_lock('ingest-user-' . $USER->id, 2);
        if (!$lock) {
            throw new \moodle_exception('errorbusy', 'local_datcursoheatmap');
        }

        try {
            [$insql, $params] = $DB->get_in_or_equal(array_keys($records), SQL_PARAMS_NAMED, 'event');
            $params['userid'] = $USER->id;
            $existing = $DB->get_fieldset_select(
                'local_datcursoheatmap_logs',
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

            $recent = $DB->count_records_select(
                'local_datcursoheatmap_logs',
                'courseid = :courseid AND userid = :userid AND timecreated >= :since',
                ['courseid' => $courseid, 'userid' => $USER->id, 'since' => $now - MINSECS]
            );
            if ($recent + count($records) > self::MAX_EVENTS_PER_MINUTE) {
                throw new \moodle_exception('errorratelimit', 'local_datcursoheatmap');
            }

            $transaction = $DB->start_delegated_transaction();
            try {
                $DB->insert_records('local_datcursoheatmap_logs', array_values($records));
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
        if (!is_array($event) || !isset($event['eventid'], $event['event_type'], $event['value']) ||
                !array_key_exists('cmid', $event) || !is_string($event['eventid']) ||
                !preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i',
                    $event['eventid']) ||
                !in_array($event['event_type'], ['click', 'scroll', 'time'], true) ||
                (!is_int($event['value']) && !is_float($event['value'])) || !is_finite((float) $event['value'])) {
            throw new \invalid_parameter_exception('Invalid heatmap event.');
        }

        if (array_key_exists('element_selector', $event) &&
                (!is_string($event['element_selector']) || strlen($event['element_selector']) > 255)) {
            throw new \invalid_parameter_exception('Invalid heatmap selector.');
        }
        $cmid = $event['cmid'];
        if ($cmid !== null && (!is_int($cmid) || $cmid <= 0 || !isset($modules[$cmid]) ||
                !$modules[$cmid]->uservisible || $modules[$cmid]->deletioninprogress)) {
            throw new \invalid_parameter_exception('Invalid heatmap activity.');
        }

        $value = (float) $event['value'];
        if (($event['event_type'] === 'click' && ($cmid === null || $value !== 1.0)) ||
                ($event['event_type'] === 'scroll' && ($value < 0 || $value > 100)) ||
                ($event['event_type'] === 'time' && ($value < 0.01 || $value > 60))) {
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
        ];
    }
}
