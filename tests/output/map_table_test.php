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

namespace local_datacurso_heatmap\output;

use local_datacurso_heatmap\local\population;
use local_datacurso_heatmap\local\report;
use local_datacurso_heatmap\local\state;
use local_datacurso_heatmap\local\view_state;
use local_datacurso_heatmap\reportbuilder\local\systemreports\course_activities;

/**
 * The "View as table" switch of the course map: the activities table is rendered with the page when the
 * map has data, hidden behind a toggle, and never when there is nothing to list.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\output\report_page
 */
final class map_table_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        population::reset_cache();
        report::reset_request_cache();
        set_config('mincohortsize', 2, 'local_datacurso_heatmap');
        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');
        state::set('lastrun', time() - HOURSECS);
    }

    /**
     * A course with students who read a page.
     *
     * @param int $students Students.
     * @return \stdClass
     */
    private function course(int $students): \stdClass {
        global $DB, $PAGE;
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['timecreated' => time() - 10 * DAYSECS]);
        $cmid = (int) $generator->create_module('page', ['course' => $course->id])->cmid;
        for ($i = 0; $i < $students; $i++) {
            $student = $generator->create_and_enrol($course, 'student');
            $DB->insert_record('local_datacurso_heatmap_daily', (object) [
                'courseid' => $course->id, 'cmid' => $cmid, 'userid' => $student->id,
                'day' => (int) (floor(time() / DAYSECS) * DAYSECS) - DAYSECS, 'seconds' => 30, 'maxscroll' => 50,
                'views' => 1, 'rageclicks' => 0, 'deadclicks' => 0, 'timemodified' => time(),
            ]);
        }
        $PAGE->set_url(new \moodle_url('/local/datacurso_heatmap/view.php', ['courseid' => $course->id]));
        return $course;
    }

    /**
     * The values view.php hands the page.
     *
     * @param \stdClass $course Course.
     * @param bool $withtable Whether the report parameters of the table travel too.
     * @param array $more Values to add or replace.
     * @return array
     */
    private function extra(\stdClass $course, bool $withtable = true, array $more = []): array {
        $today = new \DateTimeImmutable('today', \core_date::get_user_timezone_object());
        $state = view_state::from_array($course, [
            'mapfrom' => $today->modify('-9 days')->format('Y-m-d'), 'mapto' => $today->format('Y-m-d'),
        ]);
        $tab = $state->tab('map');
        return $more + [
            'start' => $tab['dates']['start'], 'end' => $tab['dates']['end'],
            'rawfindings' => [], 'rawtrendfindings' => [], 'rawcalendar' => null, 'rawcalendartrend' => null,
            'rawcompare' => null, 'pendingsince' => time(),
            'mapfilters' => ['prefix' => 'map'], 'cmpfilters' => ['prefix' => 'cmp'], 'fndfilters' => ['prefix' => 'fnd'],
        ] + ($withtable ? ['mapreportparams' => course_activities::parameters($state)] : []);
    }

    /**
     * The context of the page.
     *
     * @param \stdClass $course Course.
     * @param array $extra Values of the page.
     * @return array
     */
    private function context(\stdClass $course, array $extra): array {
        global $PAGE;
        $page = new report_page($course, 'alcance', 'all', 0, $extra);
        return $page->export_for_template($PAGE->get_renderer('local_datacurso_heatmap'));
    }

    /**
     * A map with data carries the table, already rendered.
     */
    public function test_a_map_with_data_carries_the_table(): void {
        $course = $this->course(3);
        $context = $this->context($course, $this->extra($course));

        $this->assertTrue($context['hasmaptable']);
        $this->assertStringContainsString('data-action="compare-open-activity"', $context['maptablehtml']);
        $this->assertStringContainsString('data-report-parameters', $context['maptablehtml']);
    }

    /**
     * Nothing to list, nothing to switch to: no table without data, without parameters or without access.
     */
    public function test_no_table_when_there_is_nothing_to_list(): void {
        $nostudents = $this->course(0);
        $this->assertFalse($this->context($nostudents, $this->extra($nostudents))['hasmaptable']);

        $course = $this->course(3);
        $this->assertFalse($this->context($course, $this->extra($course, false))['hasmaptable']);
        $this->assertFalse($this->context($course, $this->extra($course, true, ['mapnoaccess' => true]))['hasmaptable']);
    }

    /**
     * The map template offers the switch with both views, the table hidden until chosen.
     */
    public function test_the_template_offers_the_switch_with_the_table_hidden(): void {
        global $PAGE;
        $course = $this->course(3);
        $context = $this->context($course, $this->extra($course));

        $renderer = $PAGE->get_renderer('local_datacurso_heatmap');
        $html = $renderer->render_from_template('local_datacurso_heatmap/course_map', $context);

        $this->assertStringContainsString('data-region="map-view-toggle"', $html);
        $this->assertStringContainsString(get_string('activities:view:table', 'local_datacurso_heatmap'), $html);
        $this->assertMatchesRegularExpression('/data-region="activities-table-wrap"[^>]*\bhidden\b/', $html);
        $this->assertStringContainsString('data-region="map-visual"', $html);

        $plain = $PAGE->get_renderer('local_datacurso_heatmap')->render_from_template(
            'local_datacurso_heatmap/course_map',
            ['hasmaptable' => false] + $context
        );
        $this->assertStringNotContainsString('data-region="map-view-toggle"', $plain);
    }
}
