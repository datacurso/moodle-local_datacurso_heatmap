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
 * The truth-table resolver for per-course/per-category heatmap availability.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\availability
 */
final class availability_test extends \advanced_testcase {
    protected function tearDown(): void {
        availability::reset_cache();
        parent::tearDown();
    }

    /**
     * Full truth table: 3 course modes x 3 category modes x 2 (course id present/absent) x
     * 2 (category id present/absent).
     *
     * Case: MDL-UNIT-007.
     *
     * @dataProvider evaluate_matrix_provider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('evaluate_matrix_provider')]
    public function test_evaluate_matrix(string $cmode, string $kmode, bool $inc, bool $ink, bool $expected): void {
        $rules = [
            'cmode' => $cmode,
            'cids' => $cmode === 'all' ? [] : [1],
            'kmode' => $kmode,
            'kids' => $kmode === 'all' ? [] : [1],
        ];
        $this->assertSame($expected, availability::evaluate($inc, $ink, $rules));
    }

    /**
     * Cases for the availability evaluation matrix.
     *
     * @return array
     */
    public static function evaluate_matrix_provider(): array {
        $cases = [];
        foreach (['all', 'hide', 'only'] as $cmode) {
            foreach (['all', 'hide', 'only'] as $kmode) {
                foreach ([true, false] as $inc) {
                    foreach ([true, false] as $ink) {
                        $expected = self::expected_for($cmode, $kmode, $inc, $ink);
                        $cases["c=$cmode k=$kmode inc=" . ($inc ? '1' : '0') . ' ink=' . ($ink ? '1' : '0')] =
                            [$cmode, $kmode, $inc, $ink, $expected];
                    }
                }
            }
        }
        return $cases;
    }

    /**
     * Independent re-derivation of the expected truth table, so the test does not just mirror the SUT.
     *
     * @param string $cmode Course card mode.
     * @param string $kmode Category card mode.
     * @param bool $inc Whether the course is listed in the course card.
     * @param bool $ink Whether the course's category is listed in the category card.
     */
    private static function expected_for(string $cmode, string $kmode, bool $inc, bool $ink): bool {
        if ($inc && $cmode !== 'all') {
            return $cmode === 'only';
        }
        if ($ink && $kmode !== 'all') {
            return $kmode === 'only';
        }
        return !($cmode === 'only' || $kmode === 'only');
    }

    /**
     * The 5 explicit binding scenarios from the spec.
     *
     * Case: MDL-UNIT-007.
     */
    public function test_binding_scenario_hide_selected_courses(): void {
        $this->resetAfterTest();
        $c5 = $this->getDataGenerator()->create_course();
        $c9 = $this->getDataGenerator()->create_course();
        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', $c5->id . ',' . $c9->id, 'local_datacurso_heatmap');
        availability::reset_cache();

        $this->assertFalse(availability::is_enabled($c5->id, (int) $c5->category));
        $this->assertFalse(availability::is_enabled($c9->id, (int) $c9->category));
        $other = $this->getDataGenerator()->create_course();
        $this->assertTrue(availability::is_enabled($other->id, (int) $other->category));
    }

    /**
     * Binding scenario only selected courses.
     *
     * Case: MDL-UNIT-007.
     * Case: MDL-INT-012.
     */
    public function test_binding_scenario_only_selected_courses(): void {
        $this->resetAfterTest();
        $c5 = $this->getDataGenerator()->create_course();
        $c9 = $this->getDataGenerator()->create_course();
        set_config('coursemode', 'only', 'local_datacurso_heatmap');
        set_config('courseids', (string) $c5->id, 'local_datacurso_heatmap');
        availability::reset_cache();

        $this->assertFalse(availability::is_enabled($c9->id, (int) $c9->category));
        $this->assertTrue(availability::is_enabled($c5->id, (int) $c5->category));
    }

    /**
     * Binding scenario category with subcategory.
     *
     * Case: MDL-UNIT-007.
     */
    public function test_binding_scenario_category_with_subcategory(): void {
        $this->resetAfterTest();
        $parent = \core_course_category::create(['name' => 'Parent']);
        $child = \core_course_category::create(['name' => 'Child', 'parent' => $parent->id]);
        $course = $this->getDataGenerator()->create_course(['category' => $child->id]);
        set_config('categorymode', 'hide', 'local_datacurso_heatmap');
        set_config('categoryids', (string) $parent->id, 'local_datacurso_heatmap');
        availability::reset_cache();

        $this->assertFalse(availability::is_enabled($course->id, $child->id));
    }

    /**
     * Binding scenario course overrides category.
     *
     * Case: MDL-UNIT-007.
     * Case: MDL-E2E-003.
     */
    public function test_binding_scenario_course_overrides_category(): void {
        $this->resetAfterTest();
        $category = \core_course_category::create(['name' => 'Cat']);
        $course = $this->getDataGenerator()->create_course(['category' => $category->id]);
        set_config('categorymode', 'only', 'local_datacurso_heatmap');
        set_config('categoryids', (string) $category->id, 'local_datacurso_heatmap');
        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', (string) $course->id, 'local_datacurso_heatmap');
        availability::reset_cache();

        $this->assertFalse(availability::is_enabled($course->id, $category->id));
    }

    /**
     * Binding scenario zero cost default.
     *
     * Case: MDL-UNIT-007.
     * Case: MDL-INT-001.
     */
    public function test_binding_scenario_zero_cost_default(): void {
        $this->resetAfterTest();
        availability::reset_cache();
        $this->assertFalse(availability::is_restricted());
        // 0 DB reads on the fast path: is_enabled() must return true without ever needing a real
        // course id or category (an invalid id would force a DB round trip if the fast path were
        // not taken).
        $this->assertTrue(availability::is_enabled(-1, -1));
    }

    /**
     * Normalization: a stored mode other than the 3 valid ones is treated as 'all'.
     */
    public function test_normalization_invalid_mode_falls_back_to_all(): void {
        $this->resetAfterTest();
        set_config('coursemode', 'bogus', 'local_datacurso_heatmap');
        set_config('courseids', '5', 'local_datacurso_heatmap');
        availability::reset_cache();

        $rules = availability::rules();
        $this->assertSame('all', $rules['cmode']);
    }

    /**
     * Normalization: an empty id list forces the effective mode back to 'all' (defensive fail-open).
     *
     * Case: MDL-INT-048.
     */
    public function test_normalization_empty_ids_forces_mode_all(): void {
        $this->resetAfterTest();
        set_config('coursemode', 'only', 'local_datacurso_heatmap');
        set_config('courseids', '', 'local_datacurso_heatmap');
        availability::reset_cache();

        $rules = availability::rules();
        $this->assertSame('all', $rules['cmode']);
        $this->assertFalse(availability::is_restricted());
    }

    /**
     * Deleted/unknown ids stored in config are simply not matched -- rules() reflects raw config.
     */
    public function test_deleted_course_id_no_longer_matches(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', (string) $course->id, 'local_datacurso_heatmap');
        availability::reset_cache();
        $this->assertFalse(availability::is_enabled($course->id, (int) $course->category));

        delete_course($course, false);
        availability::reset_cache();
        // No longer resolvable via get_course(); the caller must pass the category explicitly for a
        // deleted course, and the deleted id no longer appears in any live category subtree either.
        $this->assertTrue(availability::filter_courseids([$course->id]) === []
            || !in_array($course->id, availability::filter_courseids([$course->id]), true));
    }

    /**
     * sql_filter() parity: for 12 different rule sets, the courses the SQL matches must equal the
     * courses is_enabled() reports as available.
     *
     * Case: MDL-UNIT-007.
     *
     * @dataProvider sql_filter_parity_provider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('sql_filter_parity_provider')]
    public function test_sql_filter_parity(string $cmode, string $kmode, bool $useknownc, bool $useknownk): void {
        global $DB;
        $this->resetAfterTest();

        $category = \core_course_category::create(['name' => 'ParityCat']);
        $other = \core_course_category::create(['name' => 'OtherCat']);
        $incategory = $this->getDataGenerator()->create_course(['category' => $category->id]);
        $outcategory = $this->getDataGenerator()->create_course(['category' => $other->id]);

        set_config('coursemode', $cmode, 'local_datacurso_heatmap');
        set_config('courseids', $useknownc ? (string) $incategory->id : '', 'local_datacurso_heatmap');
        set_config('categorymode', $kmode, 'local_datacurso_heatmap');
        set_config('categoryids', $useknownk ? (string) $category->id : '', 'local_datacurso_heatmap');
        availability::reset_cache();

        // Cast: the generator's course ids are not guaranteed to already be ints, and the strict
        // in_array() below (matching sql_filter()'s own int-cast output) must compare like for like.
        $incategoryid = (int) $incategory->id;
        $outcategoryid = (int) $outcategory->id;
        $candidates = [$incategoryid, $outcategoryid];
        [$sql, $params] = availability::sql_filter('id');
        $matched = $DB->get_fieldset_select('course', 'id', "id IN (" . implode(',', $candidates) . ") AND $sql", $params);
        $matched = array_map('intval', $matched);

        foreach ($candidates as $courseid) {
            $category = $courseid === $incategoryid ? $incategory->category : $outcategory->category;
            $expected = availability::is_enabled($courseid, (int) $category);
            $this->assertSame(
                $expected,
                in_array($courseid, $matched, true),
                "Parity mismatch for course $courseid, cmode=$cmode kmode=$kmode"
            );
        }
    }

    /**
     * Cases comparing the SQL filter with the PHP evaluation.
     *
     * @return array
     */
    public static function sql_filter_parity_provider(): array {
        $cases = [];
        $i = 0;
        foreach (['all', 'hide', 'only'] as $cmode) {
            foreach (['all', 'hide', 'only'] as $kmode) {
                foreach ([true, false] as $useknownc) {
                    $i++;
                    if ($i > 12) {
                        break 3;
                    }
                    $cases["parity-$i"] = [$cmode, $kmode, $useknownc, true];
                }
            }
        }
        return $cases;
    }

    /**
     * The fast path (both cards 'all') performs zero database reads.
     */
    public function test_fast_path_zero_reads(): void {
        global $DB;
        $this->resetAfterTest();
        // Warm Moodle's own config cache first: get_config()'s very first read for a plugin is a
        // real DB read regardless of our own memo, so the "zero reads" guarantee under test here is
        // specifically about OUR memo avoiding repeat reads, not about a cold Moodle cache.
        availability::rules();
        availability::reset_cache();

        $before = $DB->perf_get_reads();
        $this->assertTrue(availability::is_enabled(12345, 6789));
        [$sql, $params] = availability::sql_filter('id');
        $after = $DB->perf_get_reads();

        $this->assertSame('1=1', $sql);
        $this->assertSame([], $params);
        $this->assertSame($before, $after);
    }

    /**
     * The rules() memo invalidates the moment set_config() changes anything.
     */
    public function test_memo_invalidates_on_set_config(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        availability::reset_cache();
        $this->assertTrue(availability::is_enabled($course->id, (int) $course->category));

        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', (string) $course->id, 'local_datacurso_heatmap');

        $this->assertFalse(availability::is_enabled($course->id, (int) $course->category));
    }

    /**
     * Require enabled throws for disabled course.
     *
     * Case: MDL-INT-012.
     */
    public function test_require_enabled_throws_for_disabled_course(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', (string) $course->id, 'local_datacurso_heatmap');
        availability::reset_cache();

        $this->expectException(\moodle_exception::class);
        availability::require_enabled($course->id, (int) $course->category);
    }

    public function test_require_enabled_does_not_throw_for_enabled_course(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        availability::reset_cache();
        availability::require_enabled($course->id, (int) $course->category);
        $this->addToAssertionCount(1);
    }

    public function test_filter_courseids_removes_disabled_courses(): void {
        $this->resetAfterTest();
        $enabled = $this->getDataGenerator()->create_course();
        $disabled = $this->getDataGenerator()->create_course();
        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', (string) $disabled->id, 'local_datacurso_heatmap');
        availability::reset_cache();

        $result = availability::filter_courseids([$enabled->id, $disabled->id]);

        // Note: filter_courseids() always returns ints (see its own array_map('intval', ...)); the
        // generator's course ids are not guaranteed to already be ints, so cast before comparing.
        $this->assertContains((int) $enabled->id, $result);
        $this->assertNotContains((int) $disabled->id, $result);
    }

    public function test_filter_courseids_returns_input_unchanged_when_unrestricted(): void {
        $this->resetAfterTest();
        availability::reset_cache();
        $result = availability::filter_courseids([1, 2, 3]);
        $this->assertSame([1, 2, 3], $result);
    }

    /**
     * Scale bug: filter_courseids() used to bind every id in one `IN (...)` clause, which breaks
     * MSSQL's ~2100-parameter limit and Oracle's 1000-item IN limit on a large candidate list.
     * Passing more than 1000 ids (mostly nonexistent, to avoid creating thousands of courses)
     * proves the chunked query still returns exactly the real, enabled course.
     */
    public function test_filter_courseids_handles_more_than_a_thousand_ids(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $disabled = $this->getDataGenerator()->create_course();
        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', (string) $disabled->id, 'local_datacurso_heatmap');
        availability::reset_cache();
        // Mostly nonexistent ids, to span more than one 1000-id chunk without creating thousands
        // of real courses.
        $ids = array_merge([(int) $course->id, (int) $disabled->id], range(900000, 901499));

        $result = availability::filter_courseids($ids);

        $this->assertSame([(int) $course->id], $result);
    }

    /**
     * Summary lines all mode.
     *
     * Case: MDL-UNIT-009.
     */
    public function test_summary_lines_all_mode(): void {
        $this->resetAfterTest();
        availability::reset_cache();
        $lines = availability::summary_lines(['cmode' => 'all', 'cids' => [], 'kmode' => 'all', 'kids' => []]);
        $this->assertSame([['key' => 'all', 'a' => null]], $lines);
    }

    /**
     * Summary lines course hide with count.
     *
     * Case: MDL-UNIT-009.
     */
    public function test_summary_lines_course_hide_with_count(): void {
        $lines = availability::summary_lines(['cmode' => 'hide', 'cids' => [1, 2], 'kmode' => 'all', 'kids' => []]);
        $this->assertSame('course_hide', $lines[0]['key']);
        $this->assertSame([2], $lines[0]['a']);
    }

    /**
     * The live "Current effect" summary renders, for every combination of the shared fixture, the
     * same lines the settings page JavaScript renders, names up to five categories plus "and N more",
     * and its last line agrees with what the rule then applies to an unlisted course.
     *
     * Case: MDL-UNIT-009.
     * Case: MDL-E2E-003.
     */
    public function test_describe_matches_the_shared_summary_fixture_and_the_rule(): void {
        global $CFG;
        $fixture = json_decode(
            file_get_contents($CFG->dirroot . '/local/datacurso_heatmap/tests/fixtures/availability_summary_cases.json'),
            true
        );
        $this->assertGreaterThanOrEqual(7, count($fixture['cases']));
        foreach ($fixture['cases'] as $case) {
            $rules = $case['rules'];
            $this->assertSame($case['expected'], availability::describe($rules, $case['labels']), $case['name']);

            $lines = availability::summary_lines($rules, $case['labels']);
            $last = end($lines)['key'];
            $unlistedon = availability::evaluate(false, false, $rules);
            if ($last === 'all') {
                $this->assertTrue($unlistedon, $case['name']);
            } else {
                $this->assertSame($unlistedon ? 'rest_on' : 'rest_off', $last, $case['name']);
            }
        }
    }

    /**
     * A course in the course list decides its availability whatever its category rule says, in the
     * four combinations of restricted modes; a course outside the list follows its category.
     *
     * Case: MDL-UNIT-007.
     */
    public function test_listed_course_overrides_its_category_in_every_mode_combination(): void {
        $this->resetAfterTest();
        $category = \core_course_category::create(['name' => 'Cat']);
        $listed = $this->getDataGenerator()->create_course(['category' => $category->id]);
        $unlisted = $this->getDataGenerator()->create_course(['category' => $category->id]);
        $combinations = [
            ['hide', 'hide', false, false],
            ['hide', 'only', false, true],
            ['only', 'hide', true, false],
            ['only', 'only', true, true],
        ];
        foreach ($combinations as [$cmode, $kmode, $listedon, $unlistedon]) {
            set_config('coursemode', $cmode, 'local_datacurso_heatmap');
            set_config('courseids', (string) $listed->id, 'local_datacurso_heatmap');
            set_config('categorymode', $kmode, 'local_datacurso_heatmap');
            set_config('categoryids', (string) $category->id, 'local_datacurso_heatmap');
            availability::reset_cache();
            $label = $cmode . '/' . $kmode;
            $this->assertSame($listedon, availability::is_enabled($listed->id, $category->id), $label);
            $this->assertSame($unlistedon, availability::is_enabled($unlisted->id, $category->id), $label);
        }
    }
}
