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
 * The signed download link of the course story: bound to one user, course, period, group and
 * format, valid for 24 hours, signed with a site key the plugin creates once.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\story\link
 */
final class link_test extends \advanced_testcase {
    /**
     * The token of a link URL.
     *
     * @param \moodle_url $url Link.
     * @return string
     */
    private function token(\moodle_url $url): string {
        return (string) $url->get_param('token');
    }

    public function test_a_link_round_trips_its_claims(): void {
        $this->resetAfterTest();
        $clock = $this->mock_clock_with_frozen(1795000000);

        $url = link::create(7, 12, 1793509200, 1795582800, 3, 'pdf');
        $claims = link::verify($this->token($url), 7);

        $this->assertStringEndsWith('/local/datacurso_heatmap/story.php', $url->get_path(false));
        $this->assertSame('12', $url->get_param('courseid'));
        $this->assertNull($url->get_param('sesskey'));
        $this->assertSame(['u' => 7, 'c' => 12, 'f' => 1793509200, 't' => 1795582800, 'g' => 3, 'fmt' => 'pdf',
            'exp' => $clock->time() + DAYSECS], $claims);
        $this->assertSame(DAYSECS, link::LIFETIME);
    }

    public function test_the_token_carries_no_name_nor_secret(): void {
        $this->resetAfterTest();
        $url = link::create(7, 12, 1793509200, 1795582800, 0, 'xlsx');

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/', $this->token($url));
        $this->assertStringNotContainsString(get_config('local_datacurso_heatmap', 'storykey'), $url->out(false));
    }

    /**
     * A tampered token.
     *
     * @return array
     */
    public static function tampered_provider(): array {
        return [
            'empty' => [''],
            'no signature' => ['eyJ1Ijo3fQ'],
            'three parts' => ['a.b.c'],
            'bad characters' => ['eyJ1Ijo3fQ.@@@'],
        ];
    }

    /**
     * A malformed token is refused.
     *
     * @dataProvider tampered_provider
     * @param string $token Token.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('tampered_provider')]
    public function test_a_malformed_token_is_refused(string $token): void {
        $this->resetAfterTest();
        $this->expectExceptionMessage(get_string('story:link:invalid', 'local_datacurso_heatmap'));
        link::verify($token, 7);
    }

    public function test_a_changed_claim_breaks_the_signature(): void {
        $this->resetAfterTest();
        $token = $this->token(link::create(7, 12, 1793509200, 1795582800, 0, 'pdf'));
        [, $signature] = explode('.', $token);
        $forged = rtrim(strtr(base64_encode(json_encode(['u' => 7, 'c' => 13, 'f' => 1793509200, 't' => 1795582800,
            'g' => 0, 'fmt' => 'pdf', 'exp' => time() + DAYSECS])), '+/', '-_'), '=');

        $this->expectExceptionMessage(get_string('story:link:invalid', 'local_datacurso_heatmap'));
        link::verify($forged . '.' . $signature, 7);
    }

    public function test_another_user_cannot_use_the_link(): void {
        $this->resetAfterTest();
        $token = $this->token(link::create(7, 12, 1793509200, 1795582800, 0, 'pdf'));

        $this->expectExceptionMessage(get_string('story:link:invalid', 'local_datacurso_heatmap'));
        link::verify($token, 8);
    }

    public function test_an_expired_link_is_refused(): void {
        $this->resetAfterTest();
        $clock = $this->mock_clock_with_frozen(1795000000);
        $token = $this->token(link::create(7, 12, 1793509200, 1795582800, 0, 'pdf'));
        $clock->bump(DAYSECS - 1);
        $this->assertSame(7, link::verify($token, 7)['u']);

        $clock->bump(1);
        $this->expectExceptionMessage(get_string('story:link:expired', 'local_datacurso_heatmap'));
        link::verify($token, 7);
    }

    public function test_a_new_key_invalidates_old_links(): void {
        $this->resetAfterTest();
        $token = $this->token(link::create(7, 12, 1793509200, 1795582800, 0, 'pdf'));
        set_config('storykey', random_string(64), 'local_datacurso_heatmap');

        $this->expectExceptionMessage(get_string('story:link:invalid', 'local_datacurso_heatmap'));
        link::verify($token, 7);
    }

    public function test_the_key_is_created_once_and_kept(): void {
        $this->resetAfterTest();
        unset_config('storykey', 'local_datacurso_heatmap');

        link::create(7, 12, 1793509200, 1795582800, 0, 'pdf');
        $key = get_config('local_datacurso_heatmap', 'storykey');
        link::create(8, 12, 1793509200, 1795582800, 0, 'xlsx');

        $this->assertSame(64, strlen($key));
        $this->assertSame($key, get_config('local_datacurso_heatmap', 'storykey'));
    }

    public function test_an_unknown_format_is_refused_on_both_sides(): void {
        $this->resetAfterTest();
        $this->expectException(\coding_exception::class);
        link::create(7, 12, 1793509200, 1795582800, 0, 'docx');
    }
}
