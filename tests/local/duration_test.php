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
 * {@see duration} writes a time span with the singular or plural of each unit, in the report's
 * own strings, so a language pack that gives the plural for both forms cannot break a sentence.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\duration
 * @covers \local_datacurso_heatmap\local\report
 */
final class duration_test extends \advanced_testcase {
    /**
     * Durations and their English text.
     *
     * @return array
     */
    public static function english_provider(): array {
        return [
            'one second' => [1, '1 second'],
            'seconds' => [45, '45 seconds'],
            'one minute one second' => [61, '1 minute 1 second'],
            'minutes and seconds' => [90, '1 minute 30 seconds'],
            'whole minutes' => [240, '4 minutes'],
            'one hour' => [3600, '1 hour'],
            'hours and minutes, seconds left out' => [7322, '2 hours 2 minutes'],
            'days and hours' => [2 * 86400 + 16 * 3600 + 20 * 60, '2 days 16 hours'],
            'one day, minutes left out' => [86400 + 60, '1 day'],
            'days' => [3 * 86400, '3 days'],
        ];
    }

    /**
     * English reads in full words, like Spanish: the two largest units, the second only when not zero.
     *
     * @dataProvider english_provider
     * @param int $seconds Seconds.
     * @param string $expected Text.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('english_provider')]
    public function test_english_uses_singular_and_plural(int $seconds, string $expected): void {
        $this->assertSame($expected, duration::format($seconds));
        $this->assertSame($expected, report::format_duration($seconds));
    }

    public function test_zero_and_negative_are_zero_minutes(): void {
        $zero = get_string('duration:zero', 'local_datacurso_heatmap');
        $this->assertSame('0 minutes', $zero, 'the same long form as every other duration');
        $this->assertSame($zero, duration::format(0));
        $this->assertSame($zero, duration::format(-5));
    }

    public function test_spanish_uses_the_singular_for_one(): void {
        global $CFG;
        $this->resetAfterTest();
        $dir = $CFG->langotherroot . '/es';
        make_writable_directory($dir);
        // A Spanish pack that, like the real one, gives "segundos" for the singular "sec" too.
        file_put_contents($dir . '/langconfig.php', "<?php\n\$string['thislanguage'] = 'Español';\n"
            . "\$string['thislanguageint'] = 'Spanish';\n\$string['parentlanguage'] = '';\n");
        file_put_contents($dir . '/moodle.php', "<?php\n\$string['sec'] = 'segundos';\n\$string['min'] = 'minutos';\n");
        get_string_manager()->reset_caches(true);
        force_current_language('es');
        try {
            $texts = [duration::format(241), duration::format(60), duration::format(3661), duration::format(130)];
        } finally {
            force_current_language('');
        }
        $this->assertSame(['4 minutos 1 segundo', '1 minuto', '1 hora 1 minuto', '2 minutos 10 segundos'], $texts);
    }
}
