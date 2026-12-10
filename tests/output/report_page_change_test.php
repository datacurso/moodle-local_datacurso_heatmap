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

namespace local_datacurso_heatmap\output;

use local_datacurso_heatmap\local\population;
use local_datacurso_heatmap\local\report;

/**
 * The change against the previous period on the course map (cards, sentence, badges, toggle) and
 * in the Before / after table, with the report's group and privacy rules.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\output\report_page
 */
final class report_page_change_test extends \advanced_testcase {
    /**
     * Clear the per-request caches that survive between tests.
     */
    protected function setUp(): void {
        parent::setUp();
        population::reset_cache();
        report::reset_request_cache();
    }

    /**
     * Course with students and the given pages.
     *
     * @param int $students Number of students.
     * @param int $pages Number of pages.
     * @param int $mincohort Minimum group size.
     * @return array{0: \stdClass, 1: \stdClass[], 2: int[]} Course, students, page cmids.
     */
    private function course(int $students, int $pages, int $mincohort = 2): array {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');
        set_config('mincohortsize', $mincohort, 'local_datacurso_heatmap');
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $users = [];
        for ($i = 0; $i < $students; $i++) {
            $users[] = $generator->create_user();
            $generator->enrol_user(end($users)->id, $course->id, 'student');
        }
        $cmids = [];
        for ($i = 1; $i <= $pages; $i++) {
            $cmids[] = (int) $generator->create_module('page', ['course' => $course->id, 'name' => 'Page ' . $i])->cmid;
        }
        return [$course, $users, $cmids];
    }

    /**
     * One visit of a student, a number of days ago.
     *
     * @param \stdClass $course Course.
     * @param int $cmid Activity.
     * @param \stdClass $student Student.
     * @param int $daysago Days before today (0 = today).
     */
    private function visit(\stdClass $course, int $cmid, \stdClass $student, int $daysago): void {
        global $DB;
        $day = (int) (floor(time() / DAYSECS) * DAYSECS) - $daysago * DAYSECS;
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $course->id, 'cmid' => $cmid, 'userid' => $student->id, 'day' => $day,
            'seconds' => 10, 'maxscroll' => 0, 'views' => 1, 'rageclicks' => 0, 'deadclicks' => 0,
            'timemodified' => time(),
        ]);
    }

    /**
     * The map context of the last ten days.
     *
     * @param \stdClass $course Course.
     * @param int $groupid Group.
     * @return array
     */
    private function map(\stdClass $course, int $groupid = 0): array {
        global $PAGE;
        $today = new \DateTimeImmutable('today', \core_date::get_user_timezone_object());
        $extra = [
            'start' => $today->modify('-9 days')->getTimestamp(),
            'end' => $today->modify('+1 day')->getTimestamp(),
            'rawfindings' => [], 'rawtrendfindings' => [], 'rawcalendar' => null, 'rawcompare' => null,
        ];
        return (new report_page($course, 'alcance', 'all', $groupid, $extra))
            ->map_context($PAGE->get_renderer('local_datacurso_heatmap'));
    }

    /**
     * The cells of the map by activity name.
     *
     * @param array $context Map context.
     * @return array
     */
    private function cells(array $context): array {
        $cells = [];
        foreach ($context['sections'][0]['children'] as $child) {
            $cells[$child['name']] = $child;
        }
        return $cells;
    }

    /**
     * Every cell carries the change of its reach against the previous period: up, no change, new.
     */
    public function test_cells_carry_a_badge_per_status(): void {
        [$course, $users, $cmids] = $this->course(4, 3);
        // Page 1: 1 of 4 before, 3 of 4 now (up 50). Page 2: 2 before, 2 now (no change).
        // Page 3: nobody before, 1 now (new).
        $this->visit($course, $cmids[0], $users[0], 15);
        foreach ([0, 1, 2] as $i) {
            $this->visit($course, $cmids[0], $users[$i], 2);
        }
        foreach ([0, 1] as $i) {
            $this->visit($course, $cmids[1], $users[$i], 14);
            $this->visit($course, $cmids[1], $users[$i], 1);
        }
        $this->visit($course, $cmids[2], $users[3], 1);

        $context = $this->map($course);
        $cells = $this->cells($context);

        $this->assertTrue($context['changeavailable']);
        $this->assertTrue($cells['Page 1']['haschange']);
        $this->assertSame('up', $cells['Page 1']['changestatus']);
        $this->assertSame('up 50 points', $cells['Page 1']['changebadge']);
        $this->assertSame('same', $cells['Page 2']['changestatus']);
        $this->assertSame('no change', $cells['Page 2']['changebadge']);
        $this->assertSame('new', $cells['Page 3']['changestatus']);
        $this->assertSame('new', $cells['Page 3']['changebadge']);
        $this->assertSame('up', $cells['Page 1']['change']['status'], 'The island entry carries it too.');
    }

    /**
     * The three cards and the reading sentence come with the map.
     */
    public function test_summary_cards_and_sentence(): void {
        [$course, $users, $cmids] = $this->course(4, 2);
        $this->visit($course, $cmids[0], $users[0], 15);
        foreach ([0, 1, 2] as $i) {
            $this->visit($course, $cmids[0], $users[$i], 2);
        }
        $this->visit($course, $cmids[1], $users[0], 14);
        $this->visit($course, $cmids[1], $users[1], 14);
        $this->visit($course, $cmids[1], $users[0], 1);

        $summary = $this->map($course)['changesummary'];

        $this->assertTrue($summary['comparable']);
        $this->assertSame(['reach', 'students', 'notvisited'], array_column($summary['cards'], 'key'));
        $this->assertSame('50%', $summary['cards'][0]['value']);
        $this->assertTrue($summary['cards'][0]['isbetter']);
        $this->assertSame('4', $summary['cards'][1]['value']);
        $this->assertTrue($summary['cards'][1]['issame']);
        $this->assertSame('0', $summary['cards'][2]['value']);
        $this->assertStringContainsString('It rose mostly in Page 1; it fell in Page 2.', $summary['sentence']);
        $this->assertStringContainsString('previous 10 days', $summary['cards'][0]['changetext']);
        $this->assertNotSame('', $summary['help']);
    }

    /**
     * A previous period without data gives no change and no badge, only the note.
     */
    public function test_previous_period_without_data_shows_no_badges(): void {
        [$course, $users, $cmids] = $this->course(3, 1);
        $this->visit($course, $cmids[0], $users[0], 1);

        $context = $this->map($course);
        $cells = $this->cells($context);

        $this->assertFalse($context['changesummary']['comparable']);
        $this->assertTrue($context['changesummary']['hasnote']);
        $this->assertFalse($cells['Page 1']['haschange']);
        $this->assertFalse($context['changeavailable']);
        $this->assertFalse($context['changesummary']['cards'][0]['haschange']);
    }

    /**
     * Under the minimum group size the map is hidden and so is every figure of the change.
     */
    public function test_under_the_minimum_group_size_nothing_is_shown(): void {
        [$course, $users, $cmids] = $this->course(2, 1, 5);
        $this->visit($course, $cmids[0], $users[0], 15);
        $this->visit($course, $cmids[0], $users[0], 1);

        $context = $this->map($course);

        $this->assertTrue($context['suppressed']);
        $this->assertNull($context['changesummary']);
        $this->assertFalse($context['changeavailable']);
    }

    /**
     * The change follows the group of the map: the same activity rises inside the group while it
     * falls in the whole course.
     */
    public function test_the_change_respects_the_group(): void {
        [$course, $users, $cmids] = $this->course(4, 1);
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $users[0]->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $users[1]->id]);
        // Before: students 0, 2 and 3 reached it. Now: students 0 and 1.
        foreach ([0, 2, 3] as $i) {
            $this->visit($course, $cmids[0], $users[$i], 14);
        }
        foreach ([0, 1] as $i) {
            $this->visit($course, $cmids[0], $users[$i], 1);
        }

        $whole = $this->cells($this->map($course))['Page 1'];
        $ingroup = $this->cells($this->map($course, (int) $group->id))['Page 1'];

        $this->assertSame('down', $whole['changestatus'], '3 of 4 before, 2 of 4 now.');
        $this->assertSame('up', $ingroup['changestatus'], '1 of 2 before, 2 of 2 now.');
        $this->assertSame('up 50 points', $ingroup['changebadge']);
    }

    /**
     * The map opens on the figure only; the teacher's saved choice is read from the preference.
     */
    public function test_the_toggle_choice_is_a_user_preference(): void {
        [$course, $users, $cmids] = $this->course(3, 1);
        $this->visit($course, $cmids[0], $users[0], 15);
        $this->visit($course, $cmids[0], $users[1], 1);

        $this->assertFalse($this->map($course)['changeview']);

        set_user_preference('local_datacurso_heatmap_mapchange', 1);
        $this->assertTrue($this->map($course)['changeview']);
    }

    /**
     * The Before / after table gains the Change and What it means columns, from the same rule.
     */
    public function test_compare_rows_have_change_and_meaning(): void {
        [$course, , $cmids] = $this->course(10, 3, 5);
        $side = ['suppressed' => false, 'population' => 10, 'metrics' => [1 => ['reach' => 1]]];
        $reach = fn(?int $count): ?array => $count === null
            ? null : ['reach' => $count, 'views' => $count, 'seconds' => 0, 'timereach' => 0];
        $raw = ['before' => $side, 'after' => $side, 'beforeempty' => false, 'afterempty' => false, 'rows' => [
            $cmids[0] => ['before' => $reach(3), 'after' => $reach(5), 'deltareachpp' => 20.0],
            $cmids[1] => ['before' => $reach(5), 'after' => $reach(4), 'deltareachpp' => -10.0],
            $cmids[2] => ['before' => $reach(5), 'after' => $reach(5), 'deltareachpp' => 0.0],
        ]];

        $compare = (new report_page($course, 'alcance', 'all', 0, ['start' => 0, 'end' => 1]))->compare_context($raw);
        $rows = array_column($compare['rows'], null, 'cmid');

        $this->assertSame('up 20 points', $rows[$cmids[0]]['changebadge']);
        $this->assertSame('Many more students reached this activity', $rows[$cmids[0]]['changemeaning']);
        $this->assertSame('down 10 points', $rows[$cmids[1]]['changebadge']);
        $this->assertSame(
            'Many fewer students entered; check whether it is still visible or useful',
            $rows[$cmids[1]]['changemeaning']
        );
        $this->assertSame('No significant change (less than 3 points)', $rows[$cmids[2]]['changemeaning']);
        $this->assertTrue($rows[$cmids[0]]['changeup']);
        $this->assertNotSame('', $compare['changehelp']);
    }

    /**
     * A comparison hidden for privacy has no rows, so no change either.
     */
    public function test_compare_hidden_for_privacy_has_no_change(): void {
        [$course] = $this->course(2, 1, 5);
        $side = ['suppressed' => true, 'population' => 2, 'metrics' => []];
        $raw = ['before' => $side, 'after' => $side, 'rows' => [], 'beforeempty' => false, 'afterempty' => false];

        $compare = (new report_page($course, 'alcance', 'all', 0, ['start' => 0, 'end' => 1]))->compare_context($raw);

        $this->assertSame([], $compare['rows']);
    }
}
