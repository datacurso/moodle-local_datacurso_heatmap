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
 * One big figure of a story PDF (a value and its caption) with its tone: good, normal or
 * worrying, as {@see \local_datacurso_heatmap\local\story\verdict} reads it. The tone sets the
 * colour of the box: green, the theme colour or orange.
 *
 * The closing cards of a story ("In short") use the same shape: the value is the card's heading
 * ("The good") and the caption its sentence; a card may carry the glyph of its part, so "The good"
 * keeps its "+" even when nothing good was found and its tone stays neutral.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class story_figure {
    /** @var string A figure that reads well. */
    public const GOOD = 'good';

    /** @var string A figure that is neither good nor worrying. */
    public const NEUTRAL = 'neutral';

    /** @var string A figure that needs attention. */
    public const WORRY = 'worry';

    /**
     * Constructor.
     *
     * @param string $value Big value, already formatted ("40 / 40").
     * @param string $caption Caption under the value, already localized.
     * @param string $tone One of {@see self::GOOD}, {@see self::NEUTRAL}, {@see self::WORRY}.
     * @param string $glyph Glyph of a closing card's badge ('' = the glyph of its tone).
     */
    public function __construct(
        /** @var string Big value, already formatted. */
        public readonly string $value,
        /** @var string Caption under the value. */
        public readonly string $caption,
        /** @var string Tone of the figure. */
        public readonly string $tone = self::NEUTRAL,
        /** @var string Glyph of a closing card's badge, '' for the glyph of its tone. */
        public readonly string $glyph = '',
    ) {
        if (!in_array($tone, [self::GOOD, self::NEUTRAL, self::WORRY], true)) {
            throw new \coding_exception('Unknown story figure tone: ' . $tone);
        }
    }
}
