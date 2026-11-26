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

use local_datacurso_heatmap\local\export\story_figure;
use local_datacurso_heatmap\local\percent;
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
    private const FIGURE_CHAPTERS = ['summary', 'movement', 'when', 'sections', 'stars', 'nudges', 'closing'];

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
        $order = ['cover', 'summary', 'movement', 'when', 'sections', 'stars', 'nudges', 'actions', 'closing', 'howto'];
        $this->assertSame($order, narrative::CHAPTERS);
        foreach ($chapters as $key => $sentences) {
            $this->assertNotEmpty($sentences, $key);
            $this->assertNotSame('', narrative::title($key), $key);
        }
    }

    public function test_every_chapter_after_the_summary_opens_with_its_bridge(): void {
        $bridges = [];
        foreach (['movement', 'when', 'sections', 'stars', 'nudges', 'actions', 'closing'] as $key) {
            $bridge = narrative::bridge($key);
            $this->assertSame(get_string('story:bridge:' . $key, 'local_datacurso_heatmap'), $bridge, $key);
            $bridges[] = $bridge;
        }
        $this->assertCount(7, array_unique($bridges));
        foreach (['cover', 'summary', 'howto'] as $key) {
            $this->assertSame('', narrative::bridge($key), $key);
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

    public function test_summary_interprets_the_figures_instead_of_repeating_them(): void {
        $summary = $this->chapter($this->sample_story(), 'summary');

        $this->assertStringNotContainsString('There were 340 visits', $summary, 'the boxes already show the visits');
        $this->assertStringNotContainsString('13 of 14 students', $summary, 'the boxes already show the students');
        $this->assertStringContainsString(get_string(
            'story:summary:verdict:good',
            'local_datacurso_heatmap',
            percent::format(93)
        ), $summary);
        // 340 visits by 13 students: about 26 each; 66000 seconds: about 5077 each.
        $this->assertStringContainsString(get_string('story:summary:pervisit', 'local_datacurso_heatmap', 26), $summary);
        $this->assertStringContainsString(get_string(
            'story:summary:perstudent',
            'local_datacurso_heatmap',
            report::format_duration(5077)
        ), $summary);
    }

    public function test_summary_reads_participation_as_good_fair_or_low(): void {
        $story = $this->sample_story();
        $story['movement']['active'] = 10;
        $this->assertStringContainsString(get_string(
            'story:summary:verdict:neutral',
            'local_datacurso_heatmap',
            percent::format(71)
        ), $this->chapter($story, 'summary'));

        $story['movement']['active'] = 5;
        $this->assertStringContainsString(get_string(
            'story:summary:verdict:worry',
            'local_datacurso_heatmap',
            percent::format(36)
        ), $this->chapter($story, 'summary'));
    }

    public function test_summary_uses_the_singular_for_one_visit(): void {
        $story = $this->sample_story();
        $story['population'] = 1;
        $story['movement'] = ['active' => 1, 'views' => 1, 'seconds' => 0];

        $summary = $this->chapter($story, 'summary');

        $this->assertStringContainsString(get_string(
            'story:summary:verdict:good',
            'local_datacurso_heatmap',
            percent::format(100)
        ), $summary);
        $this->assertStringContainsString(get_string('story:summary:pervisitone', 'local_datacurso_heatmap'), $summary);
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

        $average = get_string('story:when:average', 'local_datacurso_heatmap', 9);
        $this->assertStringContainsString($average, $this->chapter($story, 'when'));

        $story['trend']['busiest'] = null;
        $this->assertStringContainsString('No student came into the course on any day', $this->chapter($story, 'when'));
    }

    public function test_the_chart_window_names_its_dates_and_the_length_of_the_period(): void {
        $this->resetAfterTest();
        $story = $this->sample_story();
        $story['days'] = 163;
        $story['trend']['truncated'] = true;
        $story['trend']['days'] = [];
        foreach (range(0, 30) as $offset) {
            $story['trend']['days'][] = ['date' => date('Y-m-d', mktime(12, 0, 0, 10, 27 + $offset, 2026)), 'count' => 3];
        }
        $story['trend']['windowfrom'] = '2026-10-27';
        $story['trend']['windowto'] = '2026-11-26';

        $when = $this->chapter($story, 'when');

        $this->assertStringContainsString(get_string('story:when:window', 'local_datacurso_heatmap', (object) [
            'from' => narrative::date(make_timestamp(2026, 10, 27)),
            'to' => narrative::date(make_timestamp(2026, 11, 26)),
            'days' => 31,
            'length' => get_string('story:when:length:months', 'local_datacurso_heatmap', 5),
        ]), $when);
        $this->assertStringNotContainsString(
            get_string('story:when:length:months', 'local_datacurso_heatmap', 5),
            $this->chapter($this->sample_story(), 'when'),
            'a period that fits the chart names no window'
        );
    }

    public function test_a_quiet_end_of_the_chart_is_explained(): void {
        $this->resetAfterTest();
        $story = $this->sample_story();
        $story['trend']['quiet'] = ['start' => 23, 'from' => '2026-11-19', 'days' => 8];

        $when = $this->chapter($story, 'when');

        $this->assertStringContainsString(get_string('story:when:quiettail', 'local_datacurso_heatmap', (object) [
            'date' => narrative::date(make_timestamp(2026, 11, 19)),
            'days' => 8,
        ]), $when);
    }

    public function test_the_sections_path_tells_the_drop_from_the_first_to_the_last(): void {
        $story = $this->sample_story();
        $story['sections'] = [
            ['name' => 'Section 1', 'reachcount' => 38, 'reachpct' => 95, 'level' => 6],
            ['name' => 'Section 2', 'reachcount' => 30, 'reachpct' => 75, 'level' => 5],
            ['name' => 'Section 3', 'reachcount' => 24, 'reachpct' => 60, 'level' => 5],
        ];

        $sections = narrative::chapters($story)['sections'];

        $a = (object) ['first' => 'Section 1', 'firstpct' => percent::format(95), 'last' => 'Section 3',
            'lastpct' => percent::format(60)];
        $this->assertSame(get_string('story:sections:trend:drop', 'local_datacurso_heatmap', $a), $sections[0]);

        $story['sections'][2]['reachpct'] = 90;
        $a->lastpct = percent::format(90);
        $this->assertSame(
            get_string('story:sections:trend:steady', 'local_datacurso_heatmap', $a),
            narrative::chapters($story)['sections'][0]
        );

        $story['sections'] = [$story['sections'][0]];
        $this->assertStringNotContainsString(
            get_string('story:sections:trend:steady', 'local_datacurso_heatmap', $a),
            $this->chapter($story, 'sections'),
            'one section has no path to tell'
        );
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
            get_string('story:actions:intro', 'local_datacurso_heatmap'),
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

    public function test_an_action_about_an_activity_not_told_before_says_where_it_is(): void {
        $story = $this->sample_story();
        $story['activities'][] = ['type' => 'book'] + $this->story_activity(14, 'Unit 1 handbook', 10, 71, 300, 69, 5);
        $story['suggestions'] = [['type' => 'cohortgap', 'name' => 'Unit 1 handbook', 'cmid' => 14, 'modname' => 'book',
            'section' => 'Section 2']];

        $actions = $this->chapter($story, 'actions');
        $cards = narrative::action_cards($story);

        $where = ['name' => 'Unit 1 handbook', 'section' => 'Section 2', 'pct' => percent::format(71),
            'level' => narrative::level_word(5)];
        $this->assertStringContainsString(get_string('story:actions:where', 'local_datacurso_heatmap', (object) $where), $actions);
        $this->assertSame('book', $cards[0]['type']);
        $this->assertSame('Unit 1 handbook', $cards[0]['name']);
        $this->assertStringContainsString(
            get_string('story:actions:wherecard', 'local_datacurso_heatmap', (object) $where),
            $cards[0]['why']
        );
        $this->assertStringContainsString(get_string('story:reason:cohortgap', 'local_datacurso_heatmap'), $cards[0]['why']);
        $this->assertSame(get_string('story:suggest:cohortgap', 'local_datacurso_heatmap'), $cards[0]['todo']);
    }

    public function test_action_cards_of_activities_told_before_carry_their_icon_reason_and_suggestion(): void {
        $cards = narrative::action_cards($this->sample_story());

        $this->assertSame([
            ['type' => 'page', 'name' => 'Forum', 'why' => get_string('story:reason:coldactivity', 'local_datacurso_heatmap'),
                'todo' => get_string('story:suggest:coldactivity', 'local_datacurso_heatmap')],
            ['type' => '', 'name' => '', 'why' => '', 'todo' => get_string('story:suggest:shallowread', 'local_datacurso_heatmap')],
        ], $cards);
    }

    public function test_the_closing_tells_the_good_the_worry_and_the_first_step(): void {
        $story = $this->sample_story();

        $closing = narrative::closing($story);

        $this->assertCount(3, $closing);
        $this->assertSame(get_string('story:closing:heading:good', 'local_datacurso_heatmap'), $closing[0]->value);
        $this->assertSame(story_figure::GOOD, $closing[0]->tone);
        $this->assertSame(get_string('story:closing:good', 'local_datacurso_heatmap', (object) ['name' => 'Reading 1',
            'pct' => percent::format(93)]), $closing[0]->caption);
        // Unit 1 (93%) to Unit 3 (36%) is the largest fall between two sections in a row.
        $this->assertSame(story_figure::WORRY, $closing[1]->tone);
        $this->assertSame(get_string('story:closing:worry', 'local_datacurso_heatmap', (object) ['section' => 'Unit 3',
            'pct' => percent::format(36), 'previous' => percent::format(93)]), $closing[1]->caption);
        $this->assertSame(get_string('story:closing:step', 'local_datacurso_heatmap', (object) ['name' => 'Forum',
            'suggest' => get_string('story:suggest:coldactivity', 'local_datacurso_heatmap')]), $closing[2]->caption);
        $this->assertSame(get_string('story:closing:heading:step', 'local_datacurso_heatmap'), $closing[2]->value);
    }

    public function test_the_closing_has_its_fallbacks(): void {
        $story = $this->sample_story();
        $story['stars'] = [];
        $story['movement']['active'] = 10;
        $story['sections'] = [$story['sections'][0]];
        $story['suggestions'] = [];

        $closing = narrative::closing($story);
        $this->assertSame(get_string('story:closing:good:none', 'local_datacurso_heatmap'), $closing[0]->caption);
        $this->assertSame(
            get_string('story:closing:worry:unopened', 'local_datacurso_heatmap', 'Quiz'),
            $closing[1]->caption,
            'without a section drop, the first nudge'
        );
        $this->assertSame(get_string('story:closing:step:none', 'local_datacurso_heatmap'), $closing[2]->caption);

        $story['movement']['active'] = 13;
        $story['nudges'] = [];
        $closing = narrative::closing($story);
        $this->assertSame(
            get_string('story:closing:good:participation', 'local_datacurso_heatmap', percent::format(93)),
            $closing[0]->caption
        );
        $this->assertSame(get_string('story:closing:worry:none', 'local_datacurso_heatmap'), $closing[1]->caption);
        $this->assertSame(get_string('story:chapter:closing', 'local_datacurso_heatmap'), narrative::title('closing'));
    }

    public function test_reading_depth_is_told_only_for_reading_activities(): void {
        $quiz = ['type' => 'quiz'] + $this->story_activity(21, 'Unit 1 quiz', 10, 71, 300, 69, 5);
        $page = $this->story_activity(22, 'Reading 2', 10, 71, 300, 69, 5);
        $book = ['type' => 'book'] + $page;
        $file = ['type' => 'resource'] + $page;

        $percent = \local_datacurso_heatmap\local\percent::format(69);
        $reading = get_string('story:activity:scroll', 'local_datacurso_heatmap', $percent);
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
        foreach (self::FIGURE_CHAPTERS as $key) {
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

        foreach (['story:when:average', 'story:sections:some', 'story:activity:reach', 'story:when:busiest'] as $key) {
            $this->assertStringContainsString('estudiantes', $strings[$key], $key);
            $this->assertStringNotContainsString('horas', $strings[$key], $key);
        }
    }
}
