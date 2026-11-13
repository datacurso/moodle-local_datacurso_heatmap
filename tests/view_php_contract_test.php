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

namespace local_datacurso_heatmap;

/**
 * Structural contract for the thin view.php: every filter param is
 * parsed by {@see \local_datacurso_heatmap\local\view_state} (shared with export.php), so view.php
 * itself may only read `courseid`, and none of its old global helper functions
 * may survive (they moved verbatim to view_state / output\filters_context).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class view_php_contract_test extends \basic_testcase {
    /** @var string[] The global helpers view.php used to declare. */
    private const MOVED = [
        'local_datacurso_heatmap_view_dates', 'local_datacurso_heatmap_view_course_default', 'local_datacurso_heatmap_view_group',
        'local_datacurso_heatmap_view_preset_url', 'local_datacurso_heatmap_view_period_context',
        'local_datacurso_heatmap_view_range_bounds', 'local_datacurso_heatmap_view_cohort_options',
        'local_datacurso_heatmap_view_group_options', 'local_datacurso_heatmap_view_comparerange_context',
        'local_datacurso_heatmap_view_hidden_fields', 'local_datacurso_heatmap_view_reset_url',
        'local_datacurso_heatmap_view_tabfilters', 'local_datacurso_heatmap_view_pending',
        'local_datacurso_heatmap_view_cohort_meta',
    ];

    /**
     * view.php source.
     */
    private function source(): string {
        return file_get_contents(__DIR__ . '/../view.php');
    }

    public function test_view_php_reads_only_courseid(): void {
        preg_match_all('/\b(?:optional|required)_param(?:_array)?\(\s*\'([a-z0-9_]+)\'/', $this->source(), $matches);
        $this->assertEqualsCanonicalizing(['courseid'], array_values(array_unique($matches[1])));
        $this->assertStringContainsString('view_state::from_request(', $this->source());
    }

    /**
     * The old AI route is gone: the unsuppressed report::get_data() aggregates it read no longer
     * exist, and neither does the empty provider class it handed them to.
     */
    public function test_view_php_has_no_legacy_ai_route(): void {
        $source = $this->source();
        $this->assertStringNotContainsString('report::get_data(', $source);
        $this->assertFalse(method_exists(\local_datacurso_heatmap\local\report::class, 'get_data'));
        $this->assertStringNotContainsString('datacurso_provider', $source);
        $this->assertFalse(class_exists('\\local_datacurso_heatmap\\ai\\datacurso_provider'));
        $this->assertFileDoesNotExist(__DIR__ . '/../classes/ai/datacurso_provider.php');
    }

    public function test_view_php_declares_no_global_helpers(): void {
        $source = $this->source();
        $this->assertDoesNotMatchRegularExpression('/^\s*function\s+/m', $source);
        foreach (self::MOVED as $name) {
            $this->assertStringNotContainsString($name . '(', $source, $name);
        }
    }

    public function test_view_php_is_thin(): void {
        $this->assertLessThan(320, substr_count($this->source(), "\n"), 'view.php must stay a thin controller.');
    }

    public function test_helpers_moved_to_filters_context(): void {
        foreach (
            ['period_context', 'preset_url', 'range_bounds', 'cohort_options', 'group_options',
                'comparerange_context', 'hidden_fields', 'reset_url', 'tabfilters', 'pending', 'cohort_meta'] as $method
        ) {
            $this->assertTrue(method_exists(output\filters_context::class, $method), $method);
            // A class-string callable is only callable when the method is static.
            $this->assertTrue(is_callable([output\filters_context::class, $method]), $method);
        }
    }
}
