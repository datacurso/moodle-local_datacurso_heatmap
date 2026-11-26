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
 * One neutral, format-agnostic table cell (design: Interfaces). Immutable value object built only
 * through its own named factories, never `new` directly, so a caller can never construct a
 * half-valid combination (e.g. a numbered "nodata" cell).
 *
 * `level` is always the SAME 1-6 fixed colour-scale bucket {@see \local_datacurso_heatmap\output\report_page}
 * already computes for the page (0 for a cell that carries no heat colour at all, e.g. a plain
 * label or a KPI number) -- {@see xlsx_writer} and {@see pdf_writer} both derive their fill purely
 * from this field, never re-deriving a bucket themselves (parity holds by construction, design's
 * own "one parser, one loader, one shaper").
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class cell {
    /**
     * Constructor.
     *
     * @param string $text Display text, always shown alongside colour (PDF requirement: the level
     *      is never colour-only) -- for a numeric cell this is the SAME string a page would show
     *      (e.g. "42%", "1h 05m"), never re-derived by the writer.
     * @param ?float $number Raw numeric value, written via write_number()/SetCellValue only when
     *      not null; a text-only cell (label, KPI string, legend line) leaves this null.
     * @param ?string $numformat Optional explicit number format code (xlsx only); null uses the
     *      writer's own default General format.
     * @param int $level Fixed colour-scale bucket, 0 (no heat colour) to 6 (darkest/warmest).
     * @param bool $nodata True for an explicit "no data recorded" cell (never confused with a
     *      genuine, colour bucket-1 zero).
     * @param bool $suppressed True for a k-anonymity-suppressed cell (never a raw value).
     * @param bool $bold True for a section/heading row.
     * @param int $indent Visual indent depth (xlsx: alignment indent; pdf: left padding), 0 = none.
     * @param ?bool $positive For a {@see self::delta()} cell only: true (green "up" text),
     *      false (red "down" text), or null (neutral, no signed colour at all) -- never a heat
     *      fill (item 6b: a delta is a CHANGE, not a heat-scale reading, so 0pp must never read as
     *      "good" the way a heat bucket 1 does).
     */
    private function __construct(
        /** @var string Display text, always shown alongside colour. */
        public readonly string $text,
        /** @var ?float Raw numeric value, or null for a text-only cell. */
        public readonly ?float $number,
        /** @var ?string Optional explicit number format code (xlsx only). */
        public readonly ?string $numformat,
        /** @var int Fixed colour-scale bucket, 0 (no heat colour) to 6. */
        public readonly int $level,
        /** @var bool True for an explicit "no data recorded" cell. */
        public readonly bool $nodata,
        /** @var bool True for a k-anonymity-suppressed cell (never a raw value). */
        public readonly bool $suppressed,
        /** @var bool True for a section/heading row. */
        public readonly bool $bold,
        /** @var int Visual indent depth, 0 = none. */
        public readonly int $indent,
        /** @var ?bool Delta direction: true (up), false (down) or null (neutral). */
        public readonly ?bool $positive = null,
    ) {
    }

    /**
     * A plain text cell: a label, a section/activity name, a KPI caption, a filter value.
     *
     * @param string $text Display text.
     * @param bool $bold Bold (section/heading rows).
     * @param int $indent Visual indent depth.
     * @return self
     */
    public static function text(string $text, bool $bold = false, int $indent = 0): self {
        return new self($text, null, null, 0, false, false, $bold, $indent);
    }

    /**
     * A coloured, numeric heat cell: the display text MUST already carry the level in words too
     * (spec: "PDF level text alongside colour") -- this factory never derives it, the caller passes
     * the same localized display string the page already shows.
     *
     * @param string $text Display text (e.g. "42%", "12").
     * @param float $number Raw numeric value.
     * @param int $level Fixed colour-scale bucket, 1-6.
     * @param ?string $numformat Optional explicit xlsx number format code.
     * @return self
     */
    public static function heat(string $text, float $number, int $level, ?string $numformat = null): self {
        return new self($text, $number, $numformat, max(1, min(6, $level)), false, false, false, 0);
    }

    /**
     * A plain number, with no heat colour at all (e.g. a KPI count, a raw view count column).
     *
     * @param string $text Display text.
     * @param float $number Raw numeric value.
     * @param ?string $numformat Optional explicit xlsx number format code.
     * @return self
     */
    public static function number(string $text, float $number, ?string $numformat = null): self {
        return new self($text, $number, $numformat, 0, false, false, false, 0);
    }

    /**
     * An explicit "no data recorded" cell (never a genuine zero).
     *
     * @param string $text Display text (localized "nodata"/em dash).
     * @return self
     */
    public static function nodata(string $text): self {
        return new self($text, null, null, 0, true, false, false, 0);
    }

    /**
     * A signed delta cell (item 6b): text-coloured (or null for neutral), NEVER a heat fill -- a
     * change is not a heat-scale reading, so a 0pp delta must never read as "good" the way a heat
     * bucket 1 (dark green) would.
     *
     * @param string $text Display text (e.g. "+20.5pp", "0pp").
     * @param float $number Raw numeric delta value.
     * @param ?bool $positive True (green), false (red), or null (neutral, 0 or unavailable).
     * @return self
     */
    public static function delta(string $text, float $number, ?bool $positive): self {
        return new self($text, $number, null, 0, false, false, false, 0, $positive);
    }

    /**
     * A signed change written as words ("from 39% to 54% (+15 points)"): coloured like
     * {@see self::delta()}, but stored as text so a spreadsheet never shows the bare number.
     *
     * @param string $text Display text.
     * @param ?bool $positive True (green), false (red), or null (neutral).
     * @return self
     */
    public static function signed_text(string $text, ?bool $positive): self {
        return new self($text, null, null, 0, false, false, false, 0, $positive);
    }

    /**
     * A calendar day: a real Excel date (its serial number with the language's date format), so
     * a spreadsheet sorts and filters it as a date, while the PDF keeps the page's own text.
     * No timezone is applied: the date already comes resolved in the viewer's timezone.
     *
     * @param string $text Display text (e.g. "Wed 28 Oct", "2026-10-28").
     * @param string $isodate The day as Y-m-d.
     * @return self
     */
    public static function date(string $text, string $isodate): self {
        [$year, $month, $day] = array_map('intval', explode('-', $isodate) + [0, 0, 0]);
        $serial = (float) \PhpOffice\PhpSpreadsheet\Shared\Date::formattedPHPToExcel($year, $month, $day);
        $format = get_string('export:xlsx:dateformat', 'local_datacurso_heatmap');
        return new self($text, $serial, $format, 0, false, false, false, 0);
    }

    /**
     * A k-anonymity-suppressed cell.
     *
     * @param string $text Display text (localized suppressed caption).
     * @return self
     */
    public static function suppressed(string $text): self {
        return new self($text, null, null, 0, false, true, false, 0);
    }
}
