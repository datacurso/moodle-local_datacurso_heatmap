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
 * The shared per-user delete helper and the set-based legacy purge.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\userdata
 */
final class userdata_test extends \advanced_testcase {
    use \local_datacurso_heatmap\consent_fixtures;

    /** @var int Unique eventid suffix across the whole class. */
    private static int $sequence = 0;

    /**
     * Reset the consent and course-revision memos before each test, on top of the standard
     * sandbox setup.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        consent::reset_cache();
        course_revision::reset_cache();
    }

    /**
     * Reset the consent memo again after each test, so no state leaks into the next one.
     *
     * @return void
     */
    protected function tearDown(): void {
        consent::reset_cache();
        parent::tearDown();
    }

    /**
     * Seed one raw log, one daily row and one intervention recipient row for a user in a course.
     *
     * @param int $courseid Course id.
     * @param int $userid User id.
     * @param int $senderid Teacher id recorded as the intervention sender.
     * @return void
     */
    private function seed(int $courseid, int $userid, int $senderid): void {
        global $DB;
        self::$sequence++;
        $DB->insert_record('local_datacurso_heatmap_logs', (object) [
            'courseid' => $courseid, 'userid' => $userid, 'cmid' => null,
            'visitid' => sprintf('bbbbbbbb-bbbb-4bbb-8bbb-%012d', self::$sequence),
            'seconds' => 1, 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $courseid, 'cmid' => 0, 'userid' => $userid, 'day' => 86400 * self::$sequence,
            'clicks' => 1, 'seconds' => 0, 'maxscroll' => 0, 'views' => 0, 'rageclicks' => 0, 'deadclicks' => 0,
            'timemodified' => time(),
        ]);
        $interventionid = $DB->insert_record('local_datacurso_heatmap_interventions', (object) [
            'courseid' => $courseid, 'cmid' => 0, 'criterion' => 'test', 'criteriondata' => '{}',
            'senderid' => $senderid, 'recipientcount' => 1, 'timecreated' => time(),
        ]);
        $DB->insert_record('local_datacurso_heatmap_intrecip', (object) [
            'interventionid' => $interventionid, 'userid' => $userid,
        ]);
    }

    /**
     * Count one user's personal rows in one course.
     *
     * @param int $courseid Course id.
     * @param int $userid User id.
     * @return int Logs + daily + intrecip rows.
     */
    private function rows(int $courseid, int $userid): int {
        global $DB;
        $intrecip = $DB->count_records_sql(
            'SELECT COUNT(1) FROM {local_datacurso_heatmap_intrecip} ir
               JOIN {local_datacurso_heatmap_interventions} iv ON iv.id = ir.interventionid
              WHERE iv.courseid = :courseid AND ir.userid = :userid',
            ['courseid' => $courseid, 'userid' => $userid]
        );
        return $DB->count_records('local_datacurso_heatmap_logs', ['courseid' => $courseid, 'userid' => $userid])
            + $DB->count_records('local_datacurso_heatmap_daily', ['courseid' => $courseid, 'userid' => $userid])
            + $intrecip;
    }

    /**
     * delete_users_in_course() removes only the listed users, only in that course, and bumps datarev.
     *
     * @return void
     */
    public function test_delete_users_in_course(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $other = $this->getDataGenerator()->create_course();
        $gone = $this->getDataGenerator()->create_user();
        $kept = $this->getDataGenerator()->create_user();
        $this->seed((int) $course->id, (int) $gone->id, (int) $gone->id);
        $this->seed((int) $course->id, (int) $kept->id, (int) $kept->id);
        $this->seed((int) $other->id, (int) $gone->id, (int) $kept->id);

        userdata::delete_users_in_course([(int) $gone->id], (int) $course->id);

        $this->assertSame(0, $this->rows((int) $course->id, (int) $gone->id));
        $this->assertSame(3, $this->rows((int) $course->id, (int) $kept->id));
        $this->assertSame(3, $this->rows((int) $other->id, (int) $gone->id));
        $senderanonymised = $DB->record_exists(
            'local_datacurso_heatmap_interventions',
            ['courseid' => $course->id, 'senderid' => $gone->id]
        );
        $this->assertFalse($senderanonymised, 'Sender is anonymised.');
        $interventionkept = $DB->record_exists(
            'local_datacurso_heatmap_interventions',
            ['courseid' => $course->id, 'senderid' => 0]
        );
        $this->assertTrue($interventionkept, 'The intervention row itself is kept.');
        $datarev = (int) $DB->get_field('local_datacurso_heatmap_crev', 'datarev', ['courseid' => $course->id]);
        $this->assertGreaterThanOrEqual(1, $datarev);
    }

    /**
     * An empty user list is a no-op.
     *
     * @return void
     */
    public function test_delete_users_in_course_empty(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $this->seed((int) $course->id, (int) $user->id, (int) $user->id);
        userdata::delete_users_in_course([], (int) $course->id);
        $this->assertSame(3, $this->rows((int) $course->id, (int) $user->id));
    }

    /**
     * courses_for_user() unions logs, daily and intervention-recipient courses.
     *
     * @return void
     */
    public function test_courses_for_user(): void {
        global $DB;
        $this->resetAfterTest();
        $a = $this->getDataGenerator()->create_course();
        $b = $this->getDataGenerator()->create_course();
        $c = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $this->seed((int) $a->id, (int) $user->id, 0);
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $b->id, 'cmid' => 0, 'userid' => $user->id, 'day' => 0, 'clicks' => 1,
            'seconds' => 0, 'maxscroll' => 0, 'views' => 0, 'rageclicks' => 0, 'deadclicks' => 0, 'timemodified' => 1,
        ]);
        $ivid = $DB->insert_record('local_datacurso_heatmap_interventions', (object) [
            'courseid' => $c->id, 'cmid' => 0, 'criterion' => 'x', 'criteriondata' => '{}', 'senderid' => 0,
            'recipientcount' => 1, 'timecreated' => 1,
        ]);
        $DB->insert_record('local_datacurso_heatmap_intrecip', (object) ['interventionid' => $ivid, 'userid' => $user->id]);

        $expected = [(int) $a->id, (int) $b->id, (int) $c->id];
        sort($expected);
        $this->assertSame($expected, userdata::courses_for_user((int) $user->id));
        $this->assertSame([], userdata::courses_for_user((int) $user->id + 999));
    }

    /**
     * courses_for_user() also lists a course where the user only sent interventions.
     *
     * @return void
     */
    public function test_courses_for_user_includes_sender_only_courses(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $DB->insert_record('local_datacurso_heatmap_interventions', (object) [
            'courseid' => $course->id, 'cmid' => 0, 'criterion' => 'x', 'criteriondata' => '{}',
            'senderid' => $user->id, 'recipientcount' => 1, 'timecreated' => 1,
        ]);

        $this->assertSame([(int) $course->id], userdata::courses_for_user((int) $user->id));
    }

    /**
     * The legacy purge of one course removes only the users the consent filter rejects.
     *
     * @return void
     */
    public function test_delete_not_consented_in_course(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $other = $this->getDataGenerator()->create_course();
        $accepted = $this->getDataGenerator()->create_user();
        $never = $this->getDataGenerator()->create_user();
        $version = $this->create_consent_policy();
        $this->accept_policy($version->get('id'), (int) $accepted->id);
        $this->seed((int) $course->id, (int) $accepted->id, 0);
        $this->seed((int) $course->id, (int) $never->id, 0);
        $this->seed((int) $other->id, (int) $never->id, 0);
        $this->enable_consent('required', (int) $version->get('policyid'));

        $this->assertSame(1, userdata::count_not_consented_users());
        userdata::delete_not_consented_in_course((int) $course->id);

        $this->assertSame(3, $this->rows((int) $course->id, (int) $accepted->id));
        $this->assertSame(0, $this->rows((int) $course->id, (int) $never->id));
        $this->assertSame(3, $this->rows((int) $other->id, (int) $never->id), 'Other courses are untouched.');
    }

    /**
     * Consent limited to one course: the affected count only looks at that course and the purge
     * of another course deletes nothing.
     *
     * @return void
     */
    public function test_not_consented_limited_to_the_scope(): void {
        $this->resetAfterTest();
        $inside = $this->getDataGenerator()->create_course();
        $outside = $this->getDataGenerator()->create_course();
        $insideuser = $this->getDataGenerator()->create_user();
        $outsideuser = $this->getDataGenerator()->create_user();
        $this->seed((int) $inside->id, (int) $insideuser->id, 0);
        $this->seed((int) $outside->id, (int) $outsideuser->id, 0);
        $version = $this->create_consent_policy();
        $this->enable_consent('required', (int) $version->get('policyid'));
        $this->assertSame(2, userdata::count_not_consented_users());

        $this->set_consent_scope('selected', [(int) $inside->id]);
        $this->assertSame(1, userdata::count_not_consented_users());
        userdata::delete_not_consented_in_course((int) $outside->id);
        $this->assertSame(3, $this->rows((int) $outside->id, (int) $outsideuser->id));
        userdata::delete_not_consented_in_course((int) $inside->id);
        $this->assertSame(0, $this->rows((int) $inside->id, (int) $insideuser->id));
    }

    /**
     * With the switch off the legacy purge deletes nothing, whatever it is asked.
     *
     * @return void
     */
    public function test_delete_not_consented_noop_when_off(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $this->seed((int) $course->id, (int) $user->id, 0);

        // The count previews what the configured mode would leave out (H22), but nothing is
        // deleted while the gate is off.
        $this->assertSame(1, userdata::count_not_consented_users());
        userdata::delete_not_consented_in_course((int) $course->id);
        $this->assertSame(3, $this->rows((int) $course->id, (int) $user->id));
    }
}
