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

/**
 * Data-health panel template context.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\output\health_panel
 */
final class health_panel_test extends \advanced_testcase {
    /**
     * A full summary (schema present) exports rows, and skips notices/warnings that don't apply.
     *
     * Case: MDL-INT-036.
     */
    public function test_available_summary_exports_rows_without_warnings(): void {
        $summary = $this->base_summary();

        $context = (new health_panel($summary))->export_for_template($this->get_renderer());

        $this->assertTrue($context['available']);
        $this->assertSame([], $context['warnings']);
        $this->assertSame([], $context['notices']);
        $this->assertNotEmpty($context['rows']);
        $labels = array_column($context['rows'], 'label');
        $this->assertContains(get_string('health:label:rawrows', 'local_datacurso_heatmap'), $labels);
        $this->assertContains(get_string('health:label:aggretentiondays', 'local_datacurso_heatmap'), $labels);
    }

    /**
     * Warning identifiers are turned into their matching localized message, in order.
     *
     * Case: MDL-INT-053.
     */
    public function test_warnings_are_localized_in_order(): void {
        $summary = $this->base_summary();
        $summary['warnings'] = ['stalelag', 'nologstore'];

        $context = (new health_panel($summary))->export_for_template($this->get_renderer());

        $this->assertSame([
            ['message' => get_string('health:warning:stalelag', 'local_datacurso_heatmap')],
            ['message' => get_string('health:warning:nologstore', 'local_datacurso_heatmap')],
        ], $context['warnings']);
    }

    /**
     * An unrecognized warning identifier still renders (falls back to the raw code), never fatals.
     */
    public function test_unknown_warning_code_falls_back_to_raw_string(): void {
        $summary = $this->base_summary();
        $summary['warnings'] = ['somefuturewarning'];

        $context = (new health_panel($summary))->export_for_template($this->get_renderer());

        $this->assertSame([['message' => 'somefuturewarning']], $context['warnings']);
    }

    /**
     * Backfill-in-progress and retention-recommendation notices both surface when applicable.
     *
     * Case: MDL-INT-053.
     */
    public function test_notices_surface_when_applicable(): void {
        $summary = $this->base_summary();
        $summary['backfillinprogress'] = true;
        $summary['backfillpercent'] = 42;
        $summary['retentionrecommendation'] = '14';

        $context = (new health_panel($summary))->export_for_template($this->get_renderer());

        $this->assertCount(2, $context['notices']);
        $this->assertSame(
            get_string('health:notice:backfillinprogress', 'local_datacurso_heatmap', 42),
            $context['notices'][0]['message']
        );
        $this->assertSame(
            get_string('health:notice:lowerretention', 'local_datacurso_heatmap', '14'),
            $context['notices'][1]['message']
        );
    }

    /**
     * A task running fine with simply no new events gets the milder
     * informational `nonewevents` notice (never the severe `stalelag` warning, which health.php
     * only sets when the task itself is not executing on schedule).
     *
     * Case: MDL-INT-053.
     */
    public function test_nonewevents_notice_surfaces_as_informational_not_a_warning(): void {
        $summary = $this->base_summary();
        $now = time();
        $summary['rawtsnonewevents'] = $now - 5 * HOURSECS;

        $context = (new health_panel($summary))->export_for_template($this->get_renderer());

        $this->assertSame([], $context['warnings']);
        $this->assertCount(1, $context['notices']);
        $this->assertSame(
            get_string('health:notice:nonewevents', 'local_datacurso_heatmap', userdate($now - 5 * HOURSECS)),
            $context['notices'][0]['message']
        );
    }

    /**
     * A never-run lag/purge/lastrun value renders the "Never" placeholder, not an empty string.
     *
     * Case: MDL-INT-036.
     */
    public function test_never_run_values_render_placeholder(): void {
        $summary = $this->base_summary();
        $summary['lastrun'] = 0;
        $summary['lastpurge'] = 0;
        $summary['rawlag'] = null;
        $summary['loglag'] = null;

        $context = (new health_panel($summary))->export_for_template($this->get_renderer());

        $never = get_string('health:value:never', 'local_datacurso_heatmap');
        $bylabel = array_combine(array_column($context['rows'], 'label'), array_column($context['rows'], 'value'));
        $this->assertSame($never, $bylabel[get_string('health:label:lastrun', 'local_datacurso_heatmap')]);
        $this->assertSame($never, $bylabel[get_string('health:label:lastpurge', 'local_datacurso_heatmap')]);
        $this->assertSame($never, $bylabel[get_string('health:label:rawlag', 'local_datacurso_heatmap')]);
        $this->assertSame($never, $bylabel[get_string('health:label:loglag', 'local_datacurso_heatmap')]);
    }

    /**
     * A minimal, fully-populated "everything healthy" summary, matching health::summary()'s shape.
     */
    private function base_summary(): array {
        return [
            'available' => true,
            'rawrows' => 100, 'dailyrows' => 10, 'hourlyrows' => 20,
            'lastrun' => time() - 60, 'lastrunduration' => 3,
            'rawlag' => 60, 'loglag' => 60,
            'backfilldone' => true, 'backfillinprogress' => false, 'backfillpercent' => 100,
            'logstoreenabled' => true, 'loglifetimedays' => 90,
            'lastpurge' => time() - 3600, 'lastpurgerows' => 5,
            'retentiondays' => 14, 'aggretentiondays' => 365,
            'retentionrecommendation' => null,
            'rawtsnonewevents' => null,
            'warnings' => [],
        ];
    }

    /**
     * Get a renderer instance.
     *
     * @return \renderer_base A renderer instance; export_for_template() never actually uses it.
     */
    private function get_renderer(): \renderer_base {
        global $PAGE;
        return $PAGE->get_renderer('local_datacurso_heatmap');
    }

    /**
     * With no failed courses the context carries no failure block.
     */
    public function test_no_failures_exports_no_failure_block(): void {
        $context = (new health_panel($this->base_summary()))->export_for_template($this->get_renderer());

        $this->assertFalse($context['hasfailures']);
        $this->assertSame([], $context['failures']);
    }

    /**
     * A failed course is listed with its name, a link to its report, the calculation and the count;
     * a deleted course is shown by its id; nothing carries an exception message.
     */
    public function test_failed_courses_are_listed_with_name_and_link(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['fullname' => 'Algebra <b>I</b>']);
        $summary = $this->base_summary();
        $summary['failedcourses'] = [
            ['courseid' => (int) $course->id, 'calc' => 'inst', 'count' => 3, 'lastfailed' => 1700000000],
            ['courseid' => 987654, 'calc' => 'snap', 'count' => 1, 'lastfailed' => 1690000000],
        ];

        $context = (new health_panel($summary))->export_for_template($this->get_renderer());

        $this->assertTrue($context['hasfailures']);
        $this->assertSame(
            get_string('health:failures:alert', 'local_datacurso_heatmap', 2),
            $context['failurealert']
        );
        $this->assertCount(2, $context['failures']);
        $first = $context['failures'][0];
        $this->assertSame(format_string('Algebra <b>I</b>'), $first['coursename']);
        $this->assertSame(
            (new \moodle_url('/local/datacurso_heatmap/view.php', ['courseid' => $course->id]))->out(false),
            $first['url']
        );
        $this->assertSame(get_string('health:failures:calc:inst', 'local_datacurso_heatmap'), $first['calc']);
        $this->assertSame(3, $first['count']);
        $this->assertSame(userdate(1700000000), $first['lastfailed']);
        $second = $context['failures'][1];
        $this->assertSame('987654', $second['coursename']);
        $this->assertSame(get_string('health:failures:calc:snap', 'local_datacurso_heatmap'), $second['calc']);
    }

    /**
     * Rendered, the failure block shows the course link and never an exception message.
     */
    public function test_failure_block_renders_the_link_and_no_message(): void {
        global $PAGE;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['fullname' => 'Physics']);
        $summary = $this->base_summary();
        $summary['failedcourses'] = [
            ['courseid' => (int) $course->id, 'calc' => 'snap', 'count' => 2, 'lastfailed' => time()],
        ];

        $html = $PAGE->get_renderer('core')->render_from_template(
            'local_datacurso_heatmap/health_panel',
            (new health_panel($summary))->export_for_template($this->get_renderer())
        );

        $this->assertStringContainsString('alert alert-warning', $html);
        $this->assertStringContainsString('view.php?courseid=' . $course->id, $html);
        $this->assertStringContainsString('Physics', $html);
        $this->assertStringNotContainsString('Exception', $html);
    }

    /**
     * A course name with special characters is escaped exactly once in the rendered table.
     */
    public function test_course_name_is_escaped_once(): void {
        global $PAGE;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['fullname' => 'A & B <i>x</i>']);
        $summary = $this->base_summary();
        $summary['failedcourses'] = [
            ['courseid' => (int) $course->id, 'calc' => 'inst', 'count' => 1, 'lastfailed' => time()],
        ];

        $html = $PAGE->get_renderer('core')->render_from_template(
            'local_datacurso_heatmap/health_panel',
            (new health_panel($summary))->export_for_template($this->get_renderer())
        );

        $this->assertSame(1, substr_count($html, 'A &amp; B'));
        $this->assertStringNotContainsString('&amp;amp;', $html);
        $this->assertStringNotContainsString('<i>', $html);
    }
}
