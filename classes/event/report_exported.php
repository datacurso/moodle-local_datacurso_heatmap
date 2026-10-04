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

namespace local_datacurso_heatmap\event;

defined('MOODLE_INTERNAL') || die();

/**
 * Fired once a teacher/manager successfully downloads a report export (spec: "Optional
 * report_exported event"). Read-only (`crud` 'r'): a download changes nothing, it only reads.
 * Absence of any listener never affects the download itself (design: fire-and-forget, after the
 * file is already produced) -- see {@see \local_datacurso_heatmap\local\export\request::handle()}.
 *
 * No `db/events.php` entry is needed: that file only registers OBSERVERS for events this plugin
 * listens to, never events it merely triggers (verified against this plugin's own db/events.php,
 * which holds nothing but the `$observers` array).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class report_exported extends \core\event\base {
    /**
     * Init method, called from parent constructor.
     *
     * @return void
     */
    protected function init(): void {
        $this->data['crud'] = 'r';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
    }

    /**
     * Localized event name.
     *
     * @return string
     */
    public static function get_name(): string {
        return get_string('event:reportexported', 'local_datacurso_heatmap');
    }

    /**
     * Non-localized event description for the site log.
     *
     * @return string
     */
    public function get_description(): string {
        return "The user with id '{$this->userid}' exported the '{$this->other['tab']}' heatmap " .
            "report as '{$this->other['format']}' for the course with id '{$this->courseid}'.";
    }

    /**
     * URL this event links to from the site logs.
     *
     * @return \moodle_url
     */
    public function get_url(): \moodle_url {
        return new \moodle_url('/local/datacurso_heatmap/view.php', ['courseid' => $this->courseid]);
    }

    /**
     * Validate the event's `other` data.
     *
     * @return void
     * @throws \coding_exception If a required `other` key is missing.
     */
    protected function validate_data(): void {
        parent::validate_data();
        foreach (['tab', 'format'] as $key) {
            if (!array_key_exists($key, $this->other)) {
                throw new \coding_exception("The 'other' value must contain the key '{$key}'.");
            }
        }
    }
}
