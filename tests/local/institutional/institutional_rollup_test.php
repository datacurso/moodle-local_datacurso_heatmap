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

namespace local_datacurso_heatmap\local\institutional;

use local_datacurso_heatmap\local\config;
use local_datacurso_heatmap\local\consent;
use local_datacurso_heatmap\local\snapshot;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../../fixtures/consent_fixtures.php');

/**
 * Category rollup of the institutional view.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\institutional\rollup
 */
final class institutional_rollup_test extends \advanced_testcase {
    use \local_datacurso_heatmap\consent_fixtures;

    /**
     * @var string Capability under test.
     */
    private const CAP = 'local/datacurso_heatmap:viewinstitutional';

    /**
     * An aggregable window payload, as course_stats stores it.
     *
     * @param int $pop Population.
     * @param int $active Active users.
     * @param int $cold Cold cms.
     * @param int $cms Trackable cms.
     * @return array
     */
    private static function agg(int $pop, int $active, int $cold = 0, int $cms = 4): array {
        return [
            'status' => $active > 0 ? 'active' : 'noactivity', 'population' => $pop, 'activeusers' => $active,
            'reachpct' => round($active / $pop * 100, 1), 'trackablecms' => $cms, 'coldcount' => $cold,
            'cold' => [], 'bymod' => ['page' => ['cms' => $cms, 'cold' => $cold]],
        ];
    }

    /**
     * Course sums are additive: two courses add up field by field.
     *
     * Case: MDL-UNIT-037.
     * Case: MDL-INT-033.
     */
    public function test_sums_are_additive(): void {
        $a = rollup::course_sums(self::agg(10, 5, 1), self::agg(10, 4));
        $b = rollup::course_sums(self::agg(20, 10, 2), self::agg(20, 10, 1));

        $sum = rollup::add($a, $b);

        $this->assertSame(30, $sum['last']['pop']);
        $this->assertSame(15, $sum['last']['active']);
        $this->assertSame(100.0, $sum['last']['reachsum']);
        $this->assertSame(2, $sum['last']['nagg']);
        $this->assertSame(3, $sum['last']['cold']);
        $this->assertSame(8, $sum['last']['cms']);
        $this->assertSame(['cms' => 8, 'cold' => 3], $sum['last']['bymod']['page']);
        $this->assertSame(2, $sum['last']['counts']['active']);
        $this->assertSame(rollup::add($b, $a), $sum, 'Order never matters.');
    }

    /**
     * Scenario "differencing guard": a 3-student course never enters any number, only a count.
     *
     * Case: MDL-UNIT-036.
     * Case: MDL-UNIT-037.
     */
    public function test_suppressed_course_never_enters_the_sums(): void {
        $small = rollup::course_sums(['status' => 'fewstudents'], ['status' => 'fewstudents']);
        $big = rollup::course_sums(self::agg(20, 8), self::agg(20, 8));

        $sum = rollup::add($small, $big);

        $this->assertSame(20, $sum['last']['pop']);
        $this->assertSame(1, $sum['last']['nagg']);
        $this->assertSame(1, $sum['last']['counts']['fewstudents']);
        $this->assertSame(1, $sum['last']['counts']['active']);
    }

    /**
     * R4: participation is Σactive/Σpopulation, mean reach the mean of the course reach%.
     *
     * Case: MDL-UNIT-037.
     */
    public function test_kpis_two_additive_reach_numbers(): void {
        $sum = rollup::add(
            rollup::course_sums(self::agg(10, 10), self::agg(10, 10)),
            rollup::course_sums(self::agg(30, 0), self::agg(30, 0))
        );

        $kpis = rollup::kpis($sum, 5);

        $this->assertFalse($kpis['fewdata']);
        $this->assertSame(25.0, $kpis['participation']);
        $this->assertSame(50.0, $kpis['meanreach']);
        $this->assertSame(1, $kpis['noactivity']);
        $this->assertArrayNotHasKey('distinct', $kpis);
    }

    /**
     * R7: a total under k (or with no aggregable course) shows "pocos datos", no numbers.
     *
     * Case: MDL-UNIT-037.
     */
    public function test_kpis_under_k_is_fewdata(): void {
        $none = rollup::kpis(rollup::course_sums(['status' => 'privacy'], ['status' => 'privacy']), 5);
        $this->assertTrue($none['fewdata']);
        $this->assertNull($none['participation']);
        $this->assertNull($none['meanreach']);

        $small = rollup::kpis(rollup::course_sums(self::agg(4, 2), self::agg(4, 2)), 5);
        $this->assertTrue($small['fewdata']);
        $this->assertNull($small['participation']);
    }

    /**
     * R10: the trend compares only courses aggregable in BOTH windows; the rest are counted.
     *
     * Case: MDL-UNIT-037.
     */
    public function test_trend_uses_the_matched_set_and_counts_entering_and_leaving(): void {
        $matched = rollup::course_sums(self::agg(10, 8, 1), self::agg(10, 4, 3));
        $entering = rollup::course_sums(self::agg(100, 100), ['status' => 'outofperiod']);
        $leaving = rollup::course_sums(['status' => 'notracked'], self::agg(50, 0));

        $kpis = rollup::kpis(rollup::add(rollup::add($matched, $entering), $leaving), 5);

        $this->assertSame(40.0, $kpis['trend']['participation'], '80% vs 40%, the entering course is left out.');
        $this->assertSame(40.0, $kpis['trend']['meanreach']);
        $this->assertSame(-2, $kpis['trend']['cold']);
        $this->assertSame(0, $kpis['trend']['noactivity']);
        $this->assertSame(1, $kpis['entering']);
        $this->assertSame(1, $kpis['leaving']);
    }

    /**
     * The trend carries the earlier and the current value of the comparable courses, so the page
     * can say "in 1 of 2 courses: from 40 % to 80 %" instead of a bare difference next to a figure
     * of another base.
     */
    public function test_trend_carries_both_values_of_the_comparable_courses(): void {
        $matched = rollup::course_sums(self::agg(10, 8, 1), self::agg(10, 4, 3));
        $entering = rollup::course_sums(self::agg(100, 100), ['status' => 'outofperiod']);

        $kpis = rollup::kpis(rollup::add($matched, $entering), 5);

        $this->assertSame(2, $kpis['aggregable']);
        $this->assertSame(1, $kpis['trend']['courses']);
        $this->assertSame(80.0, $kpis['trend']['participationlast']);
        $this->assertSame(40.0, $kpis['trend']['participationprev']);
        $this->assertSame(80.0, $kpis['trend']['meanreachlast']);
        $this->assertSame(40.0, $kpis['trend']['meanreachprev']);
        $this->assertSame(0, $kpis['trend']['noactivitylast']);
        $this->assertSame(0, $kpis['trend']['noactivityprev']);
        $this->assertSame(1, $kpis['trend']['coldlast']);
        $this->assertSame(3, $kpis['trend']['coldprev']);
    }

    /**
     * No matched course, or a matched set under k: no trend at all.
     *
     * Case: MDL-UNIT-037.
     */
    public function test_trend_absent_without_a_matched_set(): void {
        $kpis = rollup::kpis(rollup::course_sums(self::agg(10, 5), ['status' => 'outofperiod']), 5);
        $this->assertNull($kpis['trend']);
    }

    /**
     * Cold KPI is Σcold/Σcms, and per module type.
     *
     * Case: MDL-UNIT-037.
     */
    public function test_cold_kpi_and_bymod(): void {
        $kpis = rollup::kpis(rollup::course_sums(self::agg(10, 5, 1, 4), self::agg(10, 5)), 5);
        $this->assertSame(1, $kpis['cold']);
        $this->assertSame(4, $kpis['cms']);
        $this->assertSame(25.0, $kpis['coldpct']);
        $this->assertSame([['modname' => 'page', 'cms' => 4, 'cold' => 1, 'coldpct' => 25.0]], $kpis['bymod']);
    }

    /**
     * Scenario "subtree prohibit": the capability prohibited on K2 under K keeps K2 out of the
     * totals and out of the subcategory rows.
     *
     * Case: MDL-INT-033.
     */
    public function test_subtree_honours_a_prohibit_on_a_subcategory(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $k = $gen->create_category();
        $k1 = $gen->create_category(['parent' => $k->id]);
        $k2 = $gen->create_category(['parent' => $k->id]);
        $manager = $gen->create_user();
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'manager']);
        role_assign($roleid, $manager->id, \context_coursecat::instance($k->id));
        assign_capability(self::CAP, CAP_PROHIBIT, $roleid, \context_coursecat::instance($k2->id), true);
        $tz = \core_date::get_server_timezone_object();
        foreach ([$k->id => 10, $k1->id => 20, $k2->id => 40] as $catid => $pop) {
            $this->insert_catsnap((int) $catid, $tz, rollup::course_sums(self::agg($pop, $pop), self::agg($pop, $pop)));
        }

        $tree = rollup::subtree(\core_course_category::get($k->id), (int) $manager->id);

        $this->assertSame(30, $tree['total']['last']['pop']);
        $this->assertSame([(int) $k1->id], array_column($tree['children'], 'id'));
        $this->assertSame(20, $tree['children'][0]['sums']['last']['pop']);
        $this->assertSame(10, $tree['own']['last']['pop']);
    }

    /**
     * No catsnap row for the category itself: null, the page shows pending.
     */
    public function test_subtree_is_null_without_the_own_row(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $k = $this->getDataGenerator()->create_category();

        $this->assertNull(rollup::subtree(\core_course_category::get($k->id), 2));
    }

    /**
     * A category rollup built under other consent settings is never shown: the page shows pending
     * (and queues a rebuild) instead of figures that may count students the gate now leaves out.
     *
     * Case: MDL-INT-013.
     * Case: MDL-INT-033.
     */
    public function test_subtree_built_under_other_consent_settings_is_not_shown(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $k = $gen->create_category();
        $child = $gen->create_category(['parent' => $k->id]);
        $tz = \core_date::get_server_timezone_object();
        $this->insert_catsnap((int) $k->id, $tz, rollup::course_sums(self::agg(10, 5), self::agg(10, 5)));
        $this->insert_catsnap((int) $child->id, $tz, rollup::course_sums(self::agg(20, 5), self::agg(20, 5)));
        $this->assertNotNull(rollup::subtree(\core_course_category::get($k->id), 2));

        $this->enable_consent('required', (int) $this->create_consent_policy()->get('policyid'));

        $this->assertNull(rollup::subtree(\core_course_category::get($k->id), 2));
        consent::reset_cache();
    }

    /**
     * A course inst row built under other consent settings never enters a category fold with its
     * numbers: the course is counted by its cheap status only, until it is computed again.
     *
     * Case: MDL-INT-013.
     * Case: MDL-INT-033.
     */
    public function test_fold_category_skips_inst_rows_built_under_other_consent_settings(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $category = $gen->create_category();
        $tz = \core_date::get_server_timezone_object();
        $course = $gen->create_course(['category' => $category->id]);
        foreach (['inst:last30', 'inst:prev30'] as $key) {
            snapshot::persist((int) $course->id, 0, $key, $tz->getName(), 0, 1, 0, 0, 'x', self::agg(10, 5));
        }

        $this->enable_consent('required', (int) $this->create_consent_policy()->get('policyid'));
        rollup::fold_category((int) $category->id, $tz);
        consent::reset_cache();

        $payload = $DB->get_field('local_datacurso_heatmap_catsnap', 'payload', ['categoryid' => $category->id]);
        $data = json_decode($payload, true)['data'];
        $this->assertSame(0, $data['last']['nagg']);
        $this->assertSame(0, $data['last']['pop']);
    }

    /**
     * fold_category() sums the category's own inst rows only, never a child's.
     *
     * Case: MDL-INT-033.
     */
    public function test_fold_category_sums_own_courses_only(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $k = $gen->create_category();
        $child = $gen->create_category(['parent' => $k->id]);
        $tz = \core_date::get_server_timezone_object();
        $own = $gen->create_course(['category' => $k->id]);
        $inchild = $gen->create_course(['category' => $child->id]);
        foreach ([[$own, 10], [$inchild, 99]] as [$course, $pop]) {
            foreach (['inst:last30', 'inst:prev30'] as $key) {
                snapshot::persist((int) $course->id, 0, $key, $tz->getName(), 0, 1, 0, 0, 'x', self::agg($pop, 5));
            }
        }

        rollup::fold_category((int) $k->id, $tz);

        $row = $DB->get_record('local_datacurso_heatmap_catsnap', ['categoryid' => $k->id]);
        $data = json_decode($row->payload, true)['data'];
        $this->assertSame(10, $data['last']['pop']);
        $this->assertSame(1, $data['last']['nagg']);
    }

    /**
     * A course with no inst rows (never computed: no data, or tracking off) still enters the
     * status counts through a cheap status, but never a number (R03). Without enrolled students
     * that status is "No students", as the legend defines it.
     */
    public function test_fold_category_counts_courses_without_inst_rows(): void {
        global $DB;
        $this->resetAfterTest();
        // A single student reaches the floor, so the courses with one read "no activity".
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        $gen = $this->getDataGenerator();
        $category = $gen->create_category();
        $tz = \core_date::get_server_timezone_object();
        $built = $gen->create_course(['category' => $category->id]);
        foreach (['inst:last30', 'inst:prev30'] as $key) {
            snapshot::persist((int) $built->id, 0, $key, $tz->getName(), 0, 1, 0, 0, 'x', self::agg(10, 5));
        }
        $gen->create_and_enrol($gen->create_course(['category' => $category->id]), 'student');
        $gen->create_course(['category' => $category->id]);
        $gen->create_course(['category' => $category->id, 'visible' => 0]);
        $untracked = $gen->create_course(['category' => $category->id]);
        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', (string) $untracked->id, 'local_datacurso_heatmap');
        \local_datacurso_heatmap\local\availability::reset_cache();

        rollup::fold_category((int) $category->id, $tz);

        $payload = $DB->get_field('local_datacurso_heatmap_catsnap', 'payload', ['categoryid' => $category->id]);
        $data = json_decode($payload, true)['data'];
        $this->assertSame(1, $data['last']['counts']['active']);
        $this->assertSame(1, $data['last']['counts']['noactivity']);
        $this->assertSame(1, $data['last']['counts']['nostudents']);
        $this->assertSame(1, $data['last']['counts']['outofperiod']);
        $this->assertSame(1, $data['last']['counts']['notracked']);
        $this->assertSame(1, $data['last']['nagg']);
        $this->assertSame(10, $data['last']['pop']);
    }

    /**
     * Create courses without inst rows in a category, every other one with an enrolled student.
     *
     * @param int $categoryid Category id.
     * @param int $count Number of courses.
     * @return \stdClass[] The courses, keyed by id.
     */
    private function create_uncomputed_courses(int $categoryid, int $count): array {
        $gen = $this->getDataGenerator();
        $courses = [];
        for ($i = 0; $i < $count; $i++) {
            // Started long ago, so the course is running in both windows.
            $course = $gen->create_course(['category' => $categoryid, 'startdate' => time() - 120 * DAYSECS, 'enddate' => 0]);
            if ($i % 2 === 0) {
                $gen->create_and_enrol($course, 'student');
            }
            $courses[(int) $course->id] = $course;
        }
        return $courses;
    }

    /**
     * The cheap status of courses without inst rows costs a fixed number of reads per category:
     * folding twice as many courses reads the database exactly as often, and the counts still
     * tell courses with students from courses without.
     */
    public function test_fold_category_reads_do_not_grow_with_course_count(): void {
        global $DB;
        $this->resetAfterTest();
        // A single student reaches the floor, so the courses with one read "no activity".
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        $gen = $this->getDataGenerator();
        $tz = \core_date::get_server_timezone_object();
        $small = $gen->create_category();
        $large = $gen->create_category();
        $this->create_uncomputed_courses((int) $small->id, 4);
        $this->create_uncomputed_courses((int) $large->id, 8);
        builder::reset();
        // Warm up the per-request memos (configuration, roles) so both folds start equal.
        rollup::fold_category((int) $small->id, $tz);

        $reads = [];
        foreach (['small' => $small, 'large' => $large] as $name => $category) {
            $before = $DB->perf_get_reads();
            rollup::fold_category((int) $category->id, $tz);
            $reads[$name] = $DB->perf_get_reads() - $before;
        }

        $this->assertSame($reads['small'], $reads['large'], 'Reads per fold: ' . json_encode($reads));
        $payload = $DB->get_field('local_datacurso_heatmap_catsnap', 'payload', ['categoryid' => $large->id]);
        $data = json_decode($payload, true)['data'];
        foreach (['last', 'prev'] as $window) {
            $this->assertSame(4, $data[$window]['counts']['noactivity'], $window);
            $this->assertSame(4, $data[$window]['counts']['nostudents'], $window);
        }
    }

    /**
     * Resolving the students of many courses at once gives every course the same cheap status as
     * asking for it alone: with and without students, hidden, and with tracking off.
     */
    public function test_batched_quick_payloads_match_single_course_payloads(): void {
        global $DB;
        $this->resetAfterTest();
        // A single student reaches the floor, so the courses with one read "no activity".
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        $gen = $this->getDataGenerator();
        $category = $gen->create_category();
        $courses = $this->create_uncomputed_courses((int) $category->id, 4);
        $hidden = $gen->create_course(['category' => $category->id, 'visible' => 0]);
        $gen->create_and_enrol($hidden, 'student');
        $untracked = $gen->create_course(['category' => $category->id]);
        $gen->create_and_enrol($untracked, 'student');
        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', (string) $untracked->id, 'local_datacurso_heatmap');
        builder::reset();
        $records = $DB->get_records_select(
            'course',
            'category = :categoryid',
            ['categoryid' => $category->id],
            '',
            'id, category, visible, startdate, enddate'
        );
        $this->assertCount(count($courses) + 2, $records);
        $window = \local_datacurso_heatmap\local\viewkey::window((object) ['startdate' => 0], 'last30', builder::timezone());

        $withstudents = course_stats::with_students($records);

        $statuses = [];
        foreach ($records as $id => $record) {
            $single = course_stats::quick_payload($record, $window);
            $this->assertSame($single, course_stats::quick_payload($record, $window, $withstudents), "Course $id");
            $statuses[] = $single['status'];
        }
        sort($statuses);
        $this->assertSame(['noactivity', 'noactivity', 'nostudents', 'nostudents', 'notracked', 'outofperiod'], $statuses);
    }

    /**
     * Insert one catsnap row.
     *
     * @param int $categoryid Category id.
     * @param \DateTimeZone $tz Variant timezone.
     * @param array $data Payload data.
     * @return void
     */
    private function insert_catsnap(int $categoryid, \DateTimeZone $tz, array $data): void {
        global $DB;
        $DB->insert_record('local_datacurso_heatmap_catsnap', (object) [
            'categoryid' => $categoryid, 'viewkey' => rollup::VIEWKEY, 'variant' => $tz->getName(),
            'windowstart' => 0, 'windowend' => 1, 'settingshash' => 'x',
            'payload' => json_encode([
                'v' => 1, 'k' => config::min_cohort_size(), 'c' => consent::fingerprint(), 'data' => $data,
            ]),
            'builtat' => time(),
            'lastviewed' => time(),
        ]);
    }
}
