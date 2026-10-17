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

use local_datacurso_heatmap\local\ingestor;

/**
 * Checks the per-visit summary format sent by the browser tracker.
 *
 * A summary is stored as the same 'time', 'scroll' and frustration rows the event format always
 * produced, so the aggregation and every stored row keep working unchanged.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\ingestor
 */
final class ingestor_visit_test extends \advanced_testcase {
    /** @var \stdClass Course fixture. */
    private \stdClass $course;

    /** @var \stdClass Enrolled student fixture. */
    private \stdClass $student;

    /** @var \stdClass Activity fixture. */
    private \stdClass $activity;

    /**
     * Set up an enrolled student and a visible activity.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $this->student = $generator->create_user();
        $generator->enrol_user($this->student->id, $this->course->id, 'student');
        $this->activity = $generator->create_module('page', ['course' => $this->course->id]);
        $this->setUser($this->student);
    }

    /**
     * Build one valid visit summary.
     *
     * @param int $seq Segment number within the visit.
     * @param array $overrides Fields to replace.
     * @return array
     */
    private function visit(int $seq = 1, array $overrides = []): array {
        return array_replace([
            'visitid' => 'cccccccc-cccc-4ccc-8ccc-000000000001',
            'seq' => $seq,
            'cmid' => (int) $this->activity->cmid,
            'seconds' => 40,
            'scroll' => 75,
        ], $overrides);
    }

    /**
     * Stored rows for the student, ordered by type.
     *
     * @return \stdClass[]
     */
    private function rows(): array {
        global $DB;
        return array_values($DB->get_records(
            'local_datacurso_heatmap_logs',
            ['userid' => $this->student->id],
            'event_type ASC, id ASC'
        ));
    }

    /**
     * One summary becomes one 'time' row and one 'scroll' row, with no click rows.
     */
    public function test_summary_is_stored_as_time_and_scroll_rows(): void {
        $this->assertSame(2, ingestor::save_visits($this->course->id, [$this->visit()]));

        $rows = $this->rows();
        $this->assertCount(2, $rows);
        $this->assertSame(['scroll', 'time'], array_column($rows, 'event_type'));
        $this->assertEquals(75, $rows[0]->value);
        $this->assertEquals(40, $rows[1]->value);
        foreach ($rows as $row) {
            $this->assertEquals($this->activity->cmid, $row->cmid);
            $this->assertSame('#module-' . $this->activity->cmid, $row->element_selector);
            $this->assertMatchesRegularExpression(
                '/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
                $row->eventid
            );
        }
    }

    /**
     * Resending the same segment (a retry, or a beacon followed by a resend) stores nothing new.
     */
    public function test_resent_segment_is_deduplicated(): void {
        $this->assertSame(2, ingestor::save_visits($this->course->id, [$this->visit()]));
        $this->assertSame(0, ingestor::save_visits($this->course->id, [$this->visit()]));
        $this->assertSame(1, ingestor::save_visits($this->course->id, [$this->visit(2, ['scroll' => null])]));
        $this->assertCount(3, $this->rows());
    }

    /**
     * A segment with no new scroll reading stores only time, and one with no time only scroll.
     */
    public function test_partial_segments(): void {
        $visits = [
            $this->visit(1, ['scroll' => null]),
            $this->visit(2, ['seconds' => 0, 'scroll' => 100]),
            $this->visit(3, ['seconds' => 0, 'scroll' => null]),
        ];
        $this->assertSame(2, ingestor::save_visits($this->course->id, $visits));
        $this->assertSame(['scroll', 'time'], array_column($this->rows(), 'event_type'));
    }

    /**
     * A course-page summary (no activity) is accepted like a course-level event.
     */
    public function test_course_level_summary(): void {
        $this->assertSame(2, ingestor::save_visits($this->course->id, [$this->visit(1, ['cmid' => null])]));
        foreach ($this->rows() as $row) {
            $this->assertNull($row->cmid);
            $this->assertSame('#region-main', $row->element_selector);
        }
    }

    /**
     * Malformed summaries are rejected as a whole and nothing is written.
     */
    public function test_invalid_summaries_are_rejected(): void {
        $invalid = [
            ['visitid' => 'not-a-uuid'],
            ['seq' => 0],
            ['seq' => '1'],
            ['seconds' => -1],
            ['seconds' => 3601],
            ['seconds' => '40'],
            ['scroll' => 101],
            ['scroll' => -1],
            ['cmid' => 999999],
            ['frustration' => 'rage'],
        ];
        foreach ($invalid as $override) {
            try {
                ingestor::save_visits($this->course->id, [$this->visit(2), $this->visit(1, $override)]);
                $this->fail('Expected rejection for ' . json_encode($override));
            } catch (\invalid_parameter_exception $exception) {
                $this->assertCount(0, $this->rows());
            }
        }
    }

    /**
     * A summary without its required fields is rejected.
     */
    public function test_missing_fields_rejected(): void {
        $visit = $this->visit();
        unset($visit['seconds']);
        $this->expectException(\invalid_parameter_exception::class);
        ingestor::save_visits($this->course->id, [$visit]);
    }

    /**
     * The request carries a bounded list of summaries.
     */
    public function test_visit_list_limit(): void {
        $visits = [];
        for ($seq = 1; $seq <= ingestor::MAX_VISITS + 1; $seq++) {
            $visits[] = $this->visit($seq);
        }
        $this->expectException(\invalid_parameter_exception::class);
        ingestor::save_visits($this->course->id, $visits);
    }

    /**
     * An associative list is rejected and an empty one stores nothing.
     */
    public function test_list_shape(): void {
        $this->assertSame(0, ingestor::save_visits($this->course->id, []));
        $this->expectException(\invalid_parameter_exception::class);
        ingestor::save_visits($this->course->id, ['visit' => $this->visit()]);
    }

    /**
     * The elapsed-time cap applies to summaries exactly as it does to 'time' events.
     */
    public function test_summary_time_capped_to_elapsed(): void {
        global $DB;
        $DB->insert_record('local_datacurso_heatmap_logs', (object) [
            'courseid' => $this->course->id,
            'userid' => $this->student->id,
            'cmid' => null,
            'eventid' => 'bbbbbbbb-bbbb-4bbb-8bbb-000000000001',
            'event_type' => 'time',
            'element_selector' => '#region-main',
            'value' => 30,
            'timecreated' => time() - 20,
        ]);
        ingestor::save_visits($this->course->id, [$this->visit(1, ['seconds' => 600, 'scroll' => null])]);
        $stored = (float) $DB->get_field_sql(
            "SELECT SUM(value) FROM {local_datacurso_heatmap_logs} WHERE userid = :userid AND event_type = 'time'",
            ['userid' => $this->student->id]
        );
        $this->assertLessThanOrEqual(30 + 20 + ingestor::ELAPSED_GRACE_SECONDS + 2, $stored);
    }

    /**
     * Frustration readings ride along with the summary only when the administrator enabled them.
     */
    public function test_frustration_is_dropped_unless_enabled(): void {
        set_config('tracktypes', 'scroll,time', 'local_datacurso_heatmap');
        $visit = $this->visit(1, ['frustration' => [
            ['event_type' => 'rageclick', 'value' => 4, 'element_kind' => 'text'],
        ]]);
        $this->assertSame(2, ingestor::save_visits($this->course->id, [$visit]));
        $this->assertSame(['scroll', 'time'], array_column($this->rows(), 'event_type'));
    }

    /**
     * With frustration enabled, each reading becomes one rage or dead click row with its kind.
     */
    public function test_frustration_rows_when_enabled(): void {
        if (!\local_datacurso_heatmap\local\config::frustration_schema_ready()) {
            $this->markTestSkipped('The element_kind column is not installed on this site.');
        }
        set_config('tracktypes', 'scroll,time,frustration', 'local_datacurso_heatmap');
        $visit = $this->visit(1, ['frustration' => [
            ['event_type' => 'rageclick', 'value' => 4, 'element_kind' => 'text'],
            ['event_type' => 'deadclick', 'value' => 1, 'element_kind' => 'image'],
        ]]);
        $this->assertSame(4, ingestor::save_visits($this->course->id, [$visit]));
        $rows = $this->rows();
        $this->assertSame(['deadclick', 'rageclick', 'scroll', 'time'], array_column($rows, 'event_type'));
        $this->assertSame('image', $rows[0]->element_kind);
        $this->assertSame('text', $rows[1]->element_kind);
    }

    /**
     * A frustration reading with an unknown kind or too many readings is rejected.
     */
    public function test_invalid_frustration_rejected(): void {
        set_config('tracktypes', 'scroll,time,frustration', 'local_datacurso_heatmap');
        $readings = array_fill(0, ingestor::MAX_VISIT_FRUSTRATION + 1, [
            'event_type' => 'deadclick', 'value' => 1, 'element_kind' => 'text',
        ]);
        foreach ([[['event_type' => 'click', 'value' => 1, 'element_kind' => 'text']], $readings] as $frustration) {
            try {
                ingestor::save_visits($this->course->id, [$this->visit(1, ['frustration' => $frustration])]);
                $this->fail('Expected rejection');
            } catch (\invalid_parameter_exception $exception) {
                $this->assertCount(0, $this->rows());
            }
        }
    }

    /**
     * The same access checks as the event format apply: a non-enrolled user is rejected.
     */
    public function test_non_enrolled_user_rejected(): void {
        $this->setUser($this->getDataGenerator()->create_user());
        $this->expectException(\required_capability_exception::class);
        ingestor::save_visits($this->course->id, [$this->visit()]);
    }

    /**
     * The old event format is still accepted, so a browser with the previous script cached keeps working.
     */
    public function test_event_format_still_accepted(): void {
        $event = [
            'eventid' => 'aaaaaaaa-aaaa-4aaa-8aaa-000000000001',
            'event_type' => 'time',
            'cmid' => (int) $this->activity->cmid,
            'value' => 12,
        ];
        $this->assertSame(1, ingestor::save_batch($this->course->id, [$event]));
        $this->assertSame(1, ingestor::save_visits($this->course->id, [$this->visit(1, ['scroll' => null])]));
        $this->assertCount(2, $this->rows());
    }
}
