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

/**
 * Fired once a teacher/manager sends a follow-up intervention, strictly AFTER the
 * intervention/intrecip rows are committed and outside any DB transaction -- see
 * {@see \local_datacurso_heatmap\local\intervention::send()}.
 *
 * Carries no recipient identities at all: `other.recipientcount` is the only headcount, matching
 * every other aggregate-only surface this plugin exposes.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class intervention_sent extends \core\event\base {
    /**
     * Init method, called from parent constructor.
     *
     * @return void
     */
    protected function init(): void {
        $this->data['crud'] = 'c';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
        $this->data['objecttable'] = 'local_datacurso_heatmap_interventions';
    }

    /**
     * The intervention row is not part of course backups: its id is not mapped on restore.
     *
     * @return array
     */
    public static function get_objectid_mapping(): array {
        return ['db' => 'local_datacurso_heatmap_interventions', 'restore' => self::NOT_MAPPED];
    }

    /**
     * The target activity maps to the restored course module; the criterion and the headcount
     * are plain values.
     *
     * @return array
     */
    public static function get_other_mapping(): array {
        return ['cmid' => ['db' => 'course_modules', 'restore' => 'course_module']];
    }

    /**
     * Localized event name.
     *
     * @return string
     */
    public static function get_name(): string {
        return get_string('event:interventionsent', 'local_datacurso_heatmap');
    }

    /**
     * Non-localized event description for the site log.
     *
     * @return string
     */
    public function get_description(): string {
        return "The user with id '{$this->userid}' sent a follow-up intervention (id '{$this->objectid}', " .
            "criterion '{$this->other['criterion']}', cmid '{$this->other['cmid']}') to " .
            "{$this->other['recipientcount']} student(s) in the course with id '{$this->courseid}'.";
    }

    /**
     * URL this event links to from the site logs (never surfaced by this plugin's own UI, which
     * never navigates into the course -- this is core's own log-report convention only).
     *
     * @return \moodle_url
     */
    public function get_url(): \moodle_url {
        return new \moodle_url('/course/view.php', ['id' => $this->courseid]);
    }

    /**
     * Validate the event's `other` data.
     *
     * @return void
     * @throws \coding_exception If a required `other` key is missing.
     */
    protected function validate_data(): void {
        parent::validate_data();
        foreach (['cmid', 'criterion', 'recipientcount'] as $key) {
            if (!array_key_exists($key, $this->other)) {
                throw new \coding_exception("The 'other' value must contain the key '{$key}'.");
            }
        }
    }
}
