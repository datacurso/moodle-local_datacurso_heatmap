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
}
