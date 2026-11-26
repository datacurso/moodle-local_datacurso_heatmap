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
 * Regression for the report-export change's confirmed map bug: EVERY Map-tab export cell showed
 * "No data" even when there was real, aggregated daily data. Root cause: report_page::map_context()
 * reshapes each cm's `metrics` into a numeric LIST (`[['name' => $name] + $entry, ...]`, needed so
 * the server-rendered/no-JS markup can still show a "current" triple, {@see report_page::map_context()}
 * around the `$exported['metrics'] = array_values(array_map(...))` line) -- but
 * {@see exporter::map_cm_row()} still read it as an ASSOC map keyed by metric name
 * (`$bymetric[$metricname]`), so every lookup missed and fell into the nodata branch.
 *
 * This test goes through the REAL pipeline export.php itself uses: {@see view_state::from_array()}
 * + a real {@see report_page} + {@see exporter::build()} -- never a hand-built `metrics` array --
 * because a hand-built fixture already has the "right" (assoc) shape and cannot catch a reshape bug
 * that only exists in {@see report_page}'s OWN real output.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\export\exporter
 */
final class export_map_realdata_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        // These are per-PROCESS static caches (population by courseid/groupid, report::matrix()'s
        // own request cache, snapshot::available()'s memo), never reset by PHPUnit's per-test DB
        // rollback -- and Moodle phpunit REUSES auto-increment ids across tests (rollback-based
        // reset, not truncation), so a stale entry from an EARLIER test's course/group can silently
        // apply here too (see {@see \local_datacurso_heatmap\local\group_scope_test}'s own setUp for
        // the same reason).
        population::reset_cache();
        report::reset_request_cache();
    }

    /**
     * Find the {@see cell}[] row for the activity named $name inside $rows (map section rows are
     * [section, activity, metric1, metric2, ...], one row per activity, never a section-title row).
     *
     * @param cell[][] $rows Map section rows.
     * @param string $name Activity name to find.
     * @return cell[]
     */
    private function find_row(array $rows, string $name): array {
        foreach ($rows as $row) {
            if ($row[1]->text === $name) {
                return $row;
            }
        }
        $this->fail('No row found for activity "' . $name . '" among ' . count($rows) . ' rows.');
    }

    /**
     * Populated and empty activities export correctly through the real pipeline.
     *
     * Case: MDL-INT-031.
     * Case: MDL-UNIT-035.
     */
    public function test_populated_and_empty_activities_export_correctly_through_the_real_pipeline(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $populated = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'name' => 'Actividad con datos']);
        $empty = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'name' => 'Actividad sin datos']);

        // At least 6 students, all viewing the populated activity (never the empty one), so alcance for
        // the populated cm is a clean 100% (reach 6 / population 6) -- deterministic bucket 6, the
        // top of METRIC_THRESHOLDS['alcance'] (>= 80 => bucket 6) -- while the empty cm gets ZERO
        // daily rows at all (genuine "no data", never a recorded zero).
        $now = time();
        $day = $now - ($now % DAYSECS);
        for ($i = 0; $i < 6; $i++) {
            $student = $this->getDataGenerator()->create_user();
            $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
            $DB->insert_record('local_datacurso_heatmap_daily', (object) [
                'courseid' => $course->id, 'cmid' => $populated->cmid, 'userid' => $student->id,
                'day' => $day, 'clicks' => 3, 'seconds' => 600 + $i, 'maxscroll' => 90,
                'views' => 4, 'rageclicks' => 0, 'deadclicks' => 0, 'timemodified' => $now,
            ]);
        }
        accesslib_clear_all_caches_for_unit_testing();

        global $PAGE;
        $state = view_state::from_array($course, []);
        $tabinfo = $state->tab('map');
        $reportpage = new report_page($course, $state->metric(), $tabinfo['cohort'] ?? 'all', (int) $tabinfo['group']['groupid'], [
            'start' => $tabinfo['dates']['start'],
            'end' => $tabinfo['dates']['end'],
            'pendingsince' => time(),
            'mapnoaccess' => false,
        ]);
        $renderer = $PAGE->get_renderer('local_datacurso_heatmap');

        // Sanity check first: the page's OWN map_context() must actually carry real data for the
        // populated cm (otherwise this test would prove nothing about the export bug specifically).
        $pagectx = $reportpage->map_context($renderer);
        $this->assertFalse($pagectx['suppressed'] ?? true, 'page map must not be suppressed for 6 students');

        $document = exporter::build($state, 'map', $reportpage, $renderer);
        $mapsection = $document->sections[0];
        $this->assertSame('map', $mapsection->key);

        // The export cell shows a compact "—" glyph rather
        // than the full localized "Sin datos" string, which used to truncate inside a narrow
        // heat cell -- {@see \local_datacurso_heatmap\local\export\exporter::NODATA_SYMBOL}.
        $nodatatext = '—';

        $populatedrow = $this->find_row($mapsection->rows, 'Actividad con datos');
        $alcancecell = $populatedrow[2];
        $this->assertFalse(
            $alcancecell->nodata,
            'BUG: populated activity "Actividad con datos" exports as "' . $alcancecell->text . '" (nodata) '
            . 'even though 6/6 students viewed it -- map_cm_row() is reading export_cm()\'s numeric '
            . 'metrics LIST as if it were still keyed by metric name.'
        );
        $this->assertSame(6, $alcancecell->level, 'a clean 100% reach must land in the top (bucket 6) colour');
        // The stored number is now a 0.0-1.0 FRACTION for Excel's own '0%'
        // format (which multiplies by 100 for display) -- never the raw 0-100 percentage the
        // display TEXT/heat bucket already use.
        $this->assertSame(1.0, $alcancecell->number);
        $this->assertSame('0%', $alcancecell->numformat);
        $this->assertNotSame($nodatatext, $alcancecell->text);

        $emptyrow = $this->find_row($mapsection->rows, 'Actividad sin datos');
        $emptyalcancecell = $emptyrow[2];
        $this->assertTrue($emptyalcancecell->nodata, 'an activity with zero daily rows must genuinely show nodata');
        $this->assertSame($nodatatext, $emptyalcancecell->text);

        // Only the TEACHER'S SELECTED metric column (here "alcance",
        // the default, already asserted as coloured above) may carry a heat fill -- the single
        // legend on this table only ever explains ONE metric's own colour scale
        // ({@see \local_datacurso_heatmap\output\report_page::legend_swatches()}), so a "tiempo"/
        // "scroll" column painted with the SAME heat colours as "alcance" would misleadingly imply
        // the legend covers them too. Column order: [section, activity, alcance, tiempo, scroll].
        $tiempocell = $populatedrow[3];
        $scrollcell = $populatedrow[4];
        $this->assertSame(0, $tiempocell->level, 'a non-selected metric column must carry no heat level at all');
        $this->assertSame(0, $scrollcell->level, 'a non-selected metric column must carry no heat level at all');
        $this->assertFalse($tiempocell->nodata);
        $this->assertNotNull($tiempocell->number, 'the real value must still be shown, just uncoloured');

        // Every metric column carries its OWN Excel number format regardless of
        // whether it is the coloured (selected) one or a plain one -- 600 raw seconds with no unit
        // used to look like a bare "600"; it must now be a real Excel duration.
        $this->assertSame('[h]:mm:ss', $tiempocell->numformat);
        $this->assertEqualsWithDelta(600.0 / 86400.0, $tiempocell->number, 0.0001);
        $this->assertSame('0%', $scrollcell->numformat);

        // 3225: the average time (3615 s / 6 = 602.5 s) is rounded to the second before it
        // becomes an Excel duration, so the cell never carries a fraction of a second.
        $this->assertSame(603.0, round($tiempocell->number * 86400, 6));

        // 3225: a flat table, one row per activity: no bold section-title row, and every
        // activity carries its section in column A, without an indent.
        foreach ($mapsection->rows as $row) {
            $this->assertNotSame('', $row[1]->text, 'no section-title row with an empty activity column');
            $this->assertFalse($row[0]->bold, 'no bold section-title row');
            $this->assertNotSame('', $row[0]->text, 'every activity names its section');
            $this->assertSame(0, $row[1]->indent);
        }
    }
}
