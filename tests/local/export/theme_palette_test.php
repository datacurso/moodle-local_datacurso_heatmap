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
 * {@see theme_palette} resolves the theme's primary colour for the downloads: the compiled CSS
 * first, then the theme's (or a parent theme's) brand colour, then Moodle's default blue, and
 * picks a readable text colour on top of it.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\export\theme_palette
 */
final class theme_palette_test extends \advanced_testcase {
    /**
     * Colour values and their normalised form (null = rejected).
     *
     * @return array
     */
    public static function normalize_provider(): array {
        return [
            'short hex upper' => ['#ABC', '#aabbcc'],
            'long hex upper' => ['#0F6CBF', '#0f6cbf'],
            'long hex padded' => ['  #980000 ', '#980000'],
            'rgb' => ['rgb(15, 108, 191)', '#0f6cbf'],
            'rgb no spaces' => ['rgb(152,0,0)', '#980000'],
            'colour name' => ['blue', null],
            'css variable' => ['var(--x)', null],
            'five digit hex' => ['#12345', null],
            'rgb out of range' => ['rgb(300,0,0)', null],
            'rgba' => ['rgba(1,2,3,0.5)', null],
            'empty' => ['', null],
        ];
    }

    /**
     * Only #rgb, #rrggbb and rgb(r, g, b) become a colour.
     *
     * @dataProvider normalize_provider
     * @param string $value Raw value.
     * @param string|null $expected Normalised colour or null.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('normalize_provider')]
    public function test_normalize_accepts_only_hex_and_rgb(string $value, ?string $expected): void {
        $this->assertSame($expected, theme_palette::normalize($value));
    }

    public function test_parse_css_primary_reads_the_root_primary_variable(): void {
        $css = 'body{color:red}:root{--blue:#0f6cbf;--primary:#123456;--secondary:#ced4da}.btn{--primary:#ffffff}';

        $this->assertSame('#123456', theme_palette::parse_css_primary($css));
    }

    public function test_parse_css_primary_reads_the_bootstrap5_variable(): void {
        $css = ':root,[data-bs-theme=light]{--bs-blue:#0f6cbf;--bs-primary: #ABCDEF;}';

        $this->assertSame('#abcdef', theme_palette::parse_css_primary($css));
    }

    public function test_parse_css_primary_returns_null_without_the_variable(): void {
        $this->assertNull(theme_palette::parse_css_primary(':root{--secondary:#ced4da}'));
        $this->assertNull(theme_palette::parse_css_primary(':root{--primary:var(--blue)}'));
        $this->assertNull(theme_palette::parse_css_primary(''));
    }

    public function test_from_theme_prefers_the_compiled_css(): void {
        $this->resetAfterTest();
        set_config('brandcolor', '#980000', 'theme_boost');
        $theme = \theme_config::load('boost');
        $theme->set_css_content_cache(':root{--primary:#123456;}');

        $palette = theme_palette::from_theme($theme);

        $this->assertSame('#123456', $palette->primary);
        $this->assertSame('css', $palette->source);
    }

    public function test_from_theme_falls_back_to_the_brand_colour(): void {
        $this->resetAfterTest();
        set_config('brandcolor', '#980000', 'theme_boost');
        $theme = \theme_config::load('boost');
        $theme->set_css_content_cache('body{color:#000}');

        $palette = theme_palette::from_theme($theme);

        $this->assertSame('#980000', $palette->primary);
        $this->assertSame('brandcolor', $palette->source);
    }

    public function test_from_theme_uses_the_parent_brand_colour(): void {
        $this->resetAfterTest();
        set_config('brandcolor', '#336699', 'theme_boost');
        $theme = \theme_config::load('classic');
        $theme->set_css_content_cache('body{color:#000}');

        $palette = theme_palette::from_theme($theme);

        $this->assertSame('#336699', $palette->primary);
        $this->assertSame('brandcolor', $palette->source);
    }

    public function test_from_theme_falls_back_to_moodle_blue(): void {
        $this->resetAfterTest();
        set_config('brandcolor', '', 'theme_boost');
        $theme = \theme_config::load('boost');
        $theme->set_css_content_cache('body{color:#000}');

        $palette = theme_palette::from_theme($theme);

        $this->assertSame(theme_palette::DEFAULT_PRIMARY, $palette->primary);
        $this->assertSame('#0f6cbf', $palette->primary);
        $this->assertSame('default', $palette->source);
    }

    public function test_from_theme_ignores_an_invalid_brand_colour(): void {
        $this->resetAfterTest();
        set_config('brandcolor', 'javascript:red', 'theme_boost');
        $theme = \theme_config::load('boost');
        $theme->set_css_content_cache('body{color:#000}');

        $palette = theme_palette::from_theme($theme);

        $this->assertSame('#0f6cbf', $palette->primary);
        $this->assertSame('default', $palette->source);
    }

    public function test_current_returns_a_valid_colour(): void {
        $this->resetAfterTest();

        $palette = theme_palette::current();

        $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', $palette->primary);
    }

    public function test_primary_rgb_splits_the_hex_colour(): void {
        $palette = new theme_palette('#980000', 'brandcolor');

        $this->assertSame([152, 0, 0], $palette->primary_rgb());
    }

    /**
     * Primary colours and the text colour expected on top of them.
     *
     * @return array
     */
    public static function on_primary_provider(): array {
        return [
            'moodle blue' => ['#0f6cbf', [255, 255, 255]],
            'buen data red' => ['#980000', [255, 255, 255]],
            'brand yellow' => ['#f2c744', [26, 26, 26]],
            'white' => ['#ffffff', [26, 26, 26]],
        ];
    }

    /**
     * White text when it reaches 4.5:1, otherwise near-black.
     *
     * @dataProvider on_primary_provider
     * @param string $primary Primary colour.
     * @param int[] $expected Text RGB.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('on_primary_provider')]
    public function test_on_primary_rgb_picks_a_readable_text_colour(string $primary, array $expected): void {
        $palette = new theme_palette($primary, 'css');

        $this->assertSame($expected, $palette->on_primary_rgb());
    }

    /**
     * Title colours: the primary when it reaches 3:1 against white, near-black otherwise.
     *
     * @return array
     */
    public static function title_provider(): array {
        return [
            'moodle blue' => ['#0f6cbf', [15, 108, 191]],
            'buen data red' => ['#980000', [152, 0, 0]],
            'brand yellow' => ['#f2c744', [26, 26, 26]],
        ];
    }

    /**
     * A light brand colour never becomes an unreadable title on white paper.
     *
     * @dataProvider title_provider
     * @param string $primary Primary colour.
     * @param int[] $expected Title RGB.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('title_provider')]
    public function test_title_rgb_keeps_titles_readable_on_white(string $primary, array $expected): void {
        $palette = new theme_palette($primary, 'css');

        $this->assertSame($expected, $palette->title_rgb());
    }
}
