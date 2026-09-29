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

namespace local_datacurso_heatmap\local\export;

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
 * @package local_datacurso_heatmap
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
        // Item 4: real Title/Subject document properties, so a viewer shows "DataCurso Heatmap —
        // Mapa — Curso de Revisión" instead of "Untitled Spreadsheet". The subject names the FIRST
        // real content tab (never 'filtros'/'comparekpi', both auxiliary), matching what a teacher
        // actually asked to export.
        $tabsection = self::first_content_section($document);
        $subject = $tabsection !== null
            ? $document->title . ' — ' . $tabsection->title . ' — ' . self::header_value($document, 'export:filter:course')
            : $document->title;
        $workbook->set_properties($document->title, $subject);
        $workbook->save($path);
    }

    /**
     * The first section that is real, teacher-facing content (never the auxiliary 'filtros' or
     * 'comparekpi' sections) -- used to name the workbook's own Subject property (item 4).
     *
     * @param document $document Owning document.
     * @return ?section
     */
    private static function first_content_section(document $document): ?section {
        foreach ($document->sections as $section) {
            if ($section->key !== 'filtros' && $section->key !== 'comparekpi') {
                return $section;
            }
        }
        return null;
    }

    /**
     * Look up one {@see document::$headerlines} value by its own label string key (item 4: the
     * workbook Subject needs the course's own name, already resolved once in the header block,
     * never re-fetched from the DB) -- same technique {@see pdf_writer::header_value()} uses.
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
        // Round-3 item 2: a header/legend-caption LINE spans the table's own full width (merged,
        // never wrapped) -- it used to sit alone in narrow column A, wrapping onto several lines
        // and making every row absurdly tall.
        $lastcol = max(0, count($section->columns) - 1);

        // Item 1: EVERY header line here (never just the first 4) -- except on the "Filtros"
        // sheet, whose own rows ARE that same metadata (design D9); showing this list there too
        // would duplicate it as both a list AND a table on the same sheet.
        if ($section->key !== 'filtros') {
            foreach ($document->headerlines as $line) {
                $sheet->write_string($row, 0, $line['label'] . ': ' . $line['value']);
                $sheet->merge_row_no_wrap($row, $lastcol);
                $row++;
            }
            $row++;
        }

        // Item 4: the legend goes right above its own table (a compact horizontal row of
        // swatches), never below it -- same position {@see pdf_writer::render_section()} uses.
        if ($section->legend) {
            if ($section->legendunit) {
                $sheet->write_string($row, 0, get_string('legend:caption', 'local_datacurso_heatmap') . ' ' . $section->legendunit, ['italic' => 1]);
                $sheet->merge_row_no_wrap($row, $lastcol);
                $row++;
            }
            foreach ($section->legend as $col => $entry) {
                $sheet->write_string($row, $col, '', self::legend_format((int) $entry['level']));
            }
            foreach ($section->legend as $col => $entry) {
                $sheet->write_string($row + 1, $col, (string) $entry['text'], ['italic' => 1]);
            }
            $row += 2;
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
            // Round-3 item 3: a column def MAY carry its own `wrap` flag (Hallazgo, ~60 chars wide,
            // needs real word-wrap -- a plain 60-char-wide column with no wrap just runs one very
            // long, mostly-hidden line off the edge of the sheet).
            $colformat = !empty($coldef['wrap']) ? ['text_wrap' => 1] : null;
            $sheet->set_column($col, $col, max(8.0, min(60.0, $width)), $colformat);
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
        // Item 6b: a signed delta is text-coloured only, never a heat fill (a 0pp change must
        // never read as "good" the way a heat bucket 1 would).
        if ($cell->positive === true) {
            $format += ['color' => '#0f6b3a', 'bold' => 1];
        } else if ($cell->positive === false) {
            $format += ['color' => '#c94b0d', 'bold' => 1];
        } else if ($cell->level > 0) {
            $format += self::heat_format($cell->level);
        }
        if ($cell->number !== null) {
            $sheet->write_number($row, $col, $cell->number, $format ?: null);
            if ($cell->numformat !== null) {
                // Round-3 item 1(b): a real Excel number format (percentage/duration/...), applied
                // AFTER write_number() -- which itself sets FORMAT_GENERAL -- so this is the one
                // that actually sticks. {@see \MoodleExcelFormat::set_num_format()} cannot express
                // an arbitrary code like '0%' or '[h]:mm:ss' (only a small fixed preset list), see
                // {@see worksheet::set_number_format()}'s own docblock.
                $sheet->set_number_format($row, $col, $cell->numformat);
            }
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

    /**
     * A legend swatch's own format: {@see self::heat_format()} for a real bucket (1-6), or the
     * SAME grey {@see self::write_cell()} uses for a nodata cell when $level is 0 (the "— Sin
     * datos" legend entry, {@see \local_datacurso_heatmap\local\export\exporter::legend_with_nodata()}).
     *
     * @param int $level Bucket, 0 (nodata) to 6.
     * @return array{bg_color: string, color?: string, bold?: int}
     */
    private static function legend_format(int $level): array {
        if ($level <= 0) {
            return ['bg_color' => '#e9ecef'];
        }
        return self::heat_format($level);
    }
}
