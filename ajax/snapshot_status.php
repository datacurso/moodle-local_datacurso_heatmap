<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Poll endpoint for a "Calculando…" tab (report-snapshots change): whether the adhoc build queued
 * by {@see \local_datcursoheatmap\local\snapshot::fetch()} has finished yet.
 *
 * @package local_datcursoheatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('AJAX_SCRIPT', true);

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'errorcode' => 'methodnotallowed']);
    exit;
}

require_once(__DIR__ . '/../../../config.php');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

/** @var string Full-viewkey shape a client may ask about: "kind:relative-or-custom-id". */
const SNAPSHOT_STATUS_KEY_PATTERN = '/^[a-z]+:[a-z0-9:-]+$/';

/** @var int Maximum number of keys accepted in a single poll. */
const SNAPSHOT_STATUS_MAX_KEYS = 10;

try {
    $courseid = required_param('courseid', PARAM_INT);
    $groupidparam = optional_param('groupid', 0, PARAM_INT);
    $since = required_param('since', PARAM_INT);
    $keys = required_param_array('keys', PARAM_RAW);

    $course = get_course($courseid);
    require_login($course, false, null, false, true);
    require_sesskey();
    \local_datcursoheatmap\local\availability::require_enabled($courseid, (int) $course->category);

    $filter = \local_datcursoheatmap\local\report::group_filter($course, $groupidparam);

    if (count($keys) > SNAPSHOT_STATUS_MAX_KEYS) {
        throw new moodle_exception('invalidrequest', 'local_datcursoheatmap');
    }
    foreach ($keys as $key) {
        if (!preg_match(SNAPSHOT_STATUS_KEY_PATTERN, (string) $key)) {
            throw new moodle_exception('invalidrequest', 'local_datcursoheatmap');
        }
    }

    $result = \local_datcursoheatmap\local\snapshot::status(
        $courseid, $filter['groupid'], array_values($keys), $since,
        \core_date::get_user_timezone_object(), current_language()
    );
    echo json_encode($result);
} catch (\required_capability_exception $exception) {
    http_response_code(403);
    echo json_encode(['success' => false, 'errorcode' => 'accessdenied']);
} catch (moodle_exception $exception) {
    http_response_code(400);
    echo json_encode(['success' => false, 'errorcode' => 'invalidrequest']);
} catch (\Throwable $exception) {
    http_response_code(500);
    echo json_encode(['success' => false, 'errorcode' => 'statusfailed']);
}
