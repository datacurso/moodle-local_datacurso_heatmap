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

namespace local_datacurso_heatmap\local\export;

/**
 * The story page of a course tab's PDF draws its visuals with the shared story blocks: the big
 * figures, the chart, the activity cards with their icons and the closing, before the tables.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\export\pdf_story_page
 * @covers \local_datacurso_heatmap\local\export\pdf_story_visuals
 * @covers \local_datacurso_heatmap\local\export\pdf_writer
 */
final class pdf_story_page_visuals_test extends \advanced_testcase {
    /** @var string Component. */
    private const COMPONENT = 'local_datacurso_heatmap';

    /** @var string[] Temp files to clean up. */
    private array $tempfiles = [];

    protected function tearDown(): void {
        foreach ($this->tempfiles as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        parent::tearDown();
    }

    /**
     * A small table section.
     *
     * @param string $key Section key.
     * @param string $title Section title.
     * @return section
     */
    private function table(string $key, string $title): section {
        return new section($key, $title, [
            ['label' => 'Activity', 'width' => 20.0, 'weight' => 1.0],
            ['label' => 'Value', 'width' => 20.0, 'weight' => 1.0],
        ], [[cell::text('Forum'), cell::text('80%')]]);
    }

    /**
     * Write a story with the test palette and return the PDF bytes.
     *
     * @param story $story Story.
     * @param section[] $sections Tables.
     * @return string
     */
    private function write(story $story, array $sections = []): string {
        $lines = [['label' => get_string('export:filter:course', self::COMPONENT), 'value' => 'Demo course']];
        $document = new document('Export', $lines, $sections, '', '', false, $story);
        $path = sys_get_temp_dir() . '/dchm_tabstory_' . uniqid() . '.pdf';
        $this->tempfiles[] = $path;
        pdf_writer::write($document, $path, new theme_palette('#980000', 'brandcolor'));
        return file_get_contents($path);
    }

    /**
     * How a text appears in the uncompressed PDF.
     *
     * @param string $text Plain text.
     * @return string
     */
    private function pdf_text(string $text): string {
        return \core_text::convert($text, 'utf-8', 'utf-16be');
    }

    /**
     * A story with every visual.
     *
     * @param array[] $cards Cards.
     * @return story
     */
    private function full_story(array $cards): story {
        return new story(
            'Course map',
            [new story_point('activities have data.', '3 of 5')],
            [new story_point('Unit 1: two activities with data.')],
            false,
            [new story_figure('3 / 5', 'Activities with data'), new story_figure('90 %', 'Highest: Forum A', story_figure::GOOD)],
            [new story_bar('Unit 1', 90.0, 6, '90 % · 2 of 2'), new story_bar('Unit 2', 30.0, 3, '30 % · 1 of 2')],
            'Average per section: reach.',
            null,
            $cards,
            [
                new story_figure('The good', 'Forum A works best.', story_figure::GOOD),
                new story_figure('What worries', 'Quiz C is behind.', story_figure::WORRY),
                new story_figure('The first step', 'Open Quiz C.'),
            ]
        );
    }

    /**
     * One card.
     *
     * @param string $type Module name, '' for none.
     * @param string $name Activity name.
     * @return array
     */
    private static function card(string $type, string $name): array {
        return ['type' => $type, 'name' => $name, 'why' => 'Among the best: 90 %', 'todo' => 'Use it as a model.'];
    }

    public function test_story_page_draws_figures_bars_cards_and_closing_before_the_tables(): void {
        $story = $this->full_story([self::card('forum', 'Forum A'), self::card('quiz', 'Quiz C')]);
        $sections = [$this->table('map', 'Map table'), $this->table('filtros', 'Filters')];

        $bytes = $this->write($story, $sections);

        $texts = ['3 / 5', 'Activities with data', 'Highest: Forum A', 'Average per section: reach.', 'Unit 2',
            '30 % · 1 of 2', 'Forum A', 'Quiz C', 'Use it as a model.', 'Forum A works best.', 'Open Quiz C.',
            get_string('tabstory:closing:title', self::COMPONENT), get_string('tabstory:bridge:chart', self::COMPONENT),
            get_string('tabstory:bridge:cards', self::COMPONENT), get_string('tabstory:bridge:closing', self::COMPONENT)];
        foreach ($texts as $text) {
            $this->assertStringContainsString($this->pdf_text($text), $bytes, $text);
        }
        $closing = strpos($bytes, $this->pdf_text('Open Quiz C.'));
        $this->assertLessThan(strpos($bytes, $this->pdf_text('Map table')), $closing, 'the tables come after the story');
        $this->assertStringNotContainsString($this->pdf_text('Filters'), $bytes);
        $good = sprintf('%.6F %.6F %.6F rg', 0x0f / 255, 0x6b / 255, 0x3a / 255);
        $this->assertStringContainsString($good, $bytes, 'a good figure in green');
        $theme = sprintf('%.6F %.6F %.6F rg', 0x98 / 255, 0, 0);
        $this->assertStringContainsString($theme, $bytes, 'titles and badges in the theme colour');
    }

    public function test_cards_take_the_activity_icon_or_a_badge_without_one(): void {
        $withicon = $this->write($this->full_story([self::card('forum', 'Forum A')]));
        $withouticon = $this->write($this->full_story([self::card('', 'Forum A')]));

        // The closing's "What worries" card also draws a "!" glyph, so the card badge is the one more.
        $badge = $this->pdf_text('!');
        $this->assertSame(
            substr_count($withicon, $badge) + 1,
            substr_count($withouticon, $badge),
            'the forum icon, not the fallback badge'
        );
        $this->assertGreaterThan(strlen($withouticon), strlen($withicon), 'the icon paths are drawn');
    }

    public function test_columns_chart_draws_its_labels_and_caption(): void {
        $columns = ['labels' => ['00', '01', '02'], 'values' => [0, 7, 3], 'quiet' => null, 'caption' => 'Students per hour.'];
        $story = new story(
            'Activity per hour',
            [new story_point('busiest hour.', '7')],
            [],
            false,
            [new story_figure('01:00–02:00', 'Busiest hour')],
            [],
            '',
            $columns
        );

        $bytes = $this->write($story, [$this->table('calendar', 'Calendar table')]);

        foreach (['01:00–02:00', 'Busiest hour', '02', '7', 'Students per hour.'] as $text) {
            $this->assertStringContainsString($this->pdf_text($text), $bytes, $text);
        }
        $this->assertStringNotContainsString(
            $this->pdf_text(get_string('tabstory:closing:title', self::COMPONENT)),
            $bytes,
            'no closing title without closing cards'
        );
        $this->assertStringNotContainsString($this->pdf_text(get_string('tabstory:bridge:cards', self::COMPONENT)), $bytes);
    }

    public function test_compare_summary_table_and_filters_stay_out_of_a_story_pdf(): void {
        $sections = [
            $this->table('comparekpi', 'Summary'),
            $this->table('compare', 'Before-after'),
            $this->table('filtros', 'Filters'),
        ];

        $bytes = $this->write($this->full_story([]), $sections);

        $this->assertStringNotContainsString($this->pdf_text('Summary'), $bytes);
        $this->assertStringNotContainsString($this->pdf_text('Filters'), $bytes);
        $this->assertStringContainsString($this->pdf_text('Before-after'), $bytes);
    }

    public function test_empty_state_draws_only_its_sentence(): void {
        $bytes = $this->write(story::empty_state('Course map', 'There is no data.'), [$this->table('map', 'Map table')]);

        $this->assertStringContainsString($this->pdf_text('There is no data.'), $bytes);
        $this->assertStringNotContainsString($this->pdf_text(get_string('tabstory:closing:title', self::COMPONENT)), $bytes);
        $this->assertStringNotContainsString($this->pdf_text('Map table'), $bytes);
    }
}
