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

namespace local_datacurso_heatmap\local\ai;

/**
 * Who may use the AI analysis of the report.
 *
 * The site administrator decides with two settings, both off by default: one for the course
 * report (teachers in their courses) and one for the institutional view. A site administrator
 * always has the AI analysis. These checks come on top of the report capabilities, never
 * instead of them: the caller still checks `viewreport` or `viewinstitutional`.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class ai_access {
    /** @var string Plugin component holding the settings. */
    private const COMPONENT = 'local_datacurso_heatmap';

    /**
     * Whether the administrator enabled the AI analysis of the course report.
     *
     * @return bool
     */
    public static function course_enabled(): bool {
        return (bool) get_config(self::COMPONENT, 'aicourseenabled');
    }

    /**
     * Whether the administrator enabled the AI analysis of the institutional view.
     *
     * @return bool
     */
    public static function institutional_enabled(): bool {
        return (bool) get_config(self::COMPONENT, 'aiinstitutionalenabled');
    }

    /**
     * Whether a user may use the AI analysis of the course report.
     *
     * @param int|null $userid User id, or null for the current user.
     * @return bool
     */
    public static function allows_course(?int $userid = null): bool {
        if (self::is_admin($userid)) {
            return true;
        }
        return self::course_enabled();
    }

    /**
     * Whether a user may use the AI analysis of the institutional view.
     *
     * @param int|null $userid User id, or null for the current user.
     * @return bool
     */
    public static function allows_institutional(?int $userid = null): bool {
        if (self::is_admin($userid)) {
            return true;
        }
        return self::institutional_enabled();
    }

    /**
     * Refuse the AI analysis of the course report to the current user unless it is allowed.
     *
     * @return void
     * @throws \moodle_exception ai:disabled
     */
    public static function require_course(): void {
        if (!self::allows_course()) {
            throw new \moodle_exception('ai:disabled', 'local_datacurso_heatmap');
        }
    }

    /**
     * Refuse the AI analysis of the institutional view to the current user unless it is allowed.
     *
     * @return void
     * @throws \moodle_exception ai:disabled
     */
    public static function require_institutional(): void {
        if (!self::allows_institutional()) {
            throw new \moodle_exception('ai:disabled', 'local_datacurso_heatmap');
        }
    }

    /**
     * The prompt the report suggests in the AI assistant: the administrator's text, or the default
     * text in the user's language when the setting is empty.
     *
     * @return string
     */
    public static function suggested_prompt(): string {
        $stored = trim((string) get_config(self::COMPONENT, 'aiprompt'));
        if ($stored !== '') {
            return $stored;
        }
        return get_string('setting:aiprompt_default', self::COMPONENT);
    }

    /**
     * Whether the user is a site administrator.
     *
     * @param int|null $userid User id, or null for the current user.
     * @return bool
     */
    private static function is_admin(?int $userid): bool {
        global $USER;
        $checked = $userid;
        if ($checked === null) {
            $current = $USER->id ?? 0;
            $checked = (int) $current;
        }
        if ($checked <= 0) {
            return false;
        }
        return is_siteadmin($checked);
    }
}
