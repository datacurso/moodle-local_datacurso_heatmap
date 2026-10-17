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
use local_datacurso_heatmap\task\consent_legacy_purge_adhoc;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/consent_fixtures.php');

/**
 * The one-time legacy purge: set-based per course, requeues on deadline, done flag.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\task\consent_legacy_purge_adhoc
 */
final class consent_legacy_purge_adhoc_test extends \advanced_testcase {
    use consent_fixtures;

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
     * Seed one raw log and one daily row.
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
            'visitid' => sprintf('ffffffff-ffff-4fff-8fff-%012d', self::$sequence),
            'element_selector' => '#region-main', 'seconds' => 1, 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $courseid, 'cmid' => 0, 'userid' => $userid, 'day' => 86400 * self::$sequence,
            'clicks' => 1, 'seconds' => 0, 'maxscroll' => 0, 'views' => 0, 'rageclicks' => 0, 'deadclicks' => 0,
            'timemodified' => time(),
        ]);
    }

    /**
     * Rows of a user.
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
     * Two courses, one acceptor and one silent user in each; required mode on.
     *
     * @param string $legacy consentlegacy value.
     * @return array{0:int,1:int} [acceptor id, silent id]
     */
    private function scenario(string $legacy): array {
        $a = $this->getDataGenerator()->create_course();
        $b = $this->getDataGenerator()->create_course();
        $accepted = $this->getDataGenerator()->create_user();
        $silent = $this->getDataGenerator()->create_user();
        foreach ([$a, $b] as $course) {
            $this->seed((int) $course->id, (int) $accepted->id);
            $this->seed((int) $course->id, (int) $silent->id);
        }
        $version = $this->create_consent_policy();
        $this->accept_policy($version->get('id'), (int) $accepted->id);
        $this->enable_consent('required', (int) $version->get('policyid'));
        set_config('consentlegacy', $legacy, 'local_datacurso_heatmap');
        return [(int) $accepted->id, (int) $silent->id];
    }

    /**
     * Delete: only untrackable users' rows go, in every course, and the done flag is set.
     */
    public function test_purges_untrackable_only_and_sets_done(): void {
        $this->resetAfterTest();
        [$accepted, $silent] = $this->scenario('delete');

        (new consent_legacy_purge_adhoc())->execute();

        $this->assertSame(0, $this->rows($silent));
        $this->assertSame(4, $this->rows($accepted));
        $this->assertGreaterThan(0, (int) get_config('local_datacurso_heatmap', 'consentlegacydone'));
    }

    /**
     * Out of time after the first course: it requeues itself from the next course on.
     */
    public function test_requeues_on_deadline(): void {
        $this->resetAfterTest();
        [$accepted, $silent] = $this->scenario('delete');
        $task = new consent_legacy_purge_adhoc();
        $task->set_timelimit(0);

        $task->execute();

        $this->assertSame(2, $this->rows($silent), 'One course purged, one left.');
        $this->assertFalse(get_config('local_datacurso_heatmap', 'consentlegacydone'));
        $queued = \core\task\manager::get_adhoc_tasks(consent_legacy_purge_adhoc::class);
        $this->assertCount(1, $queued);
        $next = reset($queued);
        $this->assertGreaterThan(0, (int) $next->get_custom_data()->after);

        $next->execute();
        $this->assertSame(0, $this->rows($silent));
        $this->assertSame(4, $this->rows($accepted));
    }

    /**
     * keep, pending, switch off or already done: nothing is deleted.
     */
    public function test_noop_states(): void {
        $this->resetAfterTest();
        [, $silent] = $this->scenario('keep');
        (new consent_legacy_purge_adhoc())->execute();
        $this->assertSame(4, $this->rows($silent));

        set_config('consentlegacy', 'pending', 'local_datacurso_heatmap');
        (new consent_legacy_purge_adhoc())->execute();
        $this->assertSame(4, $this->rows($silent));

        set_config('consentlegacy', 'delete', 'local_datacurso_heatmap');
        set_config('consentlegacydone', time(), 'local_datacurso_heatmap');
        (new consent_legacy_purge_adhoc())->execute();
        $this->assertSame(4, $this->rows($silent));

        unset_config('consentlegacydone', 'local_datacurso_heatmap');
        set_config('consentenabled', 0, 'local_datacurso_heatmap');
        consent::reset_cache();
        (new consent_legacy_purge_adhoc())->execute();
        $this->assertSame(4, $this->rows($silent));
    }

    /**
     * A policy that is not usable (no current version) never triggers a purge.
     */
    public function test_noop_when_policy_not_ready(): void {
        $this->resetAfterTest();
        [, $silent] = $this->scenario('delete');
        \tool_policy\api::inactivate((int) get_config('local_datacurso_heatmap', 'consentpolicyid'));
        consent::reset_cache();

        (new consent_legacy_purge_adhoc())->execute();

        $this->assertSame(4, $this->rows($silent));
    }
}
