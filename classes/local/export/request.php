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

use local_datacurso_heatmap\event\report_exported;
use local_datacurso_heatmap\local\availability;
use local_datacurso_heatmap\local\snapshot;
use local_datacurso_heatmap\local\snapshot_pending;
use local_datacurso_heatmap\local\view_state;
use local_datacurso_heatmap\output\report_page;

/**
 * Orchestrates one export download (design: Data Flow / export.php). `export.php` itself only
 * does required_param + require_login + $PAGE/$OUTPUT setup (it needs those to render a normal
 * Moodle error page if this class redirects) -- everything below that line lives here so it can
 * be exercised without a real HTTP request.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class request {
    /**
     * Handle one export request: capability/availability/group-scope checks (mirroring the page
     * exactly), serve-only building (never inline compute on a download), then either a redirect
     * (no group access / still pending) or a real file ready to stream.
     *
     * @param \stdClass $course Course record (already require_login()'d by the caller).
     * @param string $tab One of {@see view_state::TABS} keys.
     * @param string $format 'xlsx' or 'pdf'.
     * @return array{redirect: \moodle_url, message: string, level: string}|array{path: string, filename: string, mimetype: string}
     */
    public static function handle(\stdClass $course, string $tab, string $format): array {
        $context = \context_course::instance($course->id);
        require_capability('local/datacurso_heatmap:viewreport', $context);
        availability::require_enabled($course->id, (int) $course->category);

        $state = view_state::from_request($course);

        if ($state->group_empty($tab)) {
            return self::notice($state->url($tab), 'export:nogroupaccess', \core\output\notification::NOTIFY_WARNING);
        }

        $tabinfo = $state->tab($tab);
        $reportpage = new report_page($course, $state->metric(), $tabinfo['cohort'] ?? 'all', (int) $tabinfo['group']['groupid'], [
            'start' => $tabinfo['dates']['start'],
            'end' => $tabinfo['dates']['end'],
            'pendingsince' => time(),
            // Already gated above: group_empty() is false here, so the map is never no-access.
            'mapnoaccess' => false,
        ]);

        $serveonly = snapshot::available();
        $document = null;
        if ($serveonly) {
            snapshot::set_serveonly(true);
            try {
                $document = exporter::build($state, $tab, $reportpage, self::renderer());
            } catch (snapshot_pending $exception) {
                return self::notice($state->url($tab), 'export:pending', \core\output\notification::NOTIFY_INFO);
            } finally {
                // The session is intentionally still OPEN here: a pending redirect above needs it
                // to persist its notification (design: "the session is still open at this point").
                snapshot::reset_request_state();
            }
        } else {
            // Kill switch: no snapshot layer at all, so this is exactly today's inline-compute
            // behaviour -- close the session BEFORE the (potentially slow) build, never after.
            \core\session\manager::write_close();
            $document = exporter::build($state, $tab, $reportpage, self::renderer());
        }

        // Idempotent if the kill-switch branch above already closed it.
        \core\session\manager::write_close();

        $dir = make_request_directory();
        $filename = self::filename($course, $state, $tab, $format);
        $path = $dir . '/' . $filename;
        if ($format === 'xlsx') {
            xlsx_writer::write($document, $path);
            $mimetype = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
        } else {
            pdf_writer::write($document, $path);
            $mimetype = 'application/pdf';
        }

        report_exported::create([
            'context' => $context,
            'courseid' => $course->id,
            'other' => ['tab' => $tab, 'format' => $format],
        ])->trigger();

        return ['path' => $path, 'filename' => $filename, 'mimetype' => $mimetype];
    }

    /**
     * A redirect-with-message result (no group access, or still pending).
     *
     * @param \moodle_url $url Redirect target.
     * @param string $stringkey Lang string key (local_datacurso_heatmap).
     * @param string $level One of \core\output\notification::NOTIFY_*.
     * @return array{redirect: \moodle_url, message: string, level: string}
     */
    private static function notice(\moodle_url $url, string $stringkey, string $level): array {
        return ['redirect' => $url, 'message' => get_string($stringkey, 'local_datacurso_heatmap'), 'level' => $level];
    }

    /**
     * The plugin's own renderer, for report_page::map_context()'s $output parameter.
     *
     * @return \renderer_base
     */
    private static function renderer(): \renderer_base {
        global $PAGE;
        return $PAGE->get_renderer('local_datacurso_heatmap');
    }

    /**
     * Build the download filename (design: `heatmap-{shortname}-{tab}-{from}_{to}[-vs-{cfrom}_{cto}]-{Ymd-Hi}.{ext}`).
     *
     * @param \stdClass $course Course record.
     * @param view_state $state Resolved state.
     * @param string $tab Tab key.
     * @param string $format 'xlsx' or 'pdf'.
     * @param int|null $time Timestamp of the name; null = now (a parameter so tests can fix the date).
     * @return string
     */
    private static function filename(
        \stdClass $course,
        view_state $state,
        string $tab,
        string $format,
        ?int $time = null
    ): string {
        $tabinfo = $state->tab($tab);
        $dates = $tabinfo['dates'];
        $shortname = \core_text::strtolower(\core_text::substr($course->shortname, 0, 40));
        $slug = 'heatmap-' . $shortname . '-' . $tab . '-' . $dates['from'] . '_' . $dates['to'];

        if ($tab === 'compare') {
            $compare = $state->compare();
            if ($compare['dates'] !== null) {
                $slug .= '-vs-' . $compare['from'] . '_' . $compare['to'];
            }
        }

        $slug .= '-' . userdate($time ?? time(), '%Y%m%d-%H%M', 99, false);
        return clean_filename($slug) . '.' . $format;
    }
}
