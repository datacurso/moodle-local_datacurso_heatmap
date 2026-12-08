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
use local_datacurso_heatmap\local\heat_scale;
use local_datacurso_heatmap\local\institutional\builder;
use local_datacurso_heatmap\local\institutional\course_list;
use local_datacurso_heatmap\local\institutional\rollup;
use local_datacurso_heatmap\local\institutional\story as institutional_story;
use local_datacurso_heatmap\local\percent;
use local_datacurso_heatmap\local\snapshot_pending;
use local_datacurso_heatmap\output\institutional_cards;

/**
 * The institutional export (institutional-view spec "export (MODIFIED) / Institutional export"):
 * xlsx/pdf of the SAME subtree rollup {@see rollup::subtree()} already serves to the page (never a
 * separate compute -- serve-only, R9), shaped into the document sections Summary, Subcategories,
 * Courses, Cold activities, Policy and Filters.
 *
 * Anti-ranking (R8) holds by construction: every list here is sorted by name only ({@see rollup::subtree()}'s
 * own children are already name-sorted; {@see course_list::page()} orders by fullname in SQL), no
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
        // Hidden categories too, like institutional.php: the capability (checked by the caller)
        // decides access, and rollup::subtree() still filters what the viewer may see inside.
        $category = \core_course_category::get($categoryid, IGNORE_MISSING, true);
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

        // From the general to the detail; a section with nothing to show is left out (QA 3197:
        // no empty "Courses" table on the site, no "No data" pages next to "Too little data").
        $kpis = rollup::kpis($tree['total'], $k);
        $courses = course_list::page($categoryid, $k)['rows'];
        $sections = array_values(array_filter([
            self::summary_section($tree, $kpis),
            $tree['children'] ? self::subcategories_section($tree, $k, !$courses) : null,
            $courses ? self::courses_section($courses) : null,
            !$kpis['fewdata'] && $kpis['bymod'] ? self::cold_activities_section($kpis) : null,
            self::policy_section(),
            self::filtros_section($headerlines),
        ]));
        $keys = array_map(fn(section $section): string => $section->key, $sections);
        $mainkey = array_values(array_intersect(['courses', 'subcategories', 'summary'], $keys))[0];

        // The main table leads the single Excel sheet; the PDF tells the story first and its tables
        // follow, without the summary and the policy (the story tells them).
        $title = get_string('export:title', 'local_datacurso_heatmap');
        // The story picks its highlighted courses and those that need attention from the whole
        // permitted subtree (the site holds no course of its own), never from a hidden category.
        $storycourses = course_list::subtree_rows($tree['categoryids'] ?? [], $k, $userid);
        $story = institutional_story::build($tree, $kpis, $storycourses, $k);
        return new document($title, $headerlines, $sections, $categoryname, $mainkey, true, $story, ['summary', 'policy']);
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
     * @param int|null $time Timestamp of the name; null = now (a parameter so tests can fix the date).
     * @return string
     */
    private static function filename(int $categoryid, string $format, ?int $time = null): string {
        $slug = 'heatmap-institucional-' . $categoryid . '-' . userdate($time ?? time(), '%Y%m%d-%H%M', 99, false);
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
        return \core_course_category::get($categoryid, MUST_EXIST, true)->get_formatted_name(['escape' => false]);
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
     * "Resumen": the subtree's own totals as a label/value list, with the 30-day changes written
     * like the page's cards (with their base); "too little data" (R7) replaces every number when
     * the total itself is under k.
     *
     * @param array $tree {@see rollup::subtree()}'s own result.
     * @param array $kpis {@see rollup::kpis()} of the subtree total.
     * @return section
     */
    private static function summary_section(array $tree, array $kpis): section {
        $columns = [
            ['label' => '', 'width' => 34.0, 'weight' => 1.0],
            ['label' => '', 'width' => 60.0, 'weight' => 2.0],
        ];
        if ($kpis['fewdata']) {
            $rows = [[cell::text(get_string('inst:fewdata', 'local_datacurso_heatmap'), true), cell::text('')]];
            return new section('summary', get_string('export:inst:sheet:summary', 'local_datacurso_heatmap'), $columns, $rows, 0);
        }

        $last = $tree['total']['last'];
        $label = fn(string $key): cell => cell::text(get_string($key, 'local_datacurso_heatmap'), true);
        $rows = [
            [$label('inst:kpi:participation'), cell::text(institutional_cards::percent((float) $kpis['participation'])
                . ' · ' . $last['active'] . ' / ' . $last['pop'])],
            [$label('inst:kpi:meanreach'), cell::number(
                institutional_cards::percent((float) $kpis['meanreach']),
                $kpis['meanreach'] / 100.0,
                percent::excel_format(1)
            )],
            [$label('inst:kpi:noactivity'), cell::number((string) $kpis['noactivity'], (float) $kpis['noactivity'])],
            [$label('inst:kpi:cold'), cell::text($kpis['cold'] . ' / ' . $kpis['cms'])],
            [$label('export:inst:trend:participation'), cell::text(institutional_cards::change('participation', $kpis)['text'])],
            [$label('export:inst:trend:meanreach'), cell::text(institutional_cards::change('meanreach', $kpis)['text'])],
        ];
        if ($kpis['entering'] || $kpis['leaving']) {
            $rows[] = [$label('inst:entering'), cell::number((string) $kpis['entering'], (float) $kpis['entering'])];
            $rows[] = [$label('inst:leaving'), cell::number((string) $kpis['leaving'], (float) $kpis['leaving'])];
        }
        return new section('summary', get_string('export:inst:sheet:summary', 'local_datacurso_heatmap'), $columns, $rows, 0);
    }

    /**
     * "Subcategories": the subtree's own direct children (already name-sorted, R8), one row per
     * child with the SAME KPI set as the summary -- "pocos datos" (R7) per row when that child's
     * own total is under k.
     *
     * @param array $tree {@see rollup::subtree()}'s own result.
     * @param int $k k-anonymity floor.
     * @param bool $legend Whether the heat scale legend goes under it (it is the main table).
     * @return section
     */
    private static function subcategories_section(array $tree, int $k, bool $legend): section {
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
                self::reach_cell((float) $kpis['meanreach']),
                cell::text($kpis['cold'] . ' / ' . $kpis['cms']),
            ];
        }
        return new section(
            'subcategories',
            get_string('export:inst:sheet:subcategories', 'local_datacurso_heatmap'),
            $columns,
            $rows,
            1,
            null,
            null,
            false,
            $legend ? self::reach_legend() : [],
        );
    }

    /**
     * "Cursos": every course of THIS category only (never the subtree), sorted by fullname (R8),
     * read through {@see course_list::row()} like the page: a status-only row -- no numbers at
     * all -- for every course without figures (R2/R3), including one whose population is now
     * under the CURRENT k although it was built as aggregable.
     *
     * @param array[] $courses {@see course_list::page()} rows.
     * @return section
     */
    private static function courses_section(array $courses): section {
        $columns = [
            ['label' => get_string('export:inst:col:course', 'local_datacurso_heatmap'), 'width' => 35.0, 'weight' => 2.5],
            ['label' => get_string('export:inst:col:status', 'local_datacurso_heatmap'), 'width' => 16.0, 'weight' => 1.2],
            ['label' => get_string('export:inst:col:enrolments', 'local_datacurso_heatmap'), 'width' => 14.0, 'weight' => 1.0],
            ['label' => get_string('export:inst:col:reach', 'local_datacurso_heatmap'), 'width' => 14.0, 'weight' => 1.0],
            ['label' => get_string('export:inst:col:cold', 'local_datacurso_heatmap'), 'width' => 16.0, 'weight' => 1.2],
        ];
        $rows = [];
        foreach ($courses as $course) {
            $row = [cell::text($course['fullname']), cell::text($course['statuslabel'])];
            if (!$course['aggregable']) {
                $rows[] = array_merge($row, array_fill(0, 3, cell::suppressed(self::SUPPRESSED_SYMBOL)));
                continue;
            }
            $rows[] = array_merge($row, [
                cell::number((string) $course['population'], (float) $course['population']),
                self::reach_cell((float) $course['reachpct']),
                cell::text($course['coldcount'] . ' / ' . $course['trackablecms']),
            ]);
        }
        return new section(
            'courses',
            get_string('export:inst:sheet:courses', 'local_datacurso_heatmap'),
            $columns,
            $rows,
            1,
            null,
            null,
            false,
            self::reach_legend(),
        );
    }

    /**
     * A reach cell on the heat scale of the course map: the only coloured figure.
     *
     * @param float $reach Reach percentage.
     * @return cell
     */
    private static function reach_cell(float $reach): cell {
        return cell::heat(
            institutional_cards::percent($reach),
            $reach / 100.0,
            heat_scale::bucket('alcance', $reach),
            percent::excel_format(1)
        );
    }

    /**
     * The heat scale legend under the reach table.
     *
     * @return array<int, array{level: int, text: string}>
     */
    private static function reach_legend(): array {
        return array_map(
            fn(array $swatch): array => ['level' => $swatch['bucket'], 'text' => $swatch['rangelabel']],
            heat_scale::legend_swatches('percent')
        );
    }

    /**
     * "Cold activities": the subtree's own per-module cold breakdown ({@see rollup::kpis()}'s
     * `bymod`, already sorted by module name), suppressed entirely (R7) when the total is under k.
     *
     * @param array $kpis {@see rollup::kpis()} of the subtree total (not under k).
     * @return section
     */
    private static function cold_activities_section(array $kpis): section {
        $columns = [
            ['label' => get_string('export:inst:col:module', 'local_datacurso_heatmap'), 'width' => 24.0, 'weight' => 1.5],
            ['label' => get_string('export:inst:col:trackable', 'local_datacurso_heatmap'), 'width' => 16.0, 'weight' => 1.0],
            ['label' => get_string('export:inst:col:cold', 'local_datacurso_heatmap'), 'width' => 16.0, 'weight' => 1.0],
        ];
        $rows = [];
        foreach ($kpis['bymod'] as $mod) {
            $rows[] = [
                cell::text(self::type_name((string) $mod['modname'])),
                cell::number((string) $mod['cms'], (float) $mod['cms']),
                cell::number((string) $mod['cold'], (float) $mod['cold']),
            ];
        }
        return new section(
            'coldactivities',
            get_string('export:inst:sheet:coldactivities', 'local_datacurso_heatmap'),
            $columns,
            $rows
        );
    }

    /**
     * Localised name of an activity type ("Assignment"), or its plugin name ("assign") when the
     * type has none, like the course story does.
     *
     * @param string $modname Module name.
     * @return string
     */
    private static function type_name(string $modname): string {
        if (get_string_manager()->string_exists('modulename', 'mod_' . $modname)) {
            return get_string('modulename', 'mod_' . $modname);
        }
        return $modname;
    }

    /**
     * "Policy": the anti-ranking policy note (R8), a single informational block, no columns.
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
}
