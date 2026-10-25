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

/**
 * A course backup restored as a new course carries none of the plugin data and does not fail
 * because of the plugin.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class backup_test extends \advanced_testcase {
    /**
     * Load the backup and restore libraries.
     */
    public static function setUpBeforeClass(): void {
        global $CFG;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        parent::setUpBeforeClass();
    }

    /**
     * Count the plugin rows that belong to one course.
     *
     * @param int $courseid Course id.
     * @return int Rows across the per-course plugin tables.
     */
    private function plugin_rows(int $courseid): int {
        global $DB;
        $total = 0;
        foreach (['logs', 'daily', 'hourly', 'interventions', 'snap', 'crev'] as $suffix) {
            $total += $DB->count_records('local_datacurso_heatmap_' . $suffix, ['courseid' => $courseid]);
        }
        return $total;
    }

    /**
     * Backup the course and restore it as a new course; the copy brings no plugin data and the
     * original keeps its own.
     *
     * Case: MDL-INT-045.
     */
    public function test_restored_course_has_no_plugin_data_and_original_keeps_it(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $page = $generator->create_module('page', ['course' => $course->id]);
        $student = $generator->create_user();
        $generator->enrol_user($student->id, $course->id, 'student');
        $DB->insert_record('local_datacurso_heatmap_logs', (object) [
            'courseid' => $course->id, 'userid' => $student->id, 'cmid' => $page->cmid,
            'visitid' => 'abababab-abab-4bab-8bab-000000000001', 'seconds' => 30,
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $course->id, 'cmid' => $page->cmid, 'userid' => $student->id, 'day' => 86400,
            'seconds' => 30, 'maxscroll' => 50, 'views' => 1, 'rageclicks' => 0, 'deadclicks' => 0,
            'timemodified' => time(),
        ]);
        $before = $this->plugin_rows((int) $course->id);
        $this->assertGreaterThan(0, $before);

        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $course->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            $USER->id
        );
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();

        $newcourseid = \restore_dbops::create_new_course(
            $course->fullname . ' copy',
            $course->shortname . '_copy',
            $course->category
        );
        $rc = new \restore_controller(
            $backupid,
            $newcourseid,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            $USER->id,
            \backup::TARGET_NEW_COURSE
        );
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();

        $this->assertTrue($DB->record_exists('course_modules', ['course' => $newcourseid]));
        $this->assertSame(0, $this->plugin_rows($newcourseid));
        $this->assertSame($before, $this->plugin_rows((int) $course->id));
    }
}
