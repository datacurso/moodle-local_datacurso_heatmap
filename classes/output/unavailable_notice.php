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

namespace local_datacurso_heatmap\output;

/**
 * Shown by `view.php` instead of the report when a course/category is disabled (spec/Enforcement).
 * Every visitor sees the title and body; only an admin with `moodle/site:config` additionally gets a
 * link to the availability settings, so a teacher never learns HOW to change it, only that it is off.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class unavailable_notice implements \renderable, \templatable {
    /** @var bool Whether the current viewer may configure the plugin. */
    private bool $canconfigure;

    /**
     * Constructor.
     *
     * @param bool $canconfigure True to include the settings link (site:config holders only).
     */
    public function __construct(bool $canconfigure) {
        $this->canconfigure = $canconfigure;
    }

    /**
     * Build the template context for `local_datacurso_heatmap/unavailable_notice`.
     *
     * @param \renderer_base $output Renderer requesting this export (unused, kept for the
     *      {@see \templatable} contract).
     * @return array Template context.
     */
    public function export_for_template(\renderer_base $output): array {
        $context = [
            'title' => get_string('notavailable:title', 'local_datacurso_heatmap'),
            'body' => get_string('notavailable:body', 'local_datacurso_heatmap'),
        ];
        if ($this->canconfigure) {
            // The fragment makes Boost's tabbed settings page open the Availability tab.
            $context['settingsurl'] = (new \moodle_url(
                '/admin/settings.php',
                ['section' => 'local_datacurso_heatmap'],
                'local_datacurso_heatmap_availability'
            ))->out(false);
        }
        return $context;
    }
}
