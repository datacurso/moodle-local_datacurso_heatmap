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
 * The combined availability + consent gate.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\trackable
 */
final class trackable_test extends \advanced_testcase {
    use \local_datacurso_heatmap\consent_fixtures;

    protected function tearDown(): void {
        consent::reset_cache();
        availability::reset_cache();
        parent::tearDown();
    }

    /**
     * Both gates open: trackable.
     *
     * Case: MDL-INT-013.
     */
    public function test_trackable_when_both_gates_open(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $this->assertTrue(trackable::is_trackable((int) $user->id, (int) $course->id, (int) $course->category));
        trackable::require_trackable((int) $user->id, (int) $course->id, (int) $course->category);
    }

    /**
     * A declined user in required mode is not trackable, with errornoconsent.
     *
     * Case: MDL-INT-013.
     */
    public function test_consent_gate(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $version = $this->create_consent_policy();
        $this->decline_policy($version->get('id'), (int) $user->id);
        $this->enable_consent('required', (int) $version->get('policyid'));

        $this->assertFalse(trackable::is_trackable((int) $user->id, (int) $course->id, (int) $course->category));
        try {
            trackable::require_trackable((int) $user->id, (int) $course->id, (int) $course->category);
            $this->fail('Expected errornoconsent.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('errornoconsent', $exception->errorcode);
        }
    }

    /**
     * Availability is checked FIRST: a disabled course reports errornotavailable even without consent.
     *
     * Case: MDL-INT-012.
     */
    public function test_availability_checked_before_consent(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $this->enable_consent('required', 0);
        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', (string) $course->id, 'local_datacurso_heatmap');
        availability::reset_cache();

        $this->assertFalse(trackable::is_trackable((int) $user->id, (int) $course->id, (int) $course->category));
        try {
            trackable::require_trackable((int) $user->id, (int) $course->id, (int) $course->category);
            $this->fail('Expected errornotavailable.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('errornotavailable', $exception->errorcode);
        }
    }
}
