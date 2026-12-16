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

use local_datacurso_heatmap\local\calendar;
use local_datacurso_heatmap\local\population;
use local_datacurso_heatmap\local\report;

/**
 * The public report_page builders are exactly what
 * {@see report_page::export_for_template()} composes, so the export (Batch 2) shapes data with
 * the SAME code the page renders -- parity by construction.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\output\report_page
 */
final class report_page_builders_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        population::reset_cache();
        report::reset_request_cache();
    }

    /**
     * Renderer for the builders.
     */
    private function renderer(): \renderer_base {
        global $PAGE;
        return $PAGE->get_renderer('local_datacurso_heatmap');
    }

    /**
     * Course with data on one page, plus a representative $extra like view.php builds.
     */
    private function fixture(): array {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $page = $generator->create_module('page', ['course' => $course->id, 'name' => 'Page A']);
        $now = time();
        for ($i = 0; $i < 3; $i++) {
            $student = $generator->create_user();
            $generator->enrol_user($student->id, $course->id, 'student');
            $DB->insert_record('local_datacurso_heatmap_daily', (object) [
                'courseid' => $course->id, 'cmid' => $page->cmid, 'userid' => $student->id,
                'day' => $now - ($now % DAYSECS), 'clicks' => 1, 'seconds' => 60, 'maxscroll' => 40,
                'views' => 1, 'rageclicks' => 0, 'deadclicks' => 0, 'timemodified' => $now,
            ]);
        }
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        $start = $now - 5 * DAYSECS;
        $end = $now + DAYSECS;
        $finding = [
            'type' => 'coldactivity', 'ruleversion' => 1, 'cmid' => (int) $page->cmid, 'cohort' => null,
            'metric' => 'alcance', 'value' => 20.0, 'baseline' => 100.0, 'severity' => 'warn',
            'suggestedcauses' => ['notpromoted'], 'text' => 'Low recent activity.', 'sectionid' => null,
        ];
        $extra = [
            'start' => $start,
            'end' => $end,
            'from' => '2026-01-01',
            'to' => '2026-01-06',
            'rawfindings' => [$finding],
            'rawtrendfindings' => [['type' => 'trend', 'severity' => 'high'] + $finding],
            'rawcalendar' => calendar::build($course, $start, $end, 0),
            'rawcalendartrend' => null,
            'rawcompare' => report::compare(
                $course,
                ['start' => $start, 'end' => $end],
                ['start' => $start - 10 * DAYSECS, 'end' => $start - 5 * DAYSECS],
                0
            ),
            'calfilters' => ['prefix' => 'cal'],
            'calpending' => null,
            'pendingsince' => $now,
            'mapfilters' => ['prefix' => 'map'],
            'cmpfilters' => ['prefix' => 'cmp'],
            'fndfilters' => ['prefix' => 'fnd'],
        ];
        return [$course, $extra];
    }

    /**
     * Export for template is the composition of the public builders.
     *
     * Case: MDL-INT-054.
     */
    public function test_export_for_template_is_the_composition_of_the_public_builders(): void {
        [$course, $extra] = $this->fixture();
        $output = $this->renderer();

        $full = (new report_page($course, 'alcance', 'all', 0, $extra))->export_for_template($output);

        $builder = new report_page($course, 'alcance', 'all', 0, $extra);
        $map = $builder->map_context($output);
        $findings = $builder->findings_context($extra['rawfindings'], $extra['rawtrendfindings'], get_fast_modinfo($course));
        $calendar = $builder->calendar_context($extra['rawcalendar'], $extra['rawcalendartrend']);
        $compare = $builder->compare_context($extra['rawcompare']);
        $freshness = report_page::freshness();

        foreach ($map as $key => $value) {
            $this->assertEquals($value, $full[$key], "map_context[$key]");
        }
        foreach ($findings as $key => $value) {
            $this->assertEquals($value, $full[$key], "findings_context[$key]");
        }
        $fullcalendar = $full['calendar'];
        $this->assertSame(['prefix' => 'cal', 'privacyinlegend' => true], $fullcalendar['filters']);
        $this->assertNull($fullcalendar['pending']);
        $this->assertFalse($fullcalendar['noaccess']);
        // The legend, the typical week and the view are only added by the page, not by the export builder.
        unset(
            $fullcalendar['filters'],
            $fullcalendar['pending'],
            $fullcalendar['noaccess'],
            $fullcalendar['legendinfo'],
            $fullcalendar['week'],
            $fullcalendar['legendgradient'],
            $fullcalendar['legendmaxlabel'],
            $fullcalendar['viewbydate']
        );
        $this->assertEquals($calendar, $fullcalendar);
        // The Report Builder table HTML is only added by the page, not by the export builder.
        $fullcompare = $full['compare'];
        unset($fullcompare['tablehtml']);
        $this->assertEquals($compare, $fullcompare);
        $this->assertSame($compare !== null, $full['hascompare']);
        foreach ($freshness as $key => $value) {
            $this->assertEquals($value, $full[$key], "freshness[$key]");
        }

        foreach (
            ['rawfindings', 'rawtrendfindings', 'rawcalendar', 'rawcalendartrend', 'rawcompare', 'calfilters',
                'calpending', 'pendingsince'] as $consumed
        ) {
            $this->assertArrayNotHasKey($consumed, $full, $consumed);
        }
        $this->assertSame(['prefix' => 'cmp'], $full['cmpfilters']);
        $this->assertSame(['prefix' => 'fnd'], $full['fndfilters']);
        $this->assertSame('2026-01-01', $full['from']);
        $this->assertIsArray($full['summary']);
        // The "View as table" switch is only added by the page; without report parameters it stays off.
        $this->assertFalse($full['hasmaptable']);
        $this->assertSame('', $full['maptablehtml']);

        $expectedkeys = array_unique(array_merge(
            array_keys($map),
            array_keys($findings),
            ['summary', 'calendar', 'calendarview', 'compare', 'hascompare', 'hasmaptable', 'maptablehtml'],
            array_keys($freshness),
            ['start', 'end', 'from', 'to', 'mapfilters', 'cmpfilters', 'fndfilters']
        ));
        $this->assertEqualsCanonicalizing($expectedkeys, array_keys($full));
    }

    /**
     * Map context carries population and export flags.
     *
     * Case: MDL-INT-008.
     * Case: MDL-INT-054.
     */
    public function test_map_context_carries_population_and_export_flags(): void {
        [$course, $extra] = $this->fixture();
        $map = (new report_page($course, 'alcance', 'all', 0, $extra))->map_context($this->renderer());
        $this->assertSame(3, $map['population']);
        $this->assertFalse($map['mapnoaccess']);
        $this->assertNull($map['mappending']);
        $this->assertFalse($map['mapfilters']['exportdisabled']);
        $this->assertSame('map', $map['mapfilters']['prefix']);
    }

    /**
     * A course with no counted students explains the empty map instead of showing bare dashes.
     */
    public function test_map_context_explains_a_course_without_students(): void {
        [$course, $extra] = $this->fixture();
        $empty = $this->getDataGenerator()->create_course();
        $map = (new report_page($empty, 'alcance', 'all', 0, $extra))->map_context($this->renderer());
        $this->assertSame(0, $map['population']);
        $this->assertSame(get_string('story:empty:nostudents', 'local_datacurso_heatmap'), $map['nostudentstext']);

        $withstudents = (new report_page($course, 'alcance', 'all', 0, $extra))->map_context($this->renderer());
        $this->assertSame('', $withstudents['nostudentstext']);

        $noaccess = (new report_page($empty, 'alcance', 'all', 0, ['mapnoaccess' => true] + $extra))
            ->map_context($this->renderer());
        $this->assertSame('', $noaccess['nostudentstext']);
    }

    /**
     * Map export disabled when pending or noaccess.
     *
     * Case: MDL-UNIT-035.
     * Case: MDL-INT-031.
     */
    public function test_map_export_disabled_when_pending_or_noaccess(): void {
        [$course, $extra] = $this->fixture();
        $map = (new report_page($course, 'alcance', 'all', 0, ['mapnoaccess' => true] + $extra))->map_context($this->renderer());
        $this->assertTrue($map['mapnoaccess']);
        $this->assertTrue($map['mapfilters']['exportdisabled']);
        $this->assertSame(0, $map['population']);
    }

    /**
     * Calendar noaccess is scoped into the calendar object.
     *
     * Case: MDL-INT-022.
     */
    public function test_calendar_noaccess_is_scoped_into_the_calendar_object(): void {
        [$course, $extra] = $this->fixture();
        $extra['rawcalendar'] = null;
        $extra['calnoaccess'] = true;
        $full = (new report_page($course, 'alcance', 'all', 0, $extra))->export_for_template($this->renderer());
        $this->assertTrue($full['calendar']['noaccess']);
        $this->assertFalse($full['calendar']['available']);
        $this->assertArrayNotHasKey('calnoaccess', $full);
    }

    /**
     * The findings badge counts only the findings of the chosen period: the before / after trends
     * compare two other periods, so a period without findings shows no number.
     *
     * Case: MDL-UNIT-031.
     */
    public function test_findings_badge_counts_only_period_findings(): void {
        [$course, $extra] = $this->fixture();
        $findings = (new report_page($course, 'alcance', 'all', 0, $extra))
            ->findings_context([], $extra['rawtrendfindings'], get_fast_modinfo($course));
        $this->assertSame(0, $findings['findingscount']);
        $this->assertFalse($findings['hasfindings']);
        $this->assertTrue($findings['hasfindingsgroups'], 'the trend cards are still shown');
    }

    /**
     * Findings context groups by severity.
     *
     * Case: MDL-UNIT-031.
     */
    public function test_findings_context_groups_by_severity(): void {
        [$course, $extra] = $this->fixture();
        $findings = (new report_page($course, 'alcance', 'all', 0, $extra))
            ->findings_context($extra['rawfindings'], $extra['rawtrendfindings'], get_fast_modinfo($course));
        // The tab badge counts the period's findings only, never the before / after trend card.
        $this->assertSame(1, $findings['findingscount']);
        $this->assertTrue($findings['hasfindings']);
        $this->assertTrue($findings['hastrendfindings']);
        $this->assertSame(['warn', 'trend'], array_column($findings['findingsgroups'], 'key'));
        $this->assertTrue($findings['hasfindingsgroups']);
    }

    /**
     * The before / after trend group says it compares the Before / after tab's periods, not the
     * findings period; the severity groups carry no note.
     *
     * Case: MDL-UNIT-031.
     */
    public function test_trend_group_notes_it_follows_the_compare_periods(): void {
        [$course, $extra] = $this->fixture();
        $findings = (new report_page($course, 'alcance', 'all', 0, $extra))
            ->findings_context($extra['rawfindings'], $extra['rawtrendfindings'], get_fast_modinfo($course));
        $notes = array_column($findings['findingsgroups'], 'note', 'key');
        $this->assertSame(get_string('finding:trendnote', 'local_datacurso_heatmap'), $notes['trend']);
        $this->assertSame('', $notes['warn']);
    }

    /**
     * Compare context null when not requested.
     *
     * Case: MDL-UNIT-013.
     */
    public function test_compare_context_null_when_not_requested(): void {
        [$course, $extra] = $this->fixture();
        $this->assertNull((new report_page($course, 'alcance', 'all', 0, $extra))->compare_context(null));
    }

    /**
     * The course story of every tab's download menu posts the map's filter form and follows the
     * map's disabled state (task 3219).
     *
     * Case: MDL-UNIT-035.
     */
    public function test_story_context_uses_the_map_form_and_state(): void {
        [$course, $extra] = $this->fixture();
        $extra['mapfilters']['formid'] = 'dchm-map-filters-form';

        $map = (new report_page($course, 'alcance', 'all', 0, $extra))->map_context($this->renderer());
        $this->assertSame(['formid' => 'dchm-map-filters-form', 'disabled' => false], $map['story']);

        $map = (new report_page($course, 'alcance', 'all', 0, ['mapnoaccess' => true] + $extra))->map_context($this->renderer());
        $this->assertSame(['formid' => 'dchm-map-filters-form', 'disabled' => true], $map['story']);

        $full = (new report_page($course, 'alcance', 'all', 0, $extra))->export_for_template($this->renderer());
        $this->assertSame($full['mapfilters']['formid'], $full['story']['formid']);
    }

    /**
     * Without the map's filters (no map form on the page) there is no course story entry.
     *
     * Case: MDL-UNIT-035.
     */
    public function test_story_context_absent_without_map_filters(): void {
        [$course, $extra] = $this->fixture();
        unset($extra['mapfilters']);
        $map = (new report_page($course, 'alcance', 'all', 0, $extra))->map_context($this->renderer());
        $this->assertArrayNotHasKey('story', $map);
    }
}
