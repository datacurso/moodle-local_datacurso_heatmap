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

use local_datacurso_heatmap\local\export\theme_palette;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/datacurso_heatmap/tests/fixtures/story_fixtures.php');

/**
 * The course story as a PDF: every chapter's sentences, the level words next to the heat colours,
 * the accents in the theme colour and the activity icons.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\story\pdf_writer
 * @covers \local_datacurso_heatmap\local\story\pdf_visuals
 * @covers \local_datacurso_heatmap\local\story\pdf_cards
 * @covers \local_datacurso_heatmap\local\story\pdf_icon
 */
final class pdf_writer_test extends \advanced_testcase {
    use \local_datacurso_heatmap\story_fixtures;

    /**
     * Write a story and return the PDF bytes.
     *
     * @param array $story Story.
     * @param theme_palette|null $palette Palette.
     * @return string
     */
    private function write(array $story, ?theme_palette $palette = null): string {
        $palette ??= new theme_palette('#980000', 'brandcolor');
        $path = make_request_directory() . '/story.pdf';
        pdf_writer::write($story, narrative::chapters($story), $path, $palette);
        return (string) file_get_contents($path);
    }

    /**
     * How a text appears in the uncompressed PDF: the Unicode font draws UTF-16BE code units.
     *
     * @param string $text Plain text.
     * @return string
     */
    private function pdf_text(string $text): string {
        return \core_text::convert($text, 'utf-8', 'utf-16be');
    }

    /**
     * The PDF fill colour operator for an RGB colour.
     *
     * @param int[] $rgb Colour.
     * @return string
     */
    private function rg(array $rgb): string {
        return sprintf('%.6F %.6F %.6F rg', $rgb[0] / 255, $rgb[1] / 255, $rgb[2] / 255);
    }

    public function test_the_pdf_tells_every_chapter_in_order(): void {
        $this->resetAfterTest();
        $story = $this->sample_story();

        $bytes = $this->write($story);

        $this->assertStringStartsWith('%PDF', $bytes);
        $positions = [];
        foreach (narrative::CHAPTERS as $key) {
            $position = strpos($bytes, $this->pdf_text(narrative::title($key)));
            $this->assertNotFalse($position, $key);
            $positions[] = $position;
        }
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions, 'chapters go from the general to the detail');
        // Long sentences wrap across lines, so a short sentence and the start of a long one are checked.
        $chapters = narrative::chapters($story);
        $this->assertStringContainsString($this->pdf_text($chapters['summary'][1]), $bytes);
        $this->assertStringContainsString($this->pdf_text('Compared with the previous period'), $bytes);
        $this->assertStringContainsString($this->pdf_text('Pilot course'), $bytes);
    }

    public function test_activity_cards_carry_their_evidence_reason_and_level_word(): void {
        $this->resetAfterTest();
        $story = $this->sample_story();

        $bytes = $this->write($story);

        $this->assertStringContainsString($this->pdf_text('Reading 1'), $bytes);
        $this->assertStringContainsString($this->pdf_text('13 of 14 students opened it'), $bytes);
        $this->assertStringContainsString($this->pdf_text(activity_sentences::reason($story['nudges'][1])), $bytes);
        foreach (range(1, 6) as $level) {
            $this->assertStringContainsString($this->pdf_text(narrative::level_word($level)), $bytes, "level $level");
        }
    }

    public function test_accents_use_the_theme_colour_and_reach_keeps_the_heat_scale(): void {
        $this->resetAfterTest();

        $bytes = $this->write($this->sample_story());

        $this->assertStringContainsString('0.596078 0.000000 0.000000 rg', $bytes, 'theme colour');
        $this->assertStringContainsString($this->rg([0xc9, 0x4b, 0x0d]), $bytes, 'heat level 6 keeps its colour');
        $this->assertStringNotContainsString('0.058824 0.423529 0.749020 rg', $bytes, 'no default blue with a theme colour');
    }

    public function test_a_core_activity_gets_its_svg_icon_and_an_unknown_type_its_initial(): void {
        $this->resetAfterTest();
        $palette = new theme_palette('#980000', 'brandcolor');
        $this->assertNotNull(pdf_icon::svg('page', $palette));
        $this->assertStringContainsString('#ffffff', pdf_icon::svg('page', $palette));
        $this->assertNull(pdf_icon::svg('notamodule', $palette));
        $this->assertNull(pdf_icon::svg('../../config', $palette));
        $story = $this->sample_story();
        $story['stars'][0]['type'] = 'notamodule';

        $bytes = $this->write($story, $palette);

        $this->assertStringContainsString($this->pdf_text('N'), $bytes);
        $this->assertStringContainsString('%PDF', $bytes);
    }

    public function test_every_core_module_icon_can_be_drawn(): void {
        global $CFG;
        $this->resetAfterTest();
        $palette = new theme_palette('#0f6cbf', 'default');
        $story = $this->sample_story();
        $stars = [];
        foreach (glob($CFG->dirroot . '/mod/*/pix/monologo.svg') as $file) {
            $stars[] = ['type' => basename(dirname($file, 2))] + $story['stars'][0];
        }
        $story['stars'] = $stars;

        $bytes = $this->write($story, $palette);

        $this->assertStringStartsWith('%PDF', $bytes);
    }

    public function test_a_suppressed_story_writes_the_privacy_sentence_and_no_card(): void {
        $this->resetAfterTest();
        $story = $this->sample_story();
        $story['suppressed'] = true;
        $story['movement'] = ['active' => null, 'views' => null, 'seconds' => null];
        $story['previous'] = null;
        $story['trend'] = ['days' => [], 'truncated' => false, 'busiest' => null];
        $story['sections'] = [];
        $story['activities'] = [];
        $story['stars'] = [];
        $story['nudges'] = [];
        $story['suggestions'] = [];

        $bytes = $this->write($story);

        $this->assertStringContainsString($this->pdf_text(get_string('story:suppressed', 'local_datacurso_heatmap', 5)), $bytes);
        $this->assertStringNotContainsString($this->pdf_text('Reading 1'), $bytes);
    }

    public function test_a_story_without_movement_still_has_every_chapter(): void {
        $this->resetAfterTest();
        $story = $this->sample_story();
        $story['movement'] = ['active' => 0, 'views' => 0, 'seconds' => 0];
        $story['previous']['views'] = 0;
        $story['previous']['change'] = null;
        $story['trend'] = ['days' => [], 'truncated' => false, 'busiest' => null];
        $story['stars'] = [];
        $story['suggestions'] = [];

        $bytes = $this->write($story);

        $this->assertStringContainsString($this->pdf_text(get_string('story:summary:nodata', 'local_datacurso_heatmap')), $bytes);
        $this->assertStringContainsString($this->pdf_text(get_string('story:when:nodata', 'local_datacurso_heatmap')), $bytes);
    }

    public function test_a_long_course_breaks_cards_and_sections_across_pages(): void {
        $this->resetAfterTest();
        $story = $this->sample_story();
        $story['sections'] = array_fill(0, 40, $story['sections'][1]);
        $days = [];
        foreach (range(1, 31) as $day) {
            $days[] = ['date' => sprintf('2026-10-%02d', $day), 'count' => $day % 7];
        }
        $story['trend']['days'] = $days;

        $bytes = $this->write($story);

        $this->assertGreaterThanOrEqual(3, preg_match_all('/\/Type \/Page\b/', $bytes));
    }

    public function test_the_daily_chart_names_the_month_on_its_first_day_and_when_it_changes(): void {
        $story = $this->sample_story();
        $story['trend']['days'] = [
            ['date' => '2026-10-30', 'count' => 2],
            ['date' => '2026-10-31', 'count' => 0],
            ['date' => '2026-11-01', 'count' => 4],
            ['date' => '2026-11-02', 'count' => 1],
        ];

        $bytes = $this->write($story);

        $october = userdate(make_timestamp(2026, 10, 30), '%b');
        $november = userdate(make_timestamp(2026, 11, 1), '%b');
        // A label is a text of its own: "(Oct) Tj" in the uncompressed content stream.
        $label = fn(string $text): string => '(' . $this->pdf_text($text) . ')';
        $this->assertSame(1, substr_count($bytes, $label($october)), 'the month under the first day only');
        $this->assertSame(1, substr_count($bytes, $label($november)), 'the month again where it changes');
    }

    public function test_a_period_without_activity_draws_no_change_figure(): void {
        $story = $this->sample_story();
        $story['emptyreason'] = 'noactivity';

        $bytes = $this->write($story);

        $this->assertStringContainsString($this->pdf_text(get_string('story:empty:noactivity', 'local_datacurso_heatmap')), $bytes);
        $this->assertStringNotContainsString($this->pdf_text('Compared with the previous period'), $bytes);
    }

    public function test_a_period_without_activity_tells_its_sentence_once(): void {
        $story = $this->sample_story();
        $story['emptyreason'] = 'noactivity';

        $bytes = $this->write($story);

        $this->assertSame(1, substr_count($bytes, $this->pdf_text('There is no activity data in this period')));
        $this->assertStringNotContainsString($this->pdf_text(narrative::title('when')), $bytes);
        $this->assertStringContainsString($this->pdf_text(narrative::title('howto')), $bytes);
    }

    public function test_a_single_day_names_one_date(): void {
        $story = $this->sample_story();
        $story['start'] = make_timestamp(2026, 11, 4);
        $story['end'] = make_timestamp(2026, 11, 5);
        $story['previous']['from'] = '2026-11-03';
        $story['previous']['to'] = '2026-11-03';

        $bytes = $this->write($story);

        $day = narrative::date(make_timestamp(2026, 11, 4));
        $this->assertStringContainsString($this->pdf_text(get_string('story:cover:day', 'local_datacurso_heatmap', $day)), $bytes);
        $this->assertStringNotContainsString($this->pdf_text('From ' . $day), $bytes);
    }

    public function test_the_change_arrow_is_drawn_with_a_font_that_has_its_glyph(): void {
        $story = $this->sample_story();
        $story['previous']['change'] = 12;

        $bytes = $this->write($story);

        $arrow = strpos($bytes, $this->pdf_text('▲ +12%'));
        $this->assertNotFalse($arrow);
        $this->assertSame('FreeSans', $this->font_before($bytes, $arrow), 'the bold FreeSans has no ▲ glyph');
    }

    public function test_the_pdf_closes_with_in_short_and_its_three_cards(): void {
        $this->resetAfterTest();
        $story = $this->sample_story();

        $bytes = $this->write($story);

        $this->assertStringContainsString($this->pdf_text(get_string('story:chapter:closing', 'local_datacurso_heatmap')), $bytes);
        foreach (['good', 'worry', 'step'] as $part) {
            $heading = get_string('story:closing:heading:' . $part, 'local_datacurso_heatmap');
            $this->assertStringContainsString($this->pdf_text($heading), $bytes, $part);
        }
        $this->assertStringContainsString($this->pdf_text(narrative::bridge('when')), $bytes);
    }

    public function test_the_quiet_end_of_the_daily_chart_is_drawn_and_told(): void {
        $this->resetAfterTest();
        $story = $this->sample_story();
        $days = [];
        foreach (range(1, 31) as $day) {
            $days[] = ['date' => sprintf('2026-10-%02d', $day), 'count' => $day > 23 ? 0 : 1 + $day % 7];
        }
        $story['trend']['days'] = $days;
        $story['trend']['quiet'] = verdict::quiet_tail($days);

        $bytes = $this->write($story);

        $this->assertStringContainsString($this->pdf_text(get_string('story:when:quietband', 'local_datacurso_heatmap')), $bytes);
        $sentence = get_string(
            'story:when:quiettail',
            'local_datacurso_heatmap',
            (object) ['date' => narrative::date(make_timestamp(2026, 10, 24)), 'days' => 8]
        );
        // The sentence wraps across lines: its first clause, with the date, is checked.
        $this->assertStringContainsString($this->pdf_text(explode(':', $sentence)[0]), $bytes);
    }

    public function test_a_suggested_activity_gets_a_card_with_its_name(): void {
        $this->resetAfterTest();
        $story = $this->sample_story();
        $story['activities'][] = ['type' => 'book'] + $this->story_activity(14, 'Unit 1 handbook', 10, 71, 300, 69, 5);
        $story['suggestions'] = [['type' => 'cohortgap', 'name' => 'Unit 1 handbook', 'cmid' => 14, 'modname' => 'book',
            'section' => 'Section 2']];

        $bytes = $this->write($story);

        $this->assertStringContainsString($this->pdf_text('Unit 1 handbook'), $bytes);
        $todo = get_string('story:suggest:cohortgap', 'local_datacurso_heatmap');
        $this->assertStringContainsString($this->pdf_text($todo), $bytes);
    }

    public function test_the_reading_guide_never_opens_a_page_alone(): void {
        $this->resetAfterTest();
        $story = $this->sample_story();

        $bytes = $this->write($story);

        $pages = $this->pages($bytes);
        $guide = array_values(array_filter($pages, fn(string $page): bool =>
            str_contains($page, $this->pdf_text(narrative::title('howto')))));
        $this->assertCount(1, $guide);
        $this->assertStringContainsString(
            $this->pdf_text(narrative::title('closing')),
            $guide[0],
            'the guide shares its page with the closing chapter'
        );
    }

    /**
     * The content of each page of an uncompressed PDF, in page order: TCPDF writes each page
     * object followed by its content stream.
     *
     * @param string $bytes PDF bytes.
     * @return string[]
     */
    private function pages(string $bytes): array {
        $parts = preg_split('/\/Type \/Page\b(?!s)/', $bytes);
        array_shift($parts);
        return $parts;
    }

    /**
     * The base font of the last font selection before a position of the PDF.
     *
     * @param string $bytes PDF bytes.
     * @param int $position Byte offset.
     * @return string
     */
    private function font_before(string $bytes, int $position): string {
        preg_match_all('/\/F(\d+) [\d.]+ Tf/', substr($bytes, 0, $position), $selections);
        $fontid = end($selections[1]);
        $this->assertSame(1, preg_match('/\/F' . $fontid . ' (\d+) 0 R/', $bytes, $reference));
        $pattern = '/\n' . $reference[1] . ' 0 obj\n<<[^>]*\/BaseFont \/(?:[A-Z]{6}\+)?(\w+)/';
        $this->assertSame(1, preg_match($pattern, $bytes, $font));
        return $font[1];
    }
}
