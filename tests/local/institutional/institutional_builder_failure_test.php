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

namespace local_datacurso_heatmap\local\institutional;

use local_datacurso_heatmap\local\availability;
use local_datacurso_heatmap\local\course_revision;
use local_datacurso_heatmap\local\population;
use local_datacurso_heatmap\local\snapshot;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../../fixtures/failing_lock_factory.php');

/**
 * A course whose build throws must not stop the rest of the institutional build.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\institutional\builder
 */
final class institutional_builder_failure_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        builder::reset();
        \local_datacurso_heatmap\failing_lock_factory::$failon = '';
        snapshot::reset_request_state();
        course_revision::reset_cache();
        population::reset_cache();
        availability::reset_cache();
    }

    /**
     * One course that throws is skipped: the next course is still built, the category folds and
     * the failing course gets no inst rows.
     *
     * The middle course's build throws a RuntimeException (a lock factory test double throws when it
     * is asked for that course's lock); the courses around it are healthy.
     */
    public function test_a_failing_course_does_not_stop_the_rest_of_the_build(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $category = $gen->create_category();
        $first = (int) $gen->create_course(['category' => $category->id])->id;
        $broken = (int) $gen->create_course(['category' => $category->id])->id;
        $last = (int) $gen->create_course(['category' => $category->id])->id;
        $this->daily([$first, $broken, $last]);
        $this->break_course($broken);

        $this->expectOutputRegex('/course ' . $broken . ' failed/');
        $cursor = builder::run((int) $category->id, 0, time() + 60);

        $this->assertNull($cursor);
        $this->assertSame(2, $this->inst_rows($first));
        $this->assertSame(0, $this->inst_rows($broken));
        $this->assertSame(2, $this->inst_rows($last));
        $this->assertTrue($DB->record_exists(rollup::TABLE, ['categoryid' => $category->id]));
    }

    /**
     * The failure line names the course id and the message only.
     */
    public function test_the_failure_is_traced_with_the_course_id(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $category = $gen->create_category();
        $broken = (int) $gen->create_course(['category' => $category->id])->id;
        $this->daily([$broken]);
        $this->break_course($broken);

        $this->expectOutputRegex('/local_datacurso_heatmap: course ' . $broken . ' failed: /');
        builder::run((int) $category->id, 0, time() + 60);
    }

    /**
     * Make one course's build throw: the lock factory throws when asked for that course's lock.
     *
     * @param int $courseid Course id.
     * @return void
     */
    private function break_course(int $courseid): void {
        global $CFG;
        $CFG->lock_factory = '\\local_datacurso_heatmap\\failing_lock_factory';
        \local_datacurso_heatmap\failing_lock_factory::$failon = 'instc_' . $courseid;
    }

    /**
     * Count one course's inst rows.
     *
     * @param int $courseid Course id.
     * @return int
     */
    private function inst_rows(int $courseid): int {
        global $DB;
        return $DB->count_records_select(
            'local_datacurso_heatmap_snap',
            'courseid = :c AND ' . $DB->sql_like('viewkey', ':p'),
            ['c' => $courseid, 'p' => 'inst:%']
        );
    }

    /**
     * Give each course one daily row two days ago (inside last30).
     *
     * @param int[] $courseids Course ids.
     * @return void
     */
    private function daily(array $courseids): void {
        global $DB;
        $day = intdiv(time(), DAYSECS) * DAYSECS - 2 * DAYSECS;
        foreach ($courseids as $courseid) {
            $DB->insert_record('local_datacurso_heatmap_daily', (object) [
                'courseid' => $courseid, 'cmid' => 0, 'userid' => 2, 'day' => $day, 'views' => 1, 'timemodified' => time(),
            ]);
        }
    }

    /**
     * A failing course is recorded in the failure store; once it computes fine again the entry is cleared.
     */
    public function test_a_failure_is_recorded_then_cleared_when_the_course_computes_again(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $category = $gen->create_category();
        $broken = (int) $gen->create_course(['category' => $category->id])->id;
        $this->daily([$broken]);
        $this->break_course($broken);

        $this->expectOutputRegex('/course ' . $broken . ' failed/');
        builder::run((int) $category->id, 0, time() + 60);
        builder::run((int) $category->id, 0, time() + 60);

        $failed = \local_datacurso_heatmap\local\course_failures::list();
        $this->assertCount(1, $failed);
        $this->assertSame($broken, $failed[0]['courseid']);
        $this->assertSame('inst', $failed[0]['calc']);
        $this->assertSame(2, $failed[0]['count']);

        \local_datacurso_heatmap\failing_lock_factory::$failon = '';
        builder::run((int) $category->id, 0, time() + 60);

        $this->assertSame([], \local_datacurso_heatmap\local\course_failures::list());
    }
}
