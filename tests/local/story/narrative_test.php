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

namespace local_datacurso_heatmap\local\story;

use local_datacurso_heatmap\local\report;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/datacurso_heatmap/tests/fixtures/story_fixtures.php');

/**
 * The sentences of the course story: fixed language strings filled with the story's figures, one
 * list per chapter, with a sentence of their own when there is nothing to tell.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\story\narrative
 */
final class narrative_test extends \advanced_testcase {
    use \local_datacurso_heatmap\story_fixtures;

    /** @var string[] Story chapters that carry figures. */
    private const FIGURE_CHAPTERS = ['summary', 'movement', 'when', 'sections', 'stars', 'nudges'];

    /**
     * The sentences of one chapter as one string.
     *
     * @param array $story Story.
     * @param string $chapter Chapter key.
     * @return string
     */
    private function chapter(array $story, string $chapter): string {
        $chapters = narrative::chapters($story);
        return implode(' | ', $chapters[$chapter]);
    }

    /**
     * A previous period of one day is named by its single date, never "from X to X".
     */
    public function test_a_one_day_previous_period_names_one_date(): void {
        $this->resetAfterTest();
        $story = $this->sample_story();
        $story['previous']['from'] = '2026-11-03';
        $story['previous']['to'] = '2026-11-03';
        $day = narrative::date(make_timestamp(2026, 11, 3));

        $movement = narrative::chapters($story)['movement'][0];

        $this->assertStringContainsString('(' . get_string('story:range:day', 'local_datacurso_heatmap', $day) . ')', $movement);
        $this->assertStringNotContainsString($day . ' to ' . $day, $movement);
    }

    public function test_chapters_come_from_the_general_to_the_detail(): void {
        $chapters = narrative::chapters($this->sample_story());

        $this->assertSame(narrative::CHAPTERS, array_keys($chapters));
        $order = ['cover', 'summary', 'movement', 'when', 'sections', 'stars', 'nudges', 'actions', 'howto'];
        $this->assertSame($order, narrative::CHAPTERS);
        foreach ($chapters as $key => $sentences) {
            $this->assertNotEmpty($sentences, $key);
            $this->assertNotSame('', narrative::title($key), $key);
        }
    }

    public function test_cover_names_the_course_the_period_and_the_group(): void {
        $this->resetAfterTest();
        $story = $this->sample_story();

        $cover = $this->chapter($story, 'cover');

        $this->assertStringContainsString('Pilot course', $cover);
        $this->assertStringContainsString(userdate($story['start'], get_string('strftimedate', 'langconfig')), $cover);
        $this->assertStringContainsString('Group: all students', $cover);
        $story['groupname'] = 'Group A';
        $this->assertStringContainsString('Group: Group A', $this->chapter($story, 'cover'));
    }

    public function test_summary_counts_students_visits_and_time(): void {
        $summary = $this->chapter($this->sample_story(), 'summary');

        $this->assertStringContainsString('13 of 14 students (93%) came into the course at least once.', $summary);
        $this->assertStringContainsString('There were 340 visits to activities.', $summary);
        $this->assertStringContainsString('Students spent ' . report::format_duration(66000) . ' in total', $summary);
        $this->assertStringNotContainsString('hours', str_replace(report::format_duration(66000), '', $summary));
    }

    public function test_summary_uses_the_singular_for_one_student_and_one_visit(): void {
        $story = $this->sample_story();
        $story['population'] = 1;
        $story['movement'] = ['active' => 1, 'views' => 1, 'seconds' => 0];

        $summary = $this->chapter($story, 'summary');

        $this->assertStringContainsString('1 of 1 student (100%) came into the course at least once.', $summary);
        $this->assertStringContainsString('There was 1 visit to an activity.', $summary);
        $this->assertStringContainsString('No active time was measured.', $summary);
    }

    public function test_summary_without_anybody_says_so(): void {
        $story = $this->sample_story();
        $story['movement'] = ['active' => 0, 'views' => 0, 'seconds' => 0];

        $this->assertSame('Nobody came into the course in this period.', $this->chapter($story, 'summary'));
    }

    public function test_movement_compares_with_the_previous_period(): void {
        $story = $this->sample_story();
        $this->assertStringContainsString('25% more visits (340 against 272)', $this->chapter($story, 'movement'));

        $story['previous']['change'] = -40;
        $this->assertStringContainsString('40% fewer visits', $this->chapter($story, 'movement'));

        $story['previous']['change'] = 0;
        $this->assertStringContainsString('the same number of visits', $this->chapter($story, 'movement'));

        $story['previous']['change'] = null;
        $story['previous']['views'] = 0;
        $this->assertStringContainsString('no visits to compare with', $this->chapter($story, 'movement'));
    }

    public function test_when_names_the_busiest_day_or_says_nobody_came(): void {
        $story = $this->sample_story();
        $when = $this->chapter($story, 'when');
        $date = userdate(make_timestamp(2026, 11, 18), get_string('strftimedate', 'langconfig'));
        $this->assertStringContainsString("The busiest day was $date, with 9 active students.", $when);

        $story['trend']['busiest']['count'] = 1;
        $this->assertStringContainsString('with 1 active student.', $this->chapter($story, 'when'));

        $story['trend']['truncated'] = true;
        $this->assertStringContainsString('last 31 days', $this->chapter($story, 'when'));

        $story['trend']['busiest'] = null;
        $this->assertStringContainsString('No student came into the course on any day', $this->chapter($story, 'when'));
    }

    public function test_sections_say_how_far_students_got(): void {
        $sections = $this->chapter($this->sample_story(), 'sections');

        $this->assertStringContainsString('Unit 1: almost everyone came through here (93%).', $sections);
        $this->assertStringContainsString('Unit 3: 5 of 14 students came through here (36%).', $sections);
        $this->assertStringContainsString('Unit 4: no student came here yet.', $sections);
    }

    public function test_stars_carry_the_evidence(): void {
        $stars = $this->chapter($this->sample_story(), 'stars');

        $this->assertStringContainsString('Reading 1: 13 of 14 students opened it (93%)', $stars);
        $this->assertStringContainsString(report::format_duration(360) . ' on average', $stars);
        $this->assertStringContainsString('they read down to 85% of the page', $stars);
        $this->assertSame('Almost everyone', narrative::level_word(6));
    }

    public function test_nudges_carry_the_reason(): void {
        $nudges = $this->chapter($this->sample_story(), 'nudges');

        $this->assertStringContainsString('Quiz: no student opened it yet.', $nudges);
        $this->assertStringContainsString('Forum: 3 of 14 students opened it (21%)', $nudges);
        $this->assertStringContainsString('Very few visits compared with the other activities of the course.', $nudges);
    }

    public function test_actions_follow_the_findings(): void {
        $story = $this->sample_story();
        $actions = narrative::chapters($story)['actions'];
        $this->assertSame([
            get_string('story:suggest:line', 'local_datacurso_heatmap', (object) [
                'name' => 'Forum',
                'reason' => get_string('story:reason:coldactivity', 'local_datacurso_heatmap'),
                'suggest' => get_string('story:suggest:coldactivity', 'local_datacurso_heatmap'),
            ]),
            get_string('story:suggest:shallowread', 'local_datacurso_heatmap'),
        ], $actions, 'each suggestion names the activity its finding is about, with the reason');

        $story['suggestions'] = [];
        $this->assertSame(get_string('story:actions:none', 'local_datacurso_heatmap'), $this->chapter($story, 'actions'));
    }

    public function test_reading_depth_is_told_only_for_reading_activities(): void {
        $quiz = ['type' => 'quiz'] + $this->story_activity(21, 'Unit 1 quiz', 10, 71, 300, 69, 5);
        $page = $this->story_activity(22, 'Reading 2', 10, 71, 300, 69, 5);
        $book = ['type' => 'book'] + $page;
        $file = ['type' => 'resource'] + $page;

        $reading = get_string('story:activity:scroll', 'local_datacurso_heatmap', \local_datacurso_heatmap\local\percent::format(69));
        $this->assertStringNotContainsString($reading, activity_sentences::evidence($quiz, 14));
        $this->assertStringContainsString($reading, activity_sentences::evidence($page, 14));
        $this->assertStringContainsString($reading, activity_sentences::evidence($book, 14));
        $this->assertStringContainsString($reading, activity_sentences::evidence($file, 14));
    }

    public function test_a_course_without_students_says_so_instead_of_zero_figures(): void {
        $story = $this->sample_story();
        $story['emptyreason'] = 'nostudents';

        $chapters = narrative::chapters($story);

        $sentence = get_string('story:empty:nostudents', 'local_datacurso_heatmap');
        foreach (self::FIGURE_CHAPTERS as $key) {
            $this->assertSame([$sentence], $chapters[$key], $key);
        }
        $this->assertNotEmpty($chapters['howto']);
    }

    public function test_a_period_without_activity_says_so_instead_of_a_hundred_percent_drop(): void {
        $story = $this->sample_story();
        $story['emptyreason'] = 'noactivity';

        $chapters = narrative::chapters($story);

        $sentence = get_string('story:empty:noactivity', 'local_datacurso_heatmap');
        foreach (self::FIGURE_CHAPTERS as $key) {
            $this->assertSame([$sentence], $chapters[$key], $key);
        }
        $this->assertSame([get_string('story:actions:none', 'local_datacurso_heatmap')], $chapters['actions']);
    }

    public function test_every_finding_type_has_a_reason_and_a_suggestion(): void {
        $types = ['coldactivity', 'sectiondrop', 'cohortgap', 'shallowread', 'highfrustration', 'materialskipped', 'trend'];
        foreach ($types as $type) {
            $this->assertTrue(get_string_manager()->string_exists('story:reason:' . $type, 'local_datacurso_heatmap'), $type);
            $this->assertTrue(get_string_manager()->string_exists('story:suggest:' . $type, 'local_datacurso_heatmap'), $type);
        }
    }

    public function test_howto_explains_the_figures_and_the_privacy_rule(): void {
        $story = $this->sample_story();
        $story['privacynote'] = '2 students are left out by their privacy choice.';

        $howto = $this->chapter($story, 'howto');

        $this->assertStringContainsString('fewer than 5 students', $howto);
        $this->assertStringContainsString('participation', $howto);
        $this->assertStringContainsString('2 students are left out by their privacy choice.', $howto);
    }

    public function test_a_suppressed_story_gives_no_figure_in_any_chapter(): void {
        $story = $this->sample_story();
        $story['suppressed'] = true;
        $story['population'] = 3;
        $story['movement'] = ['active' => null, 'views' => null, 'seconds' => null];
        $story['previous'] = null;
        $story['trend'] = ['days' => [], 'truncated' => false, 'busiest' => null];
        $story['sections'] = [];
        $story['activities'] = [];
        $story['stars'] = [];
        $story['nudges'] = [];
        $story['suggestions'] = [];

        $chapters = narrative::chapters($story);

        $hidden = get_string('story:suppressed', 'local_datacurso_heatmap', 5);
        foreach (['summary', 'movement', 'when', 'sections', 'stars', 'nudges'] as $key) {
            $this->assertSame([$hidden], $chapters[$key], $key);
        }
        $this->assertStringNotContainsString('340', implode(' ', array_merge(...array_values($chapters))));
    }

    public function test_empty_lists_have_their_own_sentence(): void {
        $story = $this->sample_story();
        $story['sections'] = [];
        $story['stars'] = [];
        $story['nudges'] = [];

        $this->assertSame(get_string('story:sections:nodata', 'local_datacurso_heatmap'), $this->chapter($story, 'sections'));
        $stars = $this->chapter($story, 'stars');
        $this->assertStringContainsString(get_string('story:stars:nodata', 'local_datacurso_heatmap'), $stars);
        $nudges = $this->chapter($story, 'nudges');
        $this->assertStringContainsString(get_string('story:nudges:nodata', 'local_datacurso_heatmap'), $nudges);
    }

    public function test_spanish_counts_students_never_hours(): void {
        global $CFG;
        $string = [];
        include($CFG->dirroot . '/local/datacurso_heatmap/lang/es/local_datacurso_heatmap.php');
        $strings = $string;

        foreach (['story:summary:active', 'story:sections:some', 'story:activity:reach', 'story:when:busiest'] as $key) {
            $this->assertStringContainsString('estudiantes', $strings[$key], $key);
            $this->assertStringNotContainsString('horas', $strings[$key], $key);
        }
    }
}
