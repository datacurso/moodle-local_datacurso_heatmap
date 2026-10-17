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

namespace local_datacurso_heatmap;

/**
 * Integrates tracking without using the deprecated lib.php output callback.
 *
 * @package    local_datacurso_heatmap
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class hook_callbacks {
    /**
     * Queue the tracker before Moodle finalises its JavaScript requirements.
     *
     * @param \core\hook\output\before_standard_head_html_generation $hook Output hook.
     */
    public static function before_standard_head_html_generation(
        \core\hook\output\before_standard_head_html_generation $hook
    ): void {
        require_once(\core_component::get_component_directory('local_datacurso_heatmap') . '/lib.php');
        local_datacurso_heatmap_inject_tracker();
    }
}
