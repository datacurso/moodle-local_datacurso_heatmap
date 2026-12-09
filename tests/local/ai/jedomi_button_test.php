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

namespace local_datacurso_heatmap\local\ai;

/**
 * The "Ask Jedomi" button of the course report: who gets it and the suggestion it opens Jedomi with.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\ai\jedomi_button
 */
final class jedomi_button_test extends \advanced_testcase {
    /**
     * Skip when Jedomi and its public API are not installed, and enable it in the Datacurso AI provider.
     *
     * @return void
     */
    private function require_jedomi(): void {
        if (!class_exists(\local_jedomi\public_api::class)) {
            $this->markTestSkipped('local_jedomi with its public API is not installed.');
        }
        \aiprovider_datacurso\local\plugin_settings::set_enabled('local_jedomi', true);
    }

    /**
     * A course with a teacher and a student.
     *
     * @return array{0: \context_course, 1: \stdClass, 2: \stdClass} Context, teacher, student.
     */
    private function course_with_users(): array {
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        return [\context_course::instance($course->id), $teacher, $student];
    }

    public function test_teacher_gets_the_button_whatever_the_legacy_setting_says(): void {
        $this->resetAfterTest();
        $this->require_jedomi();
        [$context, $teacher] = $this->course_with_users();

        set_config('aicourseenabled', 0, 'local_datacurso_heatmap');
        $this->assertTrue(jedomi_button::is_offered((int) $teacher->id, $context));
    }

    public function test_student_never_gets_the_button(): void {
        $this->resetAfterTest();
        $this->require_jedomi();
        [$context, , $student] = $this->course_with_users();

        $this->assertFalse(jedomi_button::is_offered((int) $student->id, $context));
    }

    public function test_no_button_when_jedomi_is_not_available(): void {
        $this->resetAfterTest();
        $this->require_jedomi();
        [$context, $teacher] = $this->course_with_users();

        \aiprovider_datacurso\local\plugin_settings::set_enabled('local_jedomi', false);

        $this->assertFalse(jedomi_button::is_offered((int) $teacher->id, $context));
        $this->assertFalse(jedomi_button::is_offered((int) get_admin()->id, $context));
    }

    public function test_prompt_is_the_setting_followed_by_the_tab_and_its_filters(): void {
        $this->resetAfterTest();
        set_config('aiprompt', 'Review my course.', 'local_datacurso_heatmap');

        $prompt = jedomi_button::prompt('findings', 'Last 30 days · Group A');

        $this->assertStringStartsWith('Review my course.', $prompt);
        $this->assertStringContainsString(get_string('tab:findings', 'local_datacurso_heatmap'), $prompt);
        $this->assertStringContainsString('Last 30 days · Group A', $prompt);
    }

    public function test_prompt_uses_the_default_text_when_the_setting_is_empty(): void {
        $this->resetAfterTest();
        set_config('aiprompt', '', 'local_datacurso_heatmap');

        $prompt = jedomi_button::prompt('map', '');

        $this->assertStringStartsWith(get_string('setting:aiprompt_default', 'local_datacurso_heatmap'), $prompt);
        $this->assertStringContainsString(get_string('tab:map', 'local_datacurso_heatmap'), $prompt);
    }

    public function test_the_context_of_a_tab_button_has_its_own_tab_name_and_the_prompt_of_that_tab(): void {
        $this->resetAfterTest();
        set_config('aiprompt', 'Review my course.', 'local_datacurso_heatmap');

        $context = jedomi_button::for_tab('summary', 'Last 30 days');

        $this->assertSame('summary', $context['tabname']);
        $this->assertSame(jedomi_button::prompt('summary', 'Last 30 days'), $context['askjedomi']['prompt']);
        $this->assertStringContainsString(get_string('tab:summary', 'local_datacurso_heatmap'), $context['askjedomi']['prompt']);
    }
}
