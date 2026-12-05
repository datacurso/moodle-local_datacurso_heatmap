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

use local_datacurso_heatmap\local\config;
use local_datacurso_heatmap\local\consent;
use local_datacurso_heatmap\local\consent_scope_sync;
use local_datacurso_heatmap\local\course_revision;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/consent_fixtures.php');

/**
 * The consent scope follows courses and categories that move or disappear without anyone saving
 * the scope card.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\observer
 * @covers \local_datacurso_heatmap\local\consent_scope_sync
 */
final class observer_consent_scope_test extends \advanced_testcase {
    use consent_fixtures;

    /**
     * Course functions (move_courses(), update_course(), delete_course()).
     */
    public static function setUpBeforeClass(): void {
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');
        parent::setUpBeforeClass();
    }

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        consent::reset_cache();
    }

    protected function tearDown(): void {
        consent::reset_cache();
        parent::tearDown();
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
        return config::consent_legacy() === 'pending' && config::consent_legacy_done() === 0;
    }

    /**
     * Give a course prepared views to invalidate: one snapshot row and a revision row.
     *
     * @param int $courseid Course id.
     * @return void
     */
    private function prepare_views(int $courseid): void {
        global $DB;
        course_revision::bump([$courseid]);
        $DB->insert_record('local_datacurso_heatmap_snap', (object) [
            'courseid' => $courseid, 'groupid' => 0, 'viewkey' => 'matrix:last30', 'variant' => 'UTC',
            'windowstart' => 0, 'windowend' => 1, 'datarev' => 1, 'cacherev' => 0,
            'settingshash' => str_repeat('a', 40),
            'payload' => '{}', 'builtat' => time(),
        ]);
    }

    /**
     * Whether a course's prepared views were invalidated since {@see self::prepare_views()}.
     *
     * @param int $courseid Course id.
     * @return bool
     */
    private function views_invalidated(int $courseid): bool {
        global $DB;
        return !$DB->record_exists('local_datacurso_heatmap_snap', ['courseid' => $courseid])
            && (int) $DB->get_field('local_datacurso_heatmap_crev', 'datarev', ['courseid' => $courseid]) > 1;
    }

    /**
     * A course moved into a selected category comes under the gate: its existing data is
     * reviewed again and its prepared views are rebuilt.
     *
     * @return void
     */
    public function test_course_moved_into_selected_category_reopens_and_invalidates(): void {
        $selected = $this->getDataGenerator()->create_category();
        $other = $this->getDataGenerator()->create_category();
        $course = $this->getDataGenerator()->create_course(['category' => $other->id]);
        $this->enable_consent('required', 0);
        $this->set_consent_scope('selected', [], [(int) $selected->id]);
        $this->decide_legacy();
        $this->prepare_views((int) $course->id);

        move_courses([$course->id], $selected->id);

        $this->assertTrue($this->legacy_reopened());
        $this->assertTrue($this->views_invalidated((int) $course->id));
    }

    /**
     * The course edit form path (update_course()) is followed too.
     *
     * @return void
     */
    public function test_course_edited_into_selected_category_reopens(): void {
        $selected = $this->getDataGenerator()->create_category();
        $other = $this->getDataGenerator()->create_category();
        $course = $this->getDataGenerator()->create_course(['category' => $other->id]);
        $this->enable_consent('required', 0);
        $this->set_consent_scope('selected', [], [(int) $selected->id]);
        $this->decide_legacy();

        update_course((object) ['id' => $course->id, 'category' => $selected->id]);

        $this->assertTrue($this->legacy_reopened());
    }

    /**
     * A course moved out of the selection is tracked without asking from now on: its views count
     * other students, so they are rebuilt, but nothing new comes under the gate.
     *
     * @return void
     */
    public function test_course_moved_out_of_selection_invalidates_without_reopening(): void {
        $selected = $this->getDataGenerator()->create_category();
        $other = $this->getDataGenerator()->create_category();
        $course = $this->getDataGenerator()->create_course(['category' => $selected->id]);
        $this->enable_consent('required', 0);
        $this->set_consent_scope('selected', [], [(int) $selected->id]);
        $this->decide_legacy();
        $this->prepare_views((int) $course->id);

        move_courses([$course->id], $other->id);

        $this->assertFalse($this->legacy_reopened());
        $this->assertTrue($this->views_invalidated((int) $course->id));
    }

    /**
     * A move between two categories outside the selection never reopens the decision.
     *
     * @return void
     */
    public function test_course_moved_between_unselected_categories_does_not_reopen(): void {
        $selected = $this->getDataGenerator()->create_category();
        $first = $this->getDataGenerator()->create_category();
        $second = $this->getDataGenerator()->create_category();
        $course = $this->getDataGenerator()->create_course(['category' => $first->id]);
        $this->enable_consent('required', 0);
        $this->set_consent_scope('selected', [], [(int) $selected->id]);
        $this->decide_legacy();

        move_courses([$course->id], $second->id);

        $this->assertFalse($this->legacy_reopened());
        $this->assertFalse(consent::applies_to((int) $course->id));
    }

    /**
     * A course selected by itself was already under the gate wherever it sits: moving it does
     * not reopen the decision.
     *
     * @return void
     */
    public function test_directly_selected_course_moved_does_not_reopen(): void {
        $selected = $this->getDataGenerator()->create_category();
        $other = $this->getDataGenerator()->create_category();
        $course = $this->getDataGenerator()->create_course(['category' => $other->id]);
        $this->enable_consent('required', 0);
        $this->set_consent_scope('selected', [(int) $course->id], [(int) $selected->id]);
        $this->decide_legacy();

        move_courses([$course->id], $selected->id);

        $this->assertFalse($this->legacy_reopened());
    }

    /**
     * With the whole-site scope (or the gate off) a move changes nothing.
     *
     * @return void
     */
    public function test_course_moved_with_site_scope_or_gate_off_changes_nothing(): void {
        $first = $this->getDataGenerator()->create_category();
        $second = $this->getDataGenerator()->create_category();
        $course = $this->getDataGenerator()->create_course(['category' => $first->id]);
        $this->enable_consent('required', 0);
        $this->set_consent_scope('site');
        $this->decide_legacy();
        $this->prepare_views((int) $course->id);

        move_courses([$course->id], $second->id);
        $this->assertFalse($this->legacy_reopened());
        $this->assertFalse($this->views_invalidated((int) $course->id));

        set_config('consentenabled', 0, 'local_datacurso_heatmap');
        $this->set_consent_scope('selected', [], [(int) $first->id]);
        move_courses([$course->id], $first->id);
        $this->assertFalse($this->legacy_reopened());
        $this->assertFalse($this->views_invalidated((int) $course->id));
    }

    /**
     * The per-request category memo follows a move made in the same process (cron).
     *
     * @return void
     */
    public function test_category_memo_follows_a_move_in_the_same_process(): void {
        $selected = $this->getDataGenerator()->create_category();
        $other = $this->getDataGenerator()->create_category();
        $course = $this->getDataGenerator()->create_course(['category' => $other->id]);
        $this->enable_consent('required', 0);
        $this->set_consent_scope('selected', [], [(int) $selected->id]);
        $this->assertFalse(consent::applies_to((int) $course->id));

        move_courses([$course->id], $selected->id);

        $this->assertTrue(consent::applies_to((int) $course->id));
    }

    /**
     * Deleting one of two selected categories drops its id and keeps the selection.
     *
     * @return void
     */
    public function test_deleting_one_selected_category_keeps_the_selection(): void {
        $first = $this->getDataGenerator()->create_category();
        $second = $this->getDataGenerator()->create_category();
        $this->enable_consent('required', 0);
        $this->set_consent_scope('selected', [], [(int) $first->id, (int) $second->id]);
        $this->decide_legacy();

        \core_course_category::get($first->id)->delete_full(false);

        $this->assertSame([(int) $second->id], config::consent_category_ids());
        $this->assertSame('selected', get_config('local_datacurso_heatmap', 'consentscope'));
        $this->assertFalse($this->legacy_reopened());
    }

    /**
     * Deleting the only selected category returns the gate to the whole site and reopens the
     * existing-data decision, since every course now comes under it.
     *
     * @return void
     */
    public function test_deleting_the_only_selected_category_returns_to_site(): void {
        $only = $this->getDataGenerator()->create_category();
        $this->enable_consent('required', 0);
        $this->set_consent_scope('selected', [], [(int) $only->id]);
        $this->decide_legacy();

        \core_course_category::get($only->id)->delete_full(false);

        $this->assertSame([], config::consent_category_ids());
        $this->assertSame('site', get_config('local_datacurso_heatmap', 'consentscope'));
        $this->assertTrue($this->legacy_reopened());
    }

    /**
     * Deleting a selected course drops its id; deleting the last one returns to the whole site.
     *
     * @return void
     */
    public function test_deleting_selected_courses_drops_their_ids(): void {
        $first = $this->getDataGenerator()->create_course();
        $second = $this->getDataGenerator()->create_course();
        $this->enable_consent('required', 0);
        $this->set_consent_scope('selected', [(int) $first->id, (int) $second->id]);
        $this->decide_legacy();

        delete_course($first, false);
        $this->assertSame([(int) $second->id], config::consent_course_ids());
        $this->assertSame('selected', get_config('local_datacurso_heatmap', 'consentscope'));
        $this->assertFalse($this->legacy_reopened());

        delete_course($second, false);
        $this->assertSame([], config::consent_course_ids());
        $this->assertSame('site', get_config('local_datacurso_heatmap', 'consentscope'));
        $this->assertTrue($this->legacy_reopened());
    }

    /**
     * Limit the gate to some categories the way the scope card does, recording which categories
     * the selection covers.
     *
     * @param int[] $categoryids Selected category ids.
     * @return void
     */
    private function select_categories(array $categoryids): void {
        $this->set_consent_scope('selected', [], $categoryids);
        consent_scope_sync::sync_coverage();
    }

    /**
     * A category moved under a selected one brings its courses under the gate: their existing
     * data is reviewed again and their prepared views are rebuilt, subcategories included.
     *
     * @return void
     */
    public function test_category_moved_under_selected_reopens_and_invalidates(): void {
        $selected = $this->getDataGenerator()->create_category();
        $moved = $this->getDataGenerator()->create_category();
        $child = $this->getDataGenerator()->create_category(['parent' => $moved->id]);
        $course = $this->getDataGenerator()->create_course(['category' => $moved->id]);
        $nested = $this->getDataGenerator()->create_course(['category' => $child->id]);
        $this->enable_consent('required', 0);
        $this->select_categories([(int) $selected->id]);
        $this->decide_legacy();
        $this->prepare_views((int) $course->id);
        $this->prepare_views((int) $nested->id);

        \core_course_category::get($moved->id)->change_parent($selected->id);

        $this->assertTrue($this->legacy_reopened());
        $this->assertTrue($this->views_invalidated((int) $course->id));
        $this->assertTrue($this->views_invalidated((int) $nested->id));
        $this->assertTrue(consent::applies_to((int) $nested->id));
    }

    /**
     * A category moved out of a selected one leaves the gate: views rebuilt, no reopen.
     *
     * @return void
     */
    public function test_category_moved_out_of_selected_invalidates_without_reopening(): void {
        $selected = $this->getDataGenerator()->create_category();
        $moved = $this->getDataGenerator()->create_category(['parent' => $selected->id]);
        $course = $this->getDataGenerator()->create_course(['category' => $moved->id]);
        $this->enable_consent('required', 0);
        $this->select_categories([(int) $selected->id]);
        $this->decide_legacy();
        $this->prepare_views((int) $course->id);

        \core_course_category::get($moved->id)->change_parent(0);

        $this->assertFalse($this->legacy_reopened());
        $this->assertTrue($this->views_invalidated((int) $course->id));
        $this->assertFalse(consent::applies_to((int) $course->id));
    }

    /**
     * Renaming a category, inside or outside the selection, changes nothing.
     *
     * @return void
     */
    public function test_category_renamed_changes_nothing(): void {
        $selected = $this->getDataGenerator()->create_category();
        $inside = $this->getDataGenerator()->create_category(['parent' => $selected->id]);
        $outside = $this->getDataGenerator()->create_category();
        $incourse = $this->getDataGenerator()->create_course(['category' => $inside->id]);
        $outcourse = $this->getDataGenerator()->create_course(['category' => $outside->id]);
        $this->enable_consent('required', 0);
        $this->select_categories([(int) $selected->id]);
        $this->decide_legacy();
        $this->prepare_views((int) $incourse->id);
        $this->prepare_views((int) $outcourse->id);

        \core_course_category::get($inside->id)->update(['name' => 'Renamed inside']);
        \core_course_category::get($outside->id)->update(['name' => 'Renamed outside']);

        $this->assertFalse($this->legacy_reopened());
        $this->assertFalse($this->views_invalidated((int) $incourse->id));
        $this->assertFalse($this->views_invalidated((int) $outcourse->id));
    }

    /**
     * Saving the scope card records the coverage, so a later rename inside it changes nothing;
     * a category created inside the selection is recorded too.
     *
     * @return void
     */
    public function test_scope_card_and_new_categories_record_the_coverage(): void {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        $selected = $this->getDataGenerator()->create_category();
        $this->enable_consent('required', 0);
        $setting = new \local_datacurso_heatmap\admin\setting_consent_scope('local_datacurso_heatmap/consentscope', 'x', 'y');
        $this->assertSame('', $setting->write_setting(['scope' => 'selected', 'categoryids' => [(string) $selected->id]]));
        $this->decide_legacy();
        $created = $this->getDataGenerator()->create_category(['parent' => $selected->id]);
        $course = $this->getDataGenerator()->create_course(['category' => $created->id]);
        $this->prepare_views((int) $course->id);

        \core_course_category::get($selected->id)->update(['name' => 'Renamed selected']);
        \core_course_category::get($created->id)->update(['name' => 'Renamed created']);

        $this->assertFalse($this->legacy_reopened());
        $this->assertFalse($this->views_invalidated((int) $course->id));
    }

    /**
     * With the whole-site scope, a category move changes nothing.
     *
     * @return void
     */
    public function test_category_moved_with_site_scope_changes_nothing(): void {
        $target = $this->getDataGenerator()->create_category();
        $moved = $this->getDataGenerator()->create_category();
        $course = $this->getDataGenerator()->create_course(['category' => $moved->id]);
        $this->enable_consent('required', 0);
        $this->set_consent_scope('site');
        consent_scope_sync::sync_coverage();
        $this->decide_legacy();
        $this->prepare_views((int) $course->id);

        \core_course_category::get($moved->id)->change_parent($target->id);

        $this->assertFalse($this->legacy_reopened());
        $this->assertFalse($this->views_invalidated((int) $course->id));
    }
}
