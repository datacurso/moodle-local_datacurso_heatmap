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

namespace local_datcursoheatmap;

use local_datcursoheatmap\task\purge_logs;

/**
 * Automatic retention bounds and batched deletion tests.
 *
 * @package local_datcursoheatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datcursoheatmap\task\purge_logs
 */
final class purge_logs_test extends \advanced_testcase {
    /**
     * Create interaction records with controlled creation timestamps.
     *
     * @param int[] $timestamps Creation times.
     * @return void
     */
    private function create_logs(array $timestamps): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $records = [];
        foreach ($timestamps as $index => $timestamp) {
            $records[] = (object) [
                'courseid' => $course->id,
                'userid' => $student->id,
                'cmid' => null,
                'eventid' => sprintf('00000000-0000-4000-8000-%012d', $index + 1),
                'event_type' => 'scroll',
                'element_selector' => 'course-content',
                'value' => 50,
                'timecreated' => $timestamp,
            ];
        }
        $DB->insert_records('local_datcursoheatmap_logs', $records);
    }

    /** Records exactly at the cutoff are retained. */
    public function test_purge_before_preserves_cutoff_and_recent_data(): void {
        global $DB;
        $this->resetAfterTest();
        $cutoff = 1700000000;
        $this->create_logs([$cutoff - 1, $cutoff, $cutoff + 1]);
        $task = new purge_logs();

        $this->assertSame(1, $task->purge_before($cutoff));
        $this->assertEquals(2, $DB->count_records('local_datcursoheatmap_logs'));
        $this->assertTrue($DB->record_exists('local_datcursoheatmap_logs', ['timecreated' => $cutoff]));
        $this->assertSame(0, $task->purge_before($cutoff));
    }

    /** More than one deletion batch is fully removed without skipping rows. */
    public function test_purge_before_deletes_multiple_batches(): void {
        global $DB;
        $this->resetAfterTest();
        $cutoff = 1700000000;
        $this->create_logs(array_merge(array_fill(0, 1005, $cutoff - 1), [$cutoff]));

        $this->assertSame(1005, (new purge_logs())->purge_before($cutoff));
        $this->assertEquals(1, $DB->count_records('local_datcursoheatmap_logs'));
        $this->assertTrue($DB->record_exists('local_datcursoheatmap_logs', ['timecreated' => $cutoff]));
    }

    /** The scheduled task uses a safe default without admin configuration. */
    public function test_execute_defaults_to_ninety_days(): void {
        global $DB;
        $this->resetAfterTest();
        $now = time();
        $this->create_logs([$now - 91 * DAYSECS, $now - 89 * DAYSECS]);

        (new purge_logs())->execute();
        $this->assertSame(90, purge_logs::RETENTION_DAYS);
        $this->assertEquals(1, $DB->count_records('local_datcursoheatmap_logs'));
        $this->assertTrue($DB->record_exists('local_datcursoheatmap_logs', ['timecreated' => $now - 89 * DAYSECS]));
    }
}
