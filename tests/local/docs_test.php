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
 * Tests for the admin-only docs viewer (student-consent change, task 2): access control, the
 * doc-key whitelist, and rendering.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\docs
 */
final class docs_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * Require access denies a non admin.
     *
     * Case: MDL-INT-043.
     * Case: MDL-INT-038.
     */
    public function test_require_access_denies_a_non_admin(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        $this->expectException(\required_capability_exception::class);
        docs::require_access();
    }

    /**
     * Require access allows a site admin.
     *
     * Case: MDL-INT-043.
     */
    public function test_require_access_allows_a_site_admin(): void {
        $this->setAdminUser();
        docs::require_access();
        // No exception: reaching here is the assertion.
        $this->assertTrue(true);
    }

    public function test_resolve_rejects_anything_outside_the_whitelist(): void {
        $this->expectException(\moodle_exception::class);
        docs::resolve('evil-payload');
    }

    public function test_resolve_rejects_path_traversal_attempts(): void {
        $this->expectException(\moodle_exception::class);
        docs::resolve('../../../../etc/passwd');
    }

    /**
     * Resolve returns the requested language file when shipped.
     *
     * Case: MDL-INT-043.
     *
     * @dataProvider allowed_docs_provider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('allowed_docs_provider')]
    public function test_resolve_finds_the_requested_language_file(string $doc): void {
        $resolved = docs::resolve($doc, 'es');
        $this->assertSame('es', $resolved['lang']);
        $this->assertFileExists($resolved['path']);
    }

    /**
     * Resolve falls back to English for an unshipped language.
     *
     * Case: MDL-INT-043.
     *
     * @dataProvider allowed_docs_provider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('allowed_docs_provider')]
    public function test_resolve_falls_back_to_english_for_an_unshipped_language(string $doc): void {
        $resolved = docs::resolve($doc, 'fr');
        $this->assertSame('en', $resolved['lang']);
        $this->assertFileExists($resolved['path']);
    }

    /**
     * Rendered documents include the legal disclaimer.
     *
     * Case: MDL-INT-043.
     *
     * @dataProvider allowed_docs_provider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('allowed_docs_provider')]
    public function test_render_renders_the_disclaimer(string $doc): void {
        $rendered = docs::render($doc, 'en');
        $this->assertStringContainsString('legal advice', $rendered['html']);
    }

    public function test_title_key_strips_dashes(): void {
        $this->assertSame('docs:title:consentnotice', docs::title_key('consent-notice'));
        $this->assertSame('docs:title:dpiatemplate', docs::title_key('dpia-template'));
    }

    /**
     * Documents that may be served.
     *
     * @return array<string, array{0:string}>
     */
    public static function allowed_docs_provider(): array {
        return [
            'consent-notice' => ['consent-notice'],
            'dpia-template' => ['dpia-template'],
        ];
    }

    /**
     * Each document, in both languages, starts by warning that it is a general template and not
     * legal advice, and is served as a Markdown file for download.
     *
     * Case: MDL-INT-043.
     */
    public function test_each_document_starts_with_the_template_warning_and_is_markdown(): void {
        global $CFG;
        $starts = [
            'en' => 'This is a general template, not legal advice.',
            'es' => 'Esta es una plantilla general, no asesoría legal.',
        ];
        foreach (docs::ALLOWED as $doc) {
            foreach ($starts as $lang => $start) {
                $resolved = docs::resolve($doc, $lang);
                $this->assertStringEndsWith('.md', $resolved['path']);
                $this->assertStringStartsWith($start, file_get_contents($resolved['path']), "$doc/$lang");
            }
        }
        $page = file_get_contents($CFG->dirroot . '/local/datacurso_heatmap/docs.php');
        $this->assertStringContainsString("'text/markdown'", $page);
        $this->assertStringContainsString("optional_param('download'", $page);
    }

    /**
     * The DPIA and the consent notice list exactly the signals the plugin records: neither
     * describes the page clicks that 1.0.2 no longer collects.
     *
     * Case: MDL-INT-043.
     */
    public function test_documents_do_not_describe_page_clicks(): void {
        $forbidden = [
            'dpia-template' => ['en' => 'a count of clicks on the page', 'es' => 'la cantidad de clics en la página'],
            'consent-notice' => ['en' => 'how many times you click', 'es' => 'cuántas veces hace clic'],
        ];
        $failures = [];
        foreach ($forbidden as $doc => $phrases) {
            foreach ($phrases as $lang => $phrase) {
                $text = \core_text::strtolower(file_get_contents(docs::resolve($doc, $lang)['path']));
                if (str_contains($text, $phrase) || preg_match('/^- \*\*click\*\*/m', $text)) {
                    $failures[] = "$doc/$lang";
                }
            }
        }
        $this->assertSame([], $failures, 'documents still describe page clicks');
    }

    /**
     * A user with a Spanish variant, such as Mexican Spanish, gets the documents in Spanish; English
     * stays English and a language without its own or base version gets English.
     *
     * Case: MDL-INT-043.
     */
    public function test_spanish_variant_gets_the_spanish_document(): void {
        foreach (docs::ALLOWED as $doc) {
            $this->assertSame('es', docs::resolve($doc, 'es_mx')['lang'], $doc);
            $this->assertSame('es', docs::resolve($doc, 'es_co')['lang'], $doc);
            $this->assertSame('en', docs::resolve($doc, 'en')['lang'], $doc);
            $this->assertSame('en', docs::resolve($doc, 'fr_ca')['lang'], $doc);
        }
    }
}
