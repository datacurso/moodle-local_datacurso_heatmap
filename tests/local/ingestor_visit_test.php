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

require_once(__DIR__ . '/../fixtures/ingestor_fixtures.php');

/**
 * Checks how the per-visit summaries sent by the browser tracker are stored.
 *
 * Each page visit is stored as one row, keyed by the visit id: its first segment creates the
 * row and every later segment updates it in place. A segment that was already applied (a retry,
 * or a beacon followed by the next visit's resend) changes nothing.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\ingestor
 * @covers \local_datacurso_heatmap\local\ingest\segment_folder
 * @covers \local_datacurso_heatmap\local\ingest\chapter_resolver
 * @covers \local_datacurso_heatmap\local\ingest\visit_store
 */
final class ingestor_visit_test extends \advanced_testcase {
    use \local_datacurso_heatmap\ingestor_fixtures;

    /**
     * Set up an enrolled student and a visible activity.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->setup_tracked_student();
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
        $this->assertSame($this->visitid(), $row->visitid);
        $this->assertEquals($this->activity->cmid, $row->cmid);
        $this->assertEquals($this->course->id, $row->courseid);
        $this->assertEquals(40, $row->seconds);
        $this->assertEquals(75, $row->maxscroll);
        $this->assertEquals(0, $row->rageclicks);
        $this->assertEquals(0, $row->deadclicks);
        $this->assertEquals(1, $row->lastseq);
        $this->assertGreaterThanOrEqual($before, (int) $row->timecreated);
        $this->assertEquals($row->timecreated, $row->timemodified);
    }

    /**
     * The browser cannot choose the user, the receipt time or anything from the page: extra
     * fields of a summary are ignored and never stored.
     *
     * Case: MDL-UNIT-019.
     * Case: MDL-INT-005.
     */
    public function test_server_owns_identity_and_ignores_extra_fields(): void {
        $before = time();
        $visit = $this->visit(1, [
            'userid' => 999999,
            'timecreated' => 1,
            'element_selector' => 'button[data-name="private-name"]',
        ]);

        $this->assertSame(1, ingestor::save_visits($this->course->id, [$visit]));

        $row = $this->rows()[0];
        $this->assertEquals($this->student->id, $row->userid);
        $this->assertObjectNotHasProperty('element_selector', $row);
        $encoded = json_encode($row);
        $this->assertStringNotContainsString('private-name', $encoded);
        $this->assertGreaterThanOrEqual($before, (int) $row->timecreated);
    }

    /**
     * An upper-case visit id is accepted and stored in lower case.
     *
     * Case: MDL-INT-058.
     */
    public function test_visit_id_is_stored_in_lower_case(): void {
        $visitid = strtoupper($this->visitid());

        $this->assertSame(1, ingestor::save_visits($this->course->id, [$this->visit(1, ['visitid' => $visitid])]));
        $this->assertSame($this->visitid(), $this->rows()[0]->visitid);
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
     * A shallower scroll in a later segment never lowers the stored depth.
     *
     * Case: MDL-UNIT-016.
     */
    public function test_shallower_scroll_keeps_the_deepest(): void {
        ingestor::save_visits($this->course->id, [$this->visit(1, ['scroll' => 80])]);
        $this->age_reports(300);
        ingestor::save_visits($this->course->id, [$this->visit(2, ['scroll' => 20])]);

        $this->assertEquals(80, $this->rows()[0]->maxscroll);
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
     * The same segment repeated within one send counts once.
     *
     * Case: MDL-INT-058.
     */
    public function test_repeated_segment_in_one_send_counts_once(): void {
        $this->assertSame(1, ingestor::save_visits($this->course->id, [$this->visit(), $this->visit()]));

        $rows = $this->rows();
        $this->assertCount(1, $rows);
        $this->assertEquals(40, $rows[0]->seconds);
    }

    /**
     * Two different visits are two rows.
     *
     * Case: MDL-INT-058.
     */
    public function test_each_visit_is_its_own_row(): void {
        $this->assertSame(2, ingestor::save_visits($this->course->id, [
            $this->visit(),
            $this->visit(1, ['visitid' => $this->visitid(2), 'cmid' => null]),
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
     * Course-page summaries (no activity) are stored without an activity.
     *
     * Case: MDL-INT-056.
     */
    public function test_course_level_summaries(): void {
        $visits = [
            $this->visit(1, ['cmid' => null]),
            $this->visit(1, ['visitid' => $this->visitid(2), 'cmid' => null, 'seconds' => 0, 'scroll' => 0]),
        ];

        $this->assertSame(2, ingestor::save_visits($this->course->id, $visits));
        foreach ($this->rows() as $row) {
            $this->assertNull($row->cmid);
        }
    }

    /**
     * A stored visit cannot move to another page.
     *
     * Case: MDL-INT-056.
     */
    public function test_visit_cannot_change_activity(): void {
        ingestor::save_visits($this->course->id, [$this->visit()]);
        $this->expectException(\invalid_parameter_exception::class);
        ingestor::save_visits($this->course->id, [$this->visit(2, ['cmid' => null])]);
    }

    /**
     * Segments of one visit within one send must name the same page.
     *
     * Case: MDL-INT-056.
     */
    public function test_segments_of_one_send_must_share_the_activity(): void {
        try {
            ingestor::save_visits($this->course->id, [$this->visit(), $this->visit(2, ['cmid' => null])]);
            $this->fail('A visit that changes activity was accepted.');
        } catch (\invalid_parameter_exception $exception) {
            $this->assertCount(0, $this->rows());
        }
    }

    /**
     * Frustration readings ride along with the summary only when the administrator enabled them.
     *
     * Case: MDL-INT-003.
     * Case: MDL-UNIT-017.
     */
    public function test_frustration_is_dropped_unless_enabled(): void {
        set_config('tracktypes', 'scroll,time', 'local_datacurso_heatmap');
        $visit = $this->visit(1, ['frustration' => [$this->reading('rageclick', 4)]]);
        $this->assertSame(1, ingestor::save_visits($this->course->id, [$visit]));
        $this->assertEquals(0, $this->rows()[0]->rageclicks);
    }

    /**
     * With frustration enabled, the visit row counts its rage and dead clicks across segments.
     *
     * Case: MDL-INT-056.
     */
    public function test_frustration_counted_when_enabled(): void {
        set_config('tracktypes', 'scroll,time,frustration', 'local_datacurso_heatmap');
        $visit = $this->visit(1, ['frustration' => [
            $this->reading('rageclick', 4, 'button'),
            $this->reading('deadclick', 1, 'image'),
            $this->reading('deadclick', 1),
        ]]);
        $this->assertSame(1, ingestor::save_visits($this->course->id, [$visit]));
        $second = $this->visit(2, ['seconds' => 0, 'scroll' => null, 'frustration' => [$this->reading('rageclick', 3)]]);
        $this->assertSame(1, ingestor::save_visits($this->course->id, [$second]));

        $row = $this->rows()[0];
        $this->assertEquals(2, $row->rageclicks);
        $this->assertEquals(2, $row->deadclicks);
        $this->assertEquals(2, $row->lastseq);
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
     * With the "Active time" type unchecked, a visit carrying time is stored with its scroll only.
     *
     * Case: MDL-INT-003.
     * Case: MDL-UNIT-015.
     */
    public function test_time_is_not_stored_when_the_time_type_is_unchecked(): void {
        set_config('tracktypes', 'scroll', 'local_datacurso_heatmap');

        $this->assertSame(1, ingestor::save_visits($this->course->id, [$this->visit(1, ['seconds' => 40, 'scroll' => 60])]));

        $rows = $this->rows();
        $this->assertCount(1, $rows);
        $this->assertEquals(0, $rows[0]->seconds);
        $this->assertEquals(60, $rows[0]->maxscroll);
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
            ['visitid' => $this->visitid(11), 'chapterid' => (int) $first->id, 'seconds' => 40],
            ['visitid' => $this->visitid(12), 'chapterid' => (int) $second->id, 'seconds' => 20],
            // A chapter of another book is never credited to this one.
            ['visitid' => $this->visitid(13), 'chapterid' => (int) $foreign->id, 'seconds' => 10],
            // A chapter that does not exist is dropped too.
            ['visitid' => $this->visitid(14), 'chapterid' => 999999, 'seconds' => 10],
        ];
        foreach ($visits as $index => $visit) {
            $visits[$index] = $this->visit(1, $visit + ['cmid' => (int) $book->cmid]);
        }
        // A page that is not a book never carries a chapter.
        $visits[] = $this->visit(1, ['chapterid' => (int) $first->id, 'seconds' => 5]);

        $this->assertSame(5, ingestor::save_visits($this->course->id, $visits));

        $chapters = [];
        foreach ($this->rows() as $row) {
            $chapters[$row->visitid] = (int) $row->chapterid;
        }
        $this->assertSame([
            $this->visitid(11) => (int) $first->id,
            $this->visitid(12) => (int) $second->id,
            $this->visitid(13) => 0,
            $this->visitid(14) => 0,
            $this->visitid() => 0,
        ], $chapters);
    }
}
