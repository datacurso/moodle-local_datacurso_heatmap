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
use local_datacurso_heatmap\local\view_state;
use local_datacurso_heatmap\output\report_page;

/**
 * The Findings export used to show the raw internal
 * codes ("info", "coldactivity") in the Severidad/Tipo columns -- never user-facing text anywhere
 * else in this plugin -- and a "Causas" cell starting with a lowercase letter (a stray mid-sentence
 * fragment once it is its own standalone cell, unlike the page's own "Possible causes:" lead-in).
 * This test goes through the REAL findings engine ({@see \local_datacurso_heatmap\local\findings::compute()})
 * so the seeded cold-activity finding is a genuine one, not a hand-built struct.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\export\exporter
 */
final class export_findings_labels_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        population::reset_cache();
        report::reset_request_cache();
    }

    /**
     * Findings export uses localized labels and capitalized causes.
     *
     * Case: MDL-INT-031.
     */
    public function test_findings_export_uses_localized_labels_and_capitalized_causes(): void {
        global $DB, $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $popular = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'name' => 'Actividad popular']);
        $cold = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'name' => 'Actividad fría']);

        $now = time();
        $day = $now - ($now % DAYSECS);
        // 6 students all view the popular activity (views=8 total across a few repeat views);
        // only ONE student, ONCE, ever views the cold one -- well under the 25% cold-activity
        // threshold against the resulting median ({@see \local_datacurso_heatmap\local\findings::cold_activity()}).
        for ($i = 0; $i < 6; $i++) {
            $student = $this->getDataGenerator()->create_user();
            $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
            $views = $i < 2 ? 4 : 0; // Two students view it twice each -> 8 total views.
            if ($views > 0) {
                $DB->insert_record('local_datacurso_heatmap_daily', (object) [
                    'courseid' => $course->id, 'cmid' => $popular->cmid, 'userid' => $student->id,
                    'day' => $day, 'clicks' => 1, 'seconds' => 60, 'maxscroll' => 90,
                    'views' => $views, 'rageclicks' => 0, 'deadclicks' => 0, 'timemodified' => $now,
                ]);
            }
            if ($i === 0) {
                $DB->insert_record('local_datacurso_heatmap_daily', (object) [
                    'courseid' => $course->id, 'cmid' => $cold->cmid, 'userid' => $student->id,
                    'day' => $day, 'clicks' => 1, 'seconds' => 10, 'maxscroll' => 20,
                    'views' => 1, 'rageclicks' => 0, 'deadclicks' => 0, 'timemodified' => $now,
                ]);
            }
        }
        accesslib_clear_all_caches_for_unit_testing();

        $state = view_state::from_array($course, []);
        $tabinfo = $state->tab('findings');
        $reportpage = new report_page($course, $state->metric(), $tabinfo['cohort'] ?? 'all', (int) $tabinfo['group']['groupid'], [
            'start' => $tabinfo['dates']['start'],
            'end' => $tabinfo['dates']['end'],
            'pendingsince' => time(),
            'mapnoaccess' => false,
        ]);
        $renderer = $PAGE->get_renderer('local_datacurso_heatmap');

        $document = exporter::build($state, 'findings', $reportpage, $renderer);
        $findingssection = $document->sections[0];
        $this->assertSame('findings', $findingssection->key);

        // 3225: six columns, the group title in a new first column "Priority".
        $this->assertCount(6, $findingssection->columns);
        $this->assertSame(get_string('export:col:priority', 'local_datacurso_heatmap'), $findingssection->columns[0]['label']);
        foreach ($findingssection->rows as $row) {
            $this->assertNotSame('', $row[1]->text, 'no group-title row: every row is a finding');
            $this->assertFalse($row[0]->bold, 'no bold group-title row');
        }

        $datarow = null;
        foreach ($findingssection->rows as $row) {
            if ($row[3]->text === 'Actividad fría') {
                $datarow = $row;
                break;
            }
        }
        $this->assertNotNull($datarow, 'the seeded cold-activity finding must actually appear (sanity check the seed itself)');

        [$prioritycell, $severitycell, $typecell, , $textcell, $causescell] = $datarow;

        $this->assertSame(get_string('finding:group:info', 'local_datacurso_heatmap'), $prioritycell->text);

        $this->assertNotSame('info', $severitycell->text, 'BUG: the raw severity code leaked into the export');
        $this->assertSame(get_string('finding:severity:info', 'local_datacurso_heatmap'), $severitycell->text);

        $this->assertNotSame('coldactivity', $typecell->text, 'BUG: the raw finding-type code leaked into the export');
        $this->assertSame(get_string('finding:type:coldactivity', 'local_datacurso_heatmap'), $typecell->text);

        $this->assertNotEmpty($causescell->text);
        $firstchar = \core_text::substr($causescell->text, 0, 1);
        $this->assertSame(
            \core_text::strtoupper($firstchar),
            $firstchar,
            'the standalone "Causas" cell must not start with a lowercase, mid-sentence-looking fragment'
        );
    }
}
