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
 * Aggregation under the consent gate: excluded users never reach the aggregates, the watermark
 * still advances, and a re-accept resumes without backfill.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\aggregator
 */
final class aggregator_consent_test extends \advanced_testcase {
    use \local_datacurso_heatmap\consent_fixtures;

    /** @var int Safety margin the aggregator uses. */
    private const SAFETY_MARGIN = 300;

    /** @var int Unique eventid suffix across the class. */
    private static int $sequence = 0;

    protected function setUp(): void {
        parent::setUp();
        consent::reset_cache();
        population::reset_cache();
        course_revision::reset_cache();
    }

    protected function tearDown(): void {
        consent::reset_cache();
        parent::tearDown();
    }

    /**
     * Insert one stored visit that measured one second of time, or one rage or dead click.
     *
     * @param int $courseid Course id.
     * @param int $userid User id.
     * @param string $type 'time', 'rageclick' or 'deadclick'.
     * @param ?int $cmid Module id.
     * @return void
     */
    private function raw(int $courseid, int $userid, string $type = 'time', ?int $cmid = null): void {
        global $DB;
        self::$sequence++;
        $timestamp = time() - self::SAFETY_MARGIN - 100;
        $DB->insert_record('local_datacurso_heatmap_logs', (object) [
            'courseid' => $courseid, 'userid' => $userid, 'cmid' => $cmid,
            'visitid' => sprintf('cccccccc-cccc-4ccc-8ccc-%012d', self::$sequence), 'lastseq' => 1,
            'seconds' => $type === 'time' ? 1 : 0,
            'rageclicks' => $type === 'rageclick' ? 1 : 0, 'deadclicks' => $type === 'deadclick' ? 1 : 0,
            'timecreated' => $timestamp, 'timemodified' => $timestamp,
        ]);
    }

    /**
     * Insert a course_module_viewed logstore row.
     *
     * @param int $courseid Course id.
     * @param int $userid User id.
     * @param int $cmid Module id.
     * @return void
     */
    private function view(int $courseid, int $userid, int $cmid): void {
        global $DB;
        $DB->insert_record('logstore_standard_log', (object) [
            'eventname' => '\\mod_page\\event\\course_module_viewed', 'component' => 'mod_page',
            'action' => 'viewed', 'target' => 'course_module', 'crud' => 'r', 'edulevel' => 2,
            'contextid' => \context_module::instance($cmid)->id, 'contextlevel' => CONTEXT_MODULE,
            'contextinstanceid' => $cmid, 'userid' => $userid, 'courseid' => $courseid, 'anonymous' => 0,
            'timecreated' => time() - self::SAFETY_MARGIN - 1, 'origin' => 'web', 'ip' => '127.0.0.1',
        ]);
    }

    /**
     * stage_raw and stage_log skip a declined user; the watermarks still advance.
     *
     * Case: MDL-INT-013.
     */
    public function test_declined_user_excluded_watermarks_advance(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('enabled_stores', 'logstore_standard', 'tool_log');
        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $declined = $this->getDataGenerator()->create_user();
        $accepted = $this->getDataGenerator()->create_user();
        $version = $this->create_consent_policy();
        $this->accept_policy($version->get('id'), (int) $accepted->id);
        $this->decline_policy($version->get('id'), (int) $declined->id);
        $this->enable_consent('required', (int) $version->get('policyid'));

        $this->raw((int) $course->id, (int) $declined->id);
        $this->raw((int) $course->id, (int) $accepted->id);
        $this->view((int) $course->id, (int) $declined->id, (int) $page->cmid);
        $this->view((int) $course->id, (int) $accepted->id, (int) $page->cmid);

        $this->assertTrue(aggregator::run(time() + 5));

        $this->assertFalse($DB->record_exists('local_datacurso_heatmap_daily', ['userid' => $declined->id]));
        $this->assertTrue($DB->record_exists('local_datacurso_heatmap_daily', ['userid' => $accepted->id]));
        $this->assertSame(1, (int) $DB->get_field(
            'local_datacurso_heatmap_daily',
            'views',
            ['userid' => $accepted->id, 'cmid' => $page->cmid]
        ));
        $this->assertGreaterThan(0, state::get('wm_rawid', 0));
        $this->assertGreaterThan(0, state::get('wm_logid', 0));
    }

    /**
     * Consent limited to one course: a student who never answered is merged in the other course
     * only, from both the visits and the standard log.
     *
     * @return void
     */
    public function test_selected_scope_filters_per_course(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('enabled_stores', 'logstore_standard', 'tool_log');
        $inside = $this->getDataGenerator()->create_course();
        $outside = $this->getDataGenerator()->create_course();
        $insidepage = $this->getDataGenerator()->create_module('page', ['course' => $inside->id]);
        $outsidepage = $this->getDataGenerator()->create_module('page', ['course' => $outside->id]);
        $user = $this->getDataGenerator()->create_user();
        $version = $this->create_consent_policy();
        $this->enable_consent('required', (int) $version->get('policyid'));
        $this->set_consent_scope('selected', [(int) $inside->id]);

        $this->raw((int) $inside->id, (int) $user->id);
        $this->raw((int) $outside->id, (int) $user->id);
        $this->view((int) $inside->id, (int) $user->id, (int) $insidepage->cmid);
        $this->view((int) $outside->id, (int) $user->id, (int) $outsidepage->cmid);

        $this->assertTrue(aggregator::run(time() + 5));

        $this->assertFalse($DB->record_exists('local_datacurso_heatmap_daily', ['courseid' => $inside->id]));
        $this->assertSame(1, (int) $DB->get_field(
            'local_datacurso_heatmap_daily',
            'views',
            ['courseid' => $outside->id, 'userid' => $user->id, 'cmid' => $outsidepage->cmid]
        ));
        $this->assertSame(1, (int) $DB->get_field(
            'local_datacurso_heatmap_daily',
            'seconds',
            ['courseid' => $outside->id, 'userid' => $user->id, 'cmid' => 0]
        ));
    }

    /**
     * The frustration counts of a declined user are never merged either.
     *
     * Case: MDL-INT-013.
     */
    public function test_frustration_excludes_declined_user(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $declined = $this->getDataGenerator()->create_user();
        $version = $this->create_consent_policy();
        $this->decline_policy($version->get('id'), (int) $declined->id);
        $this->enable_consent('objection', (int) $version->get('policyid'));

        $this->raw((int) $course->id, (int) $declined->id, 'rageclick', (int) $page->cmid);
        aggregator::run(time() + 5);

        $this->assertFalse($DB->record_exists('local_datacurso_heatmap_daily', ['courseid' => $course->id]));
    }

    /**
     * A re-accept resumes tracking from new events only (the skipped window is never backfilled).
     *
     * Case: MDL-INT-013.
     */
    public function test_reaccept_resumes_without_backfill(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $version = $this->create_consent_policy();
        $this->decline_policy($version->get('id'), (int) $user->id);
        $this->enable_consent('required', (int) $version->get('policyid'));

        $this->raw((int) $course->id, (int) $user->id);
        aggregator::run(time() + 5);
        $this->assertFalse($DB->record_exists('local_datacurso_heatmap_daily', ['userid' => $user->id]));

        $this->accept_policy($version->get('id'), (int) $user->id);
        $this->raw((int) $course->id, (int) $user->id);
        aggregator::run(time() + 5);

        $this->assertSame(1, (int) $DB->get_field('local_datacurso_heatmap_daily', 'seconds', ['userid' => $user->id]));
    }
}
