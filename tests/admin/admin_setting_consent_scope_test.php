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

namespace local_datacurso_heatmap\admin;

use local_datacurso_heatmap\local\consent;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/consent_fixtures.php');

/**
 * The consent scope card (whole site or selected courses and categories) and how widening the
 * scope reopens the decision on existing data.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\admin\setting_consent_scope
 * @covers \local_datacurso_heatmap\admin\setting_consent_switch
 */
final class admin_setting_consent_scope_test extends \advanced_testcase {
    use \local_datacurso_heatmap\consent_fixtures;

    /**
     * The admin setting base classes live in lib/adminlib.php.
     */
    public static function setUpBeforeClass(): void {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        parent::setUpBeforeClass();
    }

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        consent::reset_cache();
    }

    protected function tearDown(): void {
        consent::reset_cache();
        parent::tearDown();
    }

    /**
     * The scope card.
     *
     * @return setting_consent_scope
     */
    private function setting(): setting_consent_scope {
        return new setting_consent_scope('local_datacurso_heatmap/consentscope', 'Where', 'desc');
    }

    /**
     * Record an existing-data decision as already applied.
     *
     * @return void
     */
    private function decide_legacy(): void {
        set_config('consentlegacy', 'keep', 'local_datacurso_heatmap');
        set_config('consentlegacydone', time(), 'local_datacurso_heatmap');
    }

    /**
     * Whether the existing-data decision is open again.
     *
     * @return bool
     */
    private function legacy_reopened(): bool {
        return \local_datacurso_heatmap\local\config::consent_legacy() === 'pending'
            && \local_datacurso_heatmap\local\config::consent_legacy_done() === 0;
    }

    /**
     * Saving "selected" with nothing chosen (or only ids that no longer exist) is rejected.
     *
     * @return void
     */
    public function test_selected_requires_courses_or_categories(): void {
        $setting = $this->setting();

        $this->assertNotSame('', $setting->write_setting(['scope' => 'selected']));
        $this->assertNotSame('', $setting->write_setting(['scope' => 'selected', 'courseids' => [999999]]));
        $this->assertNotSame('selected', get_config('local_datacurso_heatmap', 'consentscope'));
        $this->assertNotSame('', $setting->write_setting(['scope' => 'nowhere']));
    }

    /**
     * A valid selection is stored; SITEID and missing ids are dropped.
     *
     * @return void
     */
    public function test_selected_scope_is_stored(): void {
        $course = $this->getDataGenerator()->create_course();
        $category = $this->getDataGenerator()->create_category();

        $this->assertSame('', $this->setting()->write_setting([
            'scope' => 'selected',
            'courseids' => [(string) $course->id, (string) SITEID, '999999'],
            'categoryids' => [(string) $category->id],
        ]));

        $this->assertSame('selected', get_config('local_datacurso_heatmap', 'consentscope'));
        $this->assertSame((string) $course->id, get_config('local_datacurso_heatmap', 'consentcourseids'));
        $this->assertSame((string) $category->id, get_config('local_datacurso_heatmap', 'consentcategoryids'));
        $this->assertSame(
            ['scope' => 'selected', 'courseids' => [(int) $course->id], 'categoryids' => [(int) $category->id]],
            $this->setting()->get_setting()
        );
    }

    /**
     * Narrowing the scope keeps the existing-data decision; widening it asks again.
     *
     * @return void
     */
    public function test_scope_expansion_reopens_the_legacy_decision(): void {
        $first = $this->getDataGenerator()->create_course();
        $second = $this->getDataGenerator()->create_course();
        $setting = $this->setting();
        $this->decide_legacy();

        // Site to one course: fewer courses ask for consent.
        $this->assertSame('', $setting->write_setting(['scope' => 'selected', 'courseids' => [$first->id]]));
        $this->assertFalse($this->legacy_reopened());

        // One more course.
        $this->assertSame('', $setting->write_setting(['scope' => 'selected', 'courseids' => [$first->id, $second->id]]));
        $this->assertTrue($this->legacy_reopened());

        // Back to one course, then to the whole site.
        $this->decide_legacy();
        $this->assertSame('', $setting->write_setting(['scope' => 'selected', 'courseids' => [$second->id]]));
        $this->assertFalse($this->legacy_reopened());
        $this->assertSame('', $setting->write_setting(['scope' => 'site']));
        $this->assertTrue($this->legacy_reopened());
    }

    /**
     * A parent category covers its subcategory's courses: swapping one for the other only widens
     * the scope in one direction.
     *
     * @return void
     */
    public function test_category_expansion_follows_the_category_tree(): void {
        $parent = $this->getDataGenerator()->create_category();
        $child = $this->getDataGenerator()->create_category(['parent' => $parent->id]);
        $this->getDataGenerator()->create_course(['category' => $parent->id]);
        $this->getDataGenerator()->create_course(['category' => $child->id]);
        $setting = $this->setting();
        $this->assertSame('', $setting->write_setting(['scope' => 'selected', 'categoryids' => [$parent->id]]));
        $this->decide_legacy();

        $this->assertSame('', $setting->write_setting(['scope' => 'selected', 'categoryids' => [$child->id]]));
        $this->assertFalse($this->legacy_reopened());

        $this->assertSame('', $setting->write_setting(['scope' => 'selected', 'categoryids' => [$parent->id]]));
        $this->assertTrue($this->legacy_reopened());
    }

    /**
     * Turning the gate on brings every in-scope course into it: the decision is asked again.
     *
     * @return void
     */
    public function test_enabling_the_gate_reopens_the_legacy_decision(): void {
        set_config('version', consent::REQUIRED_VERSION, 'local_datacurso_heatmap');
        $switch = new setting_consent_switch('local_datacurso_heatmap/consentenabled', 'On', 'desc');
        $this->assertSame('', $switch->write_setting('1'));
        $this->decide_legacy();

        // Saving the page again with the gate still on changes nothing.
        $this->assertSame('', $switch->write_setting('1'));
        $this->assertFalse($this->legacy_reopened());

        $this->assertSame('', $switch->write_setting('0'));
        $this->assertFalse($this->legacy_reopened());
        $this->assertSame('', $switch->write_setting('1'));
        $this->assertTrue($this->legacy_reopened());
    }

    /**
     * The setting shows the scope select and both pickers, hidden while the whole site is chosen.
     *
     * @return void
     */
    public function test_output_html_renders_options_and_pickers(): void {
        $course = $this->getDataGenerator()->create_course(['fullname' => 'Selected course']);

        $html = $this->setting()->output_html(null);
        $this->assertMatchesRegularExpression('/value="site"\s+selected/', $html);
        $this->assertStringContainsString('name="s_local_datacurso_heatmap_consentscope[courseids][]"', $html);
        $this->assertStringContainsString('name="s_local_datacurso_heatmap_consentscope[categoryids][]"', $html);
        $this->assertStringContainsString('data-kind="consentscope" data-closedmode="site"', $html);
        $this->assertMatchesRegularExpression('/data-region="dchm-availability-picker"\s+hidden/', $html);

        $html = $this->setting()->output_html(['scope' => 'selected', 'courseids' => [$course->id], 'categoryids' => []]);
        $this->assertStringContainsString('Selected course', $html);
        $this->assertMatchesRegularExpression('/value="selected"\s+selected/', $html);
    }
}
