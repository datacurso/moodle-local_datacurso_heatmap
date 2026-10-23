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
 * Static, plugin-wide controller contracts (hm45 bench findings on PR institutional-view,
 * 29-sep-2026): PHPUnit never runs a root controller as a real HTTP request (no
 * bootstrap_renderer, no fresh $CFG->libdir includes), so a controller-only bug -- a missing
 * library require, or a renderer type mismatch -- passes every unit test and 404s/500s for a
 * real visitor. These two checks read the controllers' own source instead of executing them,
 * exactly the way {@see view_php_contract_test} already guards view.php.
 *
 * Found and fixed by this same change: export.php (0.9.0, already shipped), institutional_export.php
 * and docs.php all called send_file() with no explicit filelib.php require anywhere in their own
 * request path -- core's setup.php and require_login() only pull it in conditionally (a $cm
 * scheduled for deletion, or an unsafe proxy config), neither of which applies to any of these
 * three controllers. All three were genuinely broken for a real download request (fatal "Call to
 * undefined function send_file()"), not just at theoretical risk.
 *
 * institutional.php separately called {@see \local_datacurso_heatmap\output\institutional_page::export_for_template()}
 * with `$OUTPUT` BEFORE `$OUTPUT->header()`: at that point $OUTPUT is still core's
 * `bootstrap_renderer` proxy, which does not extend `renderer_base`, so the type-hinted parameter
 * threw a TypeError (shown to the visitor as a 404). The fix follows view.php's own
 * `$PAGE->get_renderer('local_datacurso_heatmap')` pattern.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class controller_send_file_contract_test extends \basic_testcase {
    /** @var string[] Root-level controller files, relative to the plugin root. */
    private const CONTROLLERS = [
        'docs.php', 'export.php', 'health.php', 'institutional.php', 'institutional_export.php', 'view.php',
    ];

    /**
     * The source of one root controller.
     *
     * @param string $file Filename, relative to the plugin root.
     * @return string
     */
    private function source(string $file): string {
        return file_get_contents(__DIR__ . '/../' . $file);
    }

    /**
     * Every controller that calls send_file() must require filelib.php itself: core only loads it
     * conditionally (a $cm scheduled for deletion inside require_login(), or an unsafe proxy
     * config in setup.php), so a controller can never rely on it being loaded by something else.
     */
    public function test_every_controller_calling_send_file_requires_filelib(): void {
        foreach (self::CONTROLLERS as $file) {
            $source = $this->source($file);
            if (!str_contains($source, 'send_file(')) {
                continue;
            }
            $this->assertMatchesRegularExpression(
                '/require(?:_once)?\s*\(\s*\$CFG->libdir\s*\.\s*[\'"]\/filelib\.php[\'"]\s*\)/',
                $source,
                "$file calls send_file() but never requires \$CFG->libdir . '/filelib.php' itself."
            );
        }
    }

    /**
     * No controller may pass $OUTPUT into a \templatable::export_for_template() call before
     * $OUTPUT->header(): $OUTPUT is core's bootstrap_renderer proxy until then, which is not a
     * renderer_base and throws a TypeError against any type-hinted parameter. A controller needing
     * a renderer for that call must fetch its own via $PAGE->get_renderer(), same as view.php does
     * for render_report_page().
     */
    public function test_no_controller_passes_output_into_export_for_template(): void {
        foreach (self::CONTROLLERS as $file) {
            $source = $this->source($file);
            $this->assertDoesNotMatchRegularExpression(
                '/export_for_template\s*\(\s*\$OUTPUT\s*\)/',
                $source,
                "$file passes \$OUTPUT into export_for_template() -- fetch \$PAGE->get_renderer(...) instead."
            );
        }
    }

    /**
     * No controller may format text or render anything before it has set the page context:
     * format_text()/format_string() and the renderer all read $PAGE->context, and calling them
     * first dies with "$PAGE->context was not set" (docs.php did exactly that through
     * docs::render(), a 500 on every request).
     */
    public function test_set_context_comes_before_any_text_formatting_or_rendering(): void {
        $formatting = '/docs::render\s*\(|format_text\s*\(|format_string\s*\(|->header\s*\('
            . '|render_from_template\s*\(|->render\s*\(/';
        foreach (self::CONTROLLERS as $file) {
            // Comments are blanked out (same length, so offsets stay comparable): only code counts.
            $source = preg_replace_callback(
                '~/\*.*?\*/|//[^\n]*~s',
                fn(array $match): string => str_repeat(' ', strlen($match[0])),
                $this->source($file)
            );
            $hascontext = preg_match('/\$PAGE->set_context\s*\(/', $source, $context, PREG_OFFSET_CAPTURE);
            if (!preg_match($formatting, $source, $format, PREG_OFFSET_CAPTURE)) {
                continue;
            }
            $this->assertSame(1, $hascontext, "$file formats or renders text but never sets \$PAGE->context.");
            $this->assertLessThan(
                $format[0][1],
                $context[0][1],
                "$file calls {$format[0][0]} before \$PAGE->set_context()."
            );
        }
    }
}
