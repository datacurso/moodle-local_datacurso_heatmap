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

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/visit_fixtures.php');

/**
 * Checks the per-visit summary format sent by the browser tracker.
 *
 * Each page visit is stored as one row, keyed by the visit id: its first segment creates the
 * row and every later segment updates it in place. A segment that was already applied (a retry,
 * or a beacon followed by the next visit's resend) changes nothing.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\ingestor
 */
final class ingestor_visit_test extends \advanced_testcase {
    use \local_datacurso_heatmap\visit_fixtures;

    /** @var string Visit id used by the fixtures. */
    private const VISITID = 'cccccccc-cccc-4ccc-8ccc-000000000001';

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
            'visitid' => self::VISITID,
            'seq' => $seq,
            'cmid' => (int) $this->activity->cmid,
            'seconds' => 40,
            'scroll' => 75,
        ], $overrides);
    }

    /**
     * Stored rows for the student, oldest first.
     *
     * @return \stdClass[]
     */
    private function rows(): array {
        global $DB;
        return array_values($DB->get_records('local_datacurso_heatmap_logs', ['userid' => $this->student->id], 'id ASC'));
    }

    /**
     * Move the student's stored reports back in time, so the elapsed-time cap leaves room for
     * the next report.
     *
     * @param int $seconds How far back.
     */
    private function age_reports(int $seconds): void {
        global $DB;
        $DB->execute(
            'UPDATE {local_datacurso_heatmap_logs} SET timemodified = timemodified - :seconds WHERE userid = :userid',
            ['seconds' => $seconds, 'userid' => $this->student->id]
        );
    }

    /**
     * One summary becomes one visit row with its time and scroll, and nothing else identifying.
     *
     * Case: MDL-UNIT-019.
     * Case: MDL-INT-009.
     */
    public function test_summary_is_stored_as_one_visit_row(): void {
        $before = time();
        $this->assertSame(1, ingestor::save_visits($this->course->id, [$this->visit()]));

        $rows = $this->rows();
        $this->assertCount(1, $rows);
        $row = $rows[0];
        $this->assertSame(self::VISITID, $row->visitid);
        $this->assertEquals($this->activity->cmid, $row->cmid);
        $this->assertEquals(40, $row->seconds);
        $this->assertEquals(75, $row->maxscroll);
        $this->assertEquals(0, $row->rageclicks);
        $this->assertEquals(0, $row->deadclicks);
        $this->assertEquals(1, $row->lastseq);
        $this->assertGreaterThanOrEqual($before, (int) $row->timecreated);
        $this->assertEquals($row->timecreated, $row->timemodified);
    }

    /**
     * Later segments of the same visit update its row in place: time adds up, scroll keeps the
     * deepest reading, and the last applied segment is remembered.
     *
     * Case: MDL-INT-058.
     * Case: MDL-UNIT-016.
     */
    public function test_later_segments_update_the_same_row(): void {
        ingestor::save_visits($this->course->id, [$this->visit(1, ['seconds' => 30, 'scroll' => 40])]);
        $this->age_reports(300);
        $this->assertSame(1, ingestor::save_visits($this->course->id, [
            $this->visit(2, ['seconds' => 15, 'scroll' => null]),
            $this->visit(3, ['seconds' => 5, 'scroll' => 90]),
        ]));

        $rows = $this->rows();
        $this->assertCount(1, $rows);
        $this->assertEquals(50, $rows[0]->seconds);
        $this->assertEquals(90, $rows[0]->maxscroll);
        $this->assertEquals(3, $rows[0]->lastseq);
    }

    /**
     * A resent segment (a retry, or a beacon followed by a resend) changes nothing, while a new
     * segment travelling with it is still applied.
     *
     * Case: MDL-INT-058.
     * Case: MDL-UNIT-018.
     */
    public function test_resent_segment_is_applied_once(): void {
        $this->assertSame(1, ingestor::save_visits($this->course->id, [$this->visit()]));
        $this->assertSame(0, ingestor::save_visits($this->course->id, [$this->visit()]));
        $this->age_reports(300);
        $this->assertSame(1, ingestor::save_visits($this->course->id, [$this->visit(), $this->visit(2, ['scroll' => null])]));

        $rows = $this->rows();
        $this->assertCount(1, $rows);
        $this->assertEquals(80, $rows[0]->seconds);
        $this->assertEquals(2, $rows[0]->lastseq);
    }

    /**
     * Two different visits are two rows.
     *
     * Case: MDL-INT-058.
     */
    public function test_each_visit_is_its_own_row(): void {
        $other = 'cccccccc-cccc-4ccc-8ccc-000000000002';
        $this->assertSame(2, ingestor::save_visits($this->course->id, [
            $this->visit(),
            $this->visit(1, ['visitid' => $other, 'cmid' => null]),
        ]));
        $this->assertCount(2, $this->rows());
    }

    /**
     * A segment with nothing measured stores nothing.
     *
     * Case: MDL-UNIT-018.
     */
    public function test_empty_segment_stores_nothing(): void {
        $this->assertSame(0, ingestor::save_visits($this->course->id, [$this->visit(1, ['seconds' => 0, 'scroll' => null])]));
        $this->assertCount(0, $this->rows());
    }

    /**
     * A course-page summary (no activity) is accepted.
     */
    public function test_course_level_summary(): void {
        $this->assertSame(1, ingestor::save_visits($this->course->id, [$this->visit(1, ['cmid' => null])]));
        $row = $this->rows()[0];
        $this->assertNull($row->cmid);
    }

    /**
     * Segments of one visit must all be about the same page.
     *
     * Case: MDL-INT-056.
     */
    public function test_visit_cannot_change_activity(): void {
        ingestor::save_visits($this->course->id, [$this->visit()]);
        $this->expectException(\invalid_parameter_exception::class);
        ingestor::save_visits($this->course->id, [$this->visit(2, ['cmid' => null])]);
    }

    /**
     * Malformed summaries are rejected as a whole and nothing is written.
     *
     * Case: MDL-INT-005.
     * Case: MDL-INT-056.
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
     *
     * Case: MDL-INT-005.
     */
    public function test_missing_fields_rejected(): void {
        $visit = $this->visit();
        unset($visit['seconds']);
        $this->expectException(\invalid_parameter_exception::class);
        ingestor::save_visits($this->course->id, [$visit]);
    }

    /**
     * The request carries a bounded list of summaries.
     *
     * Case: MDL-INT-005.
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
     *
     * Case: MDL-INT-005.
     */
    public function test_list_shape(): void {
        $this->assertSame(0, ingestor::save_visits($this->course->id, []));
        $this->expectException(\invalid_parameter_exception::class);
        ingestor::save_visits($this->course->id, ['visit' => $this->visit()]);
    }

    /**
     * The elapsed-time cap applies to visit time: a user's total never exceeds the real time
     * elapsed since their last report.
     *
     * Case: MDL-INT-058.
     * Case: MDL-UNIT-015.
     */
    public function test_summary_time_capped_to_elapsed(): void {
        global $DB;
        $this->insert_visit($this->course->id, $this->student->id, ['seconds' => 30, 'timecreated' => time() - 20]);
        ingestor::save_visits($this->course->id, [$this->visit(1, ['seconds' => 600, 'scroll' => null])]);
        $stored = (float) $DB->get_field_sql(
            'SELECT SUM(seconds) FROM {local_datacurso_heatmap_logs} WHERE userid = :userid',
            ['userid' => $this->student->id]
        );
        $this->assertLessThanOrEqual(30 + 20 + ingestor::ELAPSED_GRACE_SECONDS + 2, $stored);
    }

    /**
     * Frustration readings ride along with the summary only when the administrator enabled them.
     *
     * Case: MDL-INT-003.
     * Case: MDL-UNIT-017.
     */
    public function test_frustration_is_dropped_unless_enabled(): void {
        set_config('tracktypes', 'scroll,time', 'local_datacurso_heatmap');
        $visit = $this->visit(1, ['frustration' => [
            ['event_type' => 'rageclick', 'value' => 4, 'element_kind' => 'text'],
        ]]);
        $this->assertSame(1, ingestor::save_visits($this->course->id, [$visit]));
        $this->assertEquals(0, $this->rows()[0]->rageclicks);
    }

    /**
     * With frustration enabled, the visit row counts its rage and dead clicks.
     *
     * Case: MDL-INT-056.
     */
    public function test_frustration_counted_when_enabled(): void {
        set_config('tracktypes', 'scroll,time,frustration', 'local_datacurso_heatmap');
        $visit = $this->visit(1, ['frustration' => [
            ['event_type' => 'rageclick', 'value' => 4, 'element_kind' => 'text'],
            ['event_type' => 'deadclick', 'value' => 1, 'element_kind' => 'image'],
            ['event_type' => 'deadclick', 'value' => 1, 'element_kind' => 'text'],
        ]]);
        $this->assertSame(1, ingestor::save_visits($this->course->id, [$visit]));
        ingestor::save_visits($this->course->id, [$this->visit(2, ['seconds' => 0, 'scroll' => null, 'frustration' => [
            ['event_type' => 'rageclick', 'value' => 3, 'element_kind' => 'button'],
        ]])]);
        $row = $this->rows()[0];
        $this->assertEquals(2, $row->rageclicks);
        $this->assertEquals(2, $row->deadclicks);
    }

    /**
     * A frustration reading with an unknown kind or too many readings is rejected.
     *
     * Case: MDL-INT-056.
     */
    public function test_invalid_frustration_rejected(): void {
        set_config('tracktypes', 'scroll,time,frustration', 'local_datacurso_heatmap');
        $readings = array_fill(0, ingestor::MAX_VISIT_FRUSTRATION + 1, [
            'event_type' => 'deadclick', 'value' => 1, 'element_kind' => 'text',
        ]);
        $unknown = [['event_type' => 'deadclick', 'value' => 1, 'element_kind' => 'svg-canvas-widget']];
        foreach ([[['event_type' => 'click', 'value' => 1, 'element_kind' => 'text']], $readings, $unknown] as $frustration) {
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
     *
     * Case: MDL-INT-005.
     */
    public function test_non_enrolled_user_rejected(): void {
        $this->setUser($this->getDataGenerator()->create_user());
        $this->expectException(\required_capability_exception::class);
        ingestor::save_visits($this->course->id, [$this->visit()]);
    }

    /**
     * The old event format is still accepted, so a browser with the previous script cached keeps
     * working: each event is stored once, as a one-segment visit keyed by its own event id.
     *
     * Case: MDL-UNIT-018.
     */
    public function test_event_format_still_accepted(): void {
        $event = [
            'eventid' => 'aaaaaaaa-aaaa-4aaa-8aaa-000000000001',
            'event_type' => 'time',
            'cmid' => (int) $this->activity->cmid,
            'value' => 12,
        ];
        $this->assertSame(1, ingestor::save_batch($this->course->id, [$event]));
        $this->assertSame(0, ingestor::save_batch($this->course->id, [$event]));
        $this->assertSame(1, ingestor::save_visits($this->course->id, [$this->visit(1, ['scroll' => null])]));
        $rows = $this->rows();
        $this->assertCount(2, $rows);
        $this->assertSame('aaaaaaaa-aaaa-4aaa-8aaa-000000000001', $rows[0]->visitid);
        $this->assertEquals(12, $rows[0]->seconds);
    }

    /**
     * A visit with zero seconds is accepted and adds no time, while its scroll is kept.
     *
     * Case: MDL-INT-056.
     */
    public function test_zero_seconds_visit_is_accepted_without_time(): void {
        $this->assertSame(1, ingestor::save_visits($this->course->id, [$this->visit(1, ['seconds' => 0, 'scroll' => 30])]));

        $rows = $this->rows();
        $this->assertCount(1, $rows);
        $this->assertEquals(0, $rows[0]->seconds);
        $this->assertEquals(30, $rows[0]->maxscroll);
    }

    /**
     * With the "Active time" type unchecked, a visit carrying time is accepted but its time is not
     * stored.
     *
     * Case: MDL-INT-003.
     * Case: MDL-UNIT-015.
     */
    public function test_time_is_not_stored_when_the_time_type_is_unchecked(): void {
        set_config('tracktypes', 'scroll', 'local_datacurso_heatmap');

        ingestor::save_visits($this->course->id, [$this->visit(1, ['seconds' => 40, 'scroll' => 60])]);

        foreach ($this->rows() as $row) {
            $this->assertEquals(0, $row->seconds);
        }
    }

    /**
     * With tracking disabled a visit that still arrives, for example from a tab opened before the
     * change, is answered as accepted but stores nothing.
     *
     * Case: MDL-INT-003.
     */
    public function test_visit_is_discarded_while_tracking_is_disabled(): void {
        set_config('enabled', 0, 'local_datacurso_heatmap');

        ingestor::save_visits($this->course->id, [$this->visit()]);

        $this->assertCount(0, $this->rows());
    }

    /**
     * A book distinguishes its chapters (quizzes, lessons and H5P already use Moodle's own
     * durations: see aggregator_test).
     *
     * Case: MDL-INT-041.
     */
    public function test_book_time_is_kept_per_chapter(): void {
        $generator = $this->getDataGenerator();
        $book = $generator->create_module('book', ['course' => $this->course->id]);
        $bookgenerator = $generator->get_plugin_generator('mod_book');
        $first = $bookgenerator->create_chapter(['bookid' => $book->id]);
        $second = $bookgenerator->create_chapter(['bookid' => $book->id]);
        $otherbook = $generator->create_module('book', ['course' => $this->course->id]);
        $foreign = $bookgenerator->create_chapter(['bookid' => $otherbook->id]);
        $visits = [
            ['visitid' => 'cccccccc-cccc-4ccc-8ccc-000000000011', 'chapterid' => (int) $first->id, 'seconds' => 40],
            ['visitid' => 'cccccccc-cccc-4ccc-8ccc-000000000012', 'chapterid' => (int) $second->id, 'seconds' => 20],
            // A chapter of another book is never credited to this one.
            ['visitid' => 'cccccccc-cccc-4ccc-8ccc-000000000013', 'chapterid' => (int) $foreign->id, 'seconds' => 10],
        ];
        foreach ($visits as $index => $visit) {
            $visits[$index] = $this->visit(1, $visit + ['cmid' => (int) $book->cmid]);
        }
        // A page that is not a book never carries a chapter.
        $visits[] = $this->visit(1, ['chapterid' => (int) $first->id, 'seconds' => 5]);

        $this->assertSame(4, ingestor::save_visits($this->course->id, $visits));

        $chapters = [];
        foreach ($this->rows() as $row) {
            $chapters[$row->visitid] = (int) $row->chapterid;
        }
        $this->assertSame([
            'cccccccc-cccc-4ccc-8ccc-000000000011' => (int) $first->id,
            'cccccccc-cccc-4ccc-8ccc-000000000012' => (int) $second->id,
            'cccccccc-cccc-4ccc-8ccc-000000000013' => 0,
            self::VISITID => 0,
        ], $chapters);
    }

    /**
     * A chapter that is not a whole number rejects the visit like any other malformed field.
     *
     * Case: MDL-INT-041.
     */
    public function test_malformed_chapter_is_rejected(): void {
        $this->expectException(\invalid_parameter_exception::class);
        ingestor::save_visits($this->course->id, [$this->visit(1, ['chapterid' => '7'])]);
    }
}
