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

namespace local_datacurso_heatmap\task;

use local_datacurso_heatmap\local\consent;
use local_datacurso_heatmap\local\course_revision;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/consent_fixtures.php');

/**
 * The withdrawal task: deletes (or only invalidates) the user's data in every course.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\task\consent_withdrawn_adhoc
 */
final class consent_withdrawn_adhoc_test extends \advanced_testcase {
    use \local_datacurso_heatmap\consent_fixtures;

    /** @var int Unique eventid suffix. */
    private static int $sequence = 0;

    protected function setUp(): void {
        parent::setUp();
        consent::reset_cache();
        course_revision::reset_cache();
    }

    protected function tearDown(): void {
        consent::reset_cache();
        parent::tearDown();
    }

    /**
     * Seed a raw log and a daily row.
     *
     * @param int $courseid Course id.
     * @param int $userid User id.
     * @return void
     */
    private function seed(int $courseid, int $userid): void {
        global $DB;
        self::$sequence++;
        $DB->insert_record('local_datacurso_heatmap_logs', (object) [
            'courseid' => $courseid, 'userid' => $userid, 'cmid' => null,
            'visitid' => sprintf('eeeeeeee-eeee-4eee-8eee-%012d', self::$sequence),
            'seconds' => 1, 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $courseid, 'cmid' => 0, 'userid' => $userid, 'day' => 86400 * self::$sequence,
            'clicks' => 1, 'seconds' => 0, 'maxscroll' => 0, 'views' => 0, 'rageclicks' => 0, 'deadclicks' => 0,
            'timemodified' => time(),
        ]);
    }

    /**
     * Run the task for one user.
     *
     * @param int $userid User id.
     * @return void
     */
    private function run_task(int $userid): void {
        $task = new consent_withdrawn_adhoc();
        $task->set_custom_data(['userid' => $userid]);
        $task->execute();
    }

    /**
     * Rows of a user everywhere.
     *
     * @param int $userid User id.
     * @return int
     */
    private function rows(int $userid): int {
        global $DB;
        return $DB->count_records('local_datacurso_heatmap_logs', ['userid' => $userid])
            + $DB->count_records('local_datacurso_heatmap_daily', ['userid' => $userid]);
    }

    /**
     * A declined user's data goes in every course; other users stay; datarev is bumped.
     *
     * Case: MDL-INT-015.
     * Case: MDL-E2E-004.
     */
    public function test_deletes_in_every_course(): void {
        global $DB;
        $this->resetAfterTest();
        $a = $this->getDataGenerator()->create_course();
        $b = $this->getDataGenerator()->create_course();
        $gone = $this->getDataGenerator()->create_user();
        $kept = $this->getDataGenerator()->create_user();
        $this->seed((int) $a->id, (int) $gone->id);
        $this->seed((int) $b->id, (int) $gone->id);
        $this->seed((int) $a->id, (int) $kept->id);
        $version = $this->create_consent_policy();
        $this->decline_policy($version->get('id'), (int) $gone->id);
        $this->enable_consent('objection', (int) $version->get('policyid'));

        $this->run_task((int) $gone->id);

        $this->assertSame(0, $this->rows((int) $gone->id));
        $this->assertSame(2, $this->rows((int) $kept->id));
        foreach ([$a, $b] as $course) {
            $this->assertGreaterThanOrEqual(
                1,
                (int) $DB->get_field('local_datacurso_heatmap_crev', 'datarev', ['courseid' => $course->id])
            );
        }
    }

    /**
     * Consent limited to one course: a withdrawal erases the user's data there only.
     *
     * @return void
     */
    public function test_withdrawal_deletes_only_in_scope_courses(): void {
        global $DB;
        $this->resetAfterTest();
        $inside = $this->getDataGenerator()->create_course();
        $outside = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $this->seed((int) $inside->id, (int) $user->id);
        $this->seed((int) $outside->id, (int) $user->id);
        $version = $this->create_consent_policy();
        $this->decline_policy($version->get('id'), (int) $user->id);
        $this->enable_consent('objection', (int) $version->get('policyid'));
        $this->set_consent_scope('selected', [(int) $inside->id]);

        $this->run_task((int) $user->id);

        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_logs', ['courseid' => $inside->id]));
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_daily', ['courseid' => $inside->id]));
        $this->assertSame(2, $this->rows((int) $user->id), 'The course outside the selection keeps its data.');
    }

    /**
     * A teacher who declines the policy keeps their name on the follow-up messages they sent, in
     * a course where they only sent messages and in one where they also have tracking data: only
     * their own tracking data as a student is erased. A student's recipient rows are erased.
     *
     * Case: MDL-INT-015.
     * Case: MDL-INT-039.
     */
    public function test_withdrawal_keeps_the_teacher_sent_interventions(): void {
        global $DB;
        $this->resetAfterTest();
        $senderonly = $this->getDataGenerator()->create_course();
        $tracked = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_user();
        $student = $this->getDataGenerator()->create_user();
        $this->seed((int) $tracked->id, (int) $teacher->id);
        $ivids = [];
        foreach ([$senderonly, $tracked] as $course) {
            $ivids[] = $DB->insert_record('local_datacurso_heatmap_interventions', (object) [
                'courseid' => $course->id, 'cmid' => 0, 'criterion' => 'x', 'criteriondata' => '{}',
                'senderid' => $teacher->id, 'recipientcount' => 1, 'timecreated' => 1,
            ]);
        }
        $DB->insert_record('local_datacurso_heatmap_intrecip', (object) [
            'interventionid' => $ivids[1], 'userid' => $student->id, 'returnedat' => null,
        ]);
        $version = $this->create_consent_policy();
        $this->decline_policy($version->get('id'), (int) $teacher->id);
        $this->decline_policy($version->get('id'), (int) $student->id);
        $this->enable_consent('required', (int) $version->get('policyid'));

        $this->run_task((int) $teacher->id);
        $this->run_task((int) $student->id);

        foreach ($ivids as $ivid) {
            $this->assertEquals($teacher->id, $DB->get_field('local_datacurso_heatmap_interventions', 'senderid', ['id' => $ivid]));
        }
        $this->assertSame(0, $this->rows((int) $teacher->id));
        $this->assertSame(0, $DB->count_records('local_datacurso_heatmap_intrecip', ['userid' => $student->id]));
    }

    /**
     * deleteonwithdrawal = 0: data is kept, snapshots are only invalidated.
     *
     * Case: MDL-INT-015.
     */
    public function test_keep_only_invalidates(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $this->seed((int) $course->id, (int) $user->id);
        $version = $this->create_consent_policy();
        $this->decline_policy($version->get('id'), (int) $user->id);
        $this->enable_consent('objection', (int) $version->get('policyid'), 0);

        $this->run_task((int) $user->id);

        $this->assertSame(2, $this->rows((int) $user->id));
        $this->assertGreaterThanOrEqual(
            1,
            (int) $DB->get_field('local_datacurso_heatmap_crev', 'datarev', ['courseid' => $course->id])
        );
    }

    /**
     * Re-accepted before cron ran: nothing is deleted.
     *
     * Case: MDL-INT-015.
     */
    public function test_reaccept_race_is_noop(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $this->seed((int) $course->id, (int) $user->id);
        $version = $this->create_consent_policy();
        $this->decline_policy($version->get('id'), (int) $user->id);
        $this->enable_consent('required', (int) $version->get('policyid'));
        $this->accept_policy($version->get('id'), (int) $user->id);

        $this->run_task((int) $user->id);

        $this->assertSame(2, $this->rows((int) $user->id));
    }

    /**
     * Switched off after queueing: nothing is deleted.
     *
     * Case: MDL-INT-015.
     */
    public function test_switch_off_is_noop(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $this->seed((int) $course->id, (int) $user->id);

        $this->run_task((int) $user->id);

        $this->assertSame(2, $this->rows((int) $user->id));
    }
}
