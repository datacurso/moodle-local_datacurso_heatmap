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

use local_datacurso_heatmap\event\institutional_exported;
use local_datacurso_heatmap\local\config;
use local_datacurso_heatmap\local\institutional\builder;
use local_datacurso_heatmap\local\institutional\course_stats;
use local_datacurso_heatmap\local\institutional\rollup;
use local_datacurso_heatmap\local\names;
use local_datacurso_heatmap\local\snapshot;
use local_datacurso_heatmap\local\snapshot_pending;
use local_datacurso_heatmap\local\viewkey;
use local_datacurso_heatmap\output\institutional_page;

/**
 * The institutional export (institutional-view spec "export (MODIFIED) / Institutional export"):
 * xlsx/pdf of the SAME subtree rollup {@see rollup::subtree()} already serves to the page (never a
 * separate compute -- serve-only, R9), shaped into the document sections Resumen, Subcategorías,
 * Cursos, Actividades frías, Política and Filtros.
 *
 * Anti-ranking (R8) holds by construction: every list here is sorted by name only ({@see rollup::subtree()}'s
 * own children are already name-sorted; {@see self::own_courses()} orders by fullname in SQL), no
 * column here is a rank/score, and no teacher/role data is ever read. Suppressed rows (any status
 * but noactivity/active) show their status alone -- {@see cell::suppressed()} -- never a raw
 * number (R2/R3).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class institutional_exporter {
    /** @var string Compact "no data"/suppressed cell glyph, matching {@see exporter}'s own convention. */
    private const SUPPRESSED_SYMBOL = '—';

    /**
     * Handle one institutional export download: capability check, kill switch, serve-only build
     * (never inline compute, R9), then either a redirect (disabled / still pending) or a real file
     * ready to stream. Mirrors {@see request::handle()}'s own split for the course exports.
     *
     * @param int $categoryid Category id, 0 for the whole site.
     * @param string $format 'xlsx' or 'pdf'.
     * @return array{redirect: \moodle_url, message: string, level: string}|array{path: string, filename: string, mimetype: string}
     */
    public static function handle(int $categoryid, string $format): array {
        global $USER;
        $context = self::context($categoryid);
        require_capability(rollup::CAPABILITY, $context);

        if (!builder::available()) {
            return self::notice(self::url($categoryid), 'inst:disabled', \core\output\notification::NOTIFY_WARNING);
        }

        try {
            $document = self::build($categoryid, (int) $USER->id);
        } catch (snapshot_pending $exception) {
            return self::notice(self::url($categoryid), 'inst:pending', \core\output\notification::NOTIFY_INFO);
        }

        \core\session\manager::write_close();

        $dir = make_request_directory();
        $filename = self::filename($categoryid, $format);
        $path = $dir . '/' . $filename;
        if ($format === 'xlsx') {
            xlsx_writer::write($document, $path);
            $mimetype = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
        } else {
            pdf_writer::write($document, $path);
            $mimetype = 'application/pdf';
        }

        institutional_exported::create([
            'context' => $context,
            'other' => ['categoryid' => $categoryid, 'format' => $format],
        ])->trigger();

        return ['path' => $path, 'filename' => $filename, 'mimetype' => $mimetype];
    }

    /**
     * Build the neutral institutional export document. Serve-only (R9): touches the "viewed"
     * marker (keeps the subtree in the nightly build gate, same as the page would) and queues a
     * deduped adhoc when the subtree has no rollup yet, throwing {@see snapshot_pending} instead
     * of ever computing inline.
     *
     * @param int $categoryid Category id, 0 for the whole site.
     * @param int $userid Viewer, for the subtree's own permitted-capability sum (R6).
     * @return document
     * @throws snapshot_pending When the subtree has no catsnap row yet.
     */
    public static function build(int $categoryid, int $userid): document {
        rollup::touch_viewed($categoryid);
        $category = \core_course_category::get($categoryid, IGNORE_MISSING);
        if ($category === null) {
            throw new \moodle_exception('invalidrequest', 'local_datacurso_heatmap');
        }
        $tree = rollup::subtree($category, $userid);
        if ($tree === null) {
            builder::queue($categoryid);
            throw new snapshot_pending(['inst:' . $categoryid]);
        }

        $k = config::min_cohort_size();
        $categoryname = self::category_name($categoryid);
        $headerlines = self::header_lines($categoryname, $tree);

        $sections = [
            self::summary_section($tree, $k),
            self::subcategories_section($tree, $k),
            self::courses_section($categoryid, $k),
            self::cold_activities_section($tree, $k),
            self::policy_section(),
            self::filtros_section($headerlines),
        ];

        // The courses table leads the single Excel sheet; the PDF keeps the section order above.
        $title = get_string('export:title', 'local_datacurso_heatmap');
        return new document($title, $headerlines, $sections, $categoryname, 'courses');
    }

    /**
     * The category (or system, for the site) context R1 checks the capability against.
     *
     * @param int $categoryid Category id, 0 for the site.
     * @return \context
     */
    private static function context(int $categoryid): \context {
        return $categoryid > 0 ? \context_coursecat::instance($categoryid) : \context_system::instance();
    }

    /**
     * The institutional page's own URL, for a redirect notice.
     *
     * @param int $categoryid Category id.
     * @return \moodle_url
     */
    private static function url(int $categoryid): \moodle_url {
        return new \moodle_url('/local/datacurso_heatmap/institutional.php', ['categoryid' => $categoryid]);
    }

    /**
     * A redirect-with-message result (kill switch off, or still pending).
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
     * The download filename: `heatmap-institucional-{categoryid}-{Ymd-Hi}.{ext}`.
     *
     * @param int $categoryid Category id.
     * @param string $format 'xlsx' or 'pdf'.
     * @return string
     */
    private static function filename(int $categoryid, string $format): string {
        $slug = 'heatmap-institucional-' . $categoryid . '-' . userdate(time(), '%Y%m%d-%H%M');
        return clean_filename($slug) . '.' . $format;
    }

    /**
     * The category's own display name, or the site-wide label for categoryid 0
     * ({@see \core_course_category::top()} carries no `name` field to format).
     *
     * @param int $categoryid Category id.
     * @return string
     */
    private static function category_name(int $categoryid): string {
        if ($categoryid === 0) {
            return get_string('inst:site', 'local_datacurso_heatmap');
        }
        // Plain text: xlsx and PDF cells are never HTML.
        return \core_course_category::get($categoryid)->get_formatted_name(['escape' => false]);
    }

    /**
     * The shared header block: category, generated by, generated at, freshness, privacy floor.
     *
     * @param string $categoryname Resolved display name.
     * @param array $tree {@see rollup::subtree()}'s own result (for `builtat`).
     * @return array<int, array{label: string, value: string}>
     */
    private static function header_lines(string $categoryname, array $tree): array {
        global $USER;
        $lines = [
            ['label' => get_string('export:inst:col:category', 'local_datacurso_heatmap'), 'value' => $categoryname],
        ];
        if (!empty($tree['builtat'])) {
            $lines[] = [
                'label' => get_string('export:filter:freshness', 'local_datacurso_heatmap'),
                'value' => userdate((int) $tree['builtat']),
            ];
        }
        $lines[] = [
            'label' => get_string('export:filter:generatedby', 'local_datacurso_heatmap'),
            'value' => fullname($USER),
        ];
        $lines[] = [
            'label' => get_string('export:filter:generated', 'local_datacurso_heatmap'),
            'value' => userdate(time()) . ' (' . \core_date::get_user_timezone_object()->getName() . ')',
        ];
        $lines[] = [
            'label' => get_string('export:filter:privacy', 'local_datacurso_heatmap'),
            'value' => (string) config::min_cohort_size(),
        ];
        return $lines;
    }

    /**
     * "Resumen": the subtree's own totals (design's own KPI set, R4/R7/R10) as a label/value list,
     * "pocos datos" (R7) replacing every number when the total itself is under k.
     *
     * @param array $tree {@see rollup::subtree()}'s own result.
     * @param int $k k-anonymity floor.
     * @return section
     */
    private static function summary_section(array $tree, int $k): section {
        $kpis = rollup::kpis($tree['total'], $k);
        $columns = [
            ['label' => '', 'width' => 30.0, 'weight' => 1.0],
            ['label' => '', 'width' => 30.0, 'weight' => 1.0],
        ];
        if ($kpis['fewdata']) {
            $rows = [[cell::text(get_string('inst:fewdata', 'local_datacurso_heatmap'), true), cell::text('')]];
            return new section('summary', get_string('export:inst:sheet:summary', 'local_datacurso_heatmap'), $columns, $rows, 0);
        }

        $last = $tree['total']['last'];
        $rows = [
            [
                cell::text(get_string('export:inst:col:enrolments', 'local_datacurso_heatmap'), true),
                cell::text($last['active'] . ' / ' . $last['pop']),
            ],
            [
                cell::text(get_string('inst:kpi:meanreach', 'local_datacurso_heatmap'), true),
                cell::number($kpis['meanreach'] . '%', $kpis['meanreach'] / 100.0, '0%'),
            ],
            [
                cell::text(get_string('inst:kpi:noactivity', 'local_datacurso_heatmap'), true),
                cell::number((string) $kpis['noactivity'], (float) $kpis['noactivity']),
            ],
            [
                cell::text(get_string('inst:kpi:cold', 'local_datacurso_heatmap'), true),
                cell::text($kpis['cold'] . ' / ' . $kpis['cms']),
            ],
        ];
        if ($kpis['trend'] !== null) {
            $rows[] = [
                cell::text(get_string('inst:kpi:trend', 'local_datacurso_heatmap'), true),
                cell::delta(
                    institutional_page::trend_points((float) $kpis['trend']['participation']),
                    (float) $kpis['trend']['participation'],
                    $kpis['trend']['participation'] > 0 ? true : ($kpis['trend']['participation'] < 0 ? false : null)
                ),
            ];
            $rows[] = [
                cell::text(get_string('inst:entering', 'local_datacurso_heatmap'), true),
                cell::number((string) $kpis['entering'], (float) $kpis['entering']),
            ];
            $rows[] = [
                cell::text(get_string('inst:leaving', 'local_datacurso_heatmap'), true),
                cell::number((string) $kpis['leaving'], (float) $kpis['leaving']),
            ];
        }

        return new section('summary', get_string('export:inst:sheet:summary', 'local_datacurso_heatmap'), $columns, $rows, 0);
    }

    /**
     * "Subcategorías": the subtree's own direct children (already name-sorted, R8), one row per
     * child with the SAME KPI set as the summary -- "pocos datos" (R7) per row when that child's
     * own total is under k.
     *
     * @param array $tree {@see rollup::subtree()}'s own result.
     * @param int $k k-anonymity floor.
     * @return section
     */
    private static function subcategories_section(array $tree, int $k): section {
        $columns = [
            ['label' => get_string('export:inst:col:category', 'local_datacurso_heatmap'), 'width' => 30.0, 'weight' => 2.0],
            ['label' => get_string('export:inst:col:enrolments', 'local_datacurso_heatmap'), 'width' => 16.0, 'weight' => 1.0],
            ['label' => get_string('inst:kpi:meanreach', 'local_datacurso_heatmap'), 'width' => 14.0, 'weight' => 1.0],
            ['label' => get_string('inst:kpi:cold', 'local_datacurso_heatmap'), 'width' => 14.0, 'weight' => 1.0],
        ];
        $rows = [];
        foreach (($tree['children'] ?? []) as $child) {
            $kpis = rollup::kpis($child['sums'], $k);
            if ($kpis['fewdata']) {
                $rows[] = [
                    cell::text((string) $child['name']),
                    cell::suppressed(get_string('inst:fewdata', 'local_datacurso_heatmap')),
                    cell::suppressed(self::SUPPRESSED_SYMBOL),
                    cell::suppressed(self::SUPPRESSED_SYMBOL),
                ];
                continue;
            }
            $last = $child['sums']['last'];
            $rows[] = [
                cell::text((string) $child['name']),
                cell::text($last['active'] . ' / ' . $last['pop']),
                cell::number($kpis['meanreach'] . '%', $kpis['meanreach'] / 100.0, '0%'),
                cell::text($kpis['cold'] . ' / ' . $kpis['cms']),
            ];
        }
        $emptytext = $rows ? null : get_string('nodata', 'local_datacurso_heatmap');
        return new section(
            'subcategories',
            get_string('export:inst:sheet:subcategories', 'local_datacurso_heatmap'),
            $columns,
            $rows,
            1,
            null,
            $emptytext
        );
    }

    /**
     * "Cursos": every course of THIS category only (never the subtree), sorted by fullname (R8),
     * with a status-only row -- no numbers at all -- for every suppressed course (R2/R3, spec
     * scenario "suppression in cells").
     *
     * Defence in depth: a course's own population is re-checked against the CURRENT $k here, not
     * just trusted from the status {@see \local_datacurso_heatmap\local\institutional\course_stats::status()}
     * stamped on it at the last nightly build. Without this, raising `mincohortsize` would keep
     * showing numbers for an already-built course whose population now falls under the new floor,
     * until the next nightly rebuild recomputes its status.
     *
     * @param int $categoryid Category id.
     * @param int $k k-anonymity floor.
     * @return section
     */
    private static function courses_section(int $categoryid, int $k): section {
        $columns = [
            ['label' => get_string('export:inst:col:course', 'local_datacurso_heatmap'), 'width' => 35.0, 'weight' => 2.5],
            ['label' => get_string('export:inst:col:status', 'local_datacurso_heatmap'), 'width' => 16.0, 'weight' => 1.2],
            ['label' => get_string('export:inst:col:enrolments', 'local_datacurso_heatmap'), 'width' => 14.0, 'weight' => 1.0],
            ['label' => get_string('export:inst:col:reach', 'local_datacurso_heatmap'), 'width' => 14.0, 'weight' => 1.0],
            ['label' => get_string('export:inst:col:cold', 'local_datacurso_heatmap'), 'width' => 16.0, 'weight' => 1.2],
        ];
        $rows = [];
        foreach (self::own_courses($categoryid) as $course) {
            $status = in_array($course['payload']['status'] ?? '', course_stats::STATUSES, true)
                ? $course['payload']['status'] : 'notracked';
            $statuslabel = get_string('inst:status:' . $status, 'local_datacurso_heatmap');
            $aggregable = in_array($status, course_stats::AGGREGABLE, true)
                && (int) ($course['payload']['population'] ?? 0) >= $k;
            if (!$aggregable) {
                $rows[] = [
                    cell::text($course['fullname']),
                    cell::text($statuslabel),
                    cell::suppressed(self::SUPPRESSED_SYMBOL),
                    cell::suppressed(self::SUPPRESSED_SYMBOL),
                    cell::suppressed(self::SUPPRESSED_SYMBOL),
                ];
                continue;
            }
            $payload = $course['payload'];
            $rows[] = [
                cell::text($course['fullname']),
                cell::text($statuslabel),
                cell::number((string) $payload['population'], (float) $payload['population']),
                cell::number($payload['reachpct'] . '%', $payload['reachpct'] / 100.0, '0%'),
                cell::text($payload['coldcount'] . ' / ' . $payload['trackablecms']),
            ];
        }
        $emptytext = $rows ? null : get_string('nodata', 'local_datacurso_heatmap');
        return new section(
            'courses',
            get_string('export:inst:sheet:courses', 'local_datacurso_heatmap'),
            $columns,
            $rows,
            1,
            null,
            $emptytext,
        );
    }

    /**
     * "Actividades frías": the subtree's own per-module cold breakdown ({@see rollup::kpis()}'s
     * `bymod`, already sorted by module name), suppressed entirely (R7) when the total is under k.
     *
     * @param array $tree {@see rollup::subtree()}'s own result.
     * @param int $k k-anonymity floor.
     * @return section
     */
    private static function cold_activities_section(array $tree, int $k): section {
        $columns = [
            ['label' => get_string('export:inst:col:module', 'local_datacurso_heatmap'), 'width' => 24.0, 'weight' => 1.5],
            ['label' => get_string('export:inst:col:trackable', 'local_datacurso_heatmap'), 'width' => 16.0, 'weight' => 1.0],
            ['label' => get_string('export:inst:col:cold', 'local_datacurso_heatmap'), 'width' => 16.0, 'weight' => 1.0],
        ];
        $kpis = rollup::kpis($tree['total'], $k);
        $rows = [];
        if (!$kpis['fewdata']) {
            foreach ($kpis['bymod'] as $mod) {
                $rows[] = [
                    cell::text((string) $mod['modname']),
                    cell::number((string) $mod['cms'], (float) $mod['cms']),
                    cell::number((string) $mod['cold'], (float) $mod['cold']),
                ];
            }
        }
        $emptytext = $rows ? null : get_string(
            $kpis['fewdata'] ? 'inst:fewdata' : 'nodata',
            'local_datacurso_heatmap'
        );
        return new section(
            'coldactivities',
            get_string('export:inst:sheet:coldactivities', 'local_datacurso_heatmap'),
            $columns,
            $rows,
            1,
            null,
            $emptytext
        );
    }

    /**
     * "Política": the anti-ranking policy note (R8), a single informational block, no columns.
     *
     * @return section
     */
    private static function policy_section(): section {
        $columns = [['label' => '', 'width' => 60.0, 'weight' => 1.0]];
        $rows = [[cell::text(get_string('inst:policy', 'local_datacurso_heatmap', config::min_cohort_size()))]];
        return new section('policy', get_string('export:inst:sheet:policy', 'local_datacurso_heatmap'), $columns, $rows, 0);
    }

    /**
     * "Filtros": the document's own header lines as a plain label/value list, same pattern as the
     * course exports' own {@see exporter}'s filtros section.
     *
     * @param array $headerlines Header lines.
     *      Shape: array<int, array{label: string, value: string}>.
     * @return section
     */
    private static function filtros_section(array $headerlines): section {
        $columns = [
            ['label' => '', 'width' => 22.0, 'weight' => 1.0],
            ['label' => '', 'width' => 40.0, 'weight' => 2.0],
        ];
        $rows = array_map(
            fn(array $line): array => [cell::text($line['label'], true), cell::text($line['value'])],
            $headerlines
        );
        return new section('filtros', get_string('export:sheet:filters', 'local_datacurso_heatmap'), $columns, $rows, 0);
    }

    /**
     * Every course of exactly this category (never a descendant, never the front page, like the
     * page), left-joined with its own
     * inst:last30 row, sorted by fullname ASC (R8: name sort, no numeric sort/rank).
     *
     * @param int $categoryid Category id.
     * @return array<int, array{fullname: string, payload: array}>
     */
    private static function own_courses(int $categoryid): array {
        global $DB;
        $sql = "SELECT c.id, c.fullname, c.category, c.visible, c.startdate, c.enddate, s.payload
                  FROM {course} c
             LEFT JOIN {local_datacurso_heatmap_snap} s
                    ON s.courseid = c.id AND s.groupid = 0 AND s.variant = :variant AND s.viewkey = :viewkey
                 WHERE c.category = :categoryid AND c.id <> :siteid
              ORDER BY c.fullname ASC, c.id ASC";
        $params = [
            'categoryid' => $categoryid,
            'siteid' => SITEID,
            'variant' => builder::timezone()->getName(),
            'viewkey' => builder::KIND . ':last30',
        ];
        $window = viewkey::window((object) ['startdate' => 0], 'last30', builder::timezone());
        $rows = [];
        $uncomputed = [];
        $recordset = $DB->get_recordset_sql($sql, $params);
        foreach ($recordset as $row) {
            // A row built under other consent settings is read as no row, like the page does.
            $row->usable = $row->payload !== null && snapshot::same_consent($row->payload);
            $rows[] = $row;
            if (!$row->usable) {
                $uncomputed[] = $row;
            }
        }
        $recordset->close();
        $withstudents = course_stats::with_students($uncomputed);
        $courses = [];
        foreach ($rows as $row) {
            $courses[] = [
                'fullname' => names::course($row),
                'payload' => $row->usable
                    ? (json_decode($row->payload, true)['data'] ?? [])
                    : course_stats::quick_payload($row, $window, $withstudents),
            ];
        }
        return $courses;
    }
}
