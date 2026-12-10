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

use local_datacurso_heatmap\local\export\xlsx_writer;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/datacurso_heatmap/tests/fixtures/story_fixtures.php');

/**
 * The course story as a plain Excel: one sheet, the table of every activity first, the key
 * figures and the report details below, colour only in the reach column.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\story\document_factory
 */
final class document_factory_test extends \advanced_testcase {
    use \local_datacurso_heatmap\story_fixtures;

    /**
     * Write the story's Excel and reload it.
     *
     * @param array $story Story.
     * @return \PhpOffice\PhpSpreadsheet\Spreadsheet
     */
    private function load(array $story): \PhpOffice\PhpSpreadsheet\Spreadsheet {
        global $CFG;
        require_once($CFG->libdir . '/excellib.class.php');
        $path = make_request_directory() . '/story.xlsx';
        xlsx_writer::write(document_factory::activities_document($story), $path);
        return IOFactory::load($path);
    }

    /**
     * The values of column A, from row 1 to the last row.
     *
     * @param \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet Sheet.
     * @return string[]
     */
    private function column_a(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet): array {
        $values = $sheet->rangeToArray('A1:A' . $sheet->getHighestRow(), null, false, false);
        return array_map(fn(array $row): string => (string) $row[0], $values);
    }

    public function test_one_sheet_with_the_activities_table_on_row_one(): void {
        $this->resetAfterTest();

        $book = $this->load($this->sample_story());

        $this->assertSame([get_string('story:sheet:activities', 'local_datacurso_heatmap')], $book->getSheetNames());
        $sheet = $book->getSheet(0);
        $this->assertSame(get_string('export:col:section', 'local_datacurso_heatmap'), $sheet->getCell('A1')->getValue());
        $this->assertSame(get_string('export:col:activity', 'local_datacurso_heatmap'), $sheet->getCell('B1')->getValue());
        $this->assertSame('Reading 1', $sheet->getCell('B2')->getValue());
        $this->assertSame('Forum', $sheet->getCell('B3')->getValue());
        $this->assertSame('Quiz', $sheet->getCell('B4')->getValue());
        $this->assertSame(get_string('modulename', 'mod_page'), $sheet->getCell('C2')->getValue());
        $this->assertSame('A2', $sheet->getFreezePane());
    }

    public function test_figures_are_numbers_and_only_reach_has_a_colour(): void {
        $this->resetAfterTest();

        $sheet = $this->load($this->sample_story())->getSheet(0);

        $this->assertSame(13, (int) $sheet->getCell('D2')->getValue());
        $this->assertEqualsWithDelta(0.93, $sheet->getCell('E2')->getValue(), 0.0001);
        $this->assertSame('0%', $sheet->getStyle('E2')->getNumberFormat()->getFormatCode());
        $this->assertSame('C94B0D', strtoupper($sheet->getStyle('E2')->getFill()->getStartColor()->getRGB()));
        $this->assertSame(narrative::level_word(6), $sheet->getCell('F2')->getValue());
        $this->assertSame(26, (int) $sheet->getCell('G2')->getValue());
        $this->assertEqualsWithDelta(360 / 86400, $sheet->getCell('H2')->getValue(), 0.000001);
        $this->assertEqualsWithDelta(0.85, $sheet->getCell('I2')->getValue(), 0.0001);
        foreach (['A', 'B', 'C', 'D', 'F', 'G', 'H', 'I'] as $column) {
            $fill = $sheet->getStyle($column . '2')->getFill()->getFillType();
            $this->assertContains($fill, ['none', null, ''], "column $column has no fill");
        }
        // Not measured: an explicit no-data cell, never a zero.
        $this->assertSame(get_string('nodata', 'local_datacurso_heatmap'), $sheet->getCell('I3')->getValue());
    }

    public function test_key_figures_and_report_details_come_below_the_table(): void {
        $this->resetAfterTest();

        $column = $this->column_a($this->load($this->sample_story())->getSheet(0));

        $summary = array_search(get_string('story:sheet:summary', 'local_datacurso_heatmap'), $column, true);
        $details = array_search(get_string('export:reportdata', 'local_datacurso_heatmap'), $column, true);
        $this->assertGreaterThan(4, $summary);
        $this->assertGreaterThan($summary, $details);
        $this->assertContains(get_string('story:fig:active', 'local_datacurso_heatmap'), $column);
        $this->assertContains(get_string('export:filter:period', 'local_datacurso_heatmap'), $column);
        $this->assertContains(get_string('export:filter:privacy', 'local_datacurso_heatmap'), $column);
    }

    public function test_reading_depth_is_filled_only_for_page_book_and_file(): void {
        $this->resetAfterTest();
        $story = $this->sample_story();
        $story['activities'] = [];
        foreach (['page', 'book', 'resource', 'forum', 'assign', 'quiz'] as $index => $type) {
            $story['activities'][] = ['type' => $type] + $this->story_activity(20 + $index, ucfirst($type), 5, 50, 60, 70, 4);
        }

        $sheet = $this->load($story)->getSheet(0);

        foreach ([2, 3, 4] as $row) {
            $this->assertEqualsWithDelta(0.70, $sheet->getCell('I' . $row)->getValue(), 0.0001, "row $row reads");
        }
        foreach ([5, 6, 7] as $row) {
            $this->assertSame(
                get_string('nodata', 'local_datacurso_heatmap'),
                $sheet->getCell('I' . $row)->getValue(),
                "row $row is not read by scrolling"
            );
        }
    }

    public function test_change_without_a_previous_period_is_only_no_data(): void {
        $this->resetAfterTest();
        $story = $this->sample_story();
        $story['previous']['change'] = null;
        $story['previous']['views'] = 0;

        $sheet = $this->load($story)->getSheet(0);
        $column = $this->column_a($sheet);
        $row = array_search(get_string('story:fig:change', 'local_datacurso_heatmap'), $column, true) + 1;

        $this->assertSame(get_string('nodata', 'local_datacurso_heatmap'), $sheet->getCell('B' . $row)->getValue());
    }

    /**
     * The change against the previous period reads like the PDF card ("up 278 %"), with the
     * percent written as the language writes it, and never starts with a sign that Excel would
     * have to protect with a literal apostrophe.
     */
    public function test_change_reads_like_the_card_without_an_apostrophe(): void {
        $this->resetAfterTest();
        foreach ([278 => 'story:change:up', -6 => 'story:change:down'] as $change => $prefix) {
            $story = $this->sample_story();
            $story['previous']['change'] = $change;
            $story['previous']['views'] = 107;

            $sheet = $this->load($story)->getSheet(0);
            $column = $this->column_a($sheet);
            $row = array_search(get_string('story:fig:change', 'local_datacurso_heatmap'), $column, true) + 1;

            $figure = \local_datacurso_heatmap\local\percent::format(abs($change));
            $expected = get_string($prefix, 'local_datacurso_heatmap', $figure);
            $this->assertSame($expected . ' (107)', $sheet->getCell('B' . $row)->getValue());
            $this->assertSame($expected, narrative::change_text($change));
        }
        $this->assertSame(\local_datacurso_heatmap\local\percent::format(0), narrative::change_text(0));
    }

    public function test_a_period_without_activity_writes_only_its_sentence(): void {
        $this->resetAfterTest();
        $story = $this->sample_story();
        $story['emptyreason'] = 'noactivity';

        $sheet = $this->load($story)->getSheet(0);

        $this->assertSame(get_string('story:empty:noactivity', 'local_datacurso_heatmap'), $sheet->getCell('A1')->getValue());
        $this->assertNotContains(get_string('export:col:section', 'local_datacurso_heatmap'), $this->column_a($sheet));
        $this->assertNotContains('Reading 1', array_map(fn($row) => $row[1] ?? null, $sheet->toArray()));
    }

    public function test_a_name_that_looks_like_a_formula_stays_text(): void {
        $this->resetAfterTest();
        $story = $this->sample_story();
        $story['activities'][0]['name'] = '=HYPERLINK("http://example.com","x")';

        $cell = $this->load($story)->getSheet(0)->getCell('B2');

        $this->assertSame(DataType::TYPE_STRING, $cell->getDataType());
        $this->assertStringStartsWith("'", (string) $cell->getValue());
    }

    public function test_a_suppressed_story_has_an_empty_table_with_the_privacy_sentence(): void {
        $this->resetAfterTest();
        $story = $this->sample_story();
        $story['suppressed'] = true;
        $story['activities'] = [];
        $story['movement'] = ['active' => null, 'views' => null, 'seconds' => null];
        $story['previous'] = null;

        $column = $this->column_a($this->load($story)->getSheet(0));

        $this->assertSame(get_string('story:suppressed', 'local_datacurso_heatmap', 5), $column[1]);
        $this->assertNotContains(get_string('story:fig:active', 'local_datacurso_heatmap'), $column);
    }
}
