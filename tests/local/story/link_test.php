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

namespace local_datacurso_heatmap\local\story;

/**
 * The download link of the course story: a plain URL with short parameters (course, dates, group
 * and format) that an AI model can copy or compose. It carries no secret and no signature: story.php
 * checks the report access of the logged-in user on every request.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\story\link
 */
final class link_test extends \advanced_testcase {
    public function test_a_link_carries_plain_short_parameters(): void {
        $url = link::create(12, '2026-11-01', '2026-11-30', 3, 'pdf');

        $this->assertSame((new \moodle_url('/local/datacurso_heatmap/story.php'))->out(false), $url->out_omit_querystring());
        $this->assertSame(
            ['courseid' => '12', 'from' => '2026-11-01', 'to' => '2026-11-30', 'groupid' => '3', 'format' => 'pdf'],
            $url->params()
        );
    }

    public function test_the_whole_course_group_is_left_out(): void {
        $url = link::create(12, '2026-11-01', '2026-11-30', 0, 'xlsx');

        $this->assertSame(['courseid' => '12', 'from' => '2026-11-01', 'to' => '2026-11-30', 'format' => 'xlsx'], $url->params());
    }

    public function test_a_link_is_short_and_holds_no_token_or_key(): void {
        $this->resetAfterTest();
        $url = link::create(12, '2026-11-01', '2026-11-30', 3, 'pdf')->out(false);

        $this->assertLessThan(140, strlen($url) - strlen((new \moodle_url('/local/datacurso_heatmap/story.php'))->out(false)));
        $this->assertStringNotContainsString('token', $url);
        $this->assertStringNotContainsString('sesskey', $url);
        $this->assertFalse(get_config('local_datacurso_heatmap', 'storykey'), 'No signing key is created any more');
    }

    public function test_an_unknown_format_is_refused(): void {
        $this->expectException(\coding_exception::class);
        link::create(12, '2026-11-01', '2026-11-30', 0, 'docx');
    }
}
