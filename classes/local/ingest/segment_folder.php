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
 * Validates readings and folds the tracked ones into per-visit segment totals.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class segment_folder {
    /**
     * Validate every reading and fold the tracked ones into per-visit segment totals.
     *
     * A reading of a type the administrator disabled is dropped (a page opened before the change
     * may still send it), but its structure is still validated, so a malformed send is never
     * partially accepted. A slot repeated within the send counts once.
     *
     * @param int $courseid Validated course.
     * @param array[] $readings Untrusted readings from {@see visit_summary::expand()}.
     * @return array<string,array> Visit id => ['cmid' => ?int, 'chapterid' => int, 'segments' => [seq => totals]].
     * @throws \invalid_parameter_exception When a reading is malformed or a visit names two activities.
     */
    public static function fold(int $courseid, array $readings): array {
        global $USER;

        $modinfo = get_fast_modinfo($courseid, $USER->id);
        $modules = $modinfo->get_cms();
        $trackedtypes = config::track_types();
        $visits = [];
        $seen = [];
        foreach ($readings as $reading) {
            $record = reading_validator::validate($reading, $modules);
            $category = reading_validator::category($record->event_type);
            if (!in_array($category, $trackedtypes, true)) {
                // Dropped: a type the administrator disabled.
                continue;
            }
            $key = $record->visitid . '|' . $reading['seq'] . '|' . $reading['slot'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $visits = self::add_reading($visits, $record, $reading);
        }
        return $visits;
    }

    /**
     * Add one validated reading to the totals of its visit and segment.
     *
     * @param array $visits Visits folded so far.
     * @param \stdClass $record Validated reading from {@see reading_validator::validate()}.
     * @param array $reading The reading as built by {@see visit_summary::expand()}.
     * @return array The visits with the reading added.
     * @throws \invalid_parameter_exception When the visit already names another activity.
     */
    private static function add_reading(array $visits, \stdClass $record, array $reading): array {
        $visitid = $record->visitid;
        if (!isset($visits[$visitid])) {
            $chapterid = (int) $reading['chapterid'];
            $visits[$visitid] = ['cmid' => $record->cmid, 'chapterid' => $chapterid, 'segments' => []];
        } else if ($visits[$visitid]['cmid'] !== $record->cmid) {
            throw new \invalid_parameter_exception('Invalid heatmap visit.');
        }
        $seq = (int) $reading['seq'];
        $segment = $visits[$visitid]['segments'][$seq] ?? null;
        if ($segment === null) {
            $segment = self::empty_segment();
        }
        $visits[$visitid]['segments'][$seq] = self::add_to_segment($segment, $record);
        return $visits;
    }

    /**
     * Totals of a segment before any reading.
     *
     * @return array
     */
    private static function empty_segment(): array {
        return ['seconds' => 0.0, 'scroll' => 0, 'rageclicks' => 0, 'deadclicks' => 0];
    }

    /**
     * Add one validated reading to the totals of a segment.
     *
     * @param array $segment Segment totals.
     * @param \stdClass $record Validated reading.
     * @return array Updated segment totals.
     */
    private static function add_to_segment(array $segment, \stdClass $record): array {
        if ($record->event_type === 'time') {
            $segment['seconds'] += $record->value;
        } else if ($record->event_type === 'scroll') {
            $scroll = (int) round($record->value);
            $segment['scroll'] = max($segment['scroll'], $scroll);
        } else if ($record->event_type === 'rageclick') {
            $segment['rageclicks']++;
        } else {
            $segment['deadclicks']++;
        }
        return $segment;
    }
}
