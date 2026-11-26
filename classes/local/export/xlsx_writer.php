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
 * Renders a neutral {@see document} into a plain, single-sheet xlsx file.
 *
 * Layout, top to bottom: the main table's column header in row 1 (frozen), its data, its legend;
 * then every other table with its bold title, header, data and legend, separated by a blank row;
 * and last a "Report details" block with one row per {@see document::$headerlines} entry (name
 * in column A, value in column B). The order comes from {@see flat_sheet_layout}; the auxiliary
 * 'filtros' section is never written because the report details already carry it. No cell is
 * ever merged, so the table can be sorted and filtered. A view with nothing to tell (its story is
 * the single "no data" sentence) writes that sentence and the report details only, like its PDF.
 *
 * SECURITY: only write_string()/write_number() are ever called (see {@see xlsx_cells}).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class xlsx_writer {
    /** @var float Narrowest column width, in characters. */
    private const MIN_WIDTH = 8.0;

    /** @var float Widest column width, in characters. */
    private const MAX_WIDTH = 60.0;

    /** @var float Column width when a column definition sets none. */
    private const DEFAULT_WIDTH = 15.0;

    /**
     * Write $document to a real xlsx file at $path.
     *
     * @param document $document Neutral export result.
     * @param string $path Destination file path.
     * @return void
     */
    public static function write(document $document, string $path): void {
        $sections = flat_sheet_layout::ordered_sections($document);
        $main = flat_sheet_layout::main_section($document);
        $workbook = new workbook(basename($path));
        $sheetname = self::sheet_name($main);
        $sheet = $workbook->add_worksheet($sheetname);
        // Column styles first, so every cell written below inherits its column's wrap.
        $layout = self::column_layout($sections);
        self::apply_column_layout($sheet, $layout);

        if ($document->story !== null && $document->story->is_empty_state()) {
            // Nothing to tell: the PDF's one sentence, never a table full of dashes.
            $sentence = $document->story->overview ? $document->story->overview[0]->text : '';
            $sheet->write_string(0, 0, $sentence);
            self::write_report_details($sheet, $document, 1);
        } else {
            $row = self::write_main_table($sheet, $main);
            $secondary = array_slice($sections, 1);
            $row = self::write_secondary_tables($sheet, $secondary, $row);
            self::write_report_details($sheet, $document, $row);
        }

        $subject = self::subject($document, $main);
        $workbook->set_properties($document->title, $subject);
        $workbook->save($path);
    }

    /**
     * The sheet name: the main table's title, or "Report details" when there is no table.
     *
     * @param section|null $main Main section.
     * @return string
     */
    private static function sheet_name(?section $main): string {
        if ($main === null) {
            return get_string('export:reportdata', 'local_datacurso_heatmap');
        }
        return $main->title;
    }

    /**
     * The workbook Subject property: document title, main table and course name.
     *
     * @param document $document Owning document.
     * @param section|null $main Main section.
     * @return string
     */
    private static function subject(document $document, ?section $main): string {
        if ($main === null) {
            return $document->title;
        }
        $course = self::header_value($document, 'export:filter:course');
        return $document->title . ' — ' . $main->title . ' — ' . $course;
    }

    /**
     * Look up one {@see document::$headerlines} value by its own label string key -- the course
     * name is already resolved once in the header block, never re-fetched from the DB.
     *
     * @param document $document Owning document.
     * @param string $labelkey Lang string key used as that line's label.
     * @return string The line's value, or '' if not present.
     */
    private static function header_value(document $document, string $labelkey): string {
        $label = get_string($labelkey, 'local_datacurso_heatmap');
        foreach ($document->headerlines as $line) {
            if ($line['label'] === $label) {
                return (string) $line['value'];
            }
        }
        return '';
    }

    /**
     * Write the main table from row 1, freeze its header row (and its label columns) and put
     * Excel's filter on its header and data rows.
     *
     * @param worksheet $sheet Target sheet.
     * @param section|null $main Main section.
     * @return int Next free row.
     */
    private static function write_main_table(worksheet $sheet, ?section $main): int {
        if ($main === null) {
            return 0;
        }
        $freezecol = 0;
        $freezerow = $main->headerrows;
        if ($main->freeze !== null) {
            $freezerow = max($freezerow, $main->freeze[0]);
            $freezecol = $main->freeze[1];
        }
        $sheet->freeze_panes($freezerow, $freezecol);
        $next = self::write_table($sheet, $main, 0);
        self::apply_autofilter($sheet, $main);
        return $next;
    }

    /**
     * Excel's filter on the main table only (one filter per sheet): its single header row and
     * its data rows, never the legend below. A table without rows or without a header row
     * (privacy notice, empty period, a caption-value summary) gets none.
     *
     * @param worksheet $sheet Target sheet.
     * @param section $main Main section, written from row 1.
     * @return void
     */
    private static function apply_autofilter(worksheet $sheet, section $main): void {
        if ($main->headerrows !== 1 || !$main->rows || !$main->columns) {
            return;
        }
        $sheet->set_autofilter(count($main->rows), count($main->columns) - 1);
    }

    /**
     * Write every other table below the main one: blank row, bold title, then the table.
     *
     * @param worksheet $sheet Target sheet.
     * @param section[] $sections Secondary sections, in order.
     * @param int $row First free row.
     * @return int Next free row.
     */
    private static function write_secondary_tables(worksheet $sheet, array $sections, int $row): int {
        foreach ($sections as $section) {
            $row = self::block_start($row);
            $sheet->write_string($row, 0, $section->title, ['bold' => 1]);
            $row = self::write_table($sheet, $section, $row + 1);
        }
        return $row;
    }

    /**
     * Where the next block starts: right at the top of an empty sheet, otherwise after one blank row.
     *
     * @param int $row First free row.
     * @return int
     */
    private static function block_start(int $row): int {
        if ($row === 0) {
            return 0;
        }
        return $row + 1;
    }

    /**
     * Write one table: its column header row(s), its data (or its empty text) and its legend.
     *
     * @param worksheet $sheet Target sheet.
     * @param section $section Section to write.
     * @param int $row First row of the table.
     * @return int Next free row.
     */
    private static function write_table(worksheet $sheet, section $section, int $row): int {
        $row = self::write_column_headers($sheet, $section, $row);
        if (!$section->rows && $section->emptytext !== null) {
            $sheet->write_string($row, 0, $section->emptytext, ['italic' => 1]);
            $row++;
        } else {
            $row = self::write_rows($sheet, $section, $row);
        }
        return xlsx_cells::write_legend($sheet, $section, $row);
    }

    /**
     * Write the section's column header row(s).
     *
     * @param worksheet $sheet Target sheet.
     * @param section $section Section to write.
     * @param int $row First free row.
     * @return int Next free row.
     */
    private static function write_column_headers(worksheet $sheet, section $section, int $row): int {
        for ($h = 0; $h < $section->headerrows; $h++) {
            self::write_header_row($sheet, $section->columns, $row);
            $row++;
        }
        return $row;
    }

    /**
     * Write one column header row.
     *
     * @param worksheet $sheet Target sheet.
     * @param array $columns Column definitions.
     * @param int $row Row to write.
     * @return void
     */
    private static function write_header_row(worksheet $sheet, array $columns, int $row): void {
        foreach ($columns as $col => $coldef) {
            $sheet->write_string($row, $col, $coldef['label'], xlsx_cells::header_format());
        }
    }

    /**
     * Write the section's data rows.
     *
     * @param worksheet $sheet Target sheet.
     * @param section $section Section to write.
     * @param int $row First free row.
     * @return int Next free row.
     */
    private static function write_rows(worksheet $sheet, section $section, int $row): int {
        foreach ($section->rows as $datarow) {
            self::write_data_row($sheet, $datarow, $row);
            $row++;
        }
        return $row;
    }

    /**
     * Write one data row.
     *
     * @param worksheet $sheet Target sheet.
     * @param cell[] $datarow Cells of the row.
     * @param int $row Row to write.
     * @return void
     */
    private static function write_data_row(worksheet $sheet, array $datarow, int $row): void {
        foreach ($datarow as $col => $cell) {
            xlsx_cells::write_cell($sheet, $row, $col, $cell);
        }
    }

    /**
     * The "Report details" block: a bold title, then one row per header line with the name in
     * column A (bold) and the value in column B, in the document's own order.
     *
     * @param worksheet $sheet Target sheet.
     * @param document $document Owning document.
     * @param int $row First free row.
     * @return void
     */
    private static function write_report_details(worksheet $sheet, document $document, int $row): void {
        $row = self::block_start($row);
        $title = get_string('export:reportdata', 'local_datacurso_heatmap');
        $sheet->write_string($row, 0, $title, ['bold' => 1]);
        foreach ($document->headerlines as $line) {
            $row++;
            $sheet->write_string($row, 0, (string) $line['label'], ['bold' => 1]);
            $sheet->write_string($row, 1, (string) $line['value']);
        }
    }

    /**
     * Width and wrap of every column: the widest any table asks for, wrapped if any table wraps it.
     *
     * @param section[] $sections Sections written to the sheet.
     * @return array<int, array{width: float, wrap: bool}>
     */
    private static function column_layout(array $sections): array {
        $layout = [];
        foreach ($sections as $section) {
            $layout = self::merge_column_layout($layout, $section->columns);
        }
        return $layout;
    }

    /**
     * Merge one table's column definitions into the sheet's column layout.
     *
     * @param array $layout Layout so far, see {@see self::column_layout()}.
     * @param array $columns Column definitions of one section.
     * @return array The merged layout.
     */
    private static function merge_column_layout(array $layout, array $columns): array {
        foreach ($columns as $col => $coldef) {
            $width = self::DEFAULT_WIDTH;
            if (isset($coldef['width'])) {
                $width = (float) $coldef['width'];
            }
            $current = $layout[$col] ?? ['width' => 0.0, 'wrap' => false];
            $layout[$col] = [
                'width' => max($current['width'], $width),
                'wrap' => $current['wrap'] || !empty($coldef['wrap']),
            ];
        }
        return $layout;
    }

    /**
     * Apply the column layout. Every column wraps its text (final QA: long activity names,
     * finding types and headers in narrow columns), so a cell grows in height, never hides text.
     *
     * @param worksheet $sheet Target sheet.
     * @param array $layout See {@see self::column_layout()}.
     * @return void
     */
    private static function apply_column_layout(worksheet $sheet, array $layout): void {
        foreach ($layout as $col => $column) {
            $width = max(self::MIN_WIDTH, min(self::MAX_WIDTH, $column['width']));
            $sheet->set_column($col, $col, $width, ['text_wrap' => 1, 'v_align' => 'top']);
        }
    }
}
