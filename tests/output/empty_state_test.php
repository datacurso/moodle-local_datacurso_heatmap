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

use local_datacurso_heatmap\local\empty_state as cause;

/**
 * {@see empty_state}: the welcome shown by every tab, and the institutional view, when there is
 * no data yet. One template serves all of them; the cause only changes the "why" and the "what to do".
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\output\empty_state
 */
final class empty_state_test extends \advanced_testcase {
    /**
     * Every tab with every cause.
     *
     * @return array
     */
    public static function every_case(): array {
        $cases = [];
        foreach (empty_state::TABS as $tab) {
            foreach (cause::CAUSES as $cause) {
                $cases["$tab / $cause"] = [$tab, $cause];
            }
        }
        return $cases;
    }

    /**
     * Rendered text, without markup.
     *
     * @param string $tab Tab.
     * @param string $cause Cause.
     * @return string
     */
    private function render(string $tab, string $cause): string {
        global $PAGE;
        $this->resetAfterTest();
        $context = empty_state::context($tab, $cause);
        $html = $PAGE->get_renderer('local_datacurso_heatmap')->render_from_template(
            'local_datacurso_heatmap/empty_state',
            $context
        );
        return $html;
    }

    /**
     * No cause, no welcome: a tab with data never gets one.
     */
    public function test_no_cause_no_context(): void {
        $this->assertNull(empty_state::context('map', null));
    }

    /**
     * An unknown tab or cause is a coding error, never a silent blank.
     */
    public function test_unknown_tab_or_cause_is_a_coding_error(): void {
        $this->expectException(\coding_exception::class);
        empty_state::context('nothing', cause::NOSTUDENTS);
    }

    /**
     * The exported data of every tab and cause: flags, texts of the three points and the label of the example.
     *
     * @dataProvider every_case
     * @param string $tab Tab.
     * @param string $cause Cause.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('every_case')]
    public function test_exported_data(string $tab, string $cause): void {
        $this->resetAfterTest();
        set_config('mincohortsize', 7, 'local_datacurso_heatmap');
        $context = empty_state::context($tab, $cause);

        $this->assertSame($tab, $context['tab']);
        $this->assertSame($cause, $context['cause']);
        foreach (empty_state::TABS as $name) {
            $this->assertSame($name === $tab, $context['is' . $name], "is$name");
        }
        $this->assertSame(get_string('empty:' . $tab . ':headline', 'local_datacurso_heatmap'), $context['headline']);
        $this->assertSame(get_string('empty:example', 'local_datacurso_heatmap'), $context['examplelabel']);

        $this->assertCount(3, $context['points']);
        $this->assertSame([1, 2, 3], array_column($context['points'], 'number'));
        $this->assertSame(
            [
                get_string('empty:point:see', 'local_datacurso_heatmap'),
                get_string('empty:point:why', 'local_datacurso_heatmap'),
                get_string('empty:point:todo', 'local_datacurso_heatmap'),
            ],
            array_column($context['points'], 'title')
        );
        $scope = $tab === 'institutional' ? 'inst:' : '';
        $this->assertSame(
            get_string('empty:' . $tab . ':see', 'local_datacurso_heatmap'),
            $context['points'][0]['text']
        );
        $this->assertSame(
            get_string('empty:' . $scope . 'why:' . $cause, 'local_datacurso_heatmap', 7),
            $context['points'][1]['text']
        );
        $this->assertSame(
            get_string('empty:' . $scope . 'todo:' . $cause, 'local_datacurso_heatmap', 7),
            $context['points'][2]['text']
        );
        foreach ($context['points'] as $point) {
            $this->assertStringNotContainsString('[[', $point['text']);
            $this->assertNotSame('', $point['text']);
        }
        $this->assertArrayNotHasKey('helpurl', $context, 'The guide cannot be opened by teachers: no link.');
    }

    /**
     * The minimum group size of the site is the number in the texts, never a fixed 5.
     */
    public function test_the_minimum_group_size_is_in_the_text(): void {
        $this->resetAfterTest();
        set_config('mincohortsize', 9, 'local_datacurso_heatmap');
        $few = empty_state::context('map', cause::FEWSTUDENTS);
        $this->assertStringContainsString('9', $few['points'][1]['text']);
        $privacy = empty_state::context('map', cause::PRIVACY);
        $this->assertStringContainsString('9', $privacy['points'][2]['text']);
    }

    /**
     * The template renders with the exported data of every tab and cause: the headline, the numbered
     * points, the example drawing of ITS tab only and its label.
     *
     * @dataProvider every_case
     * @param string $tab Tab.
     * @param string $cause Cause.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('every_case')]
    public function test_template_renders_every_case(string $tab, string $cause): void {
        $context = empty_state::context($tab, $cause);
        $html = $this->render($tab, $cause);

        $this->assertStringContainsString('data-region="empty-state"', $html);
        $this->assertStringContainsString('data-tab="' . $tab . '"', $html);
        $this->assertStringContainsString('data-cause="' . $cause . '"', $html);
        $this->assertStringContainsString(s($context['headline']), $html);
        $this->assertStringContainsString(s($context['examplelabel']), $html);
        foreach ($context['points'] as $point) {
            $this->assertStringContainsString(s($point['title']), $html);
            $this->assertStringContainsString(s($point['text']), $html);
        }
        $this->assertSame(3, substr_count($html, 'data-region="empty-state-point"'));
        $this->assertSame(1, substr_count($html, 'data-region="empty-state-example"'), 'one drawing');
        $this->assertStringContainsString('data-example="' . $tab . '"', $html);
        $this->assertStringNotContainsString('[[', $html);
        $this->assertStringNotContainsString('<a ', $html, 'No guide link: teachers cannot open it.');
    }
}
