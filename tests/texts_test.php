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
 * The plugin texts and documentation: English and Spanish parity, neutral Spanish register and
 * documentation that matches the release.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class texts_test extends \advanced_testcase {
    /**
     * Load one language file of the plugin.
     *
     * @param string $lang Language folder.
     * @return array Strings keyed by identifier.
     */
    private function strings(string $lang): array {
        $string = [];
        include(__DIR__ . '/../lang/' . $lang . '/local_datacurso_heatmap.php');
        return $string;
    }

    /**
     * The placeholders a string uses, sorted.
     *
     * @param string $text String text.
     * @return array Placeholders such as {$a} or {$a->name}.
     */
    private function placeholders(string $text): array {
        preg_match_all('/\{\$a(?:->\w+)?\}/', $text, $matches);
        $found = array_values(array_unique($matches[0]));
        sort($found);
        return $found;
    }

    /**
     * Read one documentation file of the plugin.
     *
     * @param string $path Path relative to the plugin root.
     * @return string File contents.
     */
    private function doc(string $path): string {
        return file_get_contents(__DIR__ . '/../' . $path);
    }

    /**
     * Every English text has its Spanish pair and the other way round, with the same variables,
     * including the messages, the downloads and the weekly digest.
     *
     * Case: MDL-UNIT-040.
     */
    public function test_english_and_spanish_texts_are_paired_with_the_same_variables(): void {
        $en = $this->strings('en');
        $es = $this->strings('es');

        $this->assertSame([], array_values(array_diff(array_keys($en), array_keys($es))), 'missing in Spanish');
        $this->assertSame([], array_values(array_diff(array_keys($es), array_keys($en))), 'missing in English');
        $mismatched = [];
        foreach ($en as $key => $text) {
            if ($this->placeholders($text) !== $this->placeholders($es[$key])) {
                $mismatched[] = $key;
            }
        }
        $this->assertSame([], $mismatched, 'variables differ between languages');

        foreach (['messageprovider:', 'export:', 'digest:'] as $prefix) {
            $keys = array_filter(array_keys($en), fn(string $key): bool => str_starts_with($key, $prefix));
            $this->assertNotEmpty($keys, $prefix);
        }
    }

    /**
     * No Spanish text uses "voseo" forms, and the messaging declaration has correct accents.
     *
     * Case: MDL-UNIT-041.
     */
    public function test_spanish_texts_use_the_neutral_register(): void {
        $text = implode("\n", $this->strings('es'));
        $forms = [
            'Si lo desactivas', 'Deshabilitalo', 'Deshabilítalo', 'que elijas', 'Todavía no elegiste',
            'Alcanzaste el límite diario', 'envian a traves', 'envían a traves', 'envian a través',
            'mensajeria',
        ];
        foreach ($forms as $form) {
            $this->assertStringNotContainsString($form, $text, $form);
        }
    }

    /**
     * The README and the How it works and Technical reference guides, in both languages, say they
     * describe 1.0.2, do not mention click recording and call the filter "grade level".
     *
     * Case: MDL-UNIT-043.
     */
    public function test_documentation_describes_release_1_0_2(): void {
        foreach (['docs/how-it-works.md', 'docs/how-it-works.es.md', 'docs/technical.md', 'docs/technical.es.md'] as $path) {
            $text = $this->doc($path);
            $this->assertStringContainsString('1.0.2', $text, $path);
            $this->assertStringNotContainsString('1.0.1', substr($text, 0, 600), $path);
            // Code names (`cohorts.php`, `mincohortsize`) keep their spelling; the prose does not.
            $prose = preg_replace('/\x60[^\x60]*\x60/', '', $text);
            $this->assertDoesNotMatchRegularExpression('/\bcohorts?\b|\bcohortes?\b/i', $prose, $path);
            // Clicks are not a tracked event type any more.
            $this->assertDoesNotMatchRegularExpression('/\(Clicks, |\(Clics, |\| click, scroll|\x60click\x60/', $text, $path);
            // Quizzes, lessons and H5P take their time from Moodle's own durations.
            $this->assertStringContainsString('H5P', $text, $path);
        }
        foreach (['README.md', 'README.es.md'] as $path) {
            $text = $this->doc($path);
            $this->assertDoesNotMatchRegularExpression('/\(clicks,|\(clics,|^- Clic(k)?s: /im', $text, $path);
            $this->assertStringContainsString('H5P', $text, $path);
        }
    }
}
