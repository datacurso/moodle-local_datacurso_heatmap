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

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../lib.php');

/**
 * Verify the tracker is only ever injected on an activity's own page,
 * never on a course overview listing several modules.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers ::local_datacurso_heatmap_inject_tracker
 */
final class lib_test extends \advanced_testcase {
    /**
     * Read the AMD module names queued via {@see \page_requirements_manager::js_call_amd()} from
     * the footer JavaScript the public get_end_code() renders: js_call_amd() inlines a
     * `require(['<modname>'], ...)` snippet per call, so module names are recovered by
     * pattern-matching that generated JS, in call order.
     *
     * @param \page_requirements_manager $requires The page's requirements manager.
     * @return string[] Queued AMD module names, in call order.
     */
    private function queued_amd_modules(\page_requirements_manager $requires): array {
        $code = $requires->get_end_code();
        preg_match_all('/require\(\[\'([^\']+)\'\]/', $code, $matches);
        return $matches[1];
    }

    /**
     * Prepare a course, a page/mod activity and an enrolled tracked student.
     */
    private function prepare(): array {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $page = $generator->create_module('page', ['course' => $course->id]);
        $student = $generator->create_user();
        $generator->enrol_user($student->id, $course->id, 'student');
        return [$course, $page, $student];
    }

    /**
     * A mod-* page with $PAGE->cm set queues the tracker for a tracked, non-teacher student.
     *
     * Case: MDL-INT-006.
     * Case: MDL-INT-007.
     * Case: MDL-UNIT-019.
     */
    public function test_tracker_injected_on_activity_page(): void {
        global $PAGE, $COURSE, $USER;
        [$course, $pagemod, $student] = $this->prepare();
        $this->setUser($student);
        $modinfo = get_fast_modinfo($course);
        $cm = $modinfo->get_cm($pagemod->cmid);

        $PAGE = new \moodle_page();
        $PAGE->set_context(\context_module::instance($cm->id));
        $PAGE->set_pagelayout('incourse');
        $PAGE->set_pagetype('mod-page-view');
        $PAGE->set_cm($cm, $course);
        $COURSE = $course;

        local_datacurso_heatmap_inject_tracker();

        $this->assertContains('local_datacurso_heatmap/tracker', $this->queued_amd_modules($PAGE->requires));

        // The user id only keys the browser-side copy of unsent summaries; it is never sent back.
        $code = $PAGE->requires->get_end_code();
        $this->assertStringContainsString('"userid":' . (int) $USER->id, $code);

        // The tracker sends to the save visits web service, never to the deprecated endpoint.
        $this->assertStringContainsString('"sesskey":"' . sesskey() . '"', $code);
        $this->assertStringNotContainsString('endpoint', $code);
        $this->assertStringNotContainsString('save_batch.php', $code);
    }

    /**
     * A book page tells the tracker which chapter is on screen: the one in its address, or the
     * first visible chapter the book opens on when the address names none. Any other activity
     * page sends no chapter.
     *
     * Case: MDL-INT-041.
     */
    public function test_tracker_receives_the_book_chapter_on_screen(): void {
        global $PAGE, $COURSE;
        [$course, $pagemod, $student] = $this->prepare();
        $book = $this->getDataGenerator()->create_module('book', ['course' => $course->id]);
        $bookgenerator = $this->getDataGenerator()->get_plugin_generator('mod_book');
        $bookgenerator->create_chapter(['bookid' => $book->id, 'pagenum' => 1, 'hidden' => 1]);
        $firstvisible = $bookgenerator->create_chapter(['bookid' => $book->id, 'pagenum' => 2]);
        $last = $bookgenerator->create_chapter(['bookid' => $book->id, 'pagenum' => 3]);
        $this->setUser($student);
        $modinfo = get_fast_modinfo($course);
        $COURSE = $course;

        $render = function (\cm_info $cm, string $pagetype, array $params): string {
            global $PAGE;
            $PAGE = new \moodle_page();
            $PAGE->set_context(\context_module::instance($cm->id));
            $PAGE->set_pagelayout('incourse');
            $PAGE->set_pagetype($pagetype);
            $PAGE->set_cm($cm, $cm->get_course());
            $PAGE->set_url('/mod/' . $cm->modname . '/view.php', ['id' => $cm->id] + $params);
            local_datacurso_heatmap_inject_tracker();
            return $PAGE->requires->get_end_code();
        };

        $bookcm = $modinfo->get_cm($book->cmid);
        $code = $render($bookcm, 'mod-book-view', ['chapterid' => $last->id]);
        $this->assertStringContainsString('"chapterid":' . $last->id, $code);
        $this->assertStringContainsString('"chapterid":' . $firstvisible->id, $render($bookcm, 'mod-book-view', []));
        $this->assertStringContainsString('"chapterid":0', $render($modinfo->get_cm($pagemod->cmid), 'mod-page-view', []));
    }

    /**
     * A course-view-* overview page never queues the tracker.
     *
     * Case: MDL-INT-006.
     */
    public function test_tracker_not_injected_on_course_view(): void {
        global $PAGE, $COURSE, $USER;
        [$course, $pagemod, $student] = $this->prepare();
        $this->setUser($student);

        $PAGE = new \moodle_page();
        $PAGE->set_context(\context_course::instance($course->id));
        $PAGE->set_pagelayout('course');
        $PAGE->set_pagetype('course-view-topics');
        $PAGE->set_course($course);
        $COURSE = $course;

        local_datacurso_heatmap_inject_tracker();

        $this->assertNotContains('local_datacurso_heatmap/tracker', $this->queued_amd_modules($PAGE->requires));
    }

    /**
     * A mod-* pagetype without $PAGE->cm actually set never queues the tracker.
     *
     * Case: MDL-INT-006.
     */
    public function test_tracker_not_injected_without_cm(): void {
        global $PAGE, $COURSE, $USER;
        [$course, $pagemod, $student] = $this->prepare();
        $this->setUser($student);

        $PAGE = new \moodle_page();
        $PAGE->set_context(\context_course::instance($course->id));
        $PAGE->set_pagelayout('course');
        $PAGE->set_pagetype('mod-page-view');
        $PAGE->set_course($course);
        $COURSE = $course;

        local_datacurso_heatmap_inject_tracker();

        $this->assertNotContains('local_datacurso_heatmap/tracker', $this->queued_amd_modules($PAGE->requires));
    }

    /**
     * A teacher (viewreport holder) on an activity page never queues the tracker.
     *
     * Case: MDL-INT-007.
     * Case: MDL-E2E-001.
     */
    public function test_tracker_not_injected_for_viewreport_holder(): void {
        global $PAGE, $COURSE, $USER;
        [$course, $pagemod, ] = $this->prepare();
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $this->setUser($teacher);
        $modinfo = get_fast_modinfo($course);
        $cm = $modinfo->get_cm($pagemod->cmid);

        $PAGE = new \moodle_page();
        $PAGE->set_context(\context_module::instance($cm->id));
        $PAGE->set_pagelayout('incourse');
        $PAGE->set_pagetype('mod-page-view');
        $PAGE->set_cm($cm, $course);
        $COURSE = $course;

        local_datacurso_heatmap_inject_tracker();

        $this->assertNotContains('local_datacurso_heatmap/tracker', $this->queued_amd_modules($PAGE->requires));
    }

    /**
     * An administrator using "Log in as" a student never queues the tracker.
     *
     * Case: MDL-INT-007.
     * Case: MDL-E2E-001.
     */
    public function test_tracker_not_injected_while_logged_in_as_student(): void {
        global $PAGE, $COURSE;
        [$course, $pagemod, $student] = $this->prepare();
        $this->setAdminUser();
        \core\session\manager::loginas($student->id, \context_course::instance($course->id));
        $modinfo = get_fast_modinfo($course);
        $cm = $modinfo->get_cm($pagemod->cmid);

        $PAGE = new \moodle_page();
        $PAGE->set_context(\context_module::instance($cm->id));
        $PAGE->set_pagelayout('incourse');
        $PAGE->set_pagetype('mod-page-view');
        $PAGE->set_cm($cm, $course);
        $COURSE = $course;

        local_datacurso_heatmap_inject_tracker();

        $this->assertTrue(\core\session\manager::is_loggedinas());
        $this->assertNotContains('local_datacurso_heatmap/tracker', $this->queued_amd_modules($PAGE->requires));
    }

    /**
     * A disabled course never queues the tracker, even though every other gate would pass.
     *
     * Case: MDL-INT-006.
     * Case: MDL-INT-012.
     */
    public function test_tracker_not_injected_for_disabled_course(): void {
        global $PAGE, $COURSE, $USER;
        [$course, $pagemod, $student] = $this->prepare();
        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', (string) $course->id, 'local_datacurso_heatmap');
        \local_datacurso_heatmap\local\availability::reset_cache();
        $this->setUser($student);
        $modinfo = get_fast_modinfo($course);
        $cm = $modinfo->get_cm($pagemod->cmid);

        $PAGE = new \moodle_page();
        $PAGE->set_context(\context_module::instance($cm->id));
        $PAGE->set_pagelayout('incourse');
        $PAGE->set_pagetype('mod-page-view');
        $PAGE->set_cm($cm, $course);
        $COURSE = $course;

        local_datacurso_heatmap_inject_tracker();

        $this->assertNotContains('local_datacurso_heatmap/tracker', $this->queued_amd_modules($PAGE->requires));
    }

    /**
     * A disabled course's navigation node is hidden even for a teacher with viewreport.
     *
     * Case: MDL-INT-012.
     * Case: MDL-INT-018.
     * Case: MDL-E2E-003.
     */
    public function test_navigation_node_hidden_for_disabled_course(): void {
        [$course, , ] = $this->prepare();
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', (string) $course->id, 'local_datacurso_heatmap');
        \local_datacurso_heatmap\local\availability::reset_cache();
        $this->setUser($teacher);

        $navigation = new \navigation_node('root');
        local_datacurso_heatmap_extend_navigation_course($navigation, $course, \context_course::instance($course->id));

        $this->assertFalse($navigation->find('local_datacurso_heatmap', \navigation_node::TYPE_CUSTOM));
    }

    /**
     * An enabled course's navigation node is still added for a teacher with viewreport.
     *
     * Case: MDL-INT-012.
     * Case: MDL-INT-018.
     */
    public function test_navigation_node_shown_for_enabled_course(): void {
        [$course, , ] = $this->prepare();
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        \local_datacurso_heatmap\local\availability::reset_cache();
        $this->setUser($teacher);

        $navigation = new \navigation_node('root');
        local_datacurso_heatmap_extend_navigation_course($navigation, $course, \context_course::instance($course->id));

        $this->assertNotFalse($navigation->find('local_datacurso_heatmap', \navigation_node::TYPE_CUSTOM));
    }

    /**
     * Institutional view (institutional-view task 2.4): the kill switch hides the category nav
     * node outright, before any capability check runs.
     *
     * Case: MDL-INT-033.
     */
    public function test_category_nav_hidden_when_institutional_disabled(): void {
        $this->resetAfterTest();
        $category = $this->getDataGenerator()->create_category();
        set_config('institutionalenabled', 0, 'local_datacurso_heatmap');
        $this->setAdminUser();

        $navigation = new \navigation_node('root');
        local_datacurso_heatmap_extend_navigation_category_settings($navigation, \context_coursecat::instance($category->id));

        $this->assertFalse($navigation->find('local_datacurso_heatmap_institutional', \navigation_node::TYPE_CUSTOM));
    }

    /**
     * A viewer without the institutional capability never gets the category nav node, whether or
     * not the kill switch is on.
     *
     * Case: MDL-INT-033.
     */
    public function test_category_nav_hidden_without_capability(): void {
        $this->resetAfterTest();
        $category = $this->getDataGenerator()->create_category();
        $teacher = $this->getDataGenerator()->create_user();
        $this->setUser($teacher);

        $navigation = new \navigation_node('root');
        local_datacurso_heatmap_extend_navigation_category_settings($navigation, \context_coursecat::instance($category->id));

        $this->assertFalse($navigation->find('local_datacurso_heatmap_institutional', \navigation_node::TYPE_CUSTOM));
    }

    /**
     * Once the capability exists (release commit) and a manager holds it, the enabled kill switch
     * shows the category nav node, pointed at this category's institutional page. Skipped before
     * release: until then the capability is not registered, so has_capability() always
     * returns false regardless of role.
     *
     * Case: MDL-INT-033.
     */
    public function test_category_nav_shown_when_enabled_and_capable(): void {
        global $DB;
        $this->resetAfterTest();
        $category = $this->getDataGenerator()->create_category();
        $manager = $this->getDataGenerator()->create_user();
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'manager']);
        role_assign($roleid, $manager->id, \context_coursecat::instance($category->id));
        $this->setUser($manager);

        $navigation = new \navigation_node('root');
        local_datacurso_heatmap_extend_navigation_category_settings($navigation, \context_coursecat::instance($category->id));

        $node = $navigation->find('local_datacurso_heatmap_institutional', \navigation_node::TYPE_CUSTOM);
        $this->assertNotFalse($node);
        $this->assertStringContainsString('categoryid=' . $category->id, $node->action->out(false));
    }

    /**
     * Render an activity page as the current user and return the AMD modules it queued.
     *
     * @param \stdClass $course Course record.
     * @param int $cmid Course module id.
     * @return string Footer JavaScript the page rendered.
     */
    private function render_activity_page(\stdClass $course, int $cmid): string {
        global $PAGE, $COURSE;
        $cm = get_fast_modinfo($course)->get_cm($cmid);
        $PAGE = new \moodle_page();
        $PAGE->set_context(\context_module::instance($cm->id));
        $PAGE->set_pagelayout('incourse');
        $PAGE->set_pagetype('mod-' . $cm->modname . '-view');
        $PAGE->set_cm($cm, $course);
        $COURSE = $course;
        local_datacurso_heatmap_inject_tracker();
        return $PAGE->requires->get_end_code();
    }

    /**
     * Whether a rendered footer queued the tracker.
     *
     * @param string $code Footer JavaScript.
     * @return bool True when the tracker module is required.
     */
    private function has_tracker(string $code): bool {
        return str_contains($code, "require(['local_datacurso_heatmap/tracker']");
    }

    /**
     * The tracker loads on the own page of a quiz and a forum, not only on a page resource.
     *
     * Case: MDL-INT-006.
     */
    public function test_tracker_injected_on_quiz_and_forum_pages(): void {
        [$course, , $student] = $this->prepare();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $forum = $this->getDataGenerator()->create_module('forum', ['course' => $course->id]);
        $this->setUser($student);

        $this->assertTrue($this->has_tracker($this->render_activity_page($course, (int) $quiz->cmid)));
        $this->assertTrue($this->has_tracker($this->render_activity_page($course, (int) $forum->cmid)));
    }

    /**
     * The tracker never loads on the dashboard (personal area), outside any course.
     *
     * Case: MDL-INT-006.
     */
    public function test_tracker_not_injected_on_the_dashboard(): void {
        global $PAGE, $COURSE, $SITE;
        [, , $student] = $this->prepare();
        $this->setUser($student);

        $PAGE = new \moodle_page();
        $PAGE->set_context(\context_user::instance($student->id));
        $PAGE->set_pagelayout('mydashboard');
        $PAGE->set_pagetype('my-index');
        $COURSE = $SITE;
        local_datacurso_heatmap_inject_tracker();

        $this->assertFalse($this->has_tracker($PAGE->requires->get_end_code()));
    }

    /**
     * The tracker configuration carries the configured send interval, idle timeout and enabled
     * types, and nothing that identifies screen positions: the browser only learns the activity.
     *
     * Case: MDL-UNIT-002.
     * Case: MDL-UNIT-015.
     * Case: MDL-UNIT-018.
     * Case: MDL-UNIT-019.
     */
    public function test_tracker_receives_configured_interval_idle_and_types(): void {
        [$course, $pagemod, $student] = $this->prepare();
        set_config('flushinterval', 45, 'local_datacurso_heatmap');
        set_config('idletimeout', 90, 'local_datacurso_heatmap');
        set_config('tracktypes', 'scroll,frustration', 'local_datacurso_heatmap');
        $this->setUser($student);

        $code = $this->render_activity_page($course, (int) $pagemod->cmid);

        $this->assertTrue($this->has_tracker($code));
        $this->assertStringContainsString('"interval":45000', $code);
        $this->assertStringContainsString('"idle":90000', $code);
        $this->assertStringContainsString('"types":["scroll","frustration"]', $code);
        $this->assertStringContainsString('"cmid":' . (int) $pagemod->cmid, $code);
    }

    /**
     * With every event type unchecked, or tracking disabled, no page loads the tracker.
     *
     * Case: MDL-UNIT-002.
     * Case: MDL-INT-003.
     * Case: MDL-E2E-002.
     */
    public function test_tracker_not_injected_when_disabled_or_without_types(): void {
        [$course, $pagemod, $student] = $this->prepare();
        $this->setUser($student);

        set_config('tracktypes', '', 'local_datacurso_heatmap');
        $this->assertFalse($this->has_tracker($this->render_activity_page($course, (int) $pagemod->cmid)));

        set_config('tracktypes', 'scroll,time', 'local_datacurso_heatmap');
        set_config('enabled', 0, 'local_datacurso_heatmap');
        $this->assertFalse($this->has_tracker($this->render_activity_page($course, (int) $pagemod->cmid)));

        set_config('enabled', 1, 'local_datacurso_heatmap');
        $this->assertTrue($this->has_tracker($this->render_activity_page($course, (int) $pagemod->cmid)));
    }

    /**
     * Guests are never tracked.
     *
     * Case: MDL-INT-007.
     */
    public function test_tracker_not_injected_for_guest(): void {
        [$course, $pagemod] = $this->prepare();
        $this->setGuestUser();

        $this->assertFalse($this->has_tracker($this->render_activity_page($course, (int) $pagemod->cmid)));
    }

    /**
     * A student whose enrolment is suspended or already ended is not tracked.
     *
     * Case: MDL-INT-007.
     */
    public function test_tracker_not_injected_for_suspended_or_expired_enrolment(): void {
        [$course, $pagemod] = $this->prepare();
        $generator = $this->getDataGenerator();
        $suspended = $generator->create_user();
        $generator->enrol_user($suspended->id, $course->id, 'student', 'manual', 0, 0, ENROL_USER_SUSPENDED);
        $expired = $generator->create_user();
        $generator->enrol_user($expired->id, $course->id, 'student', 'manual', time() - 10 * DAYSECS, time() - DAYSECS);

        $this->setUser($suspended);
        $this->assertFalse($this->has_tracker($this->render_activity_page($course, (int) $pagemod->cmid)));
        $this->setUser($expired);
        $this->assertFalse($this->has_tracker($this->render_activity_page($course, (int) $pagemod->cmid)));
    }

    /**
     * A teacher using "Switch role to" student is not tracked.
     *
     * Case: MDL-INT-007.
     */
    public function test_tracker_not_injected_while_role_switched(): void {
        global $DB;
        [$course, $pagemod] = $this->prepare();
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $this->setUser($teacher);
        $studentrole = (int) $DB->get_field('role', 'id', ['shortname' => 'student']);
        role_switch($studentrole, \context_course::instance($course->id));

        $this->assertFalse($this->has_tracker($this->render_activity_page($course, (int) $pagemod->cmid)));
    }

    /**
     * A student is not tracked on an activity hidden from them.
     *
     * Case: MDL-INT-007.
     */
    public function test_tracker_not_injected_on_hidden_activity(): void {
        [$course, , $student] = $this->prepare();
        $hidden = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'visible' => 0]);
        $this->setUser($student);

        $this->assertFalse($this->has_tracker($this->render_activity_page($course, (int) $hidden->cmid)));
    }

    /**
     * The report link appears for the non-editing teacher, the teacher and the manager, and not for
     * the student.
     *
     * Case: MDL-INT-018.
     * Case: MDL-INT-038.
     */
    public function test_navigation_node_follows_the_viewreport_roles(): void {
        [$course, , $student] = $this->prepare();
        $generator = $this->getDataGenerator();
        $expected = [];
        foreach (['teacher' => true, 'editingteacher' => true, 'manager' => true] as $role => $visible) {
            $user = $generator->create_user();
            $generator->enrol_user($user->id, $course->id, $role);
            $expected[] = [$user, $visible, $role];
        }
        $expected[] = [$student, false, 'student'];

        foreach ($expected as [$user, $visible, $role]) {
            $this->setUser($user);
            $navigation = new \navigation_node('root');
            local_datacurso_heatmap_extend_navigation_course($navigation, $course, \context_course::instance($course->id));
            $found = $navigation->find('local_datacurso_heatmap', \navigation_node::TYPE_CUSTOM);
            $this->assertSame($visible, $found !== false, $role);
        }
    }
}
