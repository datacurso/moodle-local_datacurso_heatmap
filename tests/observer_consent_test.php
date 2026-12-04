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
use local_datacurso_heatmap\local\course_revision;
use local_datacurso_heatmap\task\consent_accepted_adhoc;
use local_datacurso_heatmap\task\consent_withdrawn_adhoc;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/consent_fixtures.php');

/**
 * The tool_policy acceptance observer: queues one deduplicated withdrawal task.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\observer
 */
final class observer_consent_test extends \advanced_testcase {
    use consent_fixtures;

    protected function tearDown(): void {
        consent::reset_cache();
        parent::tearDown();
    }

    /**
     * Build an acceptance event without triggering it.
     *
     * @param string $class 'created' or 'updated'.
     * @param int $userid User id.
     * @param int $versionid Policy version id.
     * @param int $status 0 or 1.
     * @return \core\event\base
     */
    private function event(string $class, int $userid, int $versionid, int $status): \core\event\base {
        $eventclass = '\\tool_policy\\event\\acceptance_' . $class;
        // The full {tool_policy_acceptances} column list: create_from_record() snapshots this
        // record via add_record_snapshot(), which on some core versions (observed on Moodle 4.5,
        // not reproduced on 5.1) raises a debugging() notice -- turned into a hard PHPUnit error by
        // advanced_testcase -- when the given record's fields don't exactly match the real table's.
        return $eventclass::create_from_record((object) [
            'id' => 1, 'userid' => $userid, 'policyversionid' => $versionid, 'status' => $status,
            'lang' => null, 'usermodified' => $userid, 'timecreated' => time(), 'timemodified' => time(),
            'note' => null,
        ]);
    }

    /**
     * Queued withdrawal tasks.
     *
     * @return \core\task\adhoc_task[]
     */
    private function queued(): array {
        return \core\task\manager::get_adhoc_tasks(consent_withdrawn_adhoc::class);
    }

    /**
     * A decline of the current version queues exactly one task, even when observed twice.
     *
     * Case: MDL-INT-015.
     */
    public function test_decline_queues_once(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $version = $this->create_consent_policy();
        $this->enable_consent('required', (int) $version->get('policyid'));

        observer::consent_acceptance_changed($this->event('created', (int) $user->id, (int) $version->get('id'), 0));
        observer::consent_acceptance_changed($this->event('updated', (int) $user->id, (int) $version->get('id'), 0));

        $tasks = $this->queued();
        $this->assertCount(1, $tasks);
        $task = reset($tasks);
        $this->assertEquals((object) ['userid' => (int) $user->id], $task->get_custom_data());
    }

    /**
     * Acceptances, other versions and a switched-off gate queue nothing.
     *
     * Case: MDL-INT-015.
     */
    public function test_ignored_events(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $version = $this->create_consent_policy();
        $other = $this->create_consent_policy();

        // Switch off.
        observer::consent_acceptance_changed($this->event('created', (int) $user->id, (int) $version->get('id'), 0));
        $this->enable_consent('required', (int) $version->get('policyid'));
        // Accepted.
        observer::consent_acceptance_changed($this->event('created', (int) $user->id, (int) $version->get('id'), 1));
        // Another policy's version.
        observer::consent_acceptance_changed($this->event('updated', (int) $user->id, (int) $other->get('id'), 0));

        $this->assertCount(0, $this->queued());
    }

    /**
     * A decline of an archived (no longer current) version queues nothing.
     *
     * Case: MDL-INT-015.
     */
    public function test_old_version_ignored(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $version = $this->create_consent_policy();
        $policyid = (int) $version->get('policyid');
        $this->publish_new_version($policyid);
        $this->enable_consent('objection', $policyid);

        observer::consent_acceptance_changed($this->event('updated', (int) $user->id, (int) $version->get('id'), 0));

        $this->assertCount(0, $this->queued());
    }

    /**
     * Accepting the policy again (after withdrawing) refreshes, once the queued task runs, the
     * prepared views of the student's courses inside the consent scope; courses outside it and
     * other users' courses stay as they are. The event itself does no work in the request.
     *
     * Case: pilot TestIA, student who withdrew and accepted again (gestor 3282).
     */
    public function test_accepting_again_refreshes_the_courses_of_the_student(): void {
        $this->resetAfterTest();
        // The acceptance observers are not internal: they run after commit. PostgreSQL runs each
        // test inside a delegated transaction, which would defer them to the end of the test.
        $this->preventResetByRollback();
        $inside = $this->getDataGenerator()->create_course();
        $outside = $this->getDataGenerator()->create_course();
        $elsewhere = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $inside->id, 'student');
        $this->getDataGenerator()->enrol_user($student->id, $outside->id, 'student');
        $version = $this->create_consent_policy();
        $this->enable_consent('objection', (int) $version->get('policyid'));
        $this->set_consent_scope('selected', [(int) $inside->id, (int) $elsewhere->id]);
        $this->decline_policy((int) $version->get('id'), (int) $student->id);
        course_revision::reset_cache();
        $before = $this->revisions([$inside, $outside, $elsewhere]);

        $this->accept_policy((int) $version->get('id'), (int) $student->id);

        course_revision::reset_cache();
        $this->assertSame($before, $this->revisions([$inside, $outside, $elsewhere]), 'Nothing is rebuilt in the request');
        $this->assertCount(1, $this->queued_accepted());

        $this->run_queued_accepted();

        course_revision::reset_cache();
        $after = $this->revisions([$inside, $outside, $elsewhere]);
        $this->assertGreaterThan($before[$inside->id], $after[$inside->id], 'The student\'s course in scope is refreshed');
        $this->assertSame($before[$outside->id], $after[$outside->id], 'A course outside the consent scope is not touched');
        $this->assertSame($before[$elsewhere->id], $after[$elsewhere->id], 'A course the student is not in is not touched');
    }

    /**
     * A first acceptance in objection mode changes nothing the report counts: no task.
     *
     * Case: security audit 3227/3282, MEDIUM finding.
     */
    public function test_first_acceptance_in_objection_mode_queues_nothing(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $version = $this->create_consent_policy();
        $this->enable_consent('objection', (int) $version->get('policyid'));

        observer::consent_acceptance_changed($this->event('created', (int) $user->id, (int) $version->get('id'), 1));

        $this->assertCount(0, $this->queued_accepted());
    }

    /**
     * A first acceptance in required mode makes the user counted: one task.
     *
     * Case: security audit 3227/3282, MEDIUM finding.
     */
    public function test_first_acceptance_in_required_mode_queues_one_task(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $version = $this->create_consent_policy();
        $this->enable_consent('required', (int) $version->get('policyid'));

        observer::consent_acceptance_changed($this->event('created', (int) $user->id, (int) $version->get('id'), 1));

        $tasks = $this->queued_accepted();
        $this->assertCount(1, $tasks);
        $this->assertEquals((object) ['userid' => (int) $user->id], reset($tasks)->get_custom_data());
    }

    /**
     * A re-acceptance (an update to status 1) queues one task even when observed twice, in both modes.
     *
     * Case: security audit 3227/3282, MEDIUM finding.
     */
    public function test_re_acceptance_queues_one_deduplicated_task(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $version = $this->create_consent_policy();
        $this->enable_consent('objection', (int) $version->get('policyid'));

        observer::consent_acceptance_changed($this->event('updated', (int) $user->id, (int) $version->get('id'), 1));
        observer::consent_acceptance_changed($this->event('updated', (int) $user->id, (int) $version->get('id'), 1));

        $tasks = $this->queued_accepted();
        $this->assertCount(1, $tasks);
        $this->assertEquals((object) ['userid' => (int) $user->id], reset($tasks)->get_custom_data());
    }

    /**
     * Queued acceptance tasks.
     *
     * @return \core\task\adhoc_task[]
     */
    private function queued_accepted(): array {
        return \core\task\manager::get_adhoc_tasks(consent_accepted_adhoc::class);
    }

    /**
     * Run every queued acceptance task, as cron would.
     *
     * @return void
     */
    private function run_queued_accepted(): void {
        foreach ($this->queued_accepted() as $task) {
            $task->execute();
        }
    }

    /**
     * Data revision of each course.
     *
     * @param \stdClass[] $courses Courses.
     * @return int[] Revision by course id.
     */
    private function revisions(array $courses): array {
        $revisions = [];
        foreach ($courses as $course) {
            $revisions[(int) $course->id] = course_revision::get((int) $course->id)->datarev;
        }
        return $revisions;
    }
}
