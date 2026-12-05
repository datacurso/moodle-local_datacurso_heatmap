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

use local_datacurso_heatmap\local\institutional\rollup;
use local_datacurso_heatmap\local\snapshot;
use local_datacurso_heatmap\output\institutional_page;

/**
 * Institutional view policy guard:
 * nothing under classes/local/institutional, institutional.php, institutional_page.php or the
 * institutional templates may ever read teacher identity, and no rendered page may print one.
 * This is a source and output policy guard, not a unit test of one class.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class no_teacher_ranking_test extends \advanced_testcase {
    /** @var string[] Forbidden patterns: any of these reading teacher/contact identity. */
    private const FORBIDDEN = [
        'get_role_users', 'course_contacts', 'role_assignments', 'editingteacher', 'get_course_contacts',
    ];

    /**
     * Every institutional source and template file this change owns.
     */
    private function institutional_files(): array {
        $root = __DIR__ . '/..';
        return array_merge(
            glob($root . '/classes/local/institutional/*.php'),
            glob($root . '/classes/reportbuilder/local/*/*.php'),
            [
                $root . '/classes/output/institutional_page.php',
                $root . '/classes/output/institutional_cards.php',
                $root . '/institutional.php',
            ],
            glob($root . '/templates/inst*.mustache')
        );
    }

    /**
     * Scenario: an rg-equivalent scan over every institutional source and
     * template must find none of the forbidden teacher-identity patterns.
     *
     * Case: MDL-INT-057.
     */
    public function test_no_forbidden_pattern_in_institutional_sources(): void {
        $files = $this->institutional_files();
        $this->assertContains(__DIR__ . '/../classes/reportbuilder/local/entities/inst_course.php', $files);
        $this->assertContains(__DIR__ . '/../templates/inst_status_cell.mustache', $files);
        // The institutional PDF story names courses: it lives here so this guard covers it.
        $this->assertContains(__DIR__ . '/../classes/local/institutional/story.php', $files);
        foreach ($files as $file) {
            $source = file_get_contents($file);
            foreach (self::FORBIDDEN as $pattern) {
                $this->assertStringNotContainsString(
                    $pattern,
                    $source,
                    basename($file) . ' must never reference ' . $pattern
                );
            }
        }
    }

    /**
     * The category settings nav hook (lib.php) only ever checks the institutional capability and
     * the kill switch: it must not reference a teacher-identity pattern either, even though the
     * whole file also serves the (unrelated) course-level tracker injection.
     */
    public function test_no_forbidden_pattern_in_the_category_nav_hook(): void {
        $source = file_get_contents(__DIR__ . '/../lib.php');
        $start = strpos($source, 'function local_datacurso_heatmap_extend_navigation_category_settings');
        $this->assertNotFalse($start);
        $hook = substr($source, $start);
        foreach (self::FORBIDDEN as $pattern) {
            $this->assertStringNotContainsString($pattern, $hook, 'The category nav hook must never reference ' . $pattern);
        }
    }

    /**
     * A rendered institutional page never contains a teacher's fullname, even when a distinctively
     * named editingteacher is enrolled in one of the listed courses.
     *
     * Case: MDL-INT-057.
     * Case: MDL-E2E-010.
     */
    public function test_rendered_page_contains_no_teacher_fullname(): void {
        global $PAGE;
        $this->resetAfterTest();
        $category = $this->getDataGenerator()->create_category();
        $course = $this->getDataGenerator()->create_course(['category' => $category->id]);
        $teacher = $this->getDataGenerator()->create_user(['firstname' => 'Zorglubovich', 'lastname' => 'McDistinctive']);
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');

        $tz = \core_date::get_server_timezone_object();
        $payload = [
            'status' => 'active', 'population' => 20, 'activeusers' => 10, 'reachpct' => 50.0,
            'trackablecms' => 4, 'coldcount' => 0, 'cold' => [], 'bymod' => [],
        ];
        foreach (['inst:last30', 'inst:prev30'] as $key) {
            snapshot::persist((int) $course->id, 0, $key, $tz->getName(), 0, 1, 0, 0, 'x', $payload);
        }
        rollup::fold_category((int) $category->id, $tz);
        $this->setAdminUser();

        $PAGE->set_url(new \moodle_url('/local/datacurso_heatmap/institutional.php'));
        $data = (new institutional_page(\core_course_category::get((int) $category->id), 2))
            ->export_page($PAGE->get_renderer('core'));
        $html = $PAGE->get_renderer('local_datacurso_heatmap')->render_from_template(
            'local_datacurso_heatmap/institutional',
            $data,
        );

        $this->assertStringNotContainsString('Zorglubovich', $html);
        $this->assertStringNotContainsString('McDistinctive', $html);
    }
}
