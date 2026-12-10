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

/**
 * Report page behaviours of the 1.0.2 case definitions not covered elsewhere: the metric offer,
 * the comparison with an empty previous period and the documented gaps of the map and its panel.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\output\report_page
 */
final class report_page_cases_test extends \advanced_testcase {
    /**
     * Clear the per-request caches that survive between tests.
     */
    protected function setUp(): void {
        parent::setUp();
        population::reset_cache();
        report::reset_request_cache();
    }

    /**
     * Minimal $extra a real view.php would supply.
     *
     * @return array
     */
    private function base_extra(): array {
        return [
            'start' => time() - 60,
            'end' => time() + 60,
            'rawfindings' => [],
            'rawtrendfindings' => [],
            'rawcalendar' => null,
            'rawcompare' => null,
        ];
    }

    /**
     * A course with one page and enrolled students, the minimum group size relaxed to 1.
     *
     * @param int $count Number of students.
     * @return array{0: \stdClass, 1: int, 2: \stdClass[]} Course, page cmid and students.
     */
    private function course_with_students(int $count): array {
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        $course = $this->getDataGenerator()->create_course();
        $cmid = (int) $this->getDataGenerator()->create_module('page', ['course' => $course->id])->cmid;
        $students = [];
        for ($i = 0; $i < $count; $i++) {
            $students[] = $this->getDataGenerator()->create_user();
            $this->getDataGenerator()->enrol_user(end($students)->id, $course->id, 'student');
        }
        return [$course, $cmid, $students];
    }

    /**
     * Insert one daily row of a student on an activity, today.
     *
     * @param \stdClass $course Course.
     * @param int $cmid Course module id.
     * @param \stdClass $student Student.
     * @param array $values Column values over the zero defaults.
     */
    private function daily_row(\stdClass $course, int $cmid, \stdClass $student, array $values): void {
        global $DB;
        $DB->insert_record('local_datacurso_heatmap_daily', (object) array_merge([
            'courseid' => $course->id, 'cmid' => $cmid, 'userid' => $student->id,
            'day' => (int) (floor(time() / DAYSECS) * DAYSECS), 'seconds' => 0, 'maxscroll' => 0,
            'views' => 0, 'rageclicks' => 0, 'deadclicks' => 0, 'timemodified' => time(),
        ], $values));
    }

    /**
     * Export the report page of a course.
     *
     * @param \stdClass $course Course.
     * @param string $metric Selected metric.
     * @return array Template context.
     */
    private function export(\stdClass $course, string $metric = 'alcance'): array {
        global $PAGE;
        $page = new report_page($course, $metric, 'all', 0, $this->base_extra());
        return $page->export_for_template($PAGE->get_renderer('local_datacurso_heatmap'));
    }

    /**
     * The metric selector offers Frustration only when an activity of the period has frustration
     * data; otherwise it offers reach, time and scroll depth only.
     *
     * Case: MDL-INT-051.
     */
    public function test_frustration_metric_is_offered_only_with_frustration_data(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        // Compute on every export: a prepared view would keep serving the first result.
        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');
        set_config('tracktypes', 'scroll,time,frustration', 'local_datacurso_heatmap');
        [$course, $cmid, $students] = $this->course_with_students(2);
        $this->daily_row($course, $cmid, $students[0], ['views' => 1, 'seconds' => 30]);

        $values = array_column($this->export($course)['metricoptions'], 'value');
        $this->assertSame(['alcance', 'tiempo', 'scroll'], $values);

        $this->daily_row($course, $cmid, $students[1], ['views' => 1, 'seconds' => 20, 'rageclicks' => 1]);
        population::reset_cache();
        report::reset_request_cache();
        $values = array_column($this->export($course)['metricoptions'], 'value');
        $this->assertSame(['alcance', 'tiempo', 'scroll', 'frustracion'], $values);
    }

    /**
     * A previous reach of zero never produces an infinite percentage nor an error in the
     * comparison.
     *
     * Case: MDL-UNIT-029.
     */
    public function test_compare_with_zero_previous_reach_has_no_infinite_percentage(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $cmid = (int) $this->getDataGenerator()->create_module('page', ['course' => $course->id])->cmid;
        $side = ['suppressed' => false, 'population' => 20, 'metrics' => []];
        $raw = ['before' => $side, 'after' => $side, 'rows' => [
            $cmid => [
                'before' => ['reach' => 0, 'views' => 0, 'seconds' => 0, 'timereach' => 0],
                'after' => ['reach' => 10, 'views' => 10, 'seconds' => 0, 'timereach' => 0],
                'deltareachpp' => 50.0,
            ],
        ]];

        $compare = (new report_page($course, 'alcance', 'all', 0, $this->base_extra()))->compare_context($raw);

        $display = $compare['rows'][0]['deltadisplay'];
        $this->assertStringContainsString('+50 points', $display);
        $this->assertStringNotContainsString('INF', $display);
        $this->assertStringNotContainsString('NAN', strtoupper($display));
    }

    /**
     * An activity with views but no measured time, for example opened without JavaScript, reads
     * "no data" on the Time metric, never "0 min", also when its scroll depth was read.
     *
     * Case: MDL-UNIT-048.
     */
    public function test_activity_with_views_and_no_measured_time_reads_no_data(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');
        [$course, $cmid, $students] = $this->course_with_students(1);
        $this->daily_row($course, $cmid, $students[0], ['views' => 1, 'maxscroll' => 40]);

        $cm = $this->export($course, 'tiempo')['sections'][0]['children'][0];
        $tiempo = array_values(array_filter($cm['metrics'], fn(array $metric): bool => $metric['name'] === 'tiempo'))[0];
        $this->assertTrue($tiempo['nodata']);
        $this->assertFalse($cm['detail']['hasavgtimetext'], 'The panel does not show "0 min" either.');
        $alcance = array_values(array_filter($cm['metrics'], fn(array $metric): bool => $metric['name'] === 'alcance'))[0];
        $this->assertFalse($alcance['nodata'], 'The reach is unchanged.');

        // A measured time still shows its value.
        global $DB;
        $DB->set_field('local_datacurso_heatmap_daily', 'seconds', 20, ['cmid' => $cmid]);
        population::reset_cache();
        report::reset_request_cache();
        $cm = $this->export($course, 'tiempo')['sections'][0]['children'][0];
        $tiempo = array_values(array_filter($cm['metrics'], fn(array $metric): bool => $metric['name'] === 'tiempo'))[0];
        $this->assertFalse($tiempo['nodata']);
    }

    /**
     * On the Frustration metric more colour means a worse result, unlike Reach, and the legend
     * explains the direction of each metric.
     *
     * Case: MDL-UNIT-026.
     */
    public function test_frustration_scale_reads_as_worse_with_more_colour(): void {
        global $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');
        set_config('tracktypes', 'scroll,time,frustration', 'local_datacurso_heatmap');
        [$course, $cmid, $students] = $this->course_with_students(2);
        $this->daily_row($course, $cmid, $students[0], ['views' => 1, 'seconds' => 20, 'rageclicks' => 1]);

        $frustration = $this->export($course, 'frustracion');
        $this->assertSame('worse', $frustration['legenddirection']);
        $this->assertTrue($frustration['legendworse']);
        $reach = $this->export($course, 'alcance');
        $this->assertSame('better', $reach['legenddirection']);
        $this->assertFalse($reach['legendworse']);

        // The map and its legend carry the scale of the metric, also for a client-side switch.
        $renderer = $PAGE->get_renderer('local_datacurso_heatmap');
        $this->assertStringContainsString('data-direction="worse"', $renderer->render_from_template(
            'local_datacurso_heatmap/course_map',
            $frustration
        ));
        $this->assertStringContainsString('data-direction="better"', $renderer->render_from_template(
            'local_datacurso_heatmap/course_map',
            $reach
        ));
        $directions = json_decode($reach['datajson'], true)['metricdirections'];
        $this->assertSame('worse', $directions['frustracion']);
        $this->assertSame('better', $directions['alcance']);
    }

    /**
     * Export the map of a course over the last 10 days and return the detail of one activity.
     *
     * @param \stdClass $course Course.
     * @param int $cmid Course module id.
     * @return array The activity's detail payload.
     */
    private function detail_last_ten_days(\stdClass $course, int $cmid): array {
        global $PAGE;
        $today = new \DateTimeImmutable('today', \core_date::get_user_timezone_object());
        $start = $today->modify('-9 days')->getTimestamp();
        $end = $today->modify('+1 day')->getTimestamp();
        // The Before / after tab compares other periods: the panel must never use them.
        $side = ['suppressed' => false, 'population' => 2, 'metrics' => []];
        $rawcompare = ['before' => $side, 'after' => $side, 'rows' => [
            $cmid => ['before' => null, 'after' => null, 'deltaviews' => 0, 'deltaseconds' => 0.0, 'deltareachpp' => -100.0],
        ]];
        $extra = ['start' => $start, 'end' => $end, 'rawcompare' => $rawcompare] + $this->base_extra();
        $context = (new report_page($course, 'alcance', 'all', 0, $extra))
            ->export_for_template($PAGE->get_renderer('local_datacurso_heatmap'));
        $cms = $context['sections'][0]['children'];
        return current(array_filter($cms, fn(array $cm): bool => $cm['cmid'] === $cmid))['detail'];
    }

    /**
     * The panel trend compares the reach with the period right before the map period when both
     * periods have data: an activity nobody opened before, in a period with other visits, went up.
     *
     * Case: MDL-UNIT-028.
     * Case: MDL-INT-023.
     */
    public function test_detail_trend_compares_with_the_period_before_the_map(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');
        [$course, $cmid, $students] = $this->course_with_students(2);
        $other = (int) $this->getDataGenerator()->create_module('page', ['course' => $course->id])->cmid;
        $utcday = (int) (floor(time() / DAYSECS) * DAYSECS);
        // Map period: one of two students opened the page. The 10 days before have data (another
        // page), but nobody opened this page then: reach went up 50 points.
        $this->daily_row($course, $cmid, $students[0], ['views' => 1, 'day' => $utcday - 3 * DAYSECS]);
        $this->daily_row($course, $other, $students[1], ['views' => 1, 'day' => $utcday - 13 * DAYSECS]);

        $detail = $this->detail_last_ten_days($course, $cmid);

        $this->assertSame(
            get_string('detail:trendup', 'local_datacurso_heatmap', format_float(50, 1, true, true)),
            $detail['trendtext']
        );
        $this->assertTrue($detail['hastrendtext']);
        $this->assertFalse($detail['hastrendnodatatext']);
    }

    /**
     * A previous period without any data is not a 0 % reach: the panel says there is nothing to
     * compare with and shows no rise.
     *
     * Case: MDL-UNIT-028.
     */
    public function test_detail_trend_without_previous_data_says_there_is_nothing_to_compare(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');
        [$course, $cmid, $students] = $this->course_with_students(2);
        $utcday = (int) (floor(time() / DAYSECS) * DAYSECS);
        // Visits only in the map period, none in the 10 days before.
        $this->daily_row($course, $cmid, $students[0], ['views' => 1, 'day' => $utcday - 3 * DAYSECS]);

        $detail = $this->detail_last_ten_days($course, $cmid);

        $this->assertNull($detail['trendtext']);
        $this->assertFalse($detail['hastrendtext']);
        $this->assertTrue($detail['hastrendnodatatext']);
        $this->assertSame(get_string('detail:trendnodata', 'local_datacurso_heatmap'), $detail['trendnodatatext']);
        $this->assertNull($detail['trenddeltapp']);
        $this->assertNull($detail['trendpositive']);
    }

    /**
     * The trend rule of the panel: a sentence only when both periods have data, "nothing to
     * compare with" when the previous one has none, and nothing for a delta of 0.
     *
     * Case: MDL-UNIT-028.
     */
    public function test_detail_trend_rule(): void {
        $this->resetAfterTest();
        $row = fn(float $delta): array => ['before' => null, 'after' => ['reach' => 19], 'deltareachpp' => $delta];

        // Case a: Previous period empty, current one at 95 %: no rise, the "no data" sentence.
        $empty = report_page::detail_trend($row(95.0), false);
        $this->assertNull($empty['trendtext']);
        $this->assertFalse($empty['hastrendtext']);
        $this->assertSame(get_string('detail:trendnodata', 'local_datacurso_heatmap'), $empty['trendnodatatext']);
        $this->assertTrue($empty['hastrendnodatatext']);
        $this->assertNull($empty['trenddeltapp']);
        $this->assertNull($empty['trendpositive']);

        // Case b: Both periods with data, +10 points.
        $up = report_page::detail_trend($row(10.0), true);
        $this->assertSame(
            get_string('detail:trendup', 'local_datacurso_heatmap', format_float(10, 1, true, true)),
            $up['trendtext']
        );
        $this->assertTrue($up['trendpositive']);
        $this->assertFalse($up['hastrendnodatatext']);

        // Case c: Both with data, −5 points.
        $down = report_page::detail_trend($row(-5.0), true);
        $this->assertSame(
            get_string('detail:trenddown', 'local_datacurso_heatmap', format_float(5, 1, true, true)),
            $down['trendtext']
        );
        $this->assertFalse($down['trendpositive']);

        // Case d: No change: nothing to say.
        $same = report_page::detail_trend($row(0.0), true);
        $this->assertNull($same['trendtext']);
        $this->assertFalse($same['hastrendtext']);
        $this->assertFalse($same['hastrendnodatatext']);

        // No comparison at all (still being prepared, or hidden for privacy): no trend section.
        $none = report_page::detail_trend(null, false);
        $this->assertFalse($none['hastrendtext']);
        $this->assertFalse($none['hastrendnodatatext']);
    }

    /**
     * An activity whose time nobody measured (a link, a file) shows "No data", like the map, never
     * "0 minutes"; the downloads carry the same cell as no data.
     */
    public function test_compare_row_without_measured_time_shows_no_data(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $cmid = (int) $this->getDataGenerator()->create_module('url', ['course' => $course->id])->cmid;
        $side = ['suppressed' => false, 'population' => 4, 'metrics' => []];
        $raw = ['before' => $side, 'after' => $side, 'rows' => [
            $cmid => [
                'before' => ['reach' => 2, 'views' => 3, 'seconds' => 0, 'timereach' => 0],
                'after' => ['reach' => 2, 'views' => 3, 'seconds' => 120, 'timereach' => 2],
                'deltareachpp' => 0.0,
            ],
        ]];
        $row = (new report_page($course, 'alcance', 'all', 0, $this->base_extra()))->compare_context($raw)['rows'][0];
        $this->assertSame(get_string('nodata', 'local_datacurso_heatmap'), $row['beforetime']);
        $this->assertFalse($row['beforetimeknown']);
        $this->assertTrue($row['aftertimeknown']);
        $this->assertSame(\local_datacurso_heatmap\local\duration::short(60), $row['aftertime']);

        $cells = \local_datacurso_heatmap\local\export\compare_export::row_cells($row);
        $this->assertTrue($cells[6]->nodata);
        $this->assertSame(get_string('nodata', 'local_datacurso_heatmap'), $cells[6]->text);
        $this->assertFalse($cells[7]->nodata);
    }

    /**
     * The download writes the average time like the screen ("4 min 30 s") and Excel shows its
     * duration cell with the same units.
     */
    public function test_compare_download_time_cells_have_units(): void {
        $row = [
            'beforetimeknown' => true, 'aftertimeknown' => true,
            'beforetime' => '4 min 30 s', 'aftertime' => '1 min',
            'beforeavgseconds' => 270.0, 'afteravgseconds' => 60.0,
        ];
        $cells = \local_datacurso_heatmap\local\export\compare_export::row_cells($row);
        $this->assertSame('4 min 30 s', $cells[6]->text);
        $this->assertEqualsWithDelta(270 / 86400, $cells[6]->number, 0.000001);
        $this->assertSame('[m]" min "ss" s"', $cells[6]->numformat);
        $this->assertSame('1 min', $cells[7]->text);
    }

    /**
     * Each row time of the comparison is expressed like the indicator above it: per student.
     *
     * Case: MDL-INT-025.
     */
    public function test_compare_row_time_is_per_student_like_the_indicator(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $cmid = (int) $this->getDataGenerator()->create_module('page', ['course' => $course->id])->cmid;
        $side = ['suppressed' => false, 'population' => 4, 'metrics' => []];
        $raw = ['before' => $side, 'after' => $side, 'rows' => [
            $cmid => [
                'before' => ['reach' => 4, 'views' => 4, 'seconds' => 1080, 'timereach' => 4],
                'after' => ['reach' => 4, 'views' => 4, 'seconds' => 240, 'timereach' => 4],
                'deltareachpp' => 0.0,
            ],
        ]];
        $row = (new report_page($course, 'alcance', 'all', 0, $this->base_extra()))->compare_context($raw)['rows'][0];
        // Short form with its units: "4 min 30 s", never a bare number.
        $this->assertSame('4 min 30 s', $row['beforetime']);
        $this->assertSame('1 min', $row['aftertime']);
        $this->assertSame(270.0, $row['beforeavgseconds']);
        $this->assertSame(60.0, $row['afteravgseconds']);

        // The table column and the download columns say it is an average per student.
        foreach (['en' => 'per student', 'es' => 'por estudiante'] as $lang => $phrase) {
            $string = [];
            include(__DIR__ . "/../../lang/$lang/local_datacurso_heatmap.php");
            $keys = ['compare:column:timebefore', 'compare:column:timeafter', 'export:col:timebefore', 'export:col:timeafter'];
            foreach ($keys as $key) {
                $this->assertStringContainsString($phrase, $string[$key], "$lang $key");
            }
        }
    }

    /**
     * Labels and other elements without a page of their own never appear as map cards, also in a
     * section that has other activities.
     *
     * Case: MDL-INT-055.
     */
    public function test_label_in_a_section_with_activities_is_not_a_map_card(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$course, $cmid] = $this->course_with_students(1);
        $label = (int) $this->getDataGenerator()->create_module('label', ['course' => $course->id])->cmid;
        $cmids = array_column($this->export($course)['sections'][0]['children'], 'cmid');
        $this->assertContains($cmid, $cmids);
        $this->assertNotContains($label, $cmids);

        // The course map every download and the section panel are built from leaves it out too.
        $map = \local_datacurso_heatmap\local\course_map::build($course);
        $this->assertArrayNotHasKey($label, $map['cms']);
        $this->assertSame([$cmid], array_column($map['sections'][0]['children'], 'cmid'));
    }

    /**
     * Without findings, on a period that has activity, the tab says there are no warnings.
     *
     * Case: MDL-UNIT-031.
     */
    public function test_findings_tab_without_findings_says_so(): void {
        global $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $page = new report_page($course, 'alcance', 'all', 0, $this->base_extra());

        $context = $page->findings_context([], [], get_fast_modinfo($course));

        $this->assertFalse($context['hasfindings']);
        $html = $PAGE->get_renderer('local_datacurso_heatmap')->render_from_template(
            'local_datacurso_heatmap/findings',
            $context
        );
        $this->assertStringContainsString(get_string('finding:nowarnings', 'local_datacurso_heatmap'), $html);
    }
}
