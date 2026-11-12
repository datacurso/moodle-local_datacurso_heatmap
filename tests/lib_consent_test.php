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

use local_datacurso_heatmap\local\consent;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../lib.php');
require_once(__DIR__ . '/fixtures/consent_fixtures.php');

/**
 * Tracker injection under the consent gate.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers ::local_datacurso_heatmap_inject_tracker
 */
final class lib_consent_test extends \advanced_testcase {
    use consent_fixtures;

    protected function tearDown(): void {
        consent::reset_cache();
        parent::tearDown();
    }

    /**
     * Queued AMD module names, read from the page footer JavaScript the public API renders.
     *
     * @param \page_requirements_manager $requires Requirements manager.
     * @return string[]
     */
    private function queued(\page_requirements_manager $requires): array {
        preg_match_all('/require\(\[\'([^\']+)\'\]/', $requires->get_end_code(), $matches);
        return $matches[1];
    }

    /**
     * Render an activity page as a student under a given consent setup and return whether the
     * tracker was queued.
     *
     * @param string $mode Consent mode.
     * @param ?bool $answer True accepted, false declined, null never answered.
     * @return bool
     */
    private function injected(string $mode, ?bool $answer): bool {
        global $PAGE, $COURSE;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $pagemod = $generator->create_module('page', ['course' => $course->id]);
        $student = $generator->create_user();
        $generator->enrol_user($student->id, $course->id, 'student');
        $version = $this->create_consent_policy();
        if ($answer === true) {
            $this->accept_policy($version->get('id'), (int) $student->id);
        } else if ($answer === false) {
            $this->decline_policy($version->get('id'), (int) $student->id);
        }
        $this->enable_consent($mode, (int) $version->get('policyid'));
        $this->setUser($student);

        $cm = get_fast_modinfo($course)->get_cm($pagemod->cmid);
        $PAGE = new \moodle_page();
        $PAGE->set_context(\context_module::instance($cm->id));
        $PAGE->set_pagelayout('incourse');
        $PAGE->set_pagetype('mod-page-view');
        $PAGE->set_cm($cm, $course);
        $COURSE = $course;

        local_datacurso_heatmap_inject_tracker();
        return in_array('local_datacurso_heatmap/tracker', $this->queued($PAGE->requires), true);
    }

    /**
     * Required mode, declined: not injected.
     *
     * Case: MDL-UNIT-010.
     * Case: MDL-INT-013.
     */
    public function test_required_declined_not_injected(): void {
        $this->assertFalse($this->injected('required', false));
    }

    /**
     * Required mode, never answered: not injected.
     *
     * Case: MDL-UNIT-010.
     * Case: MDL-INT-013.
     */
    public function test_required_unanswered_not_injected(): void {
        $this->assertFalse($this->injected('required', null));
    }

    /**
     * Required mode, accepted: injected.
     *
     * Case: MDL-UNIT-010.
     * Case: MDL-INT-013.
     */
    public function test_required_accepted_injected(): void {
        $this->assertTrue($this->injected('required', true));
    }

    /**
     * Objection mode, never answered: injected.
     *
     * Case: MDL-UNIT-010.
     * Case: MDL-INT-013.
     */
    public function test_objection_unanswered_injected(): void {
        $this->assertTrue($this->injected('objection', null));
    }

    /**
     * Objection mode, declined: not injected.
     *
     * Case: MDL-UNIT-010.
     * Case: MDL-INT-013.
     * Case: MDL-INT-007.
     */
    public function test_objection_declined_not_injected(): void {
        $this->assertFalse($this->injected('objection', false));
    }

    /**
     * Consent limited to one course: a student who never answered gets no tracker there and gets
     * it in another course.
     *
     * @return void
     */
    public function test_selected_scope_injects_only_outside_the_selection(): void {
        global $PAGE, $COURSE;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $inside = $generator->create_course();
        $outside = $generator->create_course();
        $student = $generator->create_user();
        $version = $this->create_consent_policy();
        $this->enable_consent('required', (int) $version->get('policyid'));
        $this->set_consent_scope('selected', [(int) $inside->id]);

        $results = [];
        foreach (['inside' => $inside, 'outside' => $outside] as $label => $course) {
            $pagemod = $generator->create_module('page', ['course' => $course->id]);
            $generator->enrol_user($student->id, $course->id, 'student');
            $this->setUser($student);
            $cm = get_fast_modinfo($course)->get_cm($pagemod->cmid);
            $PAGE = new \moodle_page();
            $PAGE->set_context(\context_module::instance($cm->id));
            $PAGE->set_pagelayout('incourse');
            $PAGE->set_pagetype('mod-page-view');
            $PAGE->set_cm($cm, $course);
            $COURSE = $course;
            local_datacurso_heatmap_inject_tracker();
            $results[$label] = in_array('local_datacurso_heatmap/tracker', $this->queued($PAGE->requires), true);
        }

        $this->assertSame(['inside' => false, 'outside' => true], $results);
    }
}
