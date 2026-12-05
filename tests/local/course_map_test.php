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
 * The report's own course map: format-agnostic tree from modinfo.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\course_map
 */
final class course_map_test extends \advanced_testcase {
    /**
     * Clear per-request statics shared across tests.
     */
    protected function setUp(): void {
        parent::setUp();
        population::reset_cache();
        // Report-snapshots: the snapshot layer's per-request statics (memo, crev memo) survive
        // resetAfterTest() and course ids repeat across tests; clear them like population's.
        report::reset_request_cache();
    }

    /**
     * Skip a format-specific test cleanly when that format plugin is not installed on this site.
     *
     * @param string $format Course format frankenstyle suffix, e.g. 'tiles'.
     * @return void
     */
    private function skip_unless_format_installed(string $format): void {
        if (!array_key_exists($format, \core_plugin_manager::instance()->get_plugins_of_type('format'))) {
            $this->markTestSkipped("format_$format is not installed on this site.");
        }
    }

    /**
     * A course in format_topics renders each section and its activities as flat heat cells.
     */
    public function test_topics_format_flat_sections(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['format' => 'topics', 'numsections' => 2]);
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'section' => 1]);

        $map = course_map::build($course);

        $this->assertSame('sections', $map['mode']);
        $this->assertNull($map['singlecmid']);
        $this->assertGreaterThanOrEqual(3, count($map['sections']));
        $section1 = $map['sections'][1];
        $this->assertSame(1, $section1['num']);
        $this->assertSame([['type' => 'cm', 'cmid' => (int) $page->cmid]], $section1['children']);
        $this->assertArrayHasKey($page->cmid, $map['cms']);
        $this->assertSame('page', $map['cms'][$page->cmid]['modname']);
        $this->assertTrue($map['cms'][$page->cmid]['trackable']);
    }

    /**
     * A course in format_weeks resolves to the same flat-section shape as topics.
     */
    public function test_weeks_format_flat_sections(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['format' => 'weeks', 'numsections' => 1]);
        $url = $this->getDataGenerator()->create_module('url', ['course' => $course->id, 'section' => 1]);

        $map = course_map::build($course);

        $this->assertSame('sections', $map['mode']);
        $this->assertSame([['type' => 'cm', 'cmid' => (int) $url->cmid]], $map['sections'][1]['children']);
    }

    /**
     * format_onetopic's tabbed presentation is a rendering choice; the underlying map is the same flat-section shape
     * — the report's own template decides how to draw tabs.
     */
    public function test_onetopic_format_flat_sections(): void {
        $this->skip_unless_format_installed('onetopic');
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['format' => 'onetopic', 'numsections' => 1]);
        $forum = $this->getDataGenerator()->create_module('forum', ['course' => $course->id, 'section' => 1]);

        $map = course_map::build($course);

        $this->assertSame('sections', $map['mode']);
        $this->assertSame([['type' => 'cm', 'cmid' => (int) $forum->cmid]], $map['sections'][1]['children']);
    }

    /**
     * format_tiles's own tile UI is a rendering choice over the same flat-section map.
     */
    public function test_tiles_format_flat_sections(): void {
        $this->skip_unless_format_installed('tiles');
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['format' => 'tiles', 'numsections' => 1]);
        $book = $this->getDataGenerator()->create_module('book', ['course' => $course->id, 'section' => 1]);

        $map = course_map::build($course);

        $this->assertSame('sections', $map['mode']);
        $this->assertSame([['type' => 'cm', 'cmid' => (int) $book->cmid]], $map['sections'][1]['children']);
    }

    /**
     * A native delegated subsection (mod_subsection) nests under its parent section.
     */
    public function test_native_delegated_subsection_nests(): void {
        $this->resetAfterTest();
        // Moodle 4.5 installs mod_subsection disabled (5.0+ enables it); a disabled module's cms are
        // left out of modinfo, so enable it explicitly to test the nesting itself.
        \core\plugininfo\mod::enable_plugin('subsection', 1);
        $course = $this->getDataGenerator()->create_course(['format' => 'topics', 'numsections' => 2]);
        $subsection = $this->getDataGenerator()->create_module('subsection', (object) [
            'course' => $course->id, 'section' => 1,
        ]);
        $delegated = get_fast_modinfo($course)->get_section_info_by_component('mod_subsection', $subsection->id);
        $nestedpage = $this->getDataGenerator()->create_module(
            'page',
            ['course' => $course->id, 'section' => $delegated->sectionnum]
        );

        $map = course_map::build($course);

        $section1 = $map['sections'][1];
        $this->assertCount(1, $section1['children']);
        $nestednode = $section1['children'][0];
        $this->assertSame('section', $nestednode['type']);
        $this->assertSame([['type' => 'cm', 'cmid' => (int) $nestedpage->cmid]], $nestednode['children']);
        // The subsection module itself never appears as a trackable cm: it has no view page.
        $this->assertArrayNotHasKey($subsection->cmid, $map['cms']);
        $this->assertArrayHasKey($nestedpage->cmid, $map['cms']);
    }

    /**
     * format_singleactivity shows the single-activity view with no section list.
     */
    public function test_singleactivity_format_single_mode(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['format' => 'singleactivity']);
        $forum = $this->getDataGenerator()->create_module('forum', ['course' => $course->id]);

        $map = course_map::build($course);

        $this->assertSame('single', $map['mode']);
        $this->assertSame([], $map['sections']);
        $this->assertSame((int) $forum->cmid, $map['singlecmid']);
        $this->assertArrayHasKey($forum->cmid, $map['cms']);
    }

    /**
     * format_social shows its single-activity-equivalent view without erroring.
     */
    public function test_social_format_single_mode(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['format' => 'social']);

        $map = course_map::build($course);

        $this->assertSame('single', $map['mode']);
        $this->assertSame([], $map['sections']);
    }

    /**
     * A hidden activity (or one gated by access restrictions) is still mapped, clearly marked.
     */
    public function test_hidden_and_restricted_activities_remain_in_map(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['format' => 'topics', 'numsections' => 1]);
        $hidden = $this->getDataGenerator()->create_module(
            'page',
            ['course' => $course->id, 'section' => 1, 'visible' => 0]
        );
        $restricted = $this->getDataGenerator()->create_module('page', [
            'course' => $course->id,
            'section' => 1,
            'availability' => json_encode([
                'op' => '&', 'c' => [['type' => 'date', 'd' => '>=', 't' => time() + DAYSECS]], 'showc' => [true],
            ]),
        ]);

        $map = course_map::build($course);

        $this->assertArrayHasKey($hidden->cmid, $map['cms']);
        $this->assertFalse($map['cms'][$hidden->cmid]['visible']);
        $this->assertArrayHasKey($restricted->cmid, $map['cms']);
        $this->assertTrue($map['cms'][$restricted->cmid]['restricted']);
    }

    /**
     * Activity and section names are plain text: escaping is left to whoever renders them.
     */
    public function test_names_are_plain_text(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['format' => 'topics', 'numsections' => 1]);
        $page = $this->getDataGenerator()->create_module(
            'page',
            ['course' => $course->id, 'section' => 1, 'name' => 'I+D & Calidad']
        );
        $DB->set_field('course_sections', 'name', 'Q&A', ['course' => $course->id, 'section' => 1]);
        rebuild_course_cache($course->id, true);

        $map = course_map::build($course);

        $this->assertSame('I+D & Calidad', $map['cms'][$page->cmid]['name']);
        $this->assertSame('Q&A', $map['sections'][1]['name']);
    }

    /**
     * Each activity carries the name of its section and the link to its own page, for the detail
     * panel's line under the title.
     */
    public function test_activity_carries_its_section_name_and_url(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['format' => 'topics', 'numsections' => 2]);
        $DB->set_field('course_sections', 'name', 'Unit A & B', ['course' => $course->id, 'section' => 2]);
        rebuild_course_cache($course->id, true);
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'section' => 2]);
        $first = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'section' => 1]);

        $map = course_map::build($course);
        $modinfo = get_fast_modinfo($course);

        $this->assertSame('Unit A & B', $map['cms'][$page->cmid]['sectionname']);
        $this->assertSame(
            names::section($course, $modinfo->get_section_info(1)),
            $map['cms'][$first->cmid]['sectionname']
        );
        $this->assertSame(
            (new \moodle_url('/mod/page/view.php', ['id' => $page->cmid]))->out(false),
            $map['cms'][$page->cmid]['url']
        );
    }
}
