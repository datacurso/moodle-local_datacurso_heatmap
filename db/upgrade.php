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
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle. If not, see <http://www.gnu.org/licenses/>.

/**
 * Upgrade steps for DataCurso Heatmap.
 *
 * @package    local_datacurso_heatmap
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Run every pending upgrade step for this plugin.
 *
 * The component was renamed in 2026100100 (0.7.0). Every earlier step belonged to the legacy
 * component and can never run for this one: a site coming from the legacy install gets them
 * replayed at install time by {@see \local_datacurso_heatmap\local\legacy_adoption}. New steps
 * start above 2026100100.
 *
 * 2026100200 (0.8.0, student-consent): no schema change, so there is nothing for this step to do.
 * The two new observers (`\tool_policy\event\acceptance_created`/`acceptance_updated`) are
 * registered purely via db/events.php (moved over from db/events.php.pending in the same
 * release), and the two new adhoc task classes need no db/tasks.php entry (they are queued
 * explicitly, never scheduled). No `upgrade_plugin_savepoint()` call is needed either: per
 * {@see \local_datacurso_heatmap\upgrade_test} (kept green on purpose), this function stays a
 * total no-op regardless of `$oldversion` -- core Moodle stamps the new `version.php` value into
 * `config_plugins` on its own once this function returns true, with or without an explicit
 * savepoint; calling one here for a version already equal to the installed one throws
 * `downgrade_exception`, which is exactly what broke `upgrade_test` when first tried.
 *
 * 2026100300 (0.9.0, weekly digest): no schema change either. The `weeklydigest` provider and
 * the `weekly_digest_task` scheduled task are registered by core from db/messages.php and
 * db/tasks.php (moved over from their .pending copies in the same release), the two adhoc task
 * classes are queued explicitly, and the week marker is a plain user preference. Same no-op.
 *
 * @param int $oldversion The version the site is upgrading from.
 * @return bool Always true.
 */
function xmldb_local_datacurso_heatmap_upgrade(int $oldversion): bool {
    return true;
}
