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

/**
 * The icon of an activity type in a round badge of the theme colour, for the story PDF.
 *
 * The icon is the module's own `pix/monologo.svg`, recoloured to the badge's text colour and
 * drawn with TCPDF's `ImageSVG()`. TCPDF draws simple line icons well (every core module in
 * Moodle 4.5) but not every SVG feature: an icon that uses images, patterns, references or
 * styles, a missing icon, or one TCPDF cannot draw falls back to the first letter of the
 * activity type's name in the badge.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class pdf_icon {
    /** @var string SVG features TCPDF cannot draw reliably. */
    private const UNSUPPORTED = '/<(image|pattern|use|filter|mask|style|clipPath|text|script|foreignObject)\b|url\(/i';

    /** @var string[] Colours of the core icons, replaced by the badge's text colour. */
    private const ICON_COLOURS = ['#212529', 'currentColor', '#000000'];

    /**
     * Draw the badge of an activity type.
     *
     * @param \pdf $pdf Document.
     * @param string $modname Module name (page, quiz...).
     * @param float $x Left of the badge.
     * @param float $y Top of the badge.
     * @param float $size Diameter of the badge.
     * @param theme_palette $palette Accent colours.
     * @return void
     */
    public static function draw(\pdf $pdf, string $modname, float $x, float $y, float $size, theme_palette $palette): void {
        $radius = $size / 2;
        $pdf->SetFillColor(...$palette->primary_rgb());
        $pdf->Circle($x + $radius, $y + $radius, $radius, 0, 360, 'F');
        $svg = self::svg($modname, $palette);
        $drawn = $svg !== null && self::draw_svg($pdf, $svg, $x + $size * 0.2, $y + $size * 0.2, $size * 0.6);
        if (!$drawn) {
            self::initial($pdf, $modname, $x, $y, $size, $palette);
        }
    }

    /**
     * The recoloured icon of a module, or null when it has none TCPDF can draw.
     *
     * @param string $modname Module name.
     * @param theme_palette $palette Accent colours.
     * @return string|null SVG source.
     */
    public static function svg(string $modname, theme_palette $palette): ?string {
        global $CFG;
        if (!preg_match('/^[a-z][a-z0-9_]*$/', $modname)) {
            return null;
        }
        $file = $CFG->dirroot . '/mod/' . $modname . '/pix/monologo.svg';
        if (!is_readable($file)) {
            return null;
        }
        $source = (string) file_get_contents($file);
        if ($source === '' || preg_match(self::UNSUPPORTED, $source)) {
            return null;
        }
        $rgb = $palette->on_primary_rgb();
        $colour = vsprintf('#%02x%02x%02x', $rgb);
        return str_ireplace(self::ICON_COLOURS, $colour, $source);
    }

    /**
     * Draw an SVG icon; false when TCPDF fails on it (its warnings are kept out of the page).
     *
     * @param \pdf $pdf Document.
     * @param string $svg SVG source.
     * @param float $x Left.
     * @param float $y Top.
     * @param float $size Width and height.
     * @return bool
     */
    private static function draw_svg(\pdf $pdf, string $svg, float $x, float $y, float $size): bool {
        $failed = false;
        set_error_handler(function () use (&$failed): bool {
            $failed = true;
            return true;
        });
        try {
            $pdf->ImageSVG('@' . $svg, $x, $y, $size, $size);
        } catch (\Throwable $exception) {
            $failed = true;
        } finally {
            restore_error_handler();
        }
        return !$failed;
    }

    /**
     * The first letter of the activity type's name, centred in the badge.
     *
     * @param \pdf $pdf Document.
     * @param string $modname Module name.
     * @param float $x Left of the badge.
     * @param float $y Top of the badge.
     * @param float $size Diameter of the badge.
     * @param theme_palette $palette Accent colours.
     * @return void
     */
    private static function initial(\pdf $pdf, string $modname, float $x, float $y, float $size, theme_palette $palette): void {
        $name = $modname;
        if (get_string_manager()->string_exists('modulename', 'mod_' . $modname)) {
            $name = get_string('modulename', 'mod_' . $modname);
        }
        $letter = \core_text::strtoupper(\core_text::substr($name, 0, 1));
        $pdf->SetTextColor(...$palette->on_primary_rgb());
        $pdf->SetFont('freesans', 'B', 12);
        $pdf->SetXY($x, $y);
        $pdf->Cell($size, $size, $letter, 0, 0, 'C', false, '', 0, false, 'T', 'M');
    }
}
