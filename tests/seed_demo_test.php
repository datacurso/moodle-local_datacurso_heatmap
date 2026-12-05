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

/**
 * Development seed script (cli/seed_demo.php): guard, realistic rows, load size and cleanup.
 *
 * The script ships only in the source repository (cli/ is left out of release archives), so the
 * test skips itself when the library is not there.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class seed_demo_test extends \advanced_testcase {
    /** @var string Library holding the seed functions. */
    private const LIB = __DIR__ . '/../cli/seed_demo_lib.php';

    /**
     * Load the library, or skip when the source-only cli/ folder is absent.
     */
    protected function setUp(): void {
        parent::setUp();
        if (!file_exists(self::LIB)) {
            $this->markTestSkipped('cli/seed_demo_lib.php is not part of release archives.');
        }
        require_once(self::LIB);
        $this->resetAfterTest();
    }

    /**
     * A course with two visible pages and a manual enrolment instance.
     *
     * @return \stdClass
     */
    private function demo_course(): \stdClass {
        $course = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'name' => 'Lectura 1']);
        $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'name' => 'Lectura 2']);
        return $course;
    }

    /**
     * Seed the default demo population quietly.
     *
     * @param \stdClass $course Target course.
     * @param int $users Number of demo students.
     * @return void
     */
    private function seed_default(\stdClass $course, int $users = 4): void {
        ob_start();
        try {
            heatmap_seed_default_demo(
                (int) $course->id,
                $course,
                \context_course::instance($course->id),
                'hm_demo_',
                2026,
                $users
            );
        } finally {
            ob_end_clean();
        }
    }

    /**
     * Only a site in developer debugging mode is accepted.
     */
    public function test_guard_requires_developer_debugging(): void {
        set_debugging(DEBUG_NORMAL);
        $this->assertFalse(heatmap_seed_is_development_site());

        set_debugging(DEBUG_DEVELOPER);
        $this->assertTrue(heatmap_seed_is_development_site());
    }

    /**
     * --aggregate on its own only aggregates; it no longer seeds the default population too.
     */
    public function test_aggregate_alone_does_not_seed(): void {
        $base = ['purge' => false, 'scale' => 0, 'students' => 0, 'grades-only' => false, 'views-only' => false];

        $this->assertSame('none', heatmap_seed_mode(['aggregate' => true] + $base));
        $this->assertSame('default', heatmap_seed_mode(['aggregate' => false] + $base));
        $this->assertSame('scale', heatmap_seed_mode(['aggregate' => true, 'scale' => 1] + $base));
        $this->assertSame('scale', heatmap_seed_mode(['aggregate' => false, 'students' => 5] + $base));
        $this->assertSame('purge', heatmap_seed_mode(['aggregate' => false, 'purge' => true] + $base));
        $this->assertSame('partial', heatmap_seed_mode(['aggregate' => false, 'views-only' => true] + $base));
    }

    /**
     * The default population produces only what the tracker sends: per-activity visits with time
     * and scroll, never course-page rows nor frustration.
     */
    public function test_default_seed_writes_only_tracker_rows(): void {
        global $DB;
        $course = $this->demo_course();

        $this->seed_default($course);

        $this->assertGreaterThan(0, $DB->count_records('local_datacurso_heatmap_logs', ['courseid' => $course->id]));
        $this->assertSame(0, $DB->count_records_select(
            'local_datacurso_heatmap_logs',
            'courseid = :courseid AND cmid IS NULL',
            ['courseid' => $course->id]
        ));
        $this->assertSame(0, $DB->count_records_select(
            'local_datacurso_heatmap_logs',
            'courseid = :courseid AND (seconds <= 0 OR rageclicks > 0 OR deadclicks > 0)',
            ['courseid' => $course->id]
        ));
        $this->assertGreaterThan(0, $DB->count_records('logstore_standard_log', ['courseid' => $course->id, 'origin' => 'cli']));
    }

    /**
     * A book's demo visits are spread over its visible chapters, as the tracker reports them;
     * visits to any other activity carry no chapter.
     *
     * Case: MDL-INT-041.
     */
    public function test_default_seed_spreads_book_visits_over_its_chapters(): void {
        global $DB;
        $course = $this->demo_course();
        $book = $this->getDataGenerator()->create_module('book', ['course' => $course->id, 'name' => 'Libro']);
        $bookgenerator = $this->getDataGenerator()->get_plugin_generator('mod_book');
        $chapterids = [];
        foreach ([1, 2] as $pagenum) {
            $chapterids[] = (int) $bookgenerator->create_chapter(['bookid' => $book->id, 'pagenum' => $pagenum])->id;
        }
        $bookgenerator->create_chapter(['bookid' => $book->id, 'pagenum' => 3, 'hidden' => 1]);

        $this->seed_default($course, 8);

        $bookchapters = $DB->get_fieldset_select(
            'local_datacurso_heatmap_logs',
            'chapterid',
            'courseid = :courseid AND cmid = :cmid',
            ['courseid' => $course->id, 'cmid' => $book->cmid]
        );
        $this->assertNotEmpty($bookchapters);
        $this->assertEqualsCanonicalizing($chapterids, array_values(array_unique(array_map('intval', $bookchapters))));
        $this->assertSame(0, $DB->count_records_select(
            'local_datacurso_heatmap_logs',
            'courseid = :courseid AND cmid <> :cmid AND chapterid <> 0',
            ['courseid' => $course->id, 'cmid' => $book->cmid]
        ));
    }

    /**
     * The bulk generator accepts a load smaller than the reference one.
     */
    public function test_scale_accepts_a_small_load(): void {
        global $DB;
        $course = $this->demo_course();

        ob_start();
        try {
            heatmap_seed_scale_demo((int) $course->id, \context_course::instance($course->id), 1, 2026, 3, 2);
        } finally {
            ob_end_clean();
        }

        $this->assertCount(3, get_enrolled_users(\context_course::instance($course->id)));
        $rows = $DB->count_records('local_datacurso_heatmap_logs', ['courseid' => $course->id]);
        $this->assertGreaterThan(0, $rows);
        $this->assertLessThan(2000, $rows);
        $this->assertSame(0, $DB->count_records_select(
            'local_datacurso_heatmap_logs',
            'courseid = :courseid AND cmid IS NULL',
            ['courseid' => $course->id]
        ));
    }

    /**
     * Purge removes everything the script generated in the course and leaves real students alone.
     */
    public function test_purge_removes_generated_data_only(): void {
        global $DB;
        $course = $this->demo_course();
        $real = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($real->id, $course->id, 'student');
        $cm = array_values(get_fast_modinfo($course)->get_cms())[0];
        $DB->insert_record('local_datacurso_heatmap_logs', (object) [
            'courseid' => $course->id, 'userid' => $real->id, 'cmid' => $cm->id,
            'visitid' => \core\uuid::generate(), 'seconds' => 30,
            'timecreated' => time() - 600, 'timemodified' => time() - 600,
        ]);
        $this->seed_default($course);
        ob_start();
        try {
            heatmap_seed_run_aggregate_to_convergence();
            heatmap_seed_purge((int) $course->id, 'hm_demo_', false);
        } finally {
            ob_end_clean();
        }

        $demo = $DB->get_fieldset_select('user', 'id', $DB->sql_like('username', ':p'), ['p' => 'hm_demo_%']);
        [$insql, $params] = $DB->get_in_or_equal($demo, SQL_PARAMS_NAMED);
        $this->assertSame(0, $DB->count_records_select('local_datacurso_heatmap_logs', "userid $insql", $params));
        $this->assertSame(0, $DB->count_records_select('local_datacurso_heatmap_daily', "userid $insql", $params));
        $this->assertSame(0, $DB->count_records_select('logstore_standard_log', "userid $insql", $params));
        $this->assertFalse($DB->record_exists_select('groups', 'courseid = :c AND ' . $DB->sql_like('idnumber', ':g'), [
            'c' => $course->id, 'g' => 'hm_demo_group_%',
        ]));
        $this->assertSame([(int) $real->id], array_map('intval', array_keys(
            get_enrolled_users(\context_course::instance($course->id))
        )));
        $this->assertSame(1, $DB->count_records('local_datacurso_heatmap_logs', ['userid' => $real->id]));
        // The demo accounts stay unless their deletion was asked for.
        $this->assertCount(4, $demo);
    }

    /**
     * Purge with account deletion also deletes the demo users.
     */
    public function test_purge_can_delete_demo_accounts(): void {
        global $DB;
        $course = $this->demo_course();
        $this->seed_default($course, 2);

        ob_start();
        try {
            heatmap_seed_purge((int) $course->id, 'hm_demo_', true);
        } finally {
            ob_end_clean();
        }

        $this->assertSame(0, $DB->count_records_select(
            'user',
            $DB->sql_like('username', ':p') . ' AND deleted = 0',
            ['p' => 'hm_demo_%']
        ));
    }
}
