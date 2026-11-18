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

use local_datacurso_heatmap\local\config;

/**
 * Validates one reading (time, scroll, rage click or dead click) of a visit summary.
 *
 * A reading is what {@see visit_summary::expand()} builds from a summary: the visit id, its
 * segment and slot, the reading type, the activity, the value and, for frustration, the element
 * kind. Nothing from the page (selectors, text, URLs, form fields or coordinates) is ever kept.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class reading_validator {
    /** @var string Pattern of a client-generated UUID. */
    public const UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i';

    /**
     * @var int Maximum active seconds of one segment.
     *
     * The tracker accumulates active time per activity and sends it once per
     * {@see config::flush_interval()}; one segment can legitimately cover up to one hour of
     * continuous activity on one page, and the tracker itself caps a segment at this value.
     */
    public const MAX_TIME_VALUE = 3600;

    /**
     * @var int Minimum clicks in a rage-click burst.
     *
     * The tracker only reports a rage click once a burst crosses this threshold; this is the
     * server-side floor on the reported burst size, defense in depth against a modified client.
     */
    private const MIN_RAGE_CLICKS = 3;

    /** @var int Sanity ceiling on a single reported rage-click burst size. */
    private const MAX_RAGE_CLICKS = 50;

    /**
     * @var array<string,string> Maps a reading type to the {@see config::VALID_TRACK_TYPES}
     * category an administrator toggles. 'rageclick' and 'deadclick' both belong to the single
     * 'frustration' category: there is no setting to enable one without the other.
     */
    private const CATEGORY = [
        'scroll' => 'scroll',
        'time' => 'time',
        'rageclick' => 'frustration',
        'deadclick' => 'frustration',
    ];

    /**
     * The track type category of a validated reading type.
     *
     * @param string $type Reading type returned by {@see self::validate()}.
     * @return string One of {@see config::VALID_TRACK_TYPES}.
     */
    public static function category(string $type): string {
        return self::CATEGORY[$type];
    }

    /**
     * Validate a reading before anything is written.
     *
     * @param mixed $reading Untrusted reading.
     * @param \cm_info[] $modules Course module information for this student.
     * @return \stdClass Safe record: visitid (lower case), cmid, event_type and value.
     * @throws \invalid_parameter_exception When any part of the reading is malformed.
     */
    public static function validate($reading, array $modules): \stdClass {
        self::require_known_shape($reading);
        $isfrustration = self::CATEGORY[$reading['event_type']] === 'frustration';
        $cmid = $reading['cmid'];
        self::require_valid_activity($cmid, $isfrustration, $modules);
        if ($isfrustration) {
            self::require_valid_element_kind($reading);
        }
        $value = (float) $reading['value'];
        self::require_value_in_range($reading['event_type'], $value);

        return (object) [
            'visitid' => strtolower($reading['eventid']),
            'cmid' => $cmid,
            'event_type' => $reading['event_type'],
            'value' => round($value, 2),
        ];
    }

    /**
     * Require the reading's id, a known type and a finite numeric value.
     *
     * @param mixed $reading Untrusted reading.
     * @return void
     * @throws \invalid_parameter_exception
     */
    private static function require_known_shape($reading): void {
        if (
            !is_array($reading) || !isset($reading['eventid'], $reading['event_type'], $reading['value']) ||
                !array_key_exists('cmid', $reading) || !is_string($reading['eventid']) ||
                !preg_match(self::UUID_PATTERN, $reading['eventid']) ||
                !is_string($reading['event_type']) || !array_key_exists($reading['event_type'], self::CATEGORY) ||
                (!is_int($reading['value']) && !is_float($reading['value'])) || !is_finite((float) $reading['value'])
        ) {
            throw new \invalid_parameter_exception('Invalid heatmap event.');
        }
    }

    /**
     * Require no activity (the course page) or a visible activity of the course not being deleted.
     *
     * @param mixed $cmid Untrusted course module id.
     * @param bool $isfrustration Whether the reading is a frustration reading.
     * @param \cm_info[] $modules Course module information for this student.
     * @return void
     * @throws \invalid_parameter_exception
     */
    private static function require_valid_activity($cmid, bool $isfrustration, array $modules): void {
        if ($isfrustration && $cmid === null) {
            // Frustration is always about a specific activity's content; there is no course-page
            // equivalent the way scroll and time have one.
            throw new \invalid_parameter_exception('Invalid heatmap activity.');
        }
        if (
            $cmid !== null && (!is_int($cmid) || $cmid <= 0 || !isset($modules[$cmid]) ||
                !$modules[$cmid]->uservisible || $modules[$cmid]->deletioninprogress)
        ) {
            throw new \invalid_parameter_exception('Invalid heatmap activity.');
        }
    }

    /**
     * Require a frustration element kind from the closed vocabulary.
     *
     * Only this coarse category is accepted, never a selector, DOM path or text. It is checked as
     * part of the input contract; a visit row stores only the counts.
     *
     * @param array $reading Reading with a known shape.
     * @return void
     * @throws \invalid_parameter_exception
     */
    private static function require_valid_element_kind(array $reading): void {
        if (
            !isset($reading['element_kind']) || !is_string($reading['element_kind']) ||
                !in_array($reading['element_kind'], config::VALID_ELEMENT_KINDS, true)
        ) {
            throw new \invalid_parameter_exception('Invalid heatmap element kind.');
        }
    }

    /**
     * Require the value range of the reading type.
     *
     * @param string $type Known reading type.
     * @param float $value Reported value.
     * @return void
     * @throws \invalid_parameter_exception
     */
    private static function require_value_in_range(string $type, float $value): void {
        if (
            ($type === 'scroll' && ($value < 0 || $value > 100)) ||
                ($type === 'time' && ($value < 0.01 || $value > self::MAX_TIME_VALUE)) ||
                ($type === 'rageclick' && ($value < self::MIN_RAGE_CLICKS || $value > self::MAX_RAGE_CLICKS)) ||
                ($type === 'deadclick' && $value !== 1.0)
        ) {
            throw new \invalid_parameter_exception('Invalid heatmap value.');
        }
    }
}
