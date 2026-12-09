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

namespace local_datacurso_heatmap\external;

/**
 * The descriptions of the web service functions are what an assistant reads to pick one.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class service_descriptions_test extends \basic_testcase {
    /** @var int Shortest description of a function an assistant may call. */
    private const MIN_ASSISTANT_LENGTH = 350;

    /** @var int Shortest description of a function that only the report page calls. */
    private const MIN_PAGE_LENGTH = 200;

    /** @var string[] Functions only the report page and its tracker call. */
    private const PAGE_ONLY = [
        'local_datacurso_heatmap_request_refresh',
        'local_datacurso_heatmap_get_refresh_status',
        'local_datacurso_heatmap_get_snapshot_status',
        'local_datacurso_heatmap_get_intervention_recipients',
        'local_datacurso_heatmap_send_intervention',
        'local_datacurso_heatmap_save_visits',
    ];

    /**
     * The declared functions.
     *
     * @return array
     */
    private function functions(): array {
        $functions = [];
        require(__DIR__ . '/../../db/services.php');
        return $functions;
    }

    public function test_every_description_says_what_it_answers_when_to_use_it_and_its_limits(): void {
        foreach ($this->functions() as $name => $declaration) {
            $text = $declaration['description'];
            $min = in_array($name, self::PAGE_ONLY, true) ? self::MIN_PAGE_LENGTH : self::MIN_ASSISTANT_LENGTH;
            $this->assertGreaterThanOrEqual($min, strlen($text), "$name is too short");
            $this->assertStringContainsString('Use it when', $text, "$name has no 'Use it when' guidance");
            $this->assertStringContainsString('Does not', $text, "$name does not say what it does not do");
            $this->assertStringContainsString('Keywords:', $text, "$name has no keywords");
        }
    }

    public function test_the_page_only_functions_tell_an_assistant_not_to_call_them(): void {
        $functions = $this->functions();
        foreach (self::PAGE_ONLY as $name) {
            $this->assertArrayHasKey($name, $functions);
            $this->assertStringContainsString('Page only', $functions[$name]['description'], $name);
            $this->assertStringContainsString('assistant must not call it', $functions[$name]['description'], $name);
        }
    }

    public function test_the_assistant_functions_do_not_claim_to_be_page_only(): void {
        foreach ($this->functions() as $name => $declaration) {
            if (!in_array($name, self::PAGE_ONLY, true)) {
                $this->assertStringNotContainsString('Page only', $declaration['description'], $name);
            }
        }
    }

    public function test_the_assistant_functions_give_the_english_and_spanish_words_of_a_teacher(): void {
        foreach ($this->functions() as $name => $declaration) {
            if (in_array($name, self::PAGE_ONLY, true)) {
                continue;
            }
            $keywords = substr($declaration['description'], (int) strpos($declaration['description'], 'Keywords:'));
            $this->assertMatchesRegularExpression('/[áéíóúñ]|estudiantes|curso|actividad|periodo|hora/iu', $keywords, $name);
        }
    }
}
