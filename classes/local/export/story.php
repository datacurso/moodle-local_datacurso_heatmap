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
 * The story of one course tab for its PDF, from the general to the detail: a heading, the
 * overview sentences ("In short") and the point-by-point sentences, and optionally the visuals
 * drawn with {@see \local_datacurso_heatmap\local\story\pdf_blocks}: big figures, bars,
 * columns, activity cards and the three closing cards.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class story {
    /**
     * Constructor.
     *
     * @param string $heading Tab name.
     * @param story_point[] $overview General sentences, one to five.
     * @param story_point[] $details Point-by-point sentences, possibly none.
     * @param bool $emptystate Whether the story is the single "no data / below the minimum" sentence.
     * @param story_figure[] $figures One to four big figures, with their tone.
     * @param story_bar[] $bars Horizontal bars.
     * @param string $barstitle Sentence or title written before the bars ('' = none).
     * @param array|null $columns Columns chart: {labels: string[], values: int[], quiet: ?array
     *      {start, length, label}, caption: string}, or null.
     * @param array[] $cards Activity cards, each {type: module name or '', name, why, todo}, drawn by
     *      {@see \local_datacurso_heatmap\local\story\pdf_cards::action_cards()} in two columns.
     * @param story_figure[] $closing Three closing cards (the good, what worries, the first step).
     * @param array|null $daily Daily chart drawn after the columns, same shape as $columns plus
     *      `sublabels` (string[] keyed by column: the month under a day), or null.
     */
    public function __construct(
        /** @var string Tab name. */
        public readonly string $heading,
        /** @var story_point[] General sentences. */
        public readonly array $overview,
        /** @var story_point[] Point-by-point sentences. */
        public readonly array $details = [],
        /** @var bool Whether this is the single "no data / below the minimum" sentence. */
        private readonly bool $emptystate = false,
        /** @var story_figure[] Big figures. */
        public readonly array $figures = [],
        /** @var story_bar[] Horizontal bars. */
        public readonly array $bars = [],
        /** @var string Sentence or title before the bars. */
        public readonly string $barstitle = '',
        /** @var array|null Columns chart {labels, values, quiet, caption}. */
        public readonly ?array $columns = null,
        /** @var array[] Activity cards {type, name, why, todo}. */
        public readonly array $cards = [],
        /** @var story_figure[] Three closing cards. */
        public readonly array $closing = [],
        /** @var array|null Daily chart {labels, values, quiet, sublabels, caption}. */
        public readonly ?array $daily = null,
    ) {
    }

    /**
     * The story of a tab with nothing to tell: one sentence, the same the screen shows.
     *
     * @param string $heading Tab name.
     * @param string $sentence The screen's own empty or privacy sentence.
     * @return self
     */
    public static function empty_state(string $heading, string $sentence): self {
        return new self($heading, [new story_point($sentence)], [], true);
    }

    /**
     * Whether the story is a single "no data / below the minimum" sentence.
     *
     * @return bool
     */
    public function is_empty_state(): bool {
        return $this->emptystate;
    }
}
