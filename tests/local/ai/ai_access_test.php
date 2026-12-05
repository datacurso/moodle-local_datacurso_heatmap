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
 * Who may use the AI analysis: two administrator settings, both off by default, and the site
 * administrator always.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\ai\ai_access
 */
final class ai_access_test extends \advanced_testcase {
    /**
     * A plain teacher of a new course.
     *
     * @return \stdClass The teacher, already set as the current user.
     */
    private function login_teacher(): \stdClass {
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->setUser($teacher);
        return $teacher;
    }

    /**
     * Assert that a callable throws the "AI not enabled" exception.
     *
     * @param callable $call The call.
     * @return void
     */
    private function assert_disabled(callable $call): void {
        try {
            $call();
            $this->fail('Expected the AI analysis to be refused.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('ai:disabled', $exception->errorcode);
            $this->assertSame(get_string('ai:disabled', 'local_datacurso_heatmap'), $exception->getMessage());
        }
    }

    public function test_both_settings_are_off_when_never_saved(): void {
        $this->resetAfterTest();
        unset_config('aicourseenabled', 'local_datacurso_heatmap');
        unset_config('aiinstitutionalenabled', 'local_datacurso_heatmap');
        $this->login_teacher();

        $this->assertFalse(ai_access::course_enabled());
        $this->assertFalse(ai_access::institutional_enabled());
        $this->assertFalse(ai_access::allows_course());
        $this->assertFalse(ai_access::allows_institutional());
        $this->assert_disabled(fn() => ai_access::require_course());
        $this->assert_disabled(fn() => ai_access::require_institutional());
    }

    public function test_site_administrator_always_has_ai(): void {
        $this->resetAfterTest();
        set_config('aicourseenabled', 0, 'local_datacurso_heatmap');
        set_config('aiinstitutionalenabled', 0, 'local_datacurso_heatmap');
        $this->setAdminUser();

        $this->assertTrue(ai_access::allows_course());
        $this->assertTrue(ai_access::allows_institutional());
        ai_access::require_course();
        ai_access::require_institutional();
    }

    public function test_course_setting_enables_only_the_course_report(): void {
        $this->resetAfterTest();
        set_config('aicourseenabled', 1, 'local_datacurso_heatmap');
        set_config('aiinstitutionalenabled', 0, 'local_datacurso_heatmap');
        $this->login_teacher();

        $this->assertTrue(ai_access::allows_course());
        ai_access::require_course();
        $this->assertFalse(ai_access::allows_institutional());
        $this->assert_disabled(fn() => ai_access::require_institutional());
    }

    public function test_institutional_setting_enables_only_the_institutional_view(): void {
        $this->resetAfterTest();
        set_config('aicourseenabled', 0, 'local_datacurso_heatmap');
        set_config('aiinstitutionalenabled', 1, 'local_datacurso_heatmap');
        $this->login_teacher();

        $this->assertTrue(ai_access::allows_institutional());
        ai_access::require_institutional();
        $this->assertFalse(ai_access::allows_course());
        $this->assert_disabled(fn() => ai_access::require_course());
    }

    public function test_explicit_user_is_checked_instead_of_the_current_one(): void {
        global $USER;
        $this->resetAfterTest();
        set_config('aicourseenabled', 0, 'local_datacurso_heatmap');
        $teacher = $this->login_teacher();
        $admin = get_admin();

        $this->assertTrue(ai_access::allows_course((int) $admin->id));
        $this->assertFalse(ai_access::allows_course((int) $teacher->id));
        $this->assertSame((int) $teacher->id, (int) $USER->id);
    }

    public function test_guest_and_logged_out_users_follow_the_settings(): void {
        $this->resetAfterTest();
        set_config('aicourseenabled', 0, 'local_datacurso_heatmap');
        $this->setGuestUser();
        $this->assertFalse(ai_access::allows_course());
        $this->setUser(null);
        $this->assertFalse(ai_access::allows_course());
    }

    public function test_suggested_prompt_defaults_to_the_language_text(): void {
        $this->resetAfterTest();
        unset_config('aiprompt', 'local_datacurso_heatmap');
        $default = get_string('setting:aiprompt_default', 'local_datacurso_heatmap');

        $this->assertSame($default, ai_access::suggested_prompt());

        set_config('aiprompt', "   \n  ", 'local_datacurso_heatmap');
        $this->assertSame($default, ai_access::suggested_prompt());
    }

    public function test_suggested_prompt_uses_the_administrator_text(): void {
        $this->resetAfterTest();
        set_config('aiprompt', "  Which activities need attention?\n", 'local_datacurso_heatmap');

        $this->assertSame('Which activities need attention?', ai_access::suggested_prompt());
    }
}
