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

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/consent_fixtures.php');

/**
 * Population denominators under the consent gate: one CASE WHEN query, excluded count.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\population
 */
final class population_consent_test extends \advanced_testcase {
    use \local_datacurso_heatmap\consent_fixtures;

    protected function setUp(): void {
        parent::setUp();
        population::reset_cache();
        consent::reset_cache();
        report::reset_request_cache();
    }

    protected function tearDown(): void {
        population::reset_cache();
        consent::reset_cache();
        parent::tearDown();
    }

    /**
     * Enrol $n students in a course.
     *
     * @param \stdClass $course Course.
     * @param int $n How many.
     * @return int[] Their ids.
     */
    private function students(\stdClass $course, int $n): array {
        $ids = [];
        for ($i = 0; $i < $n; $i++) {
            $user = $this->getDataGenerator()->create_user();
            $this->getDataGenerator()->enrol_user($user->id, $course->id, 'student');
            $ids[] = (int) $user->id;
        }
        return $ids;
    }

    /**
     * Switch off: same population as before, zero excluded.
     *
     * Case: MDL-INT-008.
     * Case: MDL-INT-013.
     */
    public function test_off_unchanged(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $ids = $this->students($course, 3);

        $trackable = population::trackable_userids((int) $course->id);
        sort($trackable);
        $this->assertSame($ids, $trackable);
        $this->assertSame(0, population::excluded_count((int) $course->id));
    }

    /**
     * Required mode: only acceptors count, the rest are reported as excluded.
     *
     * Case: MDL-INT-008.
     * Case: MDL-INT-013.
     */
    public function test_required_mode_excludes_and_counts(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        [$a, $b, $c] = $this->students($course, 3);
        $version = $this->create_consent_policy();
        $this->accept_policy($version->get('id'), $a);
        $this->decline_policy($version->get('id'), $b);
        $this->enable_consent('required', (int) $version->get('policyid'));

        $this->assertSame([$a], population::trackable_userids((int) $course->id));
        $this->assertSame(2, population::excluded_count((int) $course->id));
    }

    /**
     * Consent limited to another course: nobody is left out here and every student counts.
     *
     * @return void
     */
    public function test_out_of_scope_course_excludes_nobody(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $selected = $this->getDataGenerator()->create_course();
        $ids = $this->students($course, 3);
        $this->students($selected, 2);
        $version = $this->create_consent_policy();
        $this->enable_consent('required', (int) $version->get('policyid'));
        $this->set_consent_scope('selected', [(int) $selected->id]);

        $trackable = population::trackable_userids((int) $course->id);
        sort($trackable);
        $this->assertSame($ids, $trackable);
        $this->assertSame(0, population::excluded_count((int) $course->id));
        $this->assertSame([], population::trackable_userids((int) $selected->id));
        $this->assertSame(2, population::excluded_count((int) $selected->id));
    }

    /**
     * Objection mode: only decliners are excluded.
     *
     * Case: MDL-INT-013.
     */
    public function test_objection_mode(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        [$a, $b, $c] = $this->students($course, 3);
        $version = $this->create_consent_policy();
        $this->decline_policy($version->get('id'), $b);
        $this->enable_consent('objection', (int) $version->get('policyid'));

        $trackable = population::trackable_userids((int) $course->id);
        sort($trackable);
        $this->assertSame([$a, $c], $trackable);
        $this->assertSame(1, population::excluded_count((int) $course->id));
    }

    /**
     * A viewreport holder is never counted as "excluded for privacy" (they were never tracked).
     *
     * Case: MDL-INT-008.
     */
    public function test_viewreport_holder_not_counted(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->students($course, 1);
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $context = \context_course::instance($course->id);
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability('local/datacurso_heatmap:track', CAP_ALLOW, $roleid, $context->id, true);
        accesslib_clear_all_caches_for_unit_testing();
        $version = $this->create_consent_policy();
        $this->enable_consent('required', (int) $version->get('policyid'));

        $this->assertSame([], population::trackable_userids((int) $course->id));
        $this->assertSame(1, population::excluded_count((int) $course->id));
    }

    /**
     * Group scope: excluded count is per group.
     *
     * Case: MDL-INT-008.
     */
    public function test_group_scope(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        [$a, $b, $c] = $this->students($course, 3);
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $a]);
        $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $b]);
        $version = $this->create_consent_policy();
        $this->accept_policy($version->get('id'), $a);
        $this->enable_consent('required', (int) $version->get('policyid'));

        $this->assertSame([$a], population::trackable_userids((int) $course->id, (int) $group->id));
        $this->assertSame(1, population::excluded_count((int) $course->id, (int) $group->id));
        $this->assertSame(2, population::excluded_count((int) $course->id));
    }

    /**
     * k-anonymity: consent exclusion pushes a cohort under the floor and it is suppressed.
     *
     * Case: MDL-INT-050.
     */
    public function test_consent_exclusion_triggers_k_anonymity(): void {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $ids = $this->students($course, 5);
        $item = \grade_item::fetch_course_item($course->id);
        foreach ($ids as $id) {
            $item->update_final_grade($id, 90, 'test');
        }
        $this->assertFalse(cohorts::compute((int) $course->id)['high']['suppressed']);

        $version = $this->create_consent_policy();
        $this->decline_policy($version->get('id'), $ids[0]);
        $this->enable_consent('objection', (int) $version->get('policyid'));
        population::reset_cache();

        $result = cohorts::compute((int) $course->id);
        $this->assertSame(4, $result['high']['count']);
        $this->assertTrue($result['high']['suppressed']);
    }
}
