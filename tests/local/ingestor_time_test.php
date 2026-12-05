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

use local_datacurso_heatmap\local\ingest\time_budget;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/ingestor_fixtures.php');

/**
 * Reported active time is trimmed to the real time elapsed since the user's last time report.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\ingestor
 * @covers \local_datacurso_heatmap\local\ingest\time_budget
 */
final class ingestor_time_test extends \advanced_testcase {
    use \local_datacurso_heatmap\ingestor_fixtures;

    /**
     * Set up an enrolled student and a visible activity.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->setup_tracked_student();
    }

    /**
     * Store an already accepted visit with 30 seconds for the student.
     *
     * @param int $courseid Course of the earlier row.
     * @param int $timecreated Server receipt time of the earlier row.
     * @return void
     */
    private function previous_time_row(int $courseid, int $timecreated): void {
        $this->insert_visit($courseid, $this->student->id, ['seconds' => 30, 'timecreated' => $timecreated]);
    }

    /**
     * Reported time can never exceed the real time elapsed since the last accepted time report.
     *
     * Case: MDL-INT-058.
     * Case: MDL-UNIT-015.
     */
    public function test_time_capped_to_elapsed_since_last_report(): void {
        $this->previous_time_row($this->course->id, time() - 60);

        ingestor::save_visits($this->course->id, [$this->timevisit(1, 600)]);

        $this->assertGreaterThanOrEqual(60, $this->stored_seconds() - 30);
        $this->assertLessThanOrEqual(60 + time_budget::ELAPSED_GRACE_SECONDS + 2, $this->stored_seconds() - 30);
    }

    /**
     * The elapsed budget is shared across courses: one person cannot be active in two places at once.
     *
     * Case: MDL-INT-058.
     */
    public function test_time_budget_shared_across_courses(): void {
        $other = $this->getDataGenerator()->create_course();
        $this->previous_time_row((int) $other->id, time() - 20);

        ingestor::save_visits($this->course->id, [$this->timevisit(1, 300)]);

        $this->assertLessThanOrEqual(20 + time_budget::ELAPSED_GRACE_SECONDS + 2, $this->stored_seconds());
    }

    /**
     * Several visits in one send cannot add up to more than the budget (one hour without history).
     *
     * Case: MDL-INT-058.
     */
    public function test_total_of_one_send_capped_without_history(): void {
        $visits = [$this->timevisit(1, 3000), $this->timevisit(2, 3000), $this->timevisit(3, 3000)];

        ingestor::save_visits($this->course->id, $visits);

        $this->assertLessThanOrEqual(3600 + time_budget::ELAPSED_GRACE_SECONDS, $this->stored_seconds());
        $this->assertGreaterThanOrEqual(3600, $this->stored_seconds());
    }

    /**
     * Visits are trimmed in the order they were sent; a visit with only time and no budget left is
     * dropped, while a visit that also carries scroll is kept without time.
     *
     * Case: MDL-INT-058.
     */
    public function test_visits_after_the_budget_is_spent(): void {
        $this->previous_time_row($this->course->id, time());
        $visits = [
            $this->timevisit(1, 600),
            $this->timevisit(2, 600),
            $this->visit(1, ['visitid' => $this->visitid(3), 'seconds' => 600, 'scroll' => 50]),
        ];

        $this->assertSame(2, ingestor::save_visits($this->course->id, $visits));

        $rows = $this->rows();
        $this->assertCount(3, $rows);
        $this->assertSame($this->visitid(1), $rows[1]->visitid);
        $this->assertLessThanOrEqual(time_budget::ELAPSED_GRACE_SECONDS + 2, (float) $rows[1]->seconds);
        $this->assertSame($this->visitid(3), $rows[2]->visitid);
        $this->assertEquals(0, $rows[2]->seconds);
        $this->assertEquals(50, $rows[2]->maxscroll);
    }

    /**
     * Legitimate time within the elapsed budget is stored unchanged.
     *
     * Case: MDL-INT-058.
     */
    public function test_time_within_elapsed_budget_is_kept(): void {
        $this->previous_time_row($this->course->id, time() - 120);

        ingestor::save_visits($this->course->id, [$this->timevisit(1, 45), $this->timevisit(2, 55)]);

        $this->assertEqualsWithDelta(130.0, $this->stored_seconds(), 0.001);
    }

    /**
     * The cap also applies to a summary next to an earlier row in the same course.
     *
     * Case: MDL-INT-058.
     * Case: MDL-UNIT-015.
     */
    public function test_summary_time_capped_to_elapsed(): void {
        $this->previous_time_row($this->course->id, time() - 20);

        ingestor::save_visits($this->course->id, [$this->visit(1, ['seconds' => 600, 'scroll' => null])]);

        $this->assertLessThanOrEqual(30 + 20 + time_budget::ELAPSED_GRACE_SECONDS + 2, $this->stored_seconds());
    }
}
