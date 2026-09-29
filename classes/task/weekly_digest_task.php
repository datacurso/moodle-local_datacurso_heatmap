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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace local_datacurso_heatmap\task;

use local_datacurso_heatmap\local\config;
use local_datacurso_heatmap\local\digest;
use local_datacurso_heatmap\local\state;

/**
 * Weekly teacher digest (backlog #5), Monday morning in the site timezone (db/tasks.php).
 *
 * Does nothing when the `digestenabled` setting is off, when an administrator disabled the
 * `weeklydigest` provider in core, or when this ISO week was already collected. Otherwise it
 * collects under {@see config::digest_timelimit()} and leaves any remainder to
 * {@see digest_collect_adhoc}; each teacher is then sent by one deduped {@see digest_send_adhoc}.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class weekly_digest_task extends \core\task\scheduled_task {
    /**
     * Return the localized name shown in Moodle's scheduled task list.
     *
     * @return string Task name.
     */
    public function get_name(): string {
        return get_string('task:weeklydigest', 'local_datacurso_heatmap');
    }

    /**
     * Run the guards, then collect this week's recipients.
     *
     * @return void
     */
    public function execute(): void {
        if (!config::digest_enabled() || self::provider_disabled()) {
            return;
        }
        $week = digest::week_key();
        if (state::get(digest::STATE_WEEK) === digest::week_number($week)) {
            return;
        }
        digest::advance($week, 0, time() + config::digest_timelimit());
    }

    /**
     * Whether the provider was switched off site-wide in core's notification settings.
     *
     * @return bool
     */
    private static function provider_disabled(): bool {
        $defaults = get_message_output_default_preferences();
        $name = digest::COMPONENT . '_' . digest::PROVIDER . '_disable';
        return !empty($defaults->{$name});
    }
}
