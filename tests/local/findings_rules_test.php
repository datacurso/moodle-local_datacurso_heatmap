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

namespace local_datacurso_heatmap\local;

/**
 * Each finding rule fires once its value crosses the documented fixed threshold and stays quiet
 * just below it, and no rule runs with fewer students than the minimum group size.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\findings
 */
final class findings_rules_test extends \advanced_testcase {
    /** @var int Midnight UTC today. */
    private int $today;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->today = intdiv(time(), DAYSECS) * DAYSECS;
        population::reset_cache();
        report::reset_request_cache();
        snapshot::reset_request_state();
        set_config('mincohortsize', 5, 'local_datacurso_heatmap');
        set_config('tracktypes', 'scroll,time,frustration', 'local_datacurso_heatmap');
        // Compute on every call: a prepared view would keep serving an earlier result.
        set_config('snapshotsenabled', 0, 'local_datacurso_heatmap');
    }

    /**
     * Enrol students in a course.
     *
     * @param \stdClass $course Course.
     * @param int $count How many.
     * @param float|null $grade Course total percentage to give each one, or null for none.
     * @return \stdClass[] Students.
     */
    private function students(\stdClass $course, int $count, ?float $grade = null): array {
        $students = [];
        for ($i = 0; $i < $count; $i++) {
            $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
            if ($grade !== null) {
                \grade_item::fetch_course_item($course->id)->update_final_grade($student->id, $grade, 'test');
            }
            $students[] = $student;
        }
        return $students;
    }

    /**
     * Insert one daily row.
     *
     * @param \stdClass $course Course.
     * @param int $cmid Course module id.
     * @param \stdClass $student Student.
     * @param int $day Midnight UTC.
     * @param array $values Column values over the zero defaults.
     */
    private function daily(\stdClass $course, int $cmid, \stdClass $student, int $day, array $values): void {
        global $DB;
        $DB->insert_record('local_datacurso_heatmap_daily', (object) array_merge([
            'courseid' => $course->id, 'cmid' => $cmid, 'userid' => $student->id, 'day' => $day,
            'clicks' => 0, 'seconds' => 0, 'maxscroll' => 0, 'views' => 0, 'rageclicks' => 0,
            'deadclicks' => 0, 'timemodified' => time(),
        ], $values));
    }

    /**
     * The findings of one type for today.
     *
     * @param \stdClass $course Course.
     * @param string $type Finding type.
     * @return array Findings of that type.
     */
    private function today_findings(\stdClass $course, string $type): array {
        population::reset_cache();
        report::reset_request_cache();
        $all = findings::compute($course, $this->today, $this->today + DAYSECS);
        return array_values(array_filter($all, fn(array $finding): bool => $finding['type'] === $type));
    }

    /**
     * Build a section drop scenario: every student opened the section yesterday and $reached of
     * them today.
     *
     * @param int $reached Students (of 10) who opened it today.
     * @return array Section drop findings.
     */
    private function section_drop_with(int $reached): array {
        $course = $this->getDataGenerator()->create_course(['format' => 'topics', 'numsections' => 2]);
        $cmid = (int) $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'section' => 1])->cmid;
        foreach ($this->students($course, 10) as $i => $student) {
            $this->daily($course, $cmid, $student, $this->today - DAYSECS, ['views' => 1]);
            $this->daily($course, $cmid, $student, $this->today, ['views' => $i < $reached ? 1 : 0]);
        }
        return $this->today_findings($course, findings::TYPE_SECTION_DROP);
    }

    /**
     * A section whose reach falls 40 points or more against the previous period is a section
     * drop; a 30 point fall is not.
     *
     * Case: MDL-INT-026.
     */
    public function test_section_drop_fires_at_forty_points_and_not_below(): void {
        $this->assertCount(1, $this->section_drop_with(6));
        $this->assertCount(0, $this->section_drop_with(7));
    }

    /**
     * Build a reading scenario: five students each with the given deepest scroll on a page and on
     * an assignment.
     *
     * @param int $scroll Deepest scroll percentage of every student.
     * @return array{0: array, 1: int, 2: int} Shallow read findings, page cmid and assign cmid.
     */
    private function shallow_read_with(int $scroll): array {
        $course = $this->getDataGenerator()->create_course();
        $page = (int) $this->getDataGenerator()->create_module('page', ['course' => $course->id])->cmid;
        $assign = (int) $this->getDataGenerator()->create_module('assign', ['course' => $course->id])->cmid;
        foreach ($this->students($course, 5) as $student) {
            $this->daily($course, $page, $student, $this->today, ['views' => 1, 'maxscroll' => $scroll]);
            $this->daily($course, $assign, $student, $this->today, ['views' => 1, 'maxscroll' => $scroll]);
        }
        return [$this->today_findings($course, findings::TYPE_SHALLOW_READ), $page, $assign];
    }

    /**
     * On a page or book a typical depth under 40 % is a shallow read, 40 % is not, and other
     * activity types are never evaluated.
     *
     * Case: MDL-INT-026.
     */
    public function test_shallow_read_fires_under_forty_percent_on_reading_activities_only(): void {
        [$found, $page] = $this->shallow_read_with(39);
        $this->assertSame([$page], array_column($found, 'cmid'));

        [$found] = $this->shallow_read_with(40);
        $this->assertSame([], $found);
    }

    /**
     * Build a frustration scenario: five students, the given rage clicks each on one page.
     *
     * @param array $clicks Rage clicks of each of the five students.
     * @return array High frustration findings.
     */
    private function frustration_with(array $clicks): array {
        $course = $this->getDataGenerator()->create_course();
        $cmid = (int) $this->getDataGenerator()->create_module('page', ['course' => $course->id])->cmid;
        foreach ($this->students($course, 5) as $i => $student) {
            $this->daily($course, $cmid, $student, $this->today, ['views' => 1, 'seconds' => 30, 'rageclicks' => $clicks[$i]]);
        }
        return $this->today_findings($course, findings::TYPE_HIGH_FRUSTRATION);
    }

    /**
     * Three or more repeated or unanswered clicks per student is high frustration; 2.8 is not.
     *
     * Case: MDL-INT-026.
     */
    public function test_high_frustration_fires_at_three_clicks_per_student(): void {
        $this->assertCount(1, $this->frustration_with([3, 3, 3, 3, 3]));
        $this->assertCount(0, $this->frustration_with([3, 3, 3, 3, 2]));
    }

    /**
     * The decimals in a finding's text use the language's own decimal separator, like the map
     * and the detail panel ("3,4" in Spanish, never "3.4").
     *
     * Case: MDL-INT-026.
     */
    public function test_finding_text_uses_the_language_decimal_separator(): void {
        global $CFG;
        $dir = $CFG->langotherroot . '/xx';
        make_writable_directory($dir);
        file_put_contents($dir . '/langconfig.php', "<?php\n\$string['thislanguage'] = 'Test';\n"
            . "\$string['thislanguageint'] = 'Test';\n\$string['parentlanguage'] = '';\n\$string['decsep'] = ',';\n");
        get_string_manager()->reset_caches(true);
        force_current_language('xx');
        try {
            $found = $this->frustration_with([4, 4, 3, 3, 3]);
        } finally {
            force_current_language('');
        }

        $this->assertCount(1, $found);
        $this->assertStringContainsString('3,4', $found[0]['text']);
        $this->assertStringNotContainsString('3.4', $found[0]['text']);
    }

    /**
     * Build a grade level gap scenario: five high-grade students with 200 seconds each and five
     * at-risk students with the given seconds each, on one page.
     *
     * @param int $riskseconds Active seconds of each at-risk student.
     * @return array Grade level gap findings.
     */
    private function cohort_gap_with(int $riskseconds): array {
        $course = $this->getDataGenerator()->create_course();
        $cmid = (int) $this->getDataGenerator()->create_module('page', ['course' => $course->id])->cmid;
        foreach ($this->students($course, 5, 90.0) as $student) {
            $this->daily($course, $cmid, $student, $this->today, ['views' => 1, 'seconds' => 200]);
        }
        foreach ($this->students($course, 5, 30.0) as $student) {
            $this->daily($course, $cmid, $student, $this->today, ['views' => 1, 'seconds' => $riskseconds]);
        }
        return $this->today_findings($course, findings::TYPE_COHORT_GAP);
    }

    /**
     * When the at-risk level's time is half or less of the high grades level's, it is a gap
     * between levels; a little more than half is not.
     *
     * Case: MDL-INT-026.
     */
    public function test_cohort_gap_fires_at_half_the_time_and_not_above(): void {
        $this->assertCount(1, $this->cohort_gap_with(100));
        $this->assertCount(0, $this->cohort_gap_with(110));
    }

    /**
     * With fewer students than the minimum group size no rule is evaluated, even with values far
     * past every threshold.
     *
     * Case: MDL-INT-026.
     * Case: MDL-UNIT-032.
     */
    public function test_no_rule_runs_below_the_minimum_group_size(): void {
        $course = $this->getDataGenerator()->create_course(['format' => 'topics', 'numsections' => 2]);
        $page = (int) $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'section' => 1])->cmid;
        $other = (int) $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'section' => 1])->cmid;
        foreach ($this->students($course, 4) as $student) {
            $this->daily($course, $page, $student, $this->today - DAYSECS, ['views' => 1]);
            $this->daily($course, $page, $student, $this->today, ['views' => 0, 'maxscroll' => 5, 'rageclicks' => 10]);
            $this->daily($course, $other, $student, $this->today, ['views' => 20]);
        }

        population::reset_cache();
        report::reset_request_cache();
        $this->assertSame([], findings::compute($course, $this->today, $this->today + DAYSECS));
    }

    /**
     * The thresholds of the findings are fixed: the plugin settings offer none of them.
     *
     * Case: MDL-UNIT-032.
     */
    public function test_finding_thresholds_are_not_configurable(): void {
        global $CFG;
        $settings = file_get_contents($CFG->dirroot . '/local/datacurso_heatmap/settings.php');
        $pattern = '/local_datacurso_heatmap\/(cold|drop|gap|shallow|frustration|trend)\w*/';
        $this->assertDoesNotMatchRegularExpression($pattern, $settings);
    }
}
