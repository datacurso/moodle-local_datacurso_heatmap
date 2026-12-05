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
 * Callback for Jedomi's tool registry hook (`\local_jedomi\hook\tool_registry`, registered in
 * `db/hooks.php`): adds one Jedomi tool per Heatmap tool.
 *
 * Moodle stores a callback for a hook class that does not exist and simply never calls it, so the
 * registration is safe while Jedomi is not installed or does not have the hook yet. The callback
 * also does nothing when the hook cannot take tools or Jedomi's tool contract is missing.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class jedomi_hook {
    /**
     * Add the Heatmap tools to Jedomi's registry. Jedomi decides per user and page with each
     * tool's {@see jedomi_tool::is_available()}.
     *
     * @param object $hook Jedomi's tool registry hook.
     * @return void
     */
    public static function tool_registry(object $hook): void {
        if (!method_exists($hook, 'add_tool') || !interface_exists(\local_jedomi\agent\tool\agent_tool::class)) {
            return;
        }
        foreach (array_keys(tool_catalog::tools()) as $name) {
            $hook->add_tool(new jedomi_tool($name));
        }
    }
}
