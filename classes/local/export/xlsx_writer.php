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
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle. If not, see <http://www.gnu.org/licenses/>.

namespace local_datcursoheatmap\local\export;

defined('MOODLE_INTERNAL') || die();

/**
 * Renders a neutral {@see document} into a real xlsx file (design D6/D9/D10). One {@see section}
 * becomes one sheet, in the SAME order {@see exporter::build()} produced them -- the caller
 * (exporter) is the one that decides sheet order/content, this class is purely mechanical layout.
 *
 * SECURITY: only {@see \MoodleExcelWorksheet::write_string()}/{@see \MoodleExcelWorksheet::write_number()}
 * are ever called -- never `write()`, which auto-detects a leading "=" as a formula (formula
 * injection, design's own binding constraint).
 *
 * @package local_datcursoheatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class xlsx_writer {
    /** @var array<int, array{fg: string, text: string}> The 6 fixed heat colours (styles.css tokens). */
    private const HEAT_COLORS = [
        1 => ['fg' => '0f6b3a', 'text' => 'ffffff'],
        2 => ['fg' => '18834c', 'text' => 'ffffff'],
        3 => ['fg' => '7bd9a0', 'text' => '1a1a1a'],
        4 => ['fg' => 'f2c744', 'text' => '1a1a1a'],
        5 => ['fg' => 'ef9a2e', 'text' => '1a1a1a'],
        6 => ['fg' => 'c94b0d', 'text' => 'ffffff'],
    ];

    /**
     * Write $document to a real xlsx file at $path.
     *
     * @param document $document Neutral export result.
     * @param string $path Destination file path.
     * @return void
     */
    public static function write(document $document, string $path): void {
        $workbook = new workbook(basename($path));
        foreach ($document->sections as $section) {
            self::write_section($workbook, $document, $section);
        }
        $workbook->save($path);
    }

    /**
     * Render one section as one sheet: an optional 4-line header block (every sheet except
     * "filtros", whose own rows ARE that same metadata, design D9), the column header row(s),
     * the data rows (or $emptytext), and a legend block.
     *
     * @param workbook $workbook Target workbook.
     * @param document $document Owning document (for the shared header block).
     * @param section $section Section to render.
     * @return void
     */
    private static function write_section(workbook $workbook, document $document, section $section): void {
        $sheet = $workbook->add_worksheet($section->title);
        $row = 0;

        if ($section->key !== 'filtros') {
            foreach (array_slice($document->headerlines, 0, 4) as $line) {
                $sheet->write_string($row, 0, $line['label'] . ': ' . $line['value']);
                $row++;
            }
            $row++;
        }

        $headerformat = ['bold' => 1, 'bg_color' => '#f1f3f5', 'border' => 1];
        for ($h = 0; $h < $section->headerrows; $h++) {
            foreach ($section->columns as $col => $coldef) {
                $sheet->write_string($row, $col, $coldef['label'], $headerformat);
            }
            $row++;
        }
        foreach ($section->columns as $col => $coldef) {
            $width = (float) ($coldef['width'] ?? 15);
            $sheet->set_column($col, $col, max(8.0, min(60.0, $width)));
        }

        if ($section->freeze !== null) {
            [$freezerow, $freezecol] = $section->freeze;
            $sheet->freeze_panes(max($row, $freezerow), $freezecol);
        }

        if (!$section->rows && $section->emptytext !== null) {
            $sheet->write_string($row, 0, $section->emptytext, ['italic' => 1]);
            $row++;
        } else {
            foreach ($section->rows as $datarow) {
                foreach ($datarow as $col => $cell) {
                    self::write_cell($sheet, $row, $col, $cell);
                }
                $row++;
            }
        }

        if ($section->legend) {
            $row++;
            foreach ($section->legend as $entry) {
                $sheet->write_string($row, 0, '', self::heat_format((int) $entry['level']));
                $sheet->write_string($row, 1, (string) $entry['text']);
                $row++;
            }
        }
    }

    /**
     * Write one neutral {@see cell} at ($row, $col), choosing write_string vs write_number and the
     * matching format purely from the cell's own flags -- never re-deriving level/colour.
     *
     * @param worksheet $sheet Target sheet.
     * @param int $row Zero-indexed row.
     * @param int $col Zero-indexed column.
     * @param cell $cell Neutral cell.
     * @return void
     */
    private static function write_cell(worksheet $sheet, int $row, int $col, cell $cell): void {
        $text = $cell->indent > 0 ? str_repeat('   ', $cell->indent) . $cell->text : $cell->text;
        $format = $cell->bold ? ['bold' => 1] : [];

        if ($cell->nodata) {
            $format += ['italic' => 1, 'bg_color' => '#e9ecef'];
            $sheet->write_string($row, $col, $text, $format);
            return;
        }
        if ($cell->suppressed) {
            $format += ['italic' => 1, 'color' => '#495057'];
            $sheet->write_string($row, $col, $text, $format);
            return;
        }
        if ($cell->level > 0) {
            $format += self::heat_format($cell->level);
        }
        if ($cell->number !== null) {
            $sheet->write_number($row, $col, $cell->number, $format ?: null);
            return;
        }
        $sheet->write_string($row, $col, $text, $format ?: null);
    }

    /**
     * The fixed fill+font format for one 1-6 heat level, AA-contrast pairs (styles.css tokens).
     *
     * @param int $level Bucket, 1-6 (clamped).
     * @return array{bg_color: string, color: string, bold: int}
     */
    private static function heat_format(int $level): array {
        $level = max(1, min(6, $level));
        $colors = self::HEAT_COLORS[$level];
        return ['bg_color' => '#' . $colors['fg'], 'color' => '#' . $colors['text'], 'bold' => 1];
    }
}
