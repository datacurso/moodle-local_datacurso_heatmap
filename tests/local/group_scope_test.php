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

use local_datacurso_heatmap\output\report_page;

/**
 * Security regression (report-export change, spec "Separate-groups teacher with no groups gets no
 * data, never whole-course"): {@see report::group_filter()} resolves such a teacher to groupid 0
 * with `empty` set, and only the former `report::get_data()` honoured that flag -- every other data path
 * (matrix, calendar, compare, findings, cohorts) read groupid 0 as "whole course" and leaked
 * course-wide aggregates. Primary guard: {@see view_state::group_empty()} (nothing is fetched).
 * Defensive guard: {@see report::require_group_scope()} inside every primitive.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\report
 * @covers \local_datacurso_heatmap\local\view_state
 * @covers \local_datacurso_heatmap\local\tab_data
 */
final class group_scope_test extends \advanced_testcase {
    /** @var \stdClass Course (separate groups, forced). */
    private \stdClass $course;

    /** @var \stdClass Non-editing teacher, member of NO group, no accessallgroups. */
    private \stdClass $teacher;

    /** @var \stdClass Editing teacher (accessallgroups by default): the control. */
    private \stdClass $editor;

    /** @var \stdClass A group the restricted teacher does not belong to. */
    private \stdClass $group;

    /** @var int Page cmid carrying the students' views. */
    private int $cmid;

    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        population::reset_cache();
        report::reset_request_cache();

        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course(['groupmode' => SEPARATEGROUPS, 'forcegroupmode' => 1]);
        $this->cmid = (int) $generator->create_module('page', ['course' => $this->course->id])->cmid;
        $this->group = $generator->create_group(['courseid' => $this->course->id]);

        $this->teacher = $generator->create_user();
        $teacherrole = (int) $DB->get_field('role', 'id', ['shortname' => 'teacher'], MUST_EXIST);
        $generator->enrol_user($this->teacher->id, $this->course->id, $teacherrole);
        $context = \context_course::instance($this->course->id);
        assign_capability('local/datacurso_heatmap:viewreport', CAP_ALLOW, $teacherrole, $context->id, true);
        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $teacherrole, $context->id, true);

        $this->editor = $generator->create_user();
        $generator->enrol_user($this->editor->id, $this->course->id, 'editingteacher');

        $now = time();
        for ($i = 0; $i < 6; $i++) {
            $student = $generator->create_user();
            $generator->enrol_user($student->id, $this->course->id, 'student');
            if ($i < 3) {
                $generator->create_group_member(['groupid' => $this->group->id, 'userid' => $student->id]);
            }
            $DB->insert_record('local_datacurso_heatmap_daily', (object) [
                'courseid' => $this->course->id, 'cmid' => $this->cmid, 'userid' => $student->id,
                'day' => $now - ($now % DAYSECS), 'clicks' => 1, 'seconds' => 30, 'maxscroll' => 50,
                'views' => 2, 'rageclicks' => 0, 'deadclicks' => 0, 'timemodified' => $now,
            ]);
        }
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        accesslib_clear_all_caches_for_unit_testing();
    }

    protected function tearDown(): void {
        snapshot::set_building(false);
        parent::tearDown();
    }

    /**
     * Recent window covering the inserted daily rows.
     */
    private function window(): array {
        $now = time();
        return [$now - 2 * DAYSECS, $now + DAYSECS];
    }

    /**
     * Assert $fn throws errornogroupaccess (never returns data).
     *
     * @param callable $fn Call expected to throw.
     * @param string $label Label used in the failure message.
     */
    private function assert_no_group_access(callable $fn, string $label): void {
        try {
            $result = $fn();
        } catch (\moodle_exception $exception) {
            $this->assertSame('errornogroupaccess', $exception->errorcode, $label);
            return;
        }
        $this->fail($label . ' returned data instead of throwing errornogroupaccess: ' . json_encode($result));
    }

    /**
     * Restricted teacher without groups never gets whole course matrix.
     *
     * Case: MDL-INT-022.
     */
    public function test_restricted_teacher_without_groups_never_gets_whole_course_matrix(): void {
        $this->setUser($this->teacher);
        [$start, $end] = $this->window();
        $this->assert_no_group_access(fn() => report::matrix($this->course, $start, $end, 0), 'report::matrix');
        $this->assert_no_group_access(fn() => report::matrix($this->course, $start, $end, 0, 'high'), 'report::matrix high');
        $this->assert_no_group_access(fn() => report::matrix_bundle($this->course, $start, $end, 0), 'report::matrix_bundle');
        $this->assert_no_group_access(
            fn() => report::compare(
                $this->course,
                ['start' => $start - 10 * DAYSECS, 'end' => $start - 5 * DAYSECS],
                ['start' => $start, 'end' => $end],
                0
            ),
            'report::compare'
        );
    }

    /**
     * Restricted teacher without groups never gets calendar findings or cohorts.
     *
     * Case: MDL-INT-022.
     */
    public function test_restricted_teacher_without_groups_never_gets_calendar_findings_or_cohorts(): void {
        $this->setUser($this->teacher);
        [$start, $end] = $this->window();
        $this->assert_no_group_access(fn() => calendar::build($this->course, $start, $end, 0), 'calendar::build');
        $this->assert_no_group_access(fn() => calendar::grid_payload($this->course, $start, $end, 0), 'calendar::grid_payload');
        $this->assert_no_group_access(fn() => calendar::daily_trend($this->course, $start, $end, 0), 'calendar::daily_trend');
        $this->assert_no_group_access(fn() => findings::compute($this->course, $start, $end, 0), 'findings::compute');
        $this->assert_no_group_access(
            fn() => findings::trend(
                $this->course,
                ['start' => $start - 10 * DAYSECS, 'end' => $start - 5 * DAYSECS],
                ['start' => $start, 'end' => $end],
                0
            ),
            'findings::trend'
        );
        $this->assert_no_group_access(fn() => cohorts::meta((int) $this->course->id, 0), 'cohorts::meta');
        $this->assert_no_group_access(fn() => cohorts::compute((int) $this->course->id, 0), 'cohorts::compute');
    }

    /**
     * Restricted teacher cannot read a group they do not belong to.
     *
     * Case: MDL-INT-022.
     */
    public function test_restricted_teacher_cannot_read_a_group_they_do_not_belong_to(): void {
        $this->setUser($this->teacher);
        [$start, $end] = $this->window();
        $this->assert_no_group_access(
            fn() => report::matrix($this->course, $start, $end, (int) $this->group->id),
            'foreign group matrix'
        );
    }

    public function test_kill_switch_path_is_guarded_too(): void {
        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');
        report::reset_request_cache();
        $this->setUser($this->teacher);
        [$start, $end] = $this->window();
        $this->assertFalse(snapshot::available());
        $this->assert_no_group_access(fn() => report::matrix($this->course, $start, $end, 0), 'legacy report::matrix');
        $this->assert_no_group_access(fn() => calendar::build($this->course, $start, $end, 0), 'legacy calendar::build');
        $this->assert_no_group_access(fn() => findings::compute($this->course, $start, $end, 0), 'legacy findings');
    }

    /**
     * View state and tab data fetch nothing.
     *
     * Case: MDL-INT-022.
     */
    public function test_view_state_and_tab_data_fetch_nothing(): void {
        $this->setUser($this->teacher);
        $state = view_state::from_array($this->course, []);
        foreach (array_keys(view_state::TABS) as $tab) {
            $this->assertTrue($state->group_empty($tab), $tab);
            $loaded = tab_data::load($state, $tab, time());
            $this->assertTrue($loaded['noaccess'], $tab);
            $this->assertNull($loaded['pending'], $tab);
            $this->assertNull($loaded['emptycause'], $tab);
        }
        $this->assertSame(0, snapshot::computecount(), 'No primitive may run for a no-access teacher.');

        $calendar = tab_data::load($state, 'calendar', time())['raw'];
        $this->assertNull($calendar['grid']);
        $this->assertNull($calendar['trend']);
        $this->assertNull(tab_data::load($state, 'compare', time())['raw']['compare']);
        $findings = tab_data::load($state, 'findings', time())['raw'];
        $this->assertSame([], $findings['findings']);
        $this->assertSame([], $findings['trend']);
    }

    /**
     * Map context shows noaccess with zero population.
     *
     * Case: MDL-INT-022.
     */
    public function test_map_context_shows_noaccess_with_zero_population(): void {
        global $PAGE;
        $this->setUser($this->teacher);
        [$start, $end] = $this->window();
        $page = new report_page($this->course, 'alcance', 'all', 0, [
            'start' => $start, 'end' => $end, 'mapnoaccess' => true,
            'rawfindings' => [], 'rawtrendfindings' => [], 'rawcalendar' => null, 'rawcompare' => null,
        ]);
        $context = $page->map_context($PAGE->get_renderer('local_datacurso_heatmap'));
        $this->assertTrue($context['mapnoaccess']);
        $this->assertSame(0, $context['population']);
        $this->assertSame([], $context['sections']);
        $this->assertNull($context['mappending']);
        $this->assertSame(0, snapshot::computecount());
    }

    public function test_map_context_without_the_flag_fails_closed(): void {
        global $PAGE;
        $this->setUser($this->teacher);
        [$start, $end] = $this->window();
        $page = new report_page($this->course, 'alcance', 'all', 0, [
            'start' => $start, 'end' => $end,
            'rawfindings' => [], 'rawtrendfindings' => [], 'rawcalendar' => null, 'rawcompare' => null,
        ]);
        $this->assert_no_group_access(
            fn() => $page->map_context($PAGE->get_renderer('local_datacurso_heatmap')),
            'map_context without mapnoaccess'
        );
    }

    /**
     * Editing teacher control sees all six.
     *
     * Case: MDL-INT-022.
     */
    public function test_editing_teacher_control_sees_all_six(): void {
        $this->setUser($this->editor);
        [$start, $end] = $this->window();
        $state = view_state::from_array($this->course, []);
        $this->assertFalse($state->group_empty('map'));
        $matrix = report::matrix($this->course, $start, $end, 0);
        $this->assertSame(6, $matrix['population']);
        $this->assertSame(6, $matrix['metrics'][$this->cmid]['reach']);
        $groupmatrix = report::matrix($this->course, $start, $end, (int) $this->group->id);
        $this->assertSame(3, $groupmatrix['population']);
    }

    /**
     * Group member teacher sees only their group.
     *
     * Case: MDL-INT-022.
     */
    public function test_group_member_teacher_sees_only_their_group(): void {
        $this->getDataGenerator()->create_group_member(['groupid' => $this->group->id, 'userid' => $this->teacher->id]);
        report::reset_request_cache();
        $this->setUser($this->teacher);
        [$start, $end] = $this->window();
        $state = view_state::from_array($this->course, []);
        $this->assertFalse($state->group_empty('map'));
        $this->assertSame((int) $this->group->id, (int) $state->tab('map')['group']['groupid']);
        $matrix = report::matrix($this->course, $start, $end, (int) $this->group->id);
        $this->assertSame(3, $matrix['population']);
        $this->assert_no_group_access(fn() => report::matrix($this->course, $start, $end, 0), 'member teacher at groupid 0');
    }

    public function test_snapshot_builder_bypass_still_builds_whole_course(): void {
        // Cron/adhoc builds run under snapshot::building(): the course-wide bundle must still build,
        // whoever the current user is (it is persisted and only served back through the guard).
        $this->setUser($this->teacher);
        [$start, $end] = $this->window();
        snapshot::set_building(true);
        try {
            $bundle = report::matrix_bundle($this->course, $start, $end, 0);
            $grid = calendar::grid_payload($this->course, $start, $end, 0);
            $meta = cohorts::meta((int) $this->course->id, 0);
        } finally {
            snapshot::set_building(false);
        }
        $this->assertSame(6, $bundle['all']['population']);
        $this->assertArrayHasKey('available', $grid);
        $this->assertArrayHasKey('available', $meta);
    }

    /**
     * In visible groups a teacher who belongs to no group still chooses any group and the whole
     * course, and the group selector only has groups in a course that has them.
     *
     * Case: MDL-INT-022.
     */
    public function test_visible_groups_offer_every_group_and_no_groups_offer_none(): void {
        $generator = $this->getDataGenerator();
        $visible = $generator->create_course(['groupmode' => VISIBLEGROUPS, 'groupmodeforce' => 1]);
        $groupa = $generator->create_group(['courseid' => $visible->id]);
        $groupb = $generator->create_group(['courseid' => $visible->id]);
        $nogroups = $generator->create_course();
        $teacher = $generator->create_user();
        $generator->enrol_user($teacher->id, $visible->id, 'teacher');
        $generator->enrol_user($teacher->id, $nogroups->id, 'teacher');
        $this->setUser($teacher);

        $filter = report::group_filter($visible, 0);
        $this->assertFalse($filter['restricted']);
        $this->assertEqualsCanonicalizing(
            [(int) $groupa->id, (int) $groupb->id],
            array_map('intval', array_keys($filter['groups']))
        );
        $options = \local_datacurso_heatmap\output\filters_context::group_options($filter, \context_course::instance($visible->id));
        $this->assertTrue($options['hasgroups']);
        $this->assertSame(0, $options['options'][0]['value'], 'the whole course is offered');
        $this->assertSame((int) $groupb->id, (int) report::group_filter($visible, (int) $groupb->id)['groupid']);

        $options = \local_datacurso_heatmap\output\filters_context::group_options(
            report::group_filter($nogroups, 0),
            \context_course::instance($nogroups->id)
        );
        $this->assertFalse($options['hasgroups']);
    }
}
