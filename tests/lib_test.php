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
     * Read the AMD module names queued via {@see \page_requirements_manager::js_call_amd()},
     * since Moodle exposes no public accessor for this.
     *
     * As of Moodle 5.1 (`core\output\requirements\page_requirements_manager`), `js_call_amd()` no
     * longer records structured calls in an `amdjscalls` array (that property no longer exists —
     * confirmed by reading the core class): it inlines a `require(['<modname>'], ...)` snippet
     * directly into the `amdjscode` array via `js_amd_inline()`. Module names are therefore
     * recovered by pattern-matching that generated JS, in call order.
     *
     * @param \page_requirements_manager $requires The page's requirements manager.
     * @return string[] Queued AMD module names, in call order.
     */
    private function queued_amd_modules(\page_requirements_manager $requires): array {
        $property = new \ReflectionProperty(\page_requirements_manager::class, 'amdjscode');
        $property->setAccessible(true);
        $code = implode("\n", (array) $property->getValue($requires));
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
        $property = new \ReflectionProperty(\page_requirements_manager::class, 'amdjscode');
        $property->setAccessible(true);
        $code = implode("\n", (array) $property->getValue($PAGE->requires));
        $this->assertStringContainsString('"userid":' . (int) $USER->id, $code);
    }

    /**
     * A course-view-* overview page never queues the tracker.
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
     */
    public function test_category_nav_shown_when_enabled_and_capable(): void {
        global $DB;
        $this->resetAfterTest();
        if (!\local_datacurso_heatmap\local\institutional\builder::schema_ready()) {
            $this->markTestSkipped('viewinstitutional lands in db/access.php with the 0.10.0 release commit.');
        }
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
}
