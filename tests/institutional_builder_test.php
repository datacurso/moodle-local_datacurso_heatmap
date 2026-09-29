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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace local_datacurso_heatmap;

use local_datacurso_heatmap\local\course_revision;
use local_datacurso_heatmap\local\institutional\builder;
use local_datacurso_heatmap\local\institutional\rollup;
use local_datacurso_heatmap\local\population;
use local_datacurso_heatmap\local\snapshot;
use local_datacurso_heatmap\task\institutional_build_adhoc;
use local_datacurso_heatmap\task\institutional_build_task;

/**
 * Bounded cron build of the institutional view (institutional-view B1-B5, D2, D4).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\institutional\builder
 * @covers \local_datacurso_heatmap\task\institutional_build_task
 * @covers \local_datacurso_heatmap\task\institutional_build_adhoc
 */
final class institutional_builder_test extends \advanced_testcase {
    /**
     * @var string Adhoc class as stored in task_adhoc.
     */
    private const ADHOC = '\\local_datacurso_heatmap\\task\\institutional_build_adhoc';

    protected function setUp(): void {
        parent::setUp();
        builder::reset();
        snapshot::reset_request_state();
        course_revision::reset_cache();
        population::reset_cache();
    }

    /**
     * The two inst rows land on groupid 0 under the SERVER timezone, whatever the user's is.
     */
    public function test_build_course_persists_both_windows_in_server_tz(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $USER->timezone = 'Pacific/Auckland';
        $course = $this->getDataGenerator()->create_course();

        $this->assertTrue(builder::build_course(get_course($course->id), builder::timezone()));

        $rows = $DB->get_records(
            'local_datacurso_heatmap_snap',
            ['courseid' => $course->id],
            'viewkey',
            'viewkey, groupid, variant'
        );
        $this->assertSame(['inst:last30', 'inst:prev30'], array_keys($rows));
        foreach ($rows as $row) {
            $this->assertSame(0, (int) $row->groupid);
            $this->assertSame(\core_date::get_server_timezone_object()->getName(), $row->variant);
            $this->assertNotSame('Pacific/Auckland', $row->variant);
        }
        $this->assertSame(1, builder::computecount());
    }

    /**
     * B3: fresh rows are never recomputed; a datarev bump makes them stale again.
     */
    public function test_fresh_rows_are_skipped_until_the_data_changes(): void {
        $this->resetAfterTest();
        $course = get_course($this->getDataGenerator()->create_course()->id);
        $tz = builder::timezone();
        builder::build_course($course, $tz);
        builder::reset();

        $this->assertFalse(builder::build_course($course, $tz));
        $this->assertSame(0, builder::computecount());

        course_revision::bump([$course->id]);
        course_revision::reset_cache();
        $this->assertTrue(builder::build_course($course, $tz));
        $this->assertSame(1, builder::computecount());
    }

    /**
     * B4: with every compute slot busy the build yields (null) and writes nothing.
     */
    public function test_build_course_yields_when_no_slot_is_free(): void {
        global $DB, $CFG;
        $this->resetAfterTest();
        set_config('computeslots', 1, 'local_datacurso_heatmap');
        // Same reason as snapshot_builder_test: GET_LOCK() is reentrant per connection.
        $CFG->lock_factory = '\core\lock\db_record_lock_factory';
        $course = get_course($this->getDataGenerator()->create_course()->id);
        $held = \core\lock\lock_config::get_lock_factory('local_datacurso_heatmap')->get_lock('computeslot_0', 0);
        $this->assertNotFalse($held);

        try {
            $this->assertNull(builder::build_course($course, builder::timezone()));
        } finally {
            $held->release();
        }
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $course->id]));
    }

    /**
     * Single flight: another build of the same course holds instc_<id>, this one skips.
     */
    public function test_build_course_yields_to_an_existing_lock(): void {
        global $DB, $CFG;
        $this->resetAfterTest();
        $CFG->lock_factory = '\core\lock\db_record_lock_factory';
        $course = get_course($this->getDataGenerator()->create_course()->id);
        $held = \core\lock\lock_config::get_lock_factory('local_datacurso_heatmap')->get_lock('instc_' . $course->id, 0);

        try {
            $this->assertFalse(builder::build_course($course, builder::timezone()));
        } finally {
            $held->release();
        }
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_snap', ['courseid' => $course->id]));
    }

    /**
     * Scenario "first view": ten queue calls for the same category leave exactly one adhoc.
     */
    public function test_queue_is_deduped(): void {
        global $DB;
        $this->resetAfterTest();
        $category = $this->getDataGenerator()->create_category();
        for ($i = 0; $i < 10; $i++) {
            builder::queue((int) $category->id);
        }
        $this->assertSame(1, $DB->count_records('task_adhoc', ['classname' => self::ADHOC]));
    }

    /**
     * Scenario "kill switch": disabled means unavailable, and neither task computes anything.
     */
    public function test_kill_switch_makes_both_tasks_inert(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('institutionalenabled', 0, 'local_datacurso_heatmap');
        $category = $this->getDataGenerator()->create_category();
        $this->getDataGenerator()->create_course(['category' => $category->id]);

        $this->assertFalse(builder::available());
        (new institutional_build_task())->execute();
        $adhoc = new institutional_build_adhoc();
        $adhoc->set_custom_data(['categoryid' => (int) $category->id, 'after' => 0]);
        $adhoc->execute();

        $this->assertSame(0, builder::computecount());
        $this->assertSame(0, $DB->count_records_select(
            'local_datacurso_heatmap_snap',
            $DB->sql_like('viewkey', ':p'),
            ['p' => 'inst:%']
        ));
        $this->assertSame(0, $DB->count_records('task_adhoc', ['classname' => self::ADHOC]));
    }

    /**
     * Category scopes are expanded from paths: a root covers every descendant, nothing else.
     */
    public function test_expand_covers_descendants_only(): void {
        $paths = [1 => '/1', 2 => '/1/2', 3 => '/1/2/3', 4 => '/4', 5 => '/4/5'];
        $this->assertSame([2, 3], builder::expand([2], $paths));
        $this->assertSame([1, 2, 3, 5], builder::expand([1, 5], $paths));
        $this->assertSame([], builder::expand([], $paths));
    }

    /**
     * Scenario "gate": a never-viewed category gets nothing; a viewed one gets its whole subtree.
     */
    public function test_nightly_builds_only_viewed_subtrees(): void {
        global $DB;
        $this->resetAfterTest();
        $this->require_schema();
        $gen = $this->getDataGenerator();
        $viewed = $gen->create_category();
        $child = $gen->create_category(['parent' => $viewed->id]);
        $never = $gen->create_category();
        $a = $gen->create_course(['category' => $viewed->id]);
        $b = $gen->create_course(['category' => $child->id]);
        $c = $gen->create_course(['category' => $never->id]);
        $this->catsnap((int) $viewed->id, time());

        $this->assertNull(builder::run(null, 0, time() + 60));

        $this->assertSame(2, $this->inst_rows($a->id));
        $this->assertSame(2, $this->inst_rows($b->id));
        $this->assertSame(0, $this->inst_rows($c->id));
        $this->assertTrue($DB->record_exists(rollup::TABLE, ['categoryid' => $child->id]));
        $this->assertFalse($DB->record_exists(rollup::TABLE, ['categoryid' => $never->id]));
    }

    /**
     * Scenario "deadline continuation": a passed deadline still builds one course, then continues.
     */
    public function test_deadline_returns_the_cursor_and_queues_one_continuation(): void {
        global $DB;
        $this->resetAfterTest();
        $this->require_schema();
        $category = $this->getDataGenerator()->create_category();
        $ids = [];
        for ($i = 0; $i < 3; $i++) {
            $ids[] = (int) $this->getDataGenerator()->create_course(['category' => $category->id])->id;
        }
        $this->catsnap((int) $category->id, time());

        $this->assertSame($ids[0], builder::run(null, 0, time() - 1));
        builder::advance(null, $ids[0], time() - 1);

        $tasks = $DB->get_records('task_adhoc', ['classname' => self::ADHOC]);
        $this->assertCount(1, $tasks);
        $this->assertSame(['categoryid' => null, 'after' => $ids[1]], (array) json_decode(reset($tasks)->customdata));
    }

    /**
     * B5: the catsnap row of a deleted category disappears on the next completed run.
     */
    public function test_orphan_catsnap_rows_are_purged(): void {
        global $DB;
        $this->resetAfterTest();
        $this->require_schema();
        $this->catsnap(987654, time());

        builder::run(null, 0, time() + 60);

        $this->assertFalse($DB->record_exists(rollup::TABLE, ['categoryid' => 987654]));
    }

    /**
     * A first-view adhoc builds its category, folds it and records the view for the nightly gate.
     */
    public function test_first_view_adhoc_builds_and_marks_the_category_viewed(): void {
        global $DB;
        $this->resetAfterTest();
        $this->require_schema();
        $category = $this->getDataGenerator()->create_category();
        $course = $this->getDataGenerator()->create_course(['category' => $category->id]);
        builder::queue((int) $category->id);

        $task = \core\task\manager::get_next_adhoc_task(time());
        $task->execute();
        \core\task\manager::adhoc_task_complete($task);

        $this->assertSame(2, $this->inst_rows($course->id));
        $row = $DB->get_record(rollup::TABLE, ['categoryid' => $category->id]);
        $this->assertGreaterThan(0, (int) $row->lastviewed);
    }

    /**
     * Skip until the release commit ships the catsnap table (design D8).
     *
     * @return void
     */
    private function require_schema(): void {
        if (!builder::schema_ready()) {
            $this->markTestSkipped('catsnap table lands with the 0.10.0 release commit.');
        }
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
     * Insert a catsnap row with a given lastviewed (a category a manager opened).
     *
     * @param int $categoryid Category id.
     * @param int $lastviewed Unix time.
     * @return void
     */
    private function catsnap(int $categoryid, int $lastviewed): void {
        global $DB;
        $DB->insert_record(rollup::TABLE, (object) [
            'categoryid' => $categoryid, 'viewkey' => rollup::VIEWKEY, 'variant' => builder::timezone()->getName(),
            'windowstart' => 0, 'windowend' => 1, 'settingshash' => 'x',
            'payload' => json_encode(['v' => 1, 'data' => rollup::zero()]), 'builtat' => time(), 'buildms' => 0,
            'lastviewed' => $lastviewed,
        ]);
    }
}
