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
 * The theme's primary colour for the downloads, resolved in PHP because TCPDF only takes RGB.
 *
 * Resolution order: the `--primary` (or Bootstrap 5 `--bs-primary`) variable of the theme's
 * compiled CSS cache, then the `brandcolor` setting of the theme and its parents, then Moodle's
 * default blue. Only `#rgb`, `#rrggbb` and `rgb(r, g, b)` values are ever accepted, so nothing
 * but a valid RGB colour reaches a writer.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class theme_palette {
    /** @var string Moodle's default Boost primary. */
    public const DEFAULT_PRIMARY = '#0f6cbf';

    /** @var int[] Near-black used for text when white is not readable enough. */
    private const DARK_TEXT_RGB = [0x1a, 0x1a, 0x1a];

    /** @var int[] White. */
    private const WHITE_RGB = [0xff, 0xff, 0xff];

    /** @var float WCAG AA contrast for normal text (column headers). */
    private const TEXT_CONTRAST = 4.5;

    /** @var float WCAG AA contrast for large text (titles). */
    private const TITLE_CONTRAST = 3.0;

    /**
     * Constructor.
     *
     * @param string $primary Primary colour as '#rrggbb', lowercase.
     * @param string $source Where it came from: 'css', 'brandcolor' or 'default'.
     */
    public function __construct(
        /** @var string Primary colour as '#rrggbb', lowercase. */
        public readonly string $primary,
        /** @var string Where it came from: 'css', 'brandcolor' or 'default'. */
        public readonly string $source,
    ) {
    }

    /**
     * Palette of the current page's theme.
     *
     * @return self
     */
    public static function current(): self {
        global $PAGE;
        return self::from_theme($PAGE->theme);
    }

    /**
     * Palette of $theme: CSS cache, then brandcolor of the theme and its parents, then the default.
     *
     * @param \theme_config $theme Theme to read.
     * @return self
     */
    public static function from_theme(\theme_config $theme): self {
        $css = $theme->get_css_cached_content();
        if (is_string($css)) {
            $fromcss = self::parse_css_primary($css);
            if ($fromcss !== null) {
                return new self($fromcss, 'css');
            }
        }
        $brandcolor = self::brand_colour($theme);
        if ($brandcolor !== null) {
            return new self($brandcolor, 'brandcolor');
        }
        return new self(self::DEFAULT_PRIMARY, 'default');
    }

    /**
     * The first valid `brandcolor` of the theme or one of its parents.
     *
     * @param \theme_config $theme Theme to read.
     * @return string|null '#rrggbb' or null.
     */
    private static function brand_colour(\theme_config $theme): ?string {
        $names = array_merge([$theme->name], $theme->parents);
        foreach ($names as $name) {
            $value = get_config('theme_' . $name, 'brandcolor');
            if (!is_string($value)) {
                continue;
            }
            $colour = self::normalize($value);
            if ($colour !== null) {
                return $colour;
            }
        }
        return null;
    }

    /**
     * The `:root` `--primary` or `--bs-primary` value as '#rrggbb', or null.
     *
     * @param string $css Compiled CSS.
     * @return string|null
     */
    public static function parse_css_primary(string $css): ?string {
        preg_match_all('/:root[^{]*\{([^}]*)\}/', $css, $blocks);
        foreach ($blocks[1] as $block) {
            $colour = self::primary_in_block($block);
            if ($colour !== null) {
                return $colour;
            }
        }
        return null;
    }

    /**
     * The primary variable inside one `:root` declaration block, or null.
     *
     * @param string $block Declarations between the braces.
     * @return string|null
     */
    private static function primary_in_block(string $block): ?string {
        if (!preg_match('/(?:^|;)\s*--(?:bs-)?primary\s*:\s*([^;]+)/', $block, $match)) {
            return null;
        }
        return self::normalize($match[1]);
    }

    /**
     * '#abc', '#aabbcc' or 'rgb(r, g, b)' to '#aabbcc'; anything else null.
     *
     * @param string $value Raw colour value.
     * @return string|null
     */
    public static function normalize(string $value): ?string {
        $value = strtolower(trim($value));
        if (preg_match('/^#([0-9a-f])([0-9a-f])([0-9a-f])$/', $value, $m)) {
            return '#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3];
        }
        if (preg_match('/^#[0-9a-f]{6}$/', $value)) {
            return $value;
        }
        if (!preg_match('/^rgb\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})\s*\)$/', $value, $m)) {
            return null;
        }
        $channels = [(int) $m[1], (int) $m[2], (int) $m[3]];
        if (max($channels) > 255) {
            return null;
        }
        return vsprintf('#%02x%02x%02x', $channels);
    }

    /**
     * The primary colour as [r, g, b].
     *
     * @return int[]
     */
    public function primary_rgb(): array {
        $hex = substr($this->primary, 1);
        $pairs = str_split($hex, 2);
        return array_map('hexdec', $pairs);
    }

    /**
     * Text colour on a primary fill: white when it reaches 4.5:1, otherwise near-black.
     *
     * @return int[]
     */
    public function on_primary_rgb(): array {
        if ($this->contrast_with_white() >= self::TEXT_CONTRAST) {
            return self::WHITE_RGB;
        }
        return self::DARK_TEXT_RGB;
    }

    /**
     * Title colour on white paper: the primary when it reaches 3:1, otherwise near-black.
     *
     * @return int[]
     */
    public function title_rgb(): array {
        if ($this->contrast_with_white() >= self::TITLE_CONTRAST) {
            return $this->primary_rgb();
        }
        return self::DARK_TEXT_RGB;
    }

    /**
     * WCAG contrast ratio between the primary and white.
     *
     * @return float
     */
    private function contrast_with_white(): float {
        $rgb = $this->primary_rgb();
        $linear = array_map([self::class, 'linear_channel'], $rgb);
        $luminance = 0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2];
        return 1.05 / ($luminance + 0.05);
    }

    /**
     * One sRGB channel (0-255) in linear light (WCAG relative luminance).
     *
     * @param int $channel Channel value.
     * @return float
     */
    private static function linear_channel(int $channel): float {
        $value = $channel / 255;
        if ($value <= 0.03928) {
            return $value / 12.92;
        }
        return (($value + 0.055) / 1.055) ** 2.4;
    }
}
