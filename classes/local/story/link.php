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
 * The signed download link of the course story, handed to an AI assistant instead of a session
 * key: the assistant's answer reaches the model and stays in the chat history, so the link must
 * carry nothing the site uses to authenticate anybody.
 *
 * The token is `base64url(json claims) . '.' . base64url(hmac_sha256(claims part, key))`. The
 * claims bind the link to one user, course, period, group and format and give its expiry; they
 * hold only ids, timestamps and the format. The key is an internal plugin setting created once
 * with {@see random_string()}; replacing it invalidates every link. A link only lets its own user
 * download, after logging in, and story.php checks the report access again on every download.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class link {
    /** @var int How long a link works, in seconds. */
    public const LIFETIME = DAYSECS;

    /** @var string[] Formats a link may ask for. */
    public const FORMATS = ['pdf', 'xlsx'];

    /** @var string Plugin setting that holds the signing key. */
    private const KEY_SETTING = 'storykey';

    /** @var int Length of the signing key. */
    private const KEY_LENGTH = 64;

    /** @var string Shape of a token: two base64url parts. */
    private const TOKEN_PATTERN = '/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/';

    /** @var string[] Integer claims. */
    private const INT_CLAIMS = ['u', 'c', 'f', 't', 'g', 'exp'];

    /**
     * Create a signed link to the story download.
     *
     * @param int $userid User the link is for.
     * @param int $courseid Course id.
     * @param int $from Inclusive start of the period (Unix timestamp).
     * @param int $to Exclusive end of the period (Unix timestamp).
     * @param int $groupid Group id; 0 = whole course.
     * @param string $format 'pdf' or 'xlsx'.
     * @return \moodle_url
     * @throws \coding_exception On an unknown format.
     */
    public static function create(int $userid, int $courseid, int $from, int $to, int $groupid, string $format): \moodle_url {
        if (!in_array($format, self::FORMATS, true)) {
            throw new \coding_exception('Unknown story format: ' . $format);
        }
        $now = self::now();
        $claims = ['u' => $userid, 'c' => $courseid, 'f' => $from, 't' => $to, 'g' => $groupid, 'fmt' => $format,
            'exp' => $now + self::LIFETIME];
        $json = json_encode($claims);
        $payload = self::encode($json);
        $signature = self::sign($payload);
        $token = $payload . '.' . $signature;
        return new \moodle_url('/local/datacurso_heatmap/story.php', ['courseid' => $courseid, 'token' => $token]);
    }

    /**
     * Check a token for one user and return its claims.
     *
     * @param string $token Token from the link.
     * @param int $userid Logged-in user.
     * @return array{u: int, c: int, f: int, t: int, g: int, fmt: string, exp: int}
     * @throws \moodle_exception When the token is malformed, forged, for another user or expired.
     */
    public static function verify(string $token, int $userid): array {
        if (!preg_match(self::TOKEN_PATTERN, $token)) {
            throw self::invalid();
        }
        [$payload, $signature] = explode('.', $token);
        $expected = self::sign($payload);
        if (!hash_equals($expected, $signature)) {
            throw self::invalid();
        }
        $claims = self::claims($payload);
        if ($claims['u'] !== $userid) {
            throw self::invalid();
        }
        if ($claims['exp'] <= self::now()) {
            throw new \moodle_exception('story:link:expired', 'local_datacurso_heatmap');
        }
        return $claims;
    }

    /**
     * The claims of a correctly signed payload, with their types checked.
     *
     * @param string $payload Claims part of the token.
     * @return array
     * @throws \moodle_exception When a claim is missing or has the wrong type.
     */
    private static function claims(string $payload): array {
        $json = self::decode($payload);
        $claims = json_decode($json, true);
        if (!is_array($claims) || !in_array($claims['fmt'] ?? null, self::FORMATS, true)) {
            throw self::invalid();
        }
        $ints = array_intersect_key($claims, array_flip(self::INT_CLAIMS));
        $valid = array_filter($ints, 'is_int');
        if (count($valid) !== count(self::INT_CLAIMS)) {
            throw self::invalid();
        }
        return ['u' => $claims['u'], 'c' => $claims['c'], 'f' => $claims['f'], 't' => $claims['t'], 'g' => $claims['g'],
            'fmt' => $claims['fmt'], 'exp' => $claims['exp']];
    }

    /**
     * Base64url signature of a payload.
     *
     * @param string $payload Claims part of the token.
     * @return string
     */
    private static function sign(string $payload): string {
        $key = self::key();
        $mac = hash_hmac('sha256', $payload, $key, true);
        return self::encode($mac);
    }

    /**
     * The signing key, created once.
     *
     * @return string
     */
    private static function key(): string {
        $key = (string) get_config('local_datacurso_heatmap', self::KEY_SETTING);
        if (strlen($key) >= self::KEY_LENGTH) {
            return $key;
        }
        $key = random_string(self::KEY_LENGTH);
        set_config(self::KEY_SETTING, $key, 'local_datacurso_heatmap');
        return $key;
    }

    /**
     * Base64url without padding.
     *
     * @param string $bytes Bytes.
     * @return string
     */
    private static function encode(string $bytes): string {
        $base64 = base64_encode($bytes);
        $url = strtr($base64, '+/', '-_');
        return rtrim($url, '=');
    }

    /**
     * Decode base64url.
     *
     * @param string $text Base64url text.
     * @return string
     */
    private static function decode(string $text): string {
        $base64 = strtr($text, '-_', '+/');
        return (string) base64_decode($base64);
    }

    /**
     * The current time, from the clock tests can freeze.
     *
     * @return int
     */
    private static function now(): int {
        $clock = \core\di::get(\core\clock::class);
        return $clock->time();
    }

    /**
     * The "invalid link" error.
     *
     * @return \moodle_exception
     */
    private static function invalid(): \moodle_exception {
        return new \moodle_exception('story:link:invalid', 'local_datacurso_heatmap');
    }
}
