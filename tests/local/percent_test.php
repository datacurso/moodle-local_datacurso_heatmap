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

namespace local_datacurso_heatmap\local;

/**
 * {@see percent} writes every percentage of the report the same way: the number with the decimal
 * separator of the user's language and the percent sign of that language ("95 %" in Spanish).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\percent
 */
final class percent_test extends \advanced_testcase {
    /**
     * English: no space before the sign, a dot for decimals.
     */
    public function test_english_format(): void {
        $this->assertSame('95%', percent::format(95));
        $this->assertSame('95%', percent::format(94.6));
        $this->assertSame('100.0%', percent::format(100, 1));
        $this->assertSame('+125%', percent::signed(125));
        $this->assertSame('−20%', percent::signed(-20));
        $this->assertSame('0%', percent::signed(0));
        $this->assertSame('0%', percent::excel_format(0));
        $this->assertSame('0.0%', percent::excel_format(1));
    }

    /**
     * Spanish: a space before the sign and a decimal comma, in the text and in the Excel format.
     */
    public function test_spanish_format(): void {
        $this->resetAfterTest();
        $this->install_spanish();
        force_current_language('es');
        try {
            $texts = [percent::format(95), percent::format(100, 1), percent::signed(125), percent::signed(-7.5, 1),
                percent::excel_format(0), percent::excel_format(1)];
        } finally {
            force_current_language('');
        }
        $this->assertSame(['95 %', '100,0 %', '+125 %', '−7,5 %', '0 %', '0.0 %'], $texts);
    }

    /**
     * Strings that show a percentage receive it already formatted: no string glues "%" to a
     * placeholder, so the screen, the PDF and the Excel text cannot drift apart again.
     */
    public function test_no_string_glues_the_sign_to_a_placeholder(): void {
        foreach (['en', 'es'] as $lang) {
            $string = [];
            include(__DIR__ . '/../../lang/' . $lang . '/local_datacurso_heatmap.php');
            $glued = [];
            foreach ($string as $key => $text) {
                if ($key === 'percent' || str_starts_with($key, 'setting') || str_starts_with($key, 'health:')) {
                    continue;
                }
                $literal = $lang === 'es' && preg_match('/\d%/u', $text);
                if ($literal || preg_match('/\{\$a(->\w+)?\}\s?%/u', $text)) {
                    $glued[] = $key;
                }
            }
            $this->assertSame([], $glued, $lang);
        }
    }

    /**
     * A Spanish language pack with the decimal comma of the real one.
     */
    private function install_spanish(): void {
        global $CFG;
        $dir = $CFG->langotherroot . '/es';
        make_writable_directory($dir);
        file_put_contents($dir . '/langconfig.php', "<?php\n\$string['thislanguage'] = 'Español';\n"
            . "\$string['thislanguageint'] = 'Spanish';\n\$string['parentlanguage'] = '';\n"
            . "\$string['decsep'] = ',';\n\$string['thousandssep'] = '.';\n");
        get_string_manager()->reset_caches(true);
    }
}
