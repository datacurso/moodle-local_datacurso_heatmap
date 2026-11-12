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
 * Combined per-request tracking gate: course availability first, then the user's consent.
 *
 * The order matters: a disabled course always answers errornotavailable, so a client is never told
 * about a consent state for a course the heatmap does not run in.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class trackable {
    /**
     * Whether a user's interactions in a course may be tracked.
     *
     * @param int $userid User id.
     * @param int $courseid Course id.
     * @param ?int $categoryid Course category id, see {@see availability::is_enabled()}.
     * @return bool
     */
    public static function is_trackable(int $userid, int $courseid, ?int $categoryid = null): bool {
        return availability::is_enabled($courseid, $categoryid) && consent::is_consented($userid, $courseid, $categoryid);
    }

    /**
     * Throw when a user's interactions in a course may not be tracked.
     *
     * @param int $userid User id.
     * @param int $courseid Course id.
     * @param ?int $categoryid Course category id, see {@see availability::is_enabled()}.
     * @return void
     * @throws \moodle_exception errornotavailable, then errornoconsent.
     */
    public static function require_trackable(int $userid, int $courseid, ?int $categoryid = null): void {
        availability::require_enabled($courseid, $categoryid);
        consent::require_consented($userid, $courseid, $categoryid);
    }
}
