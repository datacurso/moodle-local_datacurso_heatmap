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

namespace local_datacurso_heatmap\local\export;

use local_datacurso_heatmap\local\snapshot_pending;
use local_datacurso_heatmap\local\view_state;
use local_datacurso_heatmap\output\report_page;

/**
 * Turns the SAME state, data and shaping the page already uses into a neutral {@see document}:
 * each tab feeds its raw data into report_page's own public context method, so a heat level,
 * sort order or privacy rule can never drift between the screen and the file. Each tab has its
 * own builder ({@see map_export}, {@see calendar_export}, {@see compare_export},
 * {@see findings_export}); the report details are shared ({@see export_header}).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class exporter {
    /** @var array<string, string> Builder class of each tab. */
    private const BUILDERS = [
        'calendar' => calendar_export::class,
        'compare' => compare_export::class,
        'findings' => findings_export::class,
    ];

    /**
     * Build the neutral export document for one tab.
     *
     * @param view_state $state Parsed, normalized request state.
     * @param string $tab One of view_state::TABS.
     * @param report_page $reportpage The SAME report_page instance the page itself would build.
     * @param \renderer_base $output Renderer (map's chart-free context still takes one).
     * @return document
     * @throws snapshot_pending When the tab's data cannot be served yet (an adhoc build was queued).
     */
    public static function build(view_state $state, string $tab, report_page $reportpage, \renderer_base $output): document {
        if ($tab === 'map') {
            return map_export::build($state, $reportpage, $output);
        }
        if (!isset(self::BUILDERS[$tab])) {
            throw new \coding_exception('local_datacurso_heatmap: unknown export tab "' . $tab . '"');
        }
        $builder = self::BUILDERS[$tab];
        return $builder::build($state, $reportpage);
    }
}
