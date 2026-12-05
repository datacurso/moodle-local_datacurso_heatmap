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
 * The download link of the course story, handed to an AI assistant: a plain URL with short
 * parameters (`courseid`, `from`, `to`, `groupid` and `format`) that a model can copy and even
 * compose itself. The link carries no secret and no signature, so a wrongly copied or edited
 * link can never reach more than the logged-in user may already download from the report:
 * story.php checks login, the report capability, the availability, the group and the period on
 * every request ({@see request::from_link()}).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class link {
    /** @var string[] Formats a link may ask for. */
    public const FORMATS = ['pdf', 'xlsx'];

    /**
     * Create the link to the story download.
     *
     * @param int $courseid Course id.
     * @param string $from First day of the period, YYYY-MM-DD.
     * @param string $to Last day of the period, YYYY-MM-DD.
     * @param int $groupid Group id; 0 = the default, left out of the link.
     * @param string $format 'pdf' or 'xlsx'.
     * @return \moodle_url
     * @throws \coding_exception On an unknown format.
     */
    public static function create(int $courseid, string $from, string $to, int $groupid, string $format): \moodle_url {
        if (!in_array($format, self::FORMATS, true)) {
            throw new \coding_exception('Unknown story format: ' . $format);
        }
        $params = ['courseid' => $courseid, 'from' => $from, 'to' => $to];
        if ($groupid > 0) {
            $params['groupid'] = $groupid;
        }
        $params['format'] = $format;
        return new \moodle_url('/local/datacurso_heatmap/story.php', $params);
    }
}
