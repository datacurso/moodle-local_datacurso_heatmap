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

use local_datacurso_heatmap\local\digest;

/**
 * Uninstall step behaviour.
 *
 * Core drops every table this plugin declares in db/install.xml on its own, but never touches a
 * plain `user_preferences` row: {@see \local_datacurso_heatmap\local\digest} sets one per user to
 * remember the last ISO week a weekly digest was sent, and it would otherwise survive a full
 * uninstall/reinstall cycle.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers ::xmldb_local_datacurso_heatmap_uninstall
 */
final class uninstall_test extends \advanced_testcase {
    /**
     * Load the uninstall step function once per process.
     */
    public static function setUpBeforeClass(): void {
        global $CFG;
        require_once($CFG->dirroot . '/local/datacurso_heatmap/db/uninstall.php');
        parent::setUpBeforeClass();
    }

    /**
     * The digest-week marker preference is deleted for every user who has one.
     *
     * Case: MDL-INT-044.
     */
    public function test_uninstall_deletes_digest_week_preference_for_every_user(): void {
        global $DB;
        $this->resetAfterTest();
        $usera = $this->getDataGenerator()->create_user();
        $userb = $this->getDataGenerator()->create_user();
        set_user_preference(digest::PREF, '2026-W40', $usera);
        set_user_preference(digest::PREF, '2026-W41', $userb);
        // A different, unrelated preference must never be touched.
        set_user_preference('some_other_plugin_pref', 'keep-me', $usera);

        $this->assertTrue(\xmldb_local_datacurso_heatmap_uninstall());

        $this->assertSame(0, $DB->count_records('user_preferences', ['name' => digest::PREF]));
        $this->assertSame('keep-me', get_user_preferences('some_other_plugin_pref', null, $usera));
    }

    /**
     * Uninstalling on a site where nobody has the preference yet must not error.
     *
     * Case: MDL-INT-044.
     */
    public function test_uninstall_is_safe_with_no_preferences_set(): void {
        $this->resetAfterTest();
        $this->assertTrue(\xmldb_local_datacurso_heatmap_uninstall());
    }
}
