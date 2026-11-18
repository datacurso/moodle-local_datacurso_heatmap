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

namespace local_datacurso_heatmap;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/visit_fixtures.php');

/**
 * Shared fixture for the ingestor tests: a tracked student, a visible activity and visit summaries.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait ingestor_fixtures {
    use visit_fixtures;

    /** @var \stdClass Course fixture. */
    private \stdClass $course;

    /** @var \stdClass Enrolled student fixture. */
    private \stdClass $student;

    /** @var \stdClass Activity fixture. */
    private \stdClass $activity;

    /**
     * Create a course with a visible page and an enrolled student, and log in as that student.
     *
     * @return void
     */
    protected function setup_tracked_student(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $this->student = $generator->create_user();
        $generator->enrol_user($this->student->id, $this->course->id, 'student');
        $this->activity = $generator->create_module('page', ['course' => $this->course->id]);
        $this->setUser($this->student);
    }

    /**
     * Deterministic visit id.
     *
     * @param int $number Unique visit suffix.
     * @return string
     */
    private function visitid(int $number = 1): string {
        return sprintf('cccccccc-cccc-4ccc-8ccc-%012d', $number);
    }

    /**
     * Build one valid visit summary of the fixture activity.
     *
     * @param int $seq Segment number within the visit.
     * @param array $overrides Fields to replace.
     * @return array
     */
    private function visit(int $seq = 1, array $overrides = []): array {
        $visitid = $this->visitid();
        $cmid = (int) $this->activity->cmid;
        return array_replace([
            'visitid' => $visitid,
            'seq' => $seq,
            'cmid' => $cmid,
            'seconds' => 40,
            'scroll' => 75,
        ], $overrides);
    }

    /**
     * Build one visit summary that carries only active time.
     *
     * @param int $number Unique visit suffix.
     * @param float $seconds Reported active seconds.
     * @return array
     */
    private function timevisit(int $number, float $seconds): array {
        $visitid = $this->visitid($number);
        return $this->visit(1, ['visitid' => $visitid, 'seconds' => $seconds, 'scroll' => null]);
    }

    /**
     * Build one frustration reading as the tracker sends it inside a summary.
     *
     * @param string $type 'rageclick' or 'deadclick'.
     * @param float $value Burst size for a rage click, 1 for a dead click.
     * @param string $kind Element kind.
     * @return array
     */
    private function reading(string $type, float $value, string $kind = 'text'): array {
        return ['event_type' => $type, 'value' => $value, 'element_kind' => $kind];
    }

    /**
     * Stored rows for the student, oldest first.
     *
     * @return \stdClass[]
     */
    private function rows(): array {
        global $DB;
        $records = $DB->get_records('local_datacurso_heatmap_logs', ['userid' => $this->student->id], 'id ASC');
        return array_values($records);
    }

    /**
     * Number of stored visit rows in every course.
     *
     * @return int
     */
    private function row_count(): int {
        global $DB;
        return $DB->count_records('local_datacurso_heatmap_logs');
    }

    /**
     * Move the student's stored reports back in time, so the elapsed-time cap leaves room for
     * the next report.
     *
     * @param int $seconds How far back.
     * @return void
     */
    private function age_reports(int $seconds): void {
        global $DB;
        $DB->execute(
            'UPDATE {local_datacurso_heatmap_logs} SET timemodified = timemodified - :seconds WHERE userid = :userid',
            ['seconds' => $seconds, 'userid' => $this->student->id]
        );
    }

    /**
     * Sum of the student's stored seconds in the fixture course.
     *
     * @return float
     */
    private function stored_seconds(): float {
        global $DB;
        $total = $DB->get_field_sql(
            'SELECT COALESCE(SUM(seconds), 0) FROM {local_datacurso_heatmap_logs}
              WHERE courseid = :courseid AND userid = :userid',
            ['courseid' => $this->course->id, 'userid' => $this->student->id]
        );
        return (float) $total;
    }
}
