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

namespace local_datacurso_heatmap;

/**
 * No arrow, triangle or lone dash is ever written as a value: the plugin says "No data" and uses words
 * ("from 40 % to 60 %", "up 20 points"). Date and number ranges keep their en dash.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class no_text_symbols_test extends \advanced_testcase {
    /** @var string Glyphs that never appear in what the plugin writes. */
    private const GLYPHS = '/[→▲▼↑↓]|&[ru]arr;|&darr;|&mdash;|&#(?:9650|9660|8592|8593|8594|8595|8212);/iu';

    /**
     * The language strings of both languages.
     *
     * @return array
     */
    public static function language_provider(): array {
        return [['en'], ['es']];
    }

    /**
     * No string carries an arrow, a triangle or a lone dash.
     *
     * @dataProvider language_provider
     * @param string $lang Language folder.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('language_provider')]
    public function test_language_strings_have_no_symbols(string $lang): void {
        $string = [];
        include(__DIR__ . '/../lang/' . $lang . '/local_datacurso_heatmap.php');
        $found = [];
        foreach ($string as $key => $text) {
            if (preg_match(self::GLYPHS, $text) || trim($text) === '—' || preg_match('/(^|\s)—(\s|$)/u', $text)) {
                $found[] = $key;
            }
        }
        $this->assertSame([], $found);
    }

    /**
     * The code and the templates that build what a user sees write no such symbol.
     */
    public function test_code_and_templates_write_no_symbols(): void {
        $root = dirname(__DIR__);
        $files = [];
        foreach (['classes', 'templates', 'amd/src'] as $folder) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $folder));
            foreach ($iterator as $file) {
                if (
                    $file->isFile() && preg_match('/\.(php|js|mustache)$/', $file->getFilename())
                        && $file->getFilename() !== 'echarts.js'
                ) {
                    $files[] = $file->getPathname();
                }
            }
        }
        $found = [];
        foreach ($files as $path) {
            foreach (file($path) as $number => $line) {
                $code = preg_replace('#^\s*(/?\*|//).*$#u', '', $line);
                $code = preg_replace('#\s//\s.*$#u', '', $code);
                $code = preg_replace('#\{\{!.*?\}\}#u', '', $code);
                if (
                    preg_match(self::GLYPHS, $code) || preg_match('/[\'">]—[\'"<]/u', $code)
                        || preg_match('/\s—\s/u', $code)
                ) {
                    $found[] = substr($path, strlen($root) + 1) . ':' . ($number + 1);
                }
            }
        }
        $this->assertSame([], $found);
    }
}
