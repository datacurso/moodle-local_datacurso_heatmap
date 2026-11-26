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

namespace local_datacurso_heatmap\output;

use local_datacurso_heatmap\local\docs;

/**
 * The documentation page is a renderable with its own template: the formatted guide and a
 * Moodle button to download it, no HTML printed by docs.php.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\output\docs_page
 */
final class docs_page_test extends \advanced_testcase {
    /**
     * The export carries the already formatted guide and the download URL.
     */
    public function test_export_carries_the_formatted_guide_and_the_download_url(): void {
        global $PAGE;
        $this->resetAfterTest();
        $PAGE->set_context(\context_system::instance());
        $rendered = docs::render('consent-notice', 'en');

        $context = (new docs_page('consent-notice', $rendered['html']))->export_for_template($PAGE->get_renderer('core'));

        $this->assertSame($rendered['html'], $context['contenthtml']);
        $expected = new \moodle_url('/local/datacurso_heatmap/docs.php', ['doc' => 'consent-notice', 'download' => 1]);
        $this->assertSame($expected->out(false), $context['downloadurl']);
    }

    /**
     * The page renders through its template: the guide, then a secondary download button.
     */
    public function test_page_renders_the_guide_and_a_download_button(): void {
        global $PAGE;
        $this->resetAfterTest();
        $PAGE->set_url('/local/datacurso_heatmap/docs.php');
        $PAGE->set_context(\context_system::instance());
        $renderer = $PAGE->get_renderer('local_datacurso_heatmap');

        $html = $renderer->render(new docs_page('consent-notice', '<p>Guide text</p>'));

        $content = '~<div class="local-datacurso-heatmap-docs-content">\s*<p>Guide text</p>\s*</div>~';
        $this->assertMatchesRegularExpression($content, $html);
        $button = '~<a href="[^"]*docs\.php\?doc=consent-notice&amp;download=1" class="btn btn-secondary">~';
        $this->assertMatchesRegularExpression($button, $html);
        $this->assertStringContainsString(get_string('docs:download', 'local_datacurso_heatmap'), $html);
    }
}
