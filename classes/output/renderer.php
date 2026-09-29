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

namespace local_datacurso_heatmap\output;

/**
 * Heatmap report output renderer.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class renderer extends \plugin_renderer_base {
    /**
     * Render the two-panel report using a Mustache template.
     *
     * @param array $data Validated template context.
     * @return string Report HTML.
     */
    public function report(array $data): string {
        return $this->render_from_template('local_datacurso_heatmap/report', $data);
    }

    /**
     * Render the B8 report page: own course map, filters and detail panel (no iframe).
     *
     * @param report_page $page Renderable.
     * @return string Report HTML.
     */
    public function render_report_page(report_page $page): string {
        $data = $page->export_for_template($this);
        return $this->render_from_template('local_datacurso_heatmap/report', $data);
    }

    /**
     * Render the data-health panel (D15), used both by the standalone health.php redirect target
     * and by the "Salud de datos" admin settings tab ({@see \local_datacurso_heatmap\admin\setting_health}).
     *
     * @param health_panel $panel Renderable.
     * @return string Panel HTML.
     */
    public function health_panel(health_panel $panel): string {
        $data = $panel->export_for_template($this);
        return $this->render_from_template('local_datacurso_heatmap/health_panel', $data);
    }
}
