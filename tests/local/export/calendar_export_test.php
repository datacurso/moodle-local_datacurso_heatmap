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

namespace local_datacurso_heatmap\local\export;

use local_datacurso_heatmap\local\population;
use local_datacurso_heatmap\local\report;
use local_datacurso_heatmap\local\snapshot;
use local_datacurso_heatmap\local\view_state;
use local_datacurso_heatmap\output\report_page;
use PhpOffice\PhpSpreadsheet\Shared\Date;

/**
 * The activity-by-hour download stores each day as a real Excel date (3225), so a spreadsheet can
 * sort and filter the days; the cell text stays the page's own label for the PDF.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\export\calendar_export
 */
final class calendar_export_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        population::reset_cache();
        report::reset_request_cache();
        snapshot::reset_request_state();
    }

    /**
     * Build the calendar document of a 7-day range with one recorded hour and one active day.
     *
     * @return document
     */
    private function calendar_document(): document {
        global $DB, $PAGE;
        $this->resetAfterTest();
        // The daily trend is keyed by UTC days, so its dates match the grid's local days only in a
        // time zone behind UTC: the site's own (Bogotá), not PHPUnit's default (Perth).
        $this->setTimezone('America/Bogota');
        $this->setAdminUser();
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');

        $timezone = \core_date::get_user_timezone_object();
        $today = new \DateTimeImmutable('today', $timezone);
        $start = $today->modify('-6 days');
        $recorded = $start->modify('+2 days')->modify('10:00');
        $DB->insert_record('local_datacurso_heatmap_hourly', (object) [
            'courseid' => $course->id, 'groupid' => 0, 'hourstart' => $recorded->getTimestamp(),
            'activeusers' => 1, 'seconds' => 0,
        ]);
        $utcday = $recorded->getTimestamp() - ($recorded->getTimestamp() % DAYSECS);
        $DB->insert_record('local_datacurso_heatmap_daily', (object) [
            'courseid' => $course->id, 'cmid' => 0, 'userid' => $student->id, 'day' => $utcday,
            'clicks' => 1, 'seconds' => 10, 'maxscroll' => 0, 'views' => 1,
            'rageclicks' => 0, 'deadclicks' => 0, 'timemodified' => time(),
        ]);

        $state = view_state::from_array($course, [
            'calfrom' => $start->format('Y-m-d'),
            'calto' => $today->format('Y-m-d'),
        ]);
        $tabinfo = $state->tab('calendar');
        $reportpage = new report_page($course, $state->metric(), 'all', (int) $tabinfo['group']['groupid'], [
            'start' => $tabinfo['dates']['start'],
            'end' => $tabinfo['dates']['end'],
            'pendingsince' => time(),
            'mapnoaccess' => false,
        ]);
        $renderer = $PAGE->get_renderer('local_datacurso_heatmap');
        return exporter::build($state, 'calendar', $reportpage, $renderer);
    }

    /**
     * Find one section by key.
     *
     * @param document $document Document.
     * @param string $key Section key.
     * @return section
     */
    private function section(document $document, string $key): section {
        foreach ($document->sections as $section) {
            if ($section->key === $key) {
                return $section;
            }
        }
        $this->fail("No section $key");
    }

    public function test_grid_and_trend_days_are_excel_dates_with_one_format(): void {
        $document = $this->calendar_document();
        $format = get_string('export:xlsx:dateformat', 'local_datacurso_heatmap');

        $grid = $this->section($document, 'calendar');
        $this->assertGreaterThan(1, count($grid->rows), 'one row per real date of the range');
        $previous = null;
        foreach ($grid->rows as $row) {
            $daycell = $row[0];
            $this->assertNotNull($daycell->number, 'the day is a number (an Excel date), not text');
            $this->assertSame($format, $daycell->numformat);
            $this->assertDoesNotMatchRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $daycell->text, 'the PDF keeps the page label');
            if ($previous !== null) {
                $this->assertEquals($previous + 1, $daycell->number, 'consecutive days are consecutive dates');
            }
            $previous = $daycell->number;
        }

        $trend = $this->section($document, 'trend');
        $this->assertNotEmpty($trend->rows);
        foreach ($trend->rows as $row) {
            $datecell = $row[0];
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $datecell->text, 'the PDF keeps the ISO text');
            [$year, $month, $day] = array_map('intval', explode('-', $datecell->text));
            $this->assertEquals((float) Date::formattedPHPToExcel($year, $month, $day), $datecell->number);
            $this->assertSame($format, $datecell->numformat);
        }
    }

    public function test_grid_day_matches_the_trend_date_of_the_same_day(): void {
        $document = $this->calendar_document();
        $grid = $this->section($document, 'calendar');
        $trend = $this->section($document, 'trend');

        $griddays = array_map(fn(array $row): float => (float) $row[0]->number, $grid->rows);
        foreach ($trend->rows as $row) {
            $this->assertContains((float) $row[0]->number, $griddays);
        }
    }
}
