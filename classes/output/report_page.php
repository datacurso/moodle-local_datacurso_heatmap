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

use local_datacurso_heatmap\local\charts\summary;
use local_datacurso_heatmap\local\config;
use local_datacurso_heatmap\local\cohorts;
use local_datacurso_heatmap\local\heat_scale;
use local_datacurso_heatmap\local\course_map;
use local_datacurso_heatmap\local\empty_state as empty_cause;
use local_datacurso_heatmap\local\intervention;
use local_datacurso_heatmap\local\names;
use local_datacurso_heatmap\local\percent;
use local_datacurso_heatmap\local\period_change;
use local_datacurso_heatmap\local\duration;
use local_datacurso_heatmap\local\period_change_text;
use local_datacurso_heatmap\reportbuilder\local\systemreports\compare_activities;
use local_datacurso_heatmap\reportbuilder\local\systemreports\course_activities;
use core_reportbuilder\system_report_factory;
use local_datacurso_heatmap\local\report;
use local_datacurso_heatmap\local\snapshot;
use local_datacurso_heatmap\local\snapshot_pending;
use local_datacurso_heatmap\local\state;

/**
 * Assembles the report page: the report's own course map (no iframe) with heat values attached
 * per metric, plus the cohort selector state. All narrowing (group, cohort) is a page reload via
 * GET (only the METRIC switch needs to avoid a reload); the JSON data island therefore only ever
 * needs to carry every metric's values for the CURRENT group/cohort selection, never every
 * combination at once.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class report_page implements \renderable, \templatable {
    /** @var string[] Metrics always offered, in display order. */
    private const CORE_METRICS = ['alcance', 'tiempo', 'scroll'];

    /**
     * @var int Number of discrete colour-scale buckets, SHARED by the course map and the 7x24
     * calendar (both
     * visualizations now render through the SAME 6-step dark-green -> deep-orange palette,
     * {@see self::HEAT_TOKENS} in styles.css, `--dchm-heat-1..6`). Deliberately a single constant
     * now (the map used to clamp at 5 buckets, ColorBrewer YlOrRd, with the calendar alone at 6 --
     * see this constant's own git history for that prior split): bucket 1 is ALWAYS a genuine
     * recorded zero for both visualizations (never "no data at all", which each caller renders as
     * its own separate hatched "no data" pattern), buckets 2-6 are non-zero, in ascending order.
     */
    private const LEVEL_BUCKETS = 6;

    /**
     * @var array<string, float[]> Fixed colour-scale bounds per metric, shared with the institutional
     * view and the downloads ({@see heat_scale::THRESHOLDS}, which documents the bucketing).
     */
    private const METRIC_THRESHOLDS = heat_scale::THRESHOLDS;

    /** @var string User preference remembering the map's "Change vs previous period" view. */
    public const CHANGE_PREFERENCE = 'local_datacurso_heatmap_mapchange';

    /** @var string User preference remembering the activity-per-hour view: 1 by date, 0 the typical week. */
    public const CALENDAR_VIEW_PREFERENCE = 'local_datacurso_heatmap_calendarview';

    /** @var \stdClass Course record. */
    private \stdClass $course;

    /** @var string Selected metric. */
    private string $metric;

    /** @var string Selected cohort: all|high|risk. */
    private string $cohort;

    /** @var int Selected group id. */
    private int $groupid;

    /** @var array Extra template values (dates, groups, sesskey, urls, ...). */
    private array $extra;

    /**
     * Constructor.
     *
     * @param \stdClass $course Course record.
     * @param string $metric Selected metric (validated/normalized by the caller).
     * @param string $cohort Selected cohort: all|high|risk.
     * @param int $groupid Resolved group id.
     * @param array $extra Extra values merged verbatim into the template context.
     */
    public function __construct(\stdClass $course, string $metric, string $cohort, int $groupid, array $extra) {
        $this->course = $course;
        $this->metric = in_array($metric, [...self::CORE_METRICS, 'frustracion'], true) ? $metric : self::CORE_METRICS[0];
        $this->cohort = in_array($cohort, ['all', 'high', 'risk'], true) ? $cohort : 'all';
        $this->groupid = $groupid;
        $this->extra = $extra;
    }

    /**
     * Build the template context, including the `dchm-data` JSON island payload.
     *
     * Report-export: the composition of the public builders below
     * ({@see self::map_context()}, {@see self::findings_context()}, {@see self::calendar_context()},
     * {@see self::compare_context()}, {@see self::freshness()}), so export.php shapes each tab
     * with exactly the code the page renders.
     *
     * Per-tab no-access flags ($extra, set by view.php from {@see \local_datacurso_heatmap\local\view_state::group_empty()}):
     * `mapnoaccess` (map_context fetches nothing), `calnoaccess` (nested as `calendar.noaccess`),
     * `cmpnoaccess`/`fndnoaccess` (passed through at the top level).
     *
     * @param \renderer_base $output Renderer requesting this export.
     * @return array Template context for templates/report.mustache.
     */
    public function export_for_template(\renderer_base $output): array {
        $context = $this->map_context($output);
        // The "View as table" switch: the map's activities as a Report Builder table, only when the map has data.
        $context['hasmaptable'] = false;
        $context['maptablehtml'] = '';
        $parameters = $this->extra['mapreportparams'] ?? null;
        if ($parameters !== null && $this->map_has_activities($context)) {
            $context['maptablehtml'] = $this->report_table_html(course_activities::class, $parameters);
            $context['hasmaptable'] = $context['maptablehtml'] !== '';
        }
        // The Summary, the first tab, reads the map's own period and group.
        $context['summary'] = $this->summary_context();
        $context += $this->findings_context(
            $this->extra['rawfindings'] ?? [],
            $this->extra['rawtrendfindings'] ?? [],
            get_fast_modinfo($this->course)
        );
        // The calendar tab owns its own filters row (view.php's `calfilters`), independent of
        // every other tab -- nested INSIDE this
        // template's own `calendar` sub-object (never at this method's own top level) for the
        // exact same reason `legendunit`/`legendswatches` already are, per this class's own
        // {@see self::export_calendar()} docblock and calendar.mustache's own note: this whole
        // partial is only ever included scoped as `{{#calendar}}...{{/calendar}}`, so a key meant
        // for it must live inside that same sub-object, never rely on a cross-scope Mustache
        // fallback.
        $context['calendar'] = $this->calendar_context(
            $this->extra['rawcalendar'] ?? null,
            $this->extra['rawcalendartrend'] ?? null,
            $this->build_calendar_trend_chart($output, $this->extra['rawcalendartrend'] ?? null)
        ) + [
            'filters' => $this->extra['calfilters'] ?? null,
            'pending' => $this->extra['calpending'] ?? null,
            'noaccess' => !empty($this->extra['calnoaccess']),
        ];
        // The calendar's legend (templates/report.mustache) only shows with a grid; then it carries
        // the privacy text and the filters panel does not repeat it.
        $calendar = $context['calendar'];
        if (!empty($calendar['available']) && empty($calendar['suppressed']) && empty($calendar['emptystate'])) {
            $context['calendar']['legendinfo'] = self::legend_info(
                'calendar',
                (int) $context['calendar']['population'],
                $context['calendar']['filters']['privacynote'] ?? null
            );
            // The typical week: heatmap and bars at course or group level, with the continuous
            // scale of the legend running up to the largest average.
            $week = hour_charts::context(
                $this->extra['rawcalendar']['grid'] ?? [],
                $this->extra['rawcalendartrend'] ?? null,
                config::min_cohort_size()
            );
            $context['calendar']['week'] = $week;
            $context['calendar']['legendgradient'] = true;
            $context['calendar']['legendmaxlabel'] = $week['max'];
            if (is_array($context['calendar']['filters'])) {
                $context['calendar']['filters']['privacyinlegend'] = true;
            }
        }
        // The activity-per-hour tab opens on the typical week unless the teacher chose "By date".
        $bydate = (bool) get_user_preferences(self::CALENDAR_VIEW_PREFERENCE, 0);
        $context['calendarview'] = $bydate ? 'date' : 'week';
        $context['calendar']['viewbydate'] = $bydate;
        $context['compare'] = $this->compare_context($this->extra['rawcompare'] ?? null);
        $context['hascompare'] = $context['compare'] !== null;
        if (!empty($context['compare']['hastable'])) {
            $context['compare']['tablehtml'] = $this->compare_table_html();
        }

        // Report snapshots: the status card's freshness line. Every tab's data has been read by
        // now (view.php fetched calendar/compare/findings, this method the map), so the OLDEST
        // snapshot actually served decides "Datos de hace X"; any stale one adds the background-
        // update note. Nothing served (layer unavailable, or every tab pending) keeps view.php's
        // own lastrun-based fallback text unchanged.
        $context += self::freshness();

        unset(
            $this->extra['rawfindings'],
            $this->extra['rawtrendfindings'],
            $this->extra['rawcalendar'],
            $this->extra['rawcalendartrend'],
            $this->extra['rawcompare'],
            $this->extra['calfilters'],
            $this->extra['calpending'],
            $this->extra['pendingsince'],
            $this->extra['calnoaccess'],
            $this->extra['calemptycause'],
            $this->extra['cmpemptycause'],
            $this->extra['fndemptycause']
        );

        // Note: `mapfilters`/`cmpfilters`/`fndfilters` (view.php) stay in `$this->extra` and merge in
        // via the `+` below, unchanged -- report.mustache/compare.mustache/findings.mustache are
        // all included UNSCOPED (this class's own top level IS their own template's root context),
        // unlike calendar.mustache above. map_context() already returned its own `mapfilters`
        // (with `exportdisabled`), which wins over $extra's copy.
        return $context + $this->extra;
    }

    /**
     * The Summary tab's context: five figures with their change and four charts, for the period and the
     * group of the course map (the Summary has no filters of its own). A viewer without access to any
     * group fetches nothing; a view that is still being prepared shows the "Calculating" block; a
     * selection under the minimum group size shows only a message.
     *
     * @return array For templates/summary.mustache.
     */
    private function summary_context(): array {
        if (!empty($this->extra['mapnoaccess'])) {
            return ['hasfigures' => false, 'pending' => null, 'message' => get_string('groupnoaccess', 'local_datacurso_heatmap')];
        }
        try {
            $summary = summary::build($this->course, (int) $this->extra['start'], (int) $this->extra['end'], $this->groupid);
        } catch (snapshot_pending $exception) {
            return [
                'hasfigures' => false, 'message' => '',
                'pending' => summary_cards::pending_context(
                    $exception->keys,
                    $this->groupid,
                    (int) ($this->extra['pendingsince'] ?? time())
                ),
            ];
        }
        return summary_cards::context($summary) + ['pending' => null];
    }

    /**
     * The course-map tab's own context: the map tree with heat values per metric, the legend,
     * the metric/cohort selectors and the `dchm-data` JSON island, plus the map's own
     * "Calculando…" (`mappending`) and no-access (`mapnoaccess`) states and its filters row with
     * `exportdisabled` set while either applies, and the `story` entry (map form id and disabled
     * state) that every tab's download menu uses for the course story.
     *
     * Security (report-export change): with `$extra['mapnoaccess']` set (view_state::group_empty()),
     * NOTHING is fetched -- no matrix, no cohort metadata -- and the map renders empty. Without the
     * flag, a no-access viewer's groupid 0 fails closed in {@see report::require_group_scope()}.
     *
     * @param \renderer_base $output Renderer.
     * @param bool $withisland Whether to encode the `dchm-data` JSON island (a download only
     *      reads the server-rendered tree and skips it).
     * @return array
     */
    public function map_context(\renderer_base $output, bool $withisland = true): array {
        $map = course_map::build($this->course);
        $start = $this->extra['start'];
        $end = $this->extra['end'];

        // One matrix query already carries every metric's columns per cmid, so a single call
        // (itself cached by report::matrix()) is enough for every offered metric, not one call per
        // metric name.

        // Report snapshots: the map tab's own "Calculando…" state. When its snapshot is missing and
        // cannot be computed inline, report::matrix() throws snapshot_pending (an adhoc build is
        // already queued): the tab renders templates/snapshot_pending.mustache instead of the map,
        // and every downstream consumer below sees the same empty, unsuppressed shape matrix()
        // itself returns for "no population" -- so nothing else on the page needs a special case.
        // One snapshot row carries all three cohorts, so the 'high'/'risk' calls below are served
        // by the SAME fetch; they are only skipped once the first call already came back pending.
        $emptymatrix = ['population' => 0, 'suppressed' => false, 'metrics' => []];
        $mappending = null;
        $mapnoaccess = !empty($this->extra['mapnoaccess']);
        if ($mapnoaccess) {
            $matrix = $emptymatrix;
        } else {
            try {
                $matrix = report::matrix($this->course, $start, $end, $this->groupid, $this->cohort);
            } catch (snapshot_pending $exception) {
                $mappending = [
                    'groupid' => $this->groupid,
                    'since' => (int) ($this->extra['pendingsince'] ?? time()),
                    'keys' => implode(',', $exception->keys),
                ];
                $matrix = $emptymatrix;
            }
        }
        $population = $matrix['population'];
        $suppressed = $matrix['suppressed'];
        // A no-access map renders exactly like a suppressed one (no cells at all), but keeps its
        // own `mapnoaccess` flag so the template shows the "not in any group" notice instead.
        $hidemap = $suppressed || $mapnoaccess;

        $hasfrustration = false;
        foreach ($matrix['metrics'] as $row) {
            if (($row['frustration'] ?? 0) > 0) {
                $hasfrustration = true;
                break;
            }
        }

        $metricoptions = self::CORE_METRICS;
        if ($hasfrustration) {
            $metricoptions[] = 'frustracion';
        }
        if (!in_array($this->metric, $metricoptions, true)) {
            $this->metric = self::CORE_METRICS[0];
        }

        // Detail-panel extras: a "Notas altas vs En riesgo" comparison needs BOTH grade cohorts'
        // own matrices regardless of which cohort filter is
        // currently selected, so this always asks for 'high' and 'risk' directly (never derives
        // them from $this->cohort). report::matrix() already re-derives cohorts::compute() and
        // caches its result, so this costs at most two extra (cached) queries per page view, and
        // it enforces the exact same k-anonymity gate ({@see \local_datacurso_heatmap\local\config
        // ::min_cohort_size()}) the rest of this report already relies on -- a suppressed bucket
        // here means "hidden to protect privacy", never a partial/inferred number.
        $highmatrix = $emptymatrix;
        $riskmatrix = $emptymatrix;
        if ($mappending === null && !$mapnoaccess) {
            try {
                $highmatrix = report::matrix($this->course, $start, $end, $this->groupid, 'high');
                $riskmatrix = report::matrix($this->course, $start, $end, $this->groupid, 'risk');
            } catch (snapshot_pending $exception) {
                // Detail-panel cohort bars only: degrade to "not available", never block the map.
                $highmatrix = $emptymatrix;
                $riskmatrix = $emptymatrix;
            }
        }
        // Reading `!$highmatrix['suppressed'] && !$riskmatrix['suppressed']` would be wrong here:
        // matrix() returns its own zero-valued, suppressed=FALSE `$empty` shape both when a cohort
        // is genuinely disabled (no course grade item at all, {@see cohorts::compute()}'s own
        // 'available' false) AND when there is simply no trackable population -- neither case
        // means "available", it just happens to share the same suppressed=false shape as a real,
        // unsuppressed 0-population result. Asking {@see cohorts::compute()} directly for
        // 'available' plus each bucket's own 'suppressed' flag is the actual, non-conflated
        // signal: available means "there IS a usable course grade item AND both grade cohorts
        // individually clear k-anonymity", exactly matching
        // {@see \local_datacurso_heatmap\output\report_page_test}'s own
        // "no course grade item -> hascohorthiddentext" expectation.
        $cohortbuckets = $mapnoaccess
            ? ['available' => false, 'needsupdate' => false,
                'high' => ['count' => 0, 'suppressed' => false], 'risk' => ['count' => 0, 'suppressed' => false]]
            : filters_context::cohort_meta($this->course->id, $this->groupid);
        $cohortcompareavailable = $cohortbuckets['available']
            && !$cohortbuckets['high']['suppressed']
            && !$cohortbuckets['risk']['suppressed'];

        // Panel trend per cm: the map period against the period of equal length right before it,
        // with the map's own group and grade level (never the Before / after tab's periods).
        // report::compare() counts a period without data as 0 %, so the panel only reads a delta
        // as a trend when both periods have data ({@see self::detail_trend()}).
        $comparerows = [];
        $bothperiods = false;
        $compared = null;
        if ($mappending === null && !$mapnoaccess && !$suppressed) {
            try {
                $compared = report::compare(
                    $this->course,
                    report::previous_period($start, $end),
                    ['start' => $start, 'end' => $end],
                    $this->groupid,
                    $this->cohort
                );
                $comparerows = $compared['rows'];
                $bothperiods = self::period_has_data($compared['before']) && self::period_has_data($compared['after']);
            } catch (snapshot_pending $exception) {
                // The trend is optional: without the previous period the panel shows none.
                $comparerows = [];
            }
        }

        // Related findings per cm (raw structs, not yet localized-and-shaped by
        // {@see self::export_findings()} below -- `text` is already plain, localized output either
        // way).
        // Intervention extras: computed once per page view, never per-cm, so N cms cost exactly
        // one extra capability check and one extra query, not N of each.
        // `canintervene` gates the button only; `history_for_course()` is aggregate-only
        // (recipientcount/returnedcount) and is shown alongside it rather than to every viewreport
        // holder, the same conservative "only the people who can act on it see it" choice this
        // report already makes for the refresh control.
        $canintervene = has_capability(
            'local/datacurso_heatmap:intervene',
            \context_course::instance($this->course->id)
        );
        $interventionhistorybycmid = $canintervene ? intervention::history_for_course($this->course->id) : [];
        $nextallowedbycmid = $canintervene ? intervention::next_allowed_for_course($this->course->id) : [];

        $rawfindings = $this->extra['rawfindings'] ?? [];
        $findingsbycmid = [];
        foreach ($rawfindings as $finding) {
            // A section-level finding (e.g. TYPE_SECTION_DROP) carries `cmid` => 0 and its own
            // `sectionid`: it belongs to no activity's detail panel.
            if ($finding['cmid'] && ($finding['sectionid'] ?? null) === null) {
                $findingsbycmid[$finding['cmid']][] = $finding['text'];
            }
        }

        // Change against the previous period: three cards, a reading sentence and a badge per cell,
        // all from the one comparison above, so they follow the map's group, grade level and the
        // same privacy floor. Nothing is built when either period is hidden or has no data.
        [$changesummary, $changes] = $this->change_against_previous($compared, $map['cms'], $start, $end);
        $changeavailable = (bool) $changes;
        $changeview = $changeavailable && (bool) get_user_preferences(self::CHANGE_PREFERENCE, 0);

        $cms = [];
        if (!$hidemap) {
            foreach ($map['cms'] as $cmid => $cm) {
                $exported = $this->export_cm($cm, $cmid, $matrix['metrics'], $metricoptions, $population);
                $exported += self::cell_change(isset($matrix['metrics'][$cmid]) ? ($changes[$cmid] ?? null) : null);
                // Mustache cannot index `metrics` by the dynamic `$this->metric` key, so the
                // server-rendered (no-JS / first-paint) markup also gets a flattened "current"
                // triple; map.js overwrites these on a client-side metric switch using the full
                // per-metric data already in the JSON island below.
                $bymetric = $exported['metrics'];
                $current = $bymetric[$this->metric];
                $exported['currentvalue'] = $current['display'];
                $exported['currentlevel'] = $current['level'];
                $exported['currentlevelbucket'] = $current['levelbucket'];
                $exported['currentnodata'] = $current['nodata'];
                $exported['metrics'] = array_values(array_map(
                    fn($name) => ['name' => $name] + $bymetric[$name],
                    $metricoptions
                ));
                $exported['detail'] = $this->export_detail(
                    $cmid,
                    $matrix['metrics'][$cmid] ?? null,
                    $population,
                    $hasfrustration,
                    $highmatrix,
                    $riskmatrix,
                    $cohortcompareavailable,
                    (bool) $cohortbuckets['available'],
                    $comparerows[$cmid] ?? null,
                    $bothperiods,
                    $findingsbycmid[$cmid] ?? [],
                    // Intervention fields only ever apply to a real activity: never the course page
                    // or a section-level rollup, see export_detail()'s own docblock for why
                    // $allowintervene gates this.
                    $canintervene,
                    $interventionhistorybycmid[$cmid] ?? [],
                    $nextallowedbycmid[$cmid] ?? 0
                );
                $exported['detail'] += $this->export_chapters($cmid, $matrix['metrics'][$cmid] ?? null);
                $cms[$cmid] = $exported;
            }
        }

        // An empty section (or one holding only non-trackable cms, e.g. labels, which have no view
        // page and so can never carry heat data -- course_map::add_cm()'s own 'trackable' flag
        // already says so) carries no heat signal at all and is hidden entirely, rather than
        // rendering an empty-looking block.
        $trackablesections = self::filter_untrackable_sections($map['sections'], $map['cms']);
        $exportedsections = $hidemap ? [] : $this->export_sections($trackablesections, $cms);
        $singlecm = (!$hidemap && $map['singlecmid'] !== null) ? ($cms[$map['singlecmid']] ?? null) : null;

        $cohortsdata = $cohortbuckets;
        // H08: the detail panel shows the map's period; say so, since a finding may describe another.
        $periodnote = get_string('detail:periodnote', 'local_datacurso_heatmap', (object) [
            'from' => userdate($start, get_string('strftimedateshort', 'langconfig')),
            'to' => userdate(max($start, $end - DAYSECS), get_string('strftimedateshort', 'langconfig')),
        ]);

        $context = [
            'courseid' => $this->course->id,
            'mappending' => $mappending,
            'legendmin' => 0,
            'legendmax' => 100,
            'legendswatches' => self::legend_swatches($this->metric),
            'population' => $population,
            'populationsingular' => $population === 1,
            'suppressed' => $suppressed,
            'issections' => $map['mode'] === 'sections',
            'issingle' => $map['mode'] === 'single',
            'sections' => $exportedsections,
            'singlecm' => $singlecm,
            'currentmetric' => $this->metric,
            'changesummary' => $changesummary,
            'changeavailable' => $changeavailable,
            'changeview' => $changeview,
            'changetoggle' => [
                'label' => get_string('change:toggle:label', 'local_datacurso_heatmap'),
                'change' => get_string('change:toggle:change', 'local_datacurso_heatmap'),
                'figure' => get_string('change:toggle:figure', 'local_datacurso_heatmap'),
                'changepressed' => $changeview,
                'figurepressed' => !$changeview,
            ],
            'metricoptions' => array_map(fn($name) => [
                'value' => $name,
                'label' => get_string('metric:' . $name, 'local_datacurso_heatmap'),
                'selected' => $name === $this->metric,
            ], $metricoptions),
            'cohortoptions' => [
                [
                    'value' => 'all',
                    'label' => get_string('cohort:all', 'local_datacurso_heatmap'),
                    'selected' => $this->cohort === 'all',
                ],
                [
                    'value' => 'high',
                    'label' => get_string('cohort:high', 'local_datacurso_heatmap'),
                    'selected' => $this->cohort === 'high',
                    'disabled' => !$cohortsdata['available'],
                ],
                [
                    'value' => 'risk',
                    'label' => get_string('cohort:risk', 'local_datacurso_heatmap'),
                    'selected' => $this->cohort === 'risk',
                    'disabled' => !$cohortsdata['available'],
                ],
            ],
            'cohortunavailable' => !$cohortsdata['available'],
            'cohortneedsupdate' => $cohortsdata['needsupdate'],
            'suppressedmessage' => get_string('suppressedcohort', 'local_datacurso_heatmap', config::min_cohort_size()),
            'legendunit' => get_string('unitlabel:' . $this->metric, 'local_datacurso_heatmap'),
            'legenddirection' => self::metric_direction($this->metric),
            'legendworse' => self::metric_direction($this->metric) === 'worse',
            // This value is rendered straight into an inline <script> block by the mustache
            // template (never HTML-escaped the way a normal Mustache {{ }} variable would be), so
            // it must be safe to sit inside `<script>...</script>` on its own: JSON_HEX_TAG/AMP stop
            // a stray `</script>` or `&` in any string field (activity name, label) from breaking
            // out of the script context, same convention as setting_availability_summary.php.
            'datajson' => !$withisland ? '' : json_encode([
                'mode' => $map['mode'],
                // Each activity travels once, in `cms`; the tree only references it by cmid (R10).
                'sections' => self::island_sections($exportedsections),
                'cms' => array_values($cms),
                'singlecmid' => $map['singlecmid'],
                'metric' => $this->metric,
                'changeview' => $changeview,
                'metricoptions' => $metricoptions,
                'population' => $population,
                'suppressed' => $suppressed,
                // The legend scale of every offered metric and its number of swatches: on a
                // client-side metric switch, amd/src/map.js loads that scale's swatch labels
                // (legend:<scale>:<bucket>) through core/str, the same strings
                // {@see self::legend_swatches()} renders for the first paint.
                'metriclegendtypes' => array_combine($metricoptions, array_map(
                    fn($name) => self::legend_type($name),
                    $metricoptions
                )),
                'legendbuckets' => self::LEVEL_BUCKETS,
                // The colour scale of each metric, so a client-side switch repaints the map and the
                // legend with the scale of the new metric.
                'metricdirections' => array_combine($metricoptions, array_map(
                    fn($name) => self::metric_direction($name),
                    $metricoptions
                )),
                // Request context for the intervention modal: the map tab's OWN group/date
                // selection -- view.php's own `$template['from']`/`['to']` ARE the map
                // tab's resolved dates; `mapfrom`/`mapto` are a
                // DIFFERENT, per-tab-filter-form concept nested inside `$mapfilters`, not a
                // top-level key on $this->extra (confirmed via the required live render_view.php
                // smoke test -- the first version of this code silently read an undefined key).
                // `canintervene` mirrors `$canintervene` above so the JS module never has to infer
                // capability from whether any cm happens to carry `showintervene` (a suppressed/
                // empty map would otherwise look identical to "no capability").
                'reqcontext' => [
                    'courseid' => $this->course->id,
                    'groupid' => $this->groupid,
                    'cohort' => $this->cohort,
                    'from' => $this->extra['from'] ?? '',
                    'to' => $this->extra['to'] ?? '',
                    'canintervene' => $canintervene,
                    // Recipient limit of one send, for the follow-up dialog's "too many recipients" message.
                    'maxrecipients' => config::intervention_max_recipients(),
                ],
                // This island is embedded inside a literal <script> tag: JSON_HEX_TAG/JSON_HEX_AMP
                // stop a teacher-chosen activity/section name containing "</script>" or "&" from
                // breaking out of the script context, regardless of its `type` attribute.
                // JSON_HEX_APOS/JSON_HEX_QUOT are added too (harmless for a JSON consumer: quotes
                // inside a string value are already escaped either way) for defence in depth against
                // any future non-JSON.parse consumer of this payload. Deliberately still WITHOUT
                // JSON_UNESCAPED_SLASHES: the default escaped "\/" is extra, redundant protection
                // for the same "</script>" case.
            ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
        ];

        $context['mapnoaccess'] = $mapnoaccess;
        $context['detailperiodnote'] = $periodnote;
        // H10: say it when the map is empty because consent leaves students out.
        $consentnote = $mapnoaccess ? null : self::privacy_note((int) $this->course->id, $this->groupid);
        $context['consentemptytext'] = !empty($consentnote['emptyreport'])
            ? get_string('consent:emptyreport', 'local_datacurso_heatmap')
            : '';
        // No counted students at all: say so, unless consent (or another notice) already explains it.
        $context['nostudentstext'] = ($population === 0 && !$suppressed && !$mapnoaccess && $mappending === null
            && $context['consentemptytext'] === '')
            ? get_string('story:empty:nostudents', 'local_datacurso_heatmap')
            : '';
        // The welcome of an empty map. The sentences above stay for the downloads, which read them.
        $context['mapemptystate'] = ($mapnoaccess || $mappending !== null) ? null : empty_state::context(
            'map',
            empty_cause::for_course($this->course, $this->groupid, $start, $end, $suppressed)
        );
        $context['legendinfo'] = self::legend_info(
            'map',
            $population,
            $consentnote,
            ['hasdirection' => true, 'worse' => self::metric_direction($this->metric) === 'worse',
                'changehelp' => (string) ($changesummary['help'] ?? '')]
        );
        if (isset($this->extra['mapfilters']) && is_array($this->extra['mapfilters'])) {
            // Report-export: the map tab's "Descargar" buttons are server-rendered disabled while
            // the map itself is pending or not accessible (spec: buttons disabled while pending).
            $mapfilters = $this->extra['mapfilters'];
            $mapfilters['exportdisabled'] = !empty($mapfilters['exportdisabled']) || $mappending !== null || $mapnoaccess;
            // The map's legend is always on screen and carries the privacy text, so the panel skips it.
            $mapfilters['privacyinlegend'] = true;
            $context['mapfilters'] = $mapfilters;
            // Task 3219: every tab's "Download" menu offers the course story, which always submits
            // the map's own form (story.php reads only the map's dates and group).
            $context['story'] = [
                'formid' => $mapfilters['formid'] ?? '',
                'disabled' => $mapfilters['exportdisabled'],
            ];
        }
        return $context;
    }

    /**
     * The Findings tab's own cards (public so export.php shapes findings with the same code).
     *
     * @param array $rawfindings {@see \local_datacurso_heatmap\local\findings::compute()} structs
     *                           (already cohort-filtered by the loader).
     * @param array $rawtrendfindings {@see \local_datacurso_heatmap\local\findings::trend()} structs.
     * @param \course_modinfo $modinfo This course's modinfo, for resolving names.
     * @return array{findings: array, hasfindings: bool, findingscount: int, trendfindings: array,
     *      hastrendfindings: bool, findingsgroups: array, hasfindingsgroups: bool, fndemptystate: ?array,
     *      nowarnings: bool} `fndemptystate` is the welcome of an empty tab, `nowarnings` the "data but no
     *      warnings" state (the tab has no welcome then).
     */
    public function findings_context(array $rawfindings, array $rawtrendfindings, \course_modinfo $modinfo): array {
        $context = [];
        // Without a resolved activity/section name, two findings of the same type and similar
        // values (e.g. two cold activities) would be visually indistinguishable cards -- the only
        // thing that would tell them apart is the invisible `data-cmid` attribute. Resolved here
        // (never baked into the {@see \local_datacurso_heatmap\local\findings} struct itself),
        // mirroring how {@see self::export_compare()} already resolves cm names from modinfo. A
        // section-drop finding carries its own `sectionid`
        // ({@see \local_datacurso_heatmap\local\findings::build()}), so
        // {@see self::export_findings()} reads the id straight off the struct rather than needing
        // a fragile regex over localized text.
        $context['findings'] = $this->export_findings($rawfindings, $modinfo);
        $context['hasfindings'] = (bool) $context['findings'];
        $context['trendfindings'] = $this->export_findings($rawtrendfindings, $modinfo);
        // The tab badge counts the findings of the chosen period only: the before / after trends
        // compare two other periods and are listed apart.
        $context['findingscount'] = count($context['findings']);
        $context['hastrendfindings'] = (bool) $context['trendfindings'];
        // Cards grouped by severity into three named sections plus a fourth for the before/after
        // trend cards, each rendered with
        // the SAME card markup (templates/findings.mustache now has one loop, not two near-
        // duplicate `<ul>` blocks). A group with zero cards is simply never added here (never
        // rendered-but-empty in the template): findings.mustache's own `hasfindingsgroups` mirrors
        // `hasfindings` for the whole-tab empty state. the report's side menu badge shows
        // `findingscount` only when the period has findings (`hasfindings`).
        $findingsgroups = [];
        $severitygroups = ['high' => 'finding:group:high', 'warn' => 'finding:group:warn', 'info' => 'finding:group:info'];
        foreach ($severitygroups as $severity => $stringkey) {
            $groupfindings = array_values(array_filter(
                $context['findings'],
                fn(array $finding): bool => $finding['severity'] === $severity
            ));
            if ($groupfindings) {
                $findingsgroups[] = [
                    'key' => $severity,
                    'heading' => get_string($stringkey, 'local_datacurso_heatmap'),
                    'count' => count($groupfindings),
                    'note' => '',
                    'findings' => $groupfindings,
                ];
            }
        }
        if ($context['trendfindings']) {
            $findingsgroups[] = [
                'key' => 'trend',
                'heading' => get_string('finding:trendheading', 'local_datacurso_heatmap'),
                'count' => count($context['trendfindings']),
                // Trend cards follow the Before / after tab's two periods, never this tab's own.
                'note' => get_string('finding:trendnote', 'local_datacurso_heatmap'),
                'findings' => $context['trendfindings'],
            ];
        }
        $context['findingsgroups'] = $findingsgroups;
        $context['hasfindingsgroups'] = (bool) $findingsgroups;
        // Nothing to list: either the tab has no data (the welcome says why), or it has data and no warnings.
        $cause = $this->extra['fndemptycause'] ?? null;
        $context['fndemptystate'] = empty_state::context('findings', $cause);
        $context['nowarnings'] = !$context['hasfindings'] && $cause === null
            && empty($this->extra['fndnoaccess']) && empty($this->extra['fndpending']);
        return $context;
    }

    /**
     * The calendar tab's own 7x24 context, without the page-only
     * `filters`/`pending`/`noaccess` keys {@see self::export_for_template()} adds on top.
     *
     * @param ?array $raw {@see \local_datacurso_heatmap\local\calendar::build()} result, or null.
     * @param ?array $trend {@see \local_datacurso_heatmap\local\calendar::daily_trend()} result, or null.
     * @param string $trendchart Pre-rendered trend chart HTML ('' when not rendered, e.g. export).
     * @return array
     */
    public function calendar_context(?array $raw, ?array $trend, string $trendchart = ''): array {
        return $this->export_calendar($raw, $trend, $trendchart)
            + ['emptystate' => empty_state::context('calendar', $this->extra['calemptycause'] ?? null)];
    }

    /**
     * Whether the map shows activities: not hidden, still being prepared, empty or out of the viewer's reach.
     *
     * @param array $mapcontext The context {@see self::map_context()} returned.
     * @return bool
     */
    private function map_has_activities(array $mapcontext): bool {
        return empty($mapcontext['mapnoaccess']) && empty($mapcontext['mappending']) && empty($mapcontext['mapemptystate'])
            && empty($mapcontext['suppressed']);
    }

    /**
     * The Before / after table: the Report Builder system report of the course with the parameters
     * of this request (view.php), already rendered.
     *
     * @return string The table, or '' when the page was built without report parameters.
     */
    private function compare_table_html(): string {
        $parameters = $this->extra['cmpreportparams'] ?? null;
        return $parameters === null ? '' : $this->report_table_html(compare_activities::class, $parameters);
    }

    /**
     * One course system report with the parameters of this request, already rendered. Report Builder
     * reloads it by AJAX with the same parameters, so the report checks who may see it again on every load.
     *
     * @param string $class System report class.
     * @param array $parameters Report parameters.
     * @return string
     */
    private function report_table_html(string $class, array $parameters): string {
        return system_report_factory::create(
            $class,
            \context_course::instance((int) $this->course->id),
            'local_datacurso_heatmap',
            'course',
            (int) $this->course->id,
            $parameters
        )->output();
    }

    /**
     * The compare tab's own before/after context.
     *
     * @param ?array $raw {@see \local_datacurso_heatmap\local\report::compare()} result, or null.
     * @return ?array
     */
    public function compare_context(?array $raw): ?array {
        $context = $this->export_compare($raw);
        if ($context === null) {
            return null;
        }
        return $context + ['emptystate' => empty_state::context('compare', $this->extra['cmpemptycause'] ?? null)];
    }

    /**
     * Freshness label from the snapshots served so far this request.
     *
     * @return array Either empty or {freshnesstext: string, freshnessstale: bool}.
     */
    public static function freshness(): array {
        return self::snapshot_freshness();
    }

    /**
     * The data age the status card shows: the age of the oldest prepared view served this request,
     * or, when none was served, the time since the last aggregation ("unknown" before the first).
     * The page and the downloads both use it, so they always say the same.
     *
     * @return string
     */
    public static function freshness_text(): string {
        $fresh = self::snapshot_freshness();
        return !empty($fresh['freshnesstext']) ? $fresh['freshnesstext'] : self::fallback_freshness_text();
    }

    /**
     * The data age from the last aggregation alone, for when no prepared view was served ("unknown"
     * before the first aggregation).
     *
     * @return string
     */
    public static function fallback_freshness_text(): string {
        $lastrun = (int) state::get('lastrun', 0);
        return $lastrun
            ? get_string('freshnessago', 'local_datacurso_heatmap', format_time(time() - $lastrun))
            : get_string('freshnessunknown', 'local_datacurso_heatmap');
    }

    /**
     * The one-line legend's summary and its info block (templates/legend.mustache `legendinfo`):
     * the contributing count, the short left-out count and, behind the info icon, the full privacy
     * text, the explanation of the change arrows and the "more is worse" note.
     *
     * @param string $tab Tab name, the suffix of the info block's id (one legend per tab).
     * @param int $population Students counted in this view.
     * @param ?array $note {@see self::privacy_note()} result of this tab's group, or null.
     * @param array $extra Map-only keys: hasdirection, worse, changehelp.
     * @return array
     */
    private static function legend_info(string $tab, int $population, ?array $note, array $extra = []): array {
        $info = [
            'id' => 'dchm-legend-info-' . $tab,
            'contributing' => $population === 1
                ? get_string('legend:contributingone', 'local_datacurso_heatmap')
                : get_string('legend:contributing', 'local_datacurso_heatmap', $population),
            'excluded' => (string) ($note['shorttext'] ?? ''),
            'privacytext' => (string) ($note['text'] ?? ''),
        ] + $extra;
        $info['hasexcluded'] = $info['excluded'] !== '';
        $info['hasprivacytext'] = $info['privacytext'] !== '';
        $info['haschangehelp'] = ($info['changehelp'] ?? '') !== '';
        $info['hasinfo'] = $info['hasprivacytext'] || $info['haschangehelp'] || !empty($info['hasdirection']);
        return $info;
    }

    /**
     * The teacher-facing consent-exclusion indicator: "N estudiantes no incluidos (privacidad)", or
     * "menos de K" instead of an exact count when the excluded count is small enough that naming
     * it, alongside the visible population, could let a teacher infer who specifically is
     * excluded.
     *
     * Null (nothing rendered) when the consent switch is off, or when nobody is excluded -- the
     * caller ({@see \local_datacurso_heatmap\output\filters_context::tabfilters()}, via view.php)
     * is also expected to pass null outright for a no-access tab, since population counts do not
     * apply there either.
     *
     * @param int $courseid Course id.
     * @param int $groupid Resolved group id for this tab (0 = whole course).
     * @return ?array{text: string, shorttext: string, emptyreport: bool, emptytext: ?string} Null, or the ready-to-render
     *      note text, which names the cause for the configured mode, whether the remaining students
     *      are fewer than the minimum group size (the report shows no figures because of consent)
     *      and, in that case, the explanation shown under the filters of every tab.
     */
    public static function privacy_note(int $courseid, int $groupid): ?array {
        if (
            !class_exists(\local_datacurso_heatmap\local\consent::class)
                || !\local_datacurso_heatmap\local\consent::is_active()
                || !\local_datacurso_heatmap\local\consent::applies_to($courseid)
        ) {
            return null;
        }
        $excluded = \local_datacurso_heatmap\local\population::excluded_count($courseid, $groupid);
        if ($excluded <= 0) {
            return null;
        }
        $mincohort = config::min_cohort_size();
        $mode = \local_datacurso_heatmap\local\consent::mode() === 'objection' ? 'objection' : 'required';
        if ($excluded < $mincohort) {
            $text = get_string('privacy:excluded:' . $mode . ':few', 'local_datacurso_heatmap', $mincohort);
            $short = get_string('privacy:short:' . $mode . ':few', 'local_datacurso_heatmap', $mincohort);
        } else if ($excluded === 1) {
            $text = get_string('privacy:excluded:' . $mode . ':one', 'local_datacurso_heatmap');
            $short = get_string('privacy:short:' . $mode . ':one', 'local_datacurso_heatmap');
        } else {
            $text = get_string('privacy:excluded:' . $mode, 'local_datacurso_heatmap', $excluded);
            $short = get_string('privacy:short:' . $mode, 'local_datacurso_heatmap', $excluded);
        }
        $remaining = count(\local_datacurso_heatmap\local\population::trackable_userids($courseid, $groupid));
        $emptyreport = $remaining < $mincohort;
        return [
            'text' => $text,
            // The short count of the one-line legend; it never names a small exact number either.
            'shorttext' => $short,
            'emptyreport' => $emptyreport,
            // Every tab explains under its filters why it shows no figures, not only the map.
            'emptytext' => $emptyreport ? get_string('consent:emptyreport', 'local_datacurso_heatmap') : null,
        ];
    }

    /**
     * Freshness label from the snapshots actually served this request
     * ({@see snapshot::served()}): the OLDEST builtat wins, since the page is only as fresh as its
     * stalest tab, and it is never newer than the last completed aggregation
     * ({@see state::data_current_as_of()}). Ages under a minute are shown as one minute rather
     * than "now ago".
     *
     * @return array Either empty (keep the caller's own lastrun-based fallback) or
     *               {freshnesstext: string, freshnessstale: bool}.
     */
    private static function snapshot_freshness(): array {
        if (!snapshot::available()) {
            return [];
        }
        $served = snapshot::served();
        if (!$served) {
            return [];
        }
        $oldest = state::data_current_as_of(min(array_column($served, 'builtat')));
        if ($oldest <= 0) {
            // No aggregation has completed yet: claim no age, the caller shows "unknown".
            return [];
        }
        $stale = in_array(true, array_column($served, 'stale'), true);
        return [
            'freshnesstext' => self::format_ago(max(MINSECS, time() - $oldest)),
            'freshnessstale' => $stale,
        ];
    }

    /**
     * "Data from ... ago."/"Datos de hace ..." text for an elapsed duration, with a correct EN/ES
     * singular for exactly one minute (bugfix: production showed "Datos de hace 1 minutos" --
     * get_string()'s {$a} interpolation cannot itself branch on the number it is given, and this
     * report's own age is almost always under an hour, the exact range core's {@see format_time()}
     * was being trusted -- wrongly -- to already pluralise correctly). Minute granularity only,
     * under an hour; an hour or more falls back to {@see format_time()} (day/hour pluralisation is
     * core's own concern, not reproduced here, since it is not what production reported).
     *
     * @param int $elapsed Elapsed seconds, already clamped to at least MINSECS by the caller.
     * @return string Localized "Data from ... ago." sentence.
     */
    private static function format_ago(int $elapsed): string {
        if ($elapsed < HOURSECS) {
            $minutes = max(1, (int) round($elapsed / MINSECS));
            if ($minutes === 1) {
                return get_string('snapshotageminute', 'local_datacurso_heatmap');
            }
            return get_string('snapshotageminutes', 'local_datacurso_heatmap', $minutes);
        }
        return get_string('snapshotage', 'local_datacurso_heatmap', format_time($elapsed));
    }

    /**
     * Turn deterministic finding structs ({@see \local_datacurso_heatmap\local\findings::build()})
     * into template-ready cards: the possible-cause ids are resolved to localized, non-accusatory
     * hint text here, never baked into the struct itself, so a future caller (e.g. the AI narrator)
     * can still work with the raw ids. The activity name is resolved the same way: a per-cm finding
     * with no name shown would be indistinguishable from any other finding of the same type, so
     * every card that carries a `cmid` also carries the cm's own formatted name here, resolved from
     * modinfo (never stored on the raw struct, mirroring {@see self::export_compare()}'s own
     * cm-name resolution).
     *
     * @param array $rawfindings Finding structs.
     * @param \course_modinfo $modinfo This course's modinfo, for resolving `cmid` to a name.
     * @return array Template-ready finding cards.
     */
    private function export_findings(array $rawfindings, \course_modinfo $modinfo): array {
        return array_map(function (array $finding) use ($modinfo): array {
            $cmid = $finding['cmid'];
            // A section-level finding (e.g. TYPE_SECTION_DROP) carries its own `sectionid` and
            // `cmid` 0 ("not tied to a single activity"); a course-wide one has a null cmid.
            $sectionid = $finding['sectionid'] ?? null;
            $name = ($sectionid === null && $cmid && isset($modinfo->cms[$cmid])) ? names::cm($modinfo->cms[$cmid]) : null;

            return [
                'type' => $finding['type'],
                'severity' => $finding['severity'],
                'ishigh' => $finding['severity'] === 'high',
                'iswarn' => $finding['severity'] === 'warn',
                'isinfo' => $finding['severity'] === 'info',
                'text' => $finding['text'],
                // A section-level finding's `cmid` (0, by that struct's own convention) is not a
                // real per-cm target -- `sectionid` is -- so `hascmid` must stay false for it, or
                // the template/JS would render+wire it as a data-cmid="0" card (the COURSE PAGE's
                // own target, amd/src/findings.js's `activate()`) instead of a section one.
                'cmid' => $sectionid !== null ? null : $finding['cmid'],
                'hascmid' => $sectionid === null && $finding['cmid'] !== null,
                'sectionid' => $sectionid,
                'hassectionid' => $sectionid !== null,
                'hastarget' => ($sectionid === null && $finding['cmid'] !== null) || $sectionid !== null,
                'name' => $name,
                'hasname' => $name !== null,
                'cohort' => $finding['cohort'],
                'hascauses' => (bool) $finding['suggestedcauses'],
                'causes' => array_map(
                    fn(string $id): string => get_string('finding:cause:' . $id, 'local_datacurso_heatmap'),
                    $finding['suggestedcauses']
                ),
            ];
        }, $rawfindings);
    }

    /**
     * Render the calendar's daily-trend line chart via Moodle's own chart API
     * (`\core\chart_line` + `\core\chart_series`, rendered through `$output->render($chart)`):
     * Moodle ships Chart.js through its OWN AMD modules (`core/chart_output_chartjs`), so this
     * plugin's own AMD builds need no new dependency at all -- {@see \local_datacurso_heatmap\local
     * \calendar::daily_trend()} supplies the data, this method only shapes it into the chart
     * object and lets core render the `<canvas>` + data island markup.
     *
     * Verified against this site's own Moodle 5.1 `chart_series`/`chart_line` (both `set_fill()`
     * and `set_smooth()` exist on the series, confirmed by reading `public/lib/classes/chart_*.php`
     * in the running container rather than assumed): a smooth line, no area fill under it.
     *
     * The area fill made the chart read as a thick, solid block
     * rather than a legible line, so `set_fill(false)` replaces the earlier `set_fill('origin')`.
     * `chart_series`/`chart_line` (`public/lib/classes/chart_series.php`, `chart_line.php` in this
     * Moodle 5.1 checkout) expose exactly `set_color()`, `set_colors()`, `set_smooth()`,
     * `set_fill()`, `set_labels()`, `set_type()`, `set_xaxis()`/`set_yaxis()` -- no line-width or
     * point-radius setter exists anywhere on the series, the chart, or `chart_base`, so a thinner
     * line / explicitly-sized per-day point markers are NOT achievable through this API without
     * patching Moodle core or shipping a bespoke Chart.js config; not attempted here.
     *
     * @param \renderer_base $output Renderer to render the chart through (this class's own
     *                      {@see self::export_for_template()} parameter -- {@see self::export_calendar()}
     *                      itself never receives $output, so this is built by the caller and passed
     *                      in as an already-rendered string, not built inside export_calendar()).
     * @param ?array $trend {@see \local_datacurso_heatmap\local\calendar::daily_trend()} result, or null.
     * @return string Rendered chart HTML, or '' when unavailable/suppressed/empty.
     */
    private function build_calendar_trend_chart(\renderer_base $output, ?array $trend): string {
        if ($trend === null || !$trend['available'] || $trend['suppressed'] || empty($trend['days'])) {
            return '';
        }

        $labels = [];
        $values = [];
        foreach ($trend['days'] as $day) {
            $moment = \DateTimeImmutable::createFromFormat('!Y-m-d', $day['date'], new \DateTimeZone('UTC'));
            $labels[] = $moment !== false ? userdate($moment->getTimestamp(), '%d %b') : $day['date'];
            $values[] = (int) $day['count'];
        }

        $series = new \core\chart_series(get_string('calendar:trendserieslabel', 'local_datacurso_heatmap'), $values);
        $series->set_smooth(true);
        // No area fill -- it read as a thick, solid block rather than
        // a legible line. `false` (Chart.js `fill: false`, passed through verbatim by
        // core/chart_output_chartjs) draws a plain line with no area underneath it.
        $series->set_fill(false);
        $series->set_color('#0f6cbf');

        $chart = new \core\chart_line();
        $chart->set_smooth(true);
        $chart->add_series($series);
        $chart->set_labels($labels);
        $chart->set_title(get_string('calendar:trendheading', 'local_datacurso_heatmap'));

        return $output->render($chart);
    }

    /**
     * Turn {@see \local_datacurso_heatmap\local\calendar::build()}'s raw grid into a template-ready
     * 7x24 table: day names and the per-cell accessible label are resolved here (never in the
     * calendar class itself, which stays pure data), so the same raw grid could back a future
     * non-HTML consumer unchanged.
     *
     * The old `weekly`
     * weekday-averaged fallback is GONE -- every row is now a REAL calendar date, always (`mode` is
     * always `date`, {@see \local_datacurso_heatmap\local\calendar::build()}'s own docblock), so this
     * method no longer branches on it at all.
     *
     * @param ?array $raw {@see \local_datacurso_heatmap\local\calendar::build()} result, or null.
     * @param ?array $trend {@see \local_datacurso_heatmap\local\calendar::daily_trend()} result, or
     *                      null when not computed (e.g. no range resolved at all).
     * @param string $trendchart Pre-rendered `\core\chart_line` HTML (built by the caller, which
     *                      holds the `\renderer_base` this class's own {@see self::export_for_template()}
     *                      only receives as a parameter, never stores) -- empty when the trend is
     *                      unavailable/suppressed.
     * @return array{available: bool, suppressed: bool, isdatemode: bool, rows: array, hours: array,
     *               timezone: string, population: int, hastrend: bool, trendchart: string}
     *              Note: the caller ({@see self::export_for_template()}) always adds its own
     *              `filters` key on top
     *              of whatever this method returns; it is never built in here.
     */
    private function export_calendar(?array $raw, ?array $trend, string $trendchart): array {
        $empty = ['available' => false, 'suppressed' => false, 'isdatemode' => false, 'rows' => [],
            'hours' => [], 'timezone' => '', 'population' => 0, 'populationsingular' => false,
            'hastrend' => false, 'trendchart' => ''];
        if ($raw === null || !$raw['available']) {
            return $empty;
        }
        if ($raw['suppressed']) {
            return ['available' => true, 'suppressed' => true, 'isdatemode' => false, 'rows' => [],
                'suppressedmessage' => get_string(
                    'calendar:suppressed',
                    'local_datacurso_heatmap',
                    config::min_cohort_size()
                ),
                'hours' => [], 'timezone' => '', 'population' => $raw['population'],
                'populationsingular' => $raw['population'] === 1,
                'hastrend' => false, 'trendchart' => ''];
        }

        $population = $raw['population'];

        // Perf (item 9, static-cleanup change): a full calendar grid is up to 7 rows x 24 cells and
        // every single cell/row used to re-resolve the SAME get_string() key -- 'nodata' for every
        // empty cell, 'dayshort:N' for every row sharing a weekday -- ballooning this one view's
        // get_string() call count for no benefit (the string never varies within a request/language).
        // Both are hoisted here into a per-request lookup, fetched at most once per distinct key
        // (never cached across requests/languages: plain local variables, request-scoped).
        $nodatalabel = get_string('nodata', 'local_datacurso_heatmap');
        $rows = $this->calendar_rows($raw['grid'], $raw['timezone'], $population, $nodatalabel);

        $hours = [];
        for ($hour = 0; $hour < 24; $hour++) {
            $hours[] = ['hour' => sprintf('%02d', $hour)];
        }

        $hastrend = $trend !== null && $trend['available'] && !$trend['suppressed'] && $trendchart !== '';

        return [
            'available' => true,
            'suppressed' => false,
            'isdatemode' => true,
            'rows' => $rows,
            'hours' => $hours,
            // Perf (item 9): a single top-level copy of the 'nodata' string, read by
            // templates/calendar.mustache INSIDE the per-cell {{#cells}} loop via Mustache's own
            // context-stack fallback (no 'nodatalabel' key on any row/cell, so every cell resolves
            // it up here) instead of that template calling {{#str}}nodata, local_datacurso_heatmap{{/str}}
            // itself once per empty cell (up to 168 separate get_string() calls for one grid).
            'nodatalabel' => $nodatalabel,
            'outofperiodlabel' => get_string('calendar:outofperiod', 'local_datacurso_heatmap'),
            'hasoutofperiod' => self::calendar_has_outofperiod($raw['grid']),
            // The calendar's own legend is bucketed against the
            // course's trackable POPULATION (fixed regardless of which dates are selected), never
            // the generic per-metric scale {@see self::legend_swatches()} builds for the course map
            // -- {@see self::calendar_legend_swatches()} is this sub-object's own, separate source.
            'legendswatches' => self::calendar_legend_swatches($population),
            // The calendar toolbar reuses the SAME legend partial as
            // the course map toolbar (templates/legend.mustache), which reads a generic
            // `legendunit` key -- this is the calendar's own short unit phrase, parallel to the map
            // toolbar's per-metric `unitlabel:<metric>` strings.
            'legendunit' => get_string('unitlabel:calendar:date', 'local_datacurso_heatmap'),
            'timezone' => $raw['timezone'],
            'population' => $population,
            'populationsingular' => $population === 1,
            // The daily-trend line/area chart rendered BELOW the grid, same panel.
            // Pre-rendered server-side HTML (never built here, see this method's own docblock for
            // why) -- suppressed exactly like the grid itself (k-anonymity), never merely empty.
            'hastrend' => $hastrend,
            'trendchart' => $hastrend ? $trendchart : '',
        ];
    }

    /**
     * The calendar grid's template rows: one per real calendar date, each with its localized short
     * day label and its 24 bucketed cells.
     *
     * @param array $grid Raw grid rows from {@see \local_datacurso_heatmap\local\calendar::build()}.
     * @param string $timezone The teacher's timezone the dates were resolved in.
     * @param int $population Trackable population, the bucketing denominator.
     * @param string $nodatalabel The localized "no data" cell text.
     * @return array Template rows.
     */
    private function calendar_rows(array $grid, string $timezone, int $population, string $nodatalabel): array {
        // All 7 weekday labels up front (no per-row branch: keeps the complexity low while still
        // costing at most 7 get_string() calls per render).
        $dayshortlabels = array_map(
            fn(int $d): string => get_string('dayshort:' . $d, 'local_datacurso_heatmap'),
            range(0, 6)
        );

        $rows = [];
        foreach ($grid as $row) {
            // A real date's own short label ("Lun 21 sep"): weekday name + day-of-month +
            // localized abbreviated month, built from the date string calendar.php already
            // resolved in the teacher's own timezone (never re-derived from a bare timestamp,
            // which would need the timezone threaded through here again).
            $moment = \DateTimeImmutable::createFromFormat('!Y-m-d', $row['date'], new \DateTimeZone($timezone));
            $dow = (int) $row['dow'];
            $daylabel = get_string('calendar:datelabel', 'local_datacurso_heatmap', (object) [
                'weekday' => $dayshortlabels[$dow],
                'day' => (int) $moment->format('j'),
                'month' => userdate($moment->getTimestamp(), '%b'),
            ]);
            // No more per-cell accessible label built here -- 744 of them
            // doubled this template's markup weight for nothing a real <table>'s own <th scope>
            // headers don't already give a screen reader for free. amd/src/calendar.js now builds
            // its own hover status text client-side from those same headers plus the cell's own
            // text, via a format string exported once on the table (see calendar.mustache).
            $cells = array_map(function (array $cell) use ($population, $nodatalabel): array {
                $display = $cell['nodata'] ? $nodatalabel : (string) $cell['count'];
                return [
                    'hour' => $cell['hour'],
                    'nodata' => $cell['nodata'],
                    'outofperiod' => !empty($cell['outofperiod']),
                    'bucket' => $cell['nodata'] ? 0 : self::calendar_bucket_for_count($cell['count'], $population),
                    'display' => $display,
                ];
            }, $row['cells']);
            // The Y-m-d date rides along for the Excel download (a real date cell); the template
            // ignores it.
            $rows[] = ['dayname' => $daylabel, 'date' => $row['date'], 'cells' => $cells];
        }
        return $rows;
    }

    /**
     * Whether any calendar cell falls before the first kept hour.
     *
     * @param array $grid Calendar grid from {@see \local_datacurso_heatmap\local\calendar::build()}.
     * @return bool
     */
    private static function calendar_has_outofperiod(array $grid): bool {
        foreach ($grid as $row) {
            foreach ($row['cells'] as $cell) {
                if (!empty($cell['outofperiod'])) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Turn {@see \local_datacurso_heatmap\local\report::compare()}'s raw before/after result into
     * template-ready rows, one per cm with any data on either side, resolving cm names from
     * modinfo (never stored on the raw struct, which stays cmid-keyed), plus a small KPI summary
     * the compare tab's KPI strip renders above the table.
     *
     * Design decision: a cm's SECTION is exposed as its own plain `sectionname` COLUMN rather than
     * grouping rows under section header rows. A column keeps every row a uniform, independently
     * sortable unit for the Report Builder table that lists them.
     *
     * @param ?array $raw {@see \local_datacurso_heatmap\local\report::compare()} result, or null
     *                    when no comparison was requested.
     * @return ?array Template-ready compare context, or null when not requested.
     */
    private function export_compare(?array $raw): ?array {
        if ($raw === null) {
            return null;
        }
        $suppressed = $raw['before']['suppressed'] || $raw['after']['suppressed'];
        $rows = [];
        $bigdropcount = 0;
        $reachbeforesum = 0.0;
        $reachaftersum = 0.0;
        $timebeforesum = 0.0;
        $timeaftersum = 0.0;
        $timebeforecount = 0;
        $timeaftercount = 0;
        $beforepopulation = $raw['before']['population'];
        $afterpopulation = $raw['after']['population'];
        // A period without students or data would turn every activity into growth from (or a fall
        // to) 0 %: no rows and no deltas then, just the flags the note is chosen from.
        $emptybefore = !$suppressed && !empty($raw['beforeempty']);
        $emptyafter = !$suppressed && !empty($raw['afterempty']);
        $comparable = !$suppressed && !$emptybefore && !$emptyafter;
        // One period with data and the other without: the table still lists the figures of the one with
        // data (the other side reads "No data" and has no change); both empty has nothing to list.
        $onesided = !$suppressed && ($emptybefore xor $emptyafter);
        if ($comparable || $onesided) {
            $modinfo = get_fast_modinfo($this->course);
            foreach ($raw['rows'] as $cmid => $row) {
                if (!isset($modinfo->cms[$cmid])) {
                    continue;
                }
                $name = names::cm($modinfo->cms[$cmid]);

                // The cm's own section name (none, never a crash, when
                // {@see \core_course\cm_info::get_section_info()} returns null for an orphaned cm
                // on a badly-restored course).
                $sectioninfo = $modinfo->cms[$cmid]->get_section_info();
                $sectionname = $sectioninfo ? names::section($this->course, $sectioninfo) : null;

                $beforereach = (int) ($row['before']['reach'] ?? 0);
                $afterreach = (int) ($row['after']['reach'] ?? 0);
                $beforereachpct = (int) round(report::reach_share($beforereach, $beforepopulation));
                $afterreachpct = (int) round(report::reach_share($afterreach, $afterpopulation));
                $reachbeforesum += $beforereachpct;
                $reachaftersum += $afterreachpct;

                $beforeseconds = (float) ($row['before']['seconds'] ?? 0);
                $afterseconds = (float) ($row['after']['seconds'] ?? 0);
                $beforetimereach = (int) ($row['before']['timereach'] ?? 0);
                $aftertimereach = (int) ($row['after']['timereach'] ?? 0);
                // Each row shows the same measure as the indicator above it: the average per
                // student the tracker measured, never the total of the whole period.
                $beforeavg = $beforetimereach > 0 ? $beforeseconds / $beforetimereach : 0.0;
                $afteravg = $aftertimereach > 0 ? $afterseconds / $aftertimereach : 0.0;
                if ($beforetimereach > 0) {
                    $timebeforesum += $beforeavg;
                    $timebeforecount++;
                }
                if ($aftertimereach > 0) {
                    $timeaftersum += $afteravg;
                    $timeaftercount++;
                }

                // Alert thresholds stay in points.
                $deltapp = round($row['deltareachpp'], 1);
                if ($deltapp <= -20) {
                    $bigdropcount++;
                }
                $change = self::reach_change(
                    report::reach_share($beforereach, $beforepopulation),
                    report::reach_share($afterreach, $afterpopulation)
                );

                $changeinfo = period_change::activity($row, (int) $beforepopulation, (int) $afterpopulation);
                $built = [
                    'cmid' => $cmid,
                    'name' => $name,
                    'sectionname' => $sectionname,
                    'hassectionname' => $sectionname !== null && $sectionname !== '',
                    'beforeviews' => (int) ($row['before']['views'] ?? 0),
                    'afterviews' => (int) ($row['after']['views'] ?? 0),
                    // No student with measured time (a link, a file): "No data" like the map, never "0 minutes".
                    'beforetime' => $beforetimereach > 0
                        ? duration::short((int) round($beforeavg)) : get_string('nodata', 'local_datacurso_heatmap'),
                    'aftertime' => $aftertimereach > 0
                        ? duration::short((int) round($afteravg)) : get_string('nodata', 'local_datacurso_heatmap'),
                    'beforetimeknown' => $beforetimereach > 0,
                    'aftertimeknown' => $aftertimereach > 0,
                    'beforeavgseconds' => (float) round($beforeavg),
                    'afteravgseconds' => (float) round($afteravg),
                    'beforereachpct' => $beforereachpct,
                    'afterreachpct' => $afterreachpct,
                    'deltareachpp' => $deltapp,
                    'changestatus' => $changeinfo['status'],
                    'changebadge' => period_change_text::badge($changeinfo),
                    'changemeaning' => period_change_text::meaning($changeinfo),
                    'changeup' => $changeinfo['status'] === period_change::UP,
                    'changedown' => $changeinfo['status'] === period_change::DOWN,
                ] + $change;
                $rows[] = $onesided ? self::without_change($built, $emptybefore) : $built;
            }
            // Largest drop first, ties by activity: the order the table opens in and the downloads keep.
            usort(
                $rows,
                fn(array $a, array $b): int => (($a['deltareachpp'] ?? 0.0) <=> ($b['deltareachpp'] ?? 0.0))
                    ?: $a['cmid'] <=> $b['cmid']
            );
        }

        // The rows of a one-sided comparison go to 'partialrows', read only by the Report Builder table
        // (classes/local/compare_rows.php) and so by its own download. The PDF/Excel exports and the story
        // read 'rows' and keep saying that a period has no data.
        $partialrows = $onesided ? $rows : [];
        if ($onesided) {
            $rows = [];
            $bigdropcount = 0;
        }
        $rowcount = count($rows);
        $avgreachbefore = $rowcount ? (int) round($reachbeforesum / $rowcount) : 0;
        $avgreachafter = $rowcount ? (int) round($reachaftersum / $rowcount) : 0;
        $avgtimebefore = $timebeforecount ? (int) round($timebeforesum / $timebeforecount) : 0;
        $avgtimeafter = $timeaftercount ? (int) round($timeaftersum / $timeaftercount) : 0;

        return [
            'suppressed' => $suppressed,
            'suppressedmessage' => $suppressed
                ? get_string('compare:suppressed', 'local_datacurso_heatmap', config::min_cohort_size())
                : '',
            'rows' => $rows,
            'hasrows' => (bool) $rows,
            'partialrows' => $partialrows,
            'hastable' => (bool) $rows || (bool) $partialrows,
            'changehelp' => get_string('change:comparehelp', 'local_datacurso_heatmap', config::min_cohort_size()),
            'emptybefore' => $emptybefore,
            'emptyafter' => $emptyafter,
            'emptynote' => $this->compare_empty_note($emptybefore, $emptyafter),
            'emptynotice' => $this->compare_empty_notice($emptybefore, $emptyafter, $raw['ranges'] ?? []),
            'beforepopulation' => $beforepopulation,
            'afterpopulation' => $afterpopulation,
            'kpi' => $emptybefore || $emptyafter ? null : [
                'avgreachbefore' => $avgreachbefore,
                'avgreachafter' => $avgreachafter,
                'avgreachchange' => self::reach_change((float) $avgreachbefore, (float) $avgreachafter),
                'avgtimetext' => !$timebeforecount && !$timeaftercount
                    ? get_string('nodata', 'local_datacurso_heatmap')
                    : get_string('export:story:fromto', 'local_datacurso_heatmap', (object) [
                        'before' => self::average_time_text($timebeforecount, $avgtimebefore),
                        'after' => self::average_time_text($timeaftercount, $avgtimeafter),
                    ]),
                'avgtimebefore' => self::average_time_text($timebeforecount, $avgtimebefore),
                'avgtimeafter' => self::average_time_text($timeaftercount, $avgtimeafter),
                // The same averages in seconds, for the PDF's compact figure and its reading.
                'avgtimebeforesecs' => $avgtimebefore,
                'avgtimeaftersecs' => $avgtimeafter,
                'bigdropcount' => $bigdropcount,
            ],
        ];
    }

    /**
     * The note shown instead of the table when a period of the comparison has no data.
     *
     * @param bool $emptybefore Whether the earlier period is empty.
     * @param bool $emptyafter Whether the later period is empty.
     * @return string The note, or '' when both periods have data or both are empty (the plain
     *      "no comparable data" text covers that).
     */
    private function compare_empty_note(bool $emptybefore, bool $emptyafter): string {
        if ($emptybefore === $emptyafter) {
            return '';
        }
        $key = $emptybefore ? 'export:story:compare:emptybefore' : 'export:story:compare:emptyafter';
        return get_string($key, 'local_datacurso_heatmap');
    }

    /**
     * The notice above the table of a comparison in which one period has no data: which period it is,
     * with its dates, and that other dates should be chosen.
     *
     * @param bool $emptybefore Whether the earlier period is empty.
     * @param bool $emptyafter Whether the later period is empty.
     * @param array $ranges {@see report::compare()}'s `ranges`, possibly missing.
     * @return string The notice, or '' unless exactly one period is empty.
     */
    private function compare_empty_notice(bool $emptybefore, bool $emptyafter, array $ranges): string {
        if ($emptybefore === $emptyafter) {
            return '';
        }
        $side = $emptybefore ? 'before' : 'after';
        $range = $ranges[$side] ?? null;
        if (!is_array($range) || !isset($range['start'], $range['end'])) {
            return $this->compare_empty_note($emptybefore, $emptyafter);
        }
        $format = '%d %b';
        $dates = get_string('period:daterangelabel', 'local_datacurso_heatmap', (object) [
            'from' => userdate((int) $range['start'], $format),
            'to' => userdate(max((int) $range['start'], (int) $range['end'] - DAYSECS), $format),
        ]);
        return get_string('compare:emptyperiod:' . $side, 'local_datacurso_heatmap', $dates);
    }

    /**
     * A row of the comparison with no change for the empty period: its figures read "No data" and no
     * delta, relative change or drop is given, so nothing grows from 0 %.
     *
     * @param array $row Row of {@see self::export_compare()}.
     * @param bool $emptybefore Whether the earlier period is the empty one (else the later one).
     * @return array The row.
     */
    private static function without_change(array $row, bool $emptybefore): array {
        $nodata = get_string('nodata', 'local_datacurso_heatmap');
        $side = $emptybefore ? 'before' : 'after';
        foreach (['views', 'reachpct'] as $figure) {
            $row[$side . $figure] = null;
        }
        $row[$side . 'time'] = $nodata;
        $row[$side . 'timeknown'] = false;
        $row[$side . 'avgseconds'] = 0.0;
        return [
            'deltareachpp' => null,
            'changestatus' => period_change::STATE_NODATA,
            'changebadge' => $nodata,
            'changemeaning' => '',
            'changeup' => false,
            'changedown' => false,
            'deltadisplay' => $nodata,
            'deltadirection' => 'none',
            'deltaup' => false,
            'deltadown' => false,
        ] + $row;
    }

    /**
     * A reach change shown both ways (team decision): "from 75% to 35% (−40 points, −53%)". Points
     * are what the alert thresholds use; the relative change is omitted when the first share is 0.
     *
     * @param float $before Reach share before, 0-100.
     * @param float $after Reach share after, 0-100.
     * @return array{deltadisplay: string, deltadirection: string, deltaup: bool, deltadown: bool}
     */
    private static function reach_change(float $before, float $after): array {
        $points = (int) round($after - $before);
        $signed = fn(int $value): string => $value > 0 ? '+' . $value : ($value < 0 ? '−' . abs($value) : '0');
        $a = (object) ['before' => percent::format($before), 'after' => percent::format($after), 'points' => $signed($points)];
        if ($before > 0) {
            $a->relative = percent::signed(($after - $before) / $before * 100);
            $display = get_string('compare:change', 'local_datacurso_heatmap', $a);
        } else {
            $display = get_string('compare:changenorelative', 'local_datacurso_heatmap', $a);
        }
        $direction = $points > 0 ? 'up' : ($points < 0 ? 'down' : 'none');
        return [
            'deltadisplay' => $display,
            'deltadirection' => $direction,
            'deltaup' => $direction === 'up',
            'deltadown' => $direction === 'down',
        ];
    }

    /**
     * The summary cards, reading sentence and per-activity change of the map period against the
     * period of equal length right before it.
     *
     * @param ?array $compared {@see report::compare()} of the two periods, null when unavailable
     *      (pending, hidden for privacy or no access).
     * @param array $cms Course-map cms by course module id.
     * @param int $start Inclusive start of the map period.
     * @param int $end Exclusive end of the map period.
     * @return array{0: ?array, 1: array} The summary (null without a comparison) and the
     *      {@see period_change::activities()} by course module id.
     */
    private function change_against_previous(?array $compared, array $cms, int $start, int $end): array {
        if ($compared === null) {
            return [null, []];
        }
        $names = [];
        foreach ($cms as $cmid => $cm) {
            if (!empty($cm['trackable'])) {
                $names[(int) $cmid] = (string) $cm['name'];
            }
        }
        $summary = period_change_text::summary($compared, $names, $end - $start);
        $previous = report::previous_period($start, $end);
        $dateformat = get_string('strftimedateshort', 'langconfig');
        $summary['help'] = get_string('change:help', 'local_datacurso_heatmap', (object) [
            'from' => userdate($previous['start'], $dateformat),
            'to' => userdate(max($previous['start'], $previous['end'] - DAYSECS), $dateformat),
            'min' => config::min_cohort_size(),
        ]);
        return [$summary, period_change::activities($compared)];
    }

    /**
     * The change fields of one map cell: flat for the template, nested for the JSON island.
     *
     * @param ?array $change {@see period_change::activity()}, null when the cell has no change to show.
     * @return array
     */
    private static function cell_change(?array $change): array {
        if ($change === null) {
            return ['haschange' => false, 'changestatus' => '', 'changebadge' => '', 'changelabel' => '', 'change' => null];
        }
        $badge = period_change_text::badge($change);
        $label = period_change_text::label($change);
        return [
            'haschange' => true,
            'changestatus' => $change['status'],
            'changebadge' => $badge,
            'changelabel' => $label,
            'change' => ['status' => $change['status'], 'points' => $change['points'], 'badge' => $badge, 'label' => $label],
        ];
    }

    /**
     * Drop a section (or nested subsection) that has no trackable activity anywhere inside it: a
     * section that is genuinely empty, or holds only cms with no view page (e.g. labels,
     * {@see course_map::add_cm()}'s own 'trackable' flag), can never carry heat data and would
     * otherwise render as a visually empty block with no signal for the teacher. Runs over
     * course_map::build()'s own raw section tree, BEFORE {@see self::export_sections()} shapes it
     * for the template, since 'trackable' is already a structural fact course_map.php establishes
     * for every cm, not something this export layer needs to recompute.
     *
     * @param array $sections Raw sections (or one section's `children`, section-typed entries
     *                        only), as returned by {@see course_map::build()}.
     * @param array $cms Flat cms map keyed by cmid, from {@see course_map::build()}'s own `cms`.
     * @return array Sections with any zero-trackable-activity (sub)section removed, recursively.
     */
    private static function filter_untrackable_sections(array $sections, array $cms): array {
        $kept = [];
        foreach ($sections as $section) {
            $children = [];
            foreach ($section['children'] as $child) {
                if ($child['type'] === 'cm') {
                    $children[] = $child;
                    continue;
                }
                $nested = self::filter_untrackable_sections([$child], $cms);
                if ($nested) {
                    $children[] = $nested[0];
                }
            }
            $hastrackable = false;
            foreach ($children as $child) {
                // A surviving 'section' child already passed this same check recursively, so its
                // mere presence here is proof it holds a trackable cm somewhere inside it.
                if ($child['type'] === 'section' || ($cms[$child['cmid']]['trackable'] ?? false)) {
                    $hastrackable = true;
                    break;
                }
            }
            if (!$hastrackable) {
                continue;
            }
            $section['children'] = $children;
            $kept[] = $section;
        }
        return $kept;
    }

    /**
     * Recursively convert course_map's discriminated-union children into mustache-friendly
     * booleans (`iscm`/`issection`) with the cm's own exported data inlined, since a template
     * cannot branch on an arbitrary string or look up a value by a dynamic key.
     *
     * @param array $sections Sections as returned by {@see course_map::build()}, already filtered
     *                        by {@see self::filter_untrackable_sections()}.
     * @param array $cms Exported cms keyed by cmid (from {@see self::export_cm()}).
     * @return array Sections with `children` entries carrying `iscm`/`issection` flags.
     */
    private function export_sections(array $sections, array $cms): array {
        return array_map(function (array $section) use ($cms): array {
            $section['children'] = array_map(function (array $child) use ($cms): array {
                if ($child['type'] === 'cm') {
                    return ['iscm' => true, 'issection' => false] + ($cms[$child['cmid']] ?? ['cmid' => $child['cmid']]);
                }
                $nested = $this->export_sections([$child], $cms)[0];
                return ['iscm' => false, 'issection' => true] + $nested;
            }, $section['children']);
            return $section;
        }, $sections);
    }

    /**
     * The sections tree for the JSON island: the same tree as {@see self::export_sections()}, with
     * every activity reduced to its cmid, since its full entry is already in the island's `cms`.
     *
     * @param array $sections Exported sections.
     * @return array
     */
    private static function island_sections(array $sections): array {
        return array_map(function (array $section): array {
            $section['children'] = array_map(
                fn(array $child): array => $child['iscm']
                    ? ['iscm' => true, 'issection' => false, 'cmid' => (int) $child['cmid']]
                    : self::island_sections([$child])[0],
                $section['children']
            );
            return $section;
        }, $sections);
    }

    /**
     * Build one cm's template + JSON-island entry: identity fields plus, per offered metric, a
     * `{value, level, nodata}` triple. `nodata` is true only when the cm has no rows at all for
     * that metric's underlying matrix (never merely a recorded zero).
     *
     * @param array $cm Course-map cm entry (name, modname, iconurl, visible, restricted, trackable).
     * @param int $cmid Course module id.
     * @param array $matrixrows Every cm's row from {@see report::matrix()}'s `metrics` (all metrics).
     * @param string[] $metricoptions Offered metric names.
     * @param int $population Trackable (and, if a cohort is selected, cohort-filtered) population
     *                        size, used to express "alcance" as a share of students rather than a
     *                        raw logstore-view count.
     * @return array Cm entry merged with a `metrics` map keyed by metric name.
     */
    private function export_cm(array $cm, int $cmid, array $matrixrows, array $metricoptions, int $population): array {
        $metrics = [];
        $row = $matrixrows[$cmid] ?? null;
        foreach ($metricoptions as $metricname) {
            if ($row === null || self::metric_unmeasured($metricname, $row)) {
                $metrics[$metricname] = [
                    'nodata' => true, 'value' => 0, 'level' => 0, 'levelbucket' => 0,
                    'display' => get_string('nodata', 'local_datacurso_heatmap'),
                ];
                continue;
            }
            [$value, $display] = self::metric_value($metricname, $row, $population);
            $metrics[$metricname] = [
                'nodata' => false,
                'value' => $value,
                'level' => self::metric_level($metricname, $value),
                'levelbucket' => self::metric_fixed_bucket($metricname, $value),
                'display' => $display,
            ];
        }
        $cm['cmid'] = $cmid;
        $cm['metrics'] = $metrics;
        return $cm;
    }

    /**
     * Quantize one metric's raw value into one of {@see self::LEVEL_BUCKETS} discrete colour-scale
     * buckets, using that metric's own FIXED, absolute thresholds ({@see self::METRIC_THRESHOLDS},
     * zero-anchored at bucket 1
     * -- see that constant's own docblock for the exact half-open convention) -- never relative to
     * the current date range's own observed maximum (the behaviour this replaces): the same raw
     * value always lands in the same bucket regardless of which dates are selected or how many
     * other cms have data, so "same colour = same meaning" holds across the whole report and over
     * time. Mirrors the calendar's own zero-handling ({@see self::calendar_bucket_for_count()}): an
     * exact zero is bucket 1, a real recorded value, never confused with "no data at all" (the
     * caller's own `nodata` flag, checked before this is ever reached, {@see self::export_cm()}).
     *
     * @param string $metricname Metric name.
     * @param float $rawvalue Raw value, in {@see self::metric_value()}'s own units for this metric
     *                        (a percentage for alcance/scroll, SECONDS for tiempo, frustration
     *                        events per contributing student for frustracion).
     * @return int Bucket, 1 (exact zero) to {@see self::LEVEL_BUCKETS} (darkest/warmest = deep orange).
     */
    private static function metric_fixed_bucket(string $metricname, float $rawvalue): int {
        return heat_scale::bucket($metricname, $rawvalue);
    }

    /**
     * The reading direction of a metric's colour scale: on Frustration more colour means a worse
     * result, so it gets its own scale; on the other metrics more colour means more of a good thing.
     *
     * @param string $metricname Metric name.
     * @return string 'worse' or 'better'.
     */
    private static function metric_direction(string $metricname): string {
        return $metricname === 'frustracion' ? 'worse' : 'better';
    }

    /**
     * The legend scale of a metric: the middle part of its swatch label strings
     * (`legend:<scale>:<bucket>`).
     *
     * @param string $metricname Metric name.
     * @return string 'minutes', 'frustration' or 'percent'.
     */
    private static function legend_type(string $metricname): string {
        if ($metricname === 'tiempo') {
            return 'minutes';
        }
        if ($metricname === 'frustracion') {
            return 'frustration';
        }
        return 'percent';
    }

    /**
     * The 6 legend swatches for ONE metric (6 buckets, bucket 1
     * a dedicated "exact zero" swatch, mirroring the calendar's own zero-anchored bucket 1),
     * one per colour-scale bucket, each carrying its own FIXED, localized, unit-labelled range
     * (e.g. "0%", "1–20%", "20–40%", "5–15 min", "1–2") straight from {@see self::METRIC_THRESHOLDS}
     * -- never a generic 0-100 range shared by every metric (the behaviour this replaces):
     * switching metric changes what a bucket MEANS, so its own legend label must say so.
     *
     * @param string $metricname Metric name.
     * @return array{bucket: int, rangelabel: string}[]
     */
    private static function legend_swatches(string $metricname): array {
        return heat_scale::legend_swatches(self::legend_type($metricname));
    }

    /**
     * The 6 legend swatches for the 7x24 CALENDAR (grew from 5 to 6 buckets):
     * FIXED per course (bounds derive only from the course's own trackable population, never from
     * which dates are selected), so the same colour always means the same share of the class
     * regardless of the chosen range. Bucket 1 is a genuine recorded zero (never confused with "no
     * data at all", which the calendar already renders as its own distinct "no data" pattern);
     * buckets 2-6 are the population shares (≤5%/≤10%/≤25%/≤50%/>50%), shown
     * here as the resulting ABSOLUTE headcounts (spec: "the legend shows the resulting absolute
     * numbers").
     *
     * @param int $population Trackable population for this course/group (never cohort-filtered:
     *                        the calendar has no cohort control at all, see {@see calendar}'s own
     *                        docblock).
     * @return array{bucket: int, rangelabel: string}[]
     */
    private static function calendar_legend_swatches(int $population): array {
        [$b1, $b2, $b3, $b4, $b5] = self::calendar_population_bounds($population);
        $labels = [
            get_string('legend:zero', 'local_datacurso_heatmap'),
            self::range_or_single($b1 + 1, $b2),
            self::range_or_single($b2 + 1, $b3),
            self::range_or_single($b3 + 1, $b4),
            self::range_or_single($b4 + 1, $b5),
            get_string('legend:morethan', 'local_datacurso_heatmap', $b5 + 1),
        ];
        $swatches = [];
        foreach ($labels as $index => $label) {
            $swatches[] = ['bucket' => $index + 1, 'rangelabel' => $label];
        }
        return $swatches;
    }

    /**
     * The 4 ascending headcount bounds separating the calendar's 5 non-zero buckets (5%/10%/25%/50%):
     * each rounded
     * UP to the nearest whole student (a fractional threshold, e.g. "10% of 12 students" = 1.2,
     * must still mean "1 student already crosses into the next bucket", never silently round down
     * to 1.0 and require 2). Clamped non-decreasing so a very small population (where two
     * thresholds round to the same headcount) never produces an inverted or empty bucket range.
     *
     * @param int $population Trackable population.
     * @return int[] [$b1 (always 0), $b2, $b3, $b4, $b5] upper bounds for buckets 1-5.
     */
    private static function calendar_population_bounds(int $population): array {
        $b1 = 0;
        $b2 = max($b1, (int) ceil($population * 0.05));
        $b3 = max($b2, (int) ceil($population * 0.10));
        $b4 = max($b3, (int) ceil($population * 0.25));
        $b5 = max($b4, (int) ceil($population * 0.50));
        return [$b1, $b2, $b3, $b4, $b5];
    }

    /**
     * Bucket one calendar cell's real headcount against {@see self::calendar_population_bounds()}
     * (5 bounds separating {@see self::LEVEL_BUCKETS} 6 buckets, the SAME
     * bucket count the course map shares): a genuine zero is always bucket 1
     * (distinct from "no data at all", handled entirely by the caller's own `nodata` flag before
     * this is ever called) -- exactly the same zero-anchoring convention
     * {@see self::metric_fixed_bucket()} now uses for the map.
     *
     * @param int $count Active-student headcount for this cell (an exact count, `date` mode is the
     *                   only mode left).
     * @param int $population Trackable population.
     * @return int Bucket, 1-6.
     */
    private static function calendar_bucket_for_count(int $count, int $population): int {
        if ($count <= 0) {
            return 1;
        }
        $bounds = self::calendar_population_bounds($population);
        $bucket = 1;
        foreach ($bounds as $bound) {
            if ($count > $bound) {
                $bucket++;
            }
        }
        return max(1, min(self::LEVEL_BUCKETS, $bucket));
    }

    /**
     * Render an inclusive integer range as "{min}–{max}", or just "{min}" when the range has
     * collapsed to a single value (a very small population can make two adjacent bucket bounds
     * equal) -- never a degenerate "5–4" when $min ends up above $max for the same reason.
     *
     * @param int $min Lower bound (inclusive).
     * @param int $max Upper bound (inclusive); clamped up to $min if it fell below it.
     * @return string Localized range label.
     */
    private static function range_or_single(int $min, int $max): string {
        if ($max < $min) {
            $max = $min;
        }
        if ($min === $max) {
            return (string) $min;
        }
        return get_string('legend:range', 'local_datacurso_heatmap', (object) ['min' => $min, 'max' => $max]);
    }

    /**
     * Whether one period of {@see report::compare()} has data to compare: not hidden for privacy,
     * with a population and at least one activity with figures.
     *
     * @param array $side The `before` or `after` side of a {@see report::compare()} result.
     * @return bool True when the period has data.
     */
    public static function period_has_data(array $side): bool {
        return empty($side['suppressed']) && (int) ($side['population'] ?? 0) > 0 && !empty($side['metrics']);
    }

    /**
     * The detail panel's trend against the previous period. {@see report::compare()} counts a
     * period without data as 0 %, so a delta only means something when both periods have data:
     * otherwise the panel says there is nothing to compare with. A delta of 0 says nothing.
     *
     * @param ?array $comparerow This activity's {@see report::compare()} `rows[cmid]` entry, or
     *      null when there is no comparison (still being prepared, hidden for privacy, or no data
     *      for the activity in either period).
     * @param bool $bothperiods Whether both periods have data ({@see self::period_has_data()}).
     * @return array{trendtext: ?string, hastrendtext: bool, trendnodatatext: ?string,
     *      hastrendnodatatext: bool, trenddeltapp: ?float, trendpositive: ?bool}
     */
    public static function detail_trend(?array $comparerow, bool $bothperiods): array {
        $trend = [
            'trendtext' => null,
            'hastrendtext' => false,
            'trendnodatatext' => null,
            'hastrendnodatatext' => false,
            'trenddeltapp' => null,
            'trendpositive' => null,
        ];
        if ($comparerow === null) {
            return $trend;
        }
        if (!$bothperiods) {
            $trend['trendnodatatext'] = get_string('detail:trendnodata', 'local_datacurso_heatmap');
            $trend['hastrendnodatatext'] = true;
            return $trend;
        }
        $deltapp = round((float) $comparerow['deltareachpp'], 1);
        $trend['trenddeltapp'] = $deltapp;
        $trend['trendpositive'] = $deltapp >= 0;
        if ($deltapp > 0) {
            $trend['trendtext'] = get_string('detail:trendup', 'local_datacurso_heatmap', format_float($deltapp, 1, true, true));
        } else if ($deltapp < 0) {
            $trend['trendtext'] = get_string(
                'detail:trenddown',
                'local_datacurso_heatmap',
                format_float(abs($deltapp), 1, true, true)
            );
        }
        $trend['hastrendtext'] = $trend['trendtext'] !== null;
        return $trend;
    }

    /**
     * Build one cm's detail-panel payload: extended, plain-language, k-anonymity-safe facts
     * already resolved server-side (never baked into the raw matrix/finding structs themselves),
     * so amd/src/detail_panel.js only ever has to render pre-formatted strings from data already
     * in the page's own JSON island -- no extra request, and nothing here ever links to or acts on
     * the course. Every optional field is `null`
     * (or an empty array) when its condition is not met, and detail_panel.js is expected to skip a
     * null field entirely rather than render an empty line.
     *
     * @param int $cmid Course module id.
     * @param ?array $row This cm's {@see report::matrix()} row for the CURRENTLY selected
     *                    group/cohort filter, or null when the cm has no data at all.
     * @param int $population Trackable/cohort population size for the current filter selection.
     * @param bool $hasfrustration Whether frustration capture is schema-ready and enabled.
     * @param array $highmatrix {@see report::matrix()} result for the 'high' grade cohort,
     *                          independent of the currently selected cohort filter.
     * @param array $riskmatrix {@see report::matrix()} result for the 'risk' grade cohort.
     * @param bool $cohortcompareavailable Whether BOTH cohorts above cleared k-anonymity.
     * @param bool $cohortavailable Whether the course has a usable course total, so grade levels exist.
     * @param ?array $comparerow This cm's {@see report::compare()} `rows[cmid]` entry for the map
     *                           period against the period before it, or null when unavailable.
     * @param bool $bothperiods Whether both periods of that comparison have data.
     * @param string[] $relatedfindings Already-localized finding texts naming this cm.
     * @param bool $allowintervene Whether the "Enviar mensaje" action may show for this cm at all:
     *      false for the course page/section rollups (never a valid intervention target) or when
     *      the viewing user lacks `local/datacurso_heatmap:intervene`, regardless of whether
     *      $notyet turns out to be > 0.
     * @param array[] $history Interventions for this cm, open and closed, most recent first
     *      ({@see intervention::history_for_course()}, aggregate-only reporting).
     * @param int $nextallowed Unix time of the next allowed send for this cm, 0 when there is no wait.
     * @return array Detail-panel payload; see method body for keys.
     */
    private function export_detail(
        int $cmid,
        ?array $row,
        int $population,
        bool $hasfrustration,
        array $highmatrix,
        array $riskmatrix,
        bool $cohortcompareavailable,
        bool $cohortavailable,
        ?array $comparerow,
        bool $bothperiods,
        array $relatedfindings,
        bool $allowintervene = false,
        array $history = [],
        int $nextallowed = 0
    ): array {
        $reach = (int) ($row['reach'] ?? 0);
        $pct = (int) round(report::reach_share($reach, $population));
        $reachtext = get_string('detail:reach', 'local_datacurso_heatmap', (object) [
            'pct' => percent::format($pct), 'reach' => $reach, 'population' => $population,
        ]);

        // The metric-card grid's headline
        // value must be JUST the formatted duration ("23 mins 2 secs"), never the full sentence
        // ("Average active time per student who opened it: 23 mins 2 secs.") -- that full sentence
        // stays available as `avgtimetext` for other consumers, but the card reads `avgtimeduration`
        // instead. Uses {@see report::format_duration()} (not raw format_time()) so a genuine
        // zero-length average (reach > 0 but every contributing student's time rounds to 0s) never
        // reads as core's "now" (item 3 bugfix).
        $avgtimetext = null;
        $avgtimeduration = null;
        $timereach = (int) ($row['timereach'] ?? 0);
        if ($timereach > 0 && !self::metric_unmeasured('tiempo', $row)) {
            $avgseconds = (int) round((float) ($row['seconds'] ?? 0) / $timereach);
            $avgtimeduration = report::format_duration($avgseconds);
            $avgtimetext = get_string('detail:avgtime', 'local_datacurso_heatmap', $avgtimeduration);
        }

        $notyet = max(0, $population - $reach);
        $notyettext = $notyet > 0 ? get_string('detail:notyet', 'local_datacurso_heatmap', $notyet) : null;

        // Intervention action: only the "has not opened this activity yet" criterion is
        // implemented so far, already anchored to this exact callout.
        // Not offered on a hidden activity: students cannot see it, so there is nobody to write to.
        $showintervene = $allowintervene && $notyet > 0 && !intervention::is_hidden_from_students($this->course, $cmid);
        // The wait between sends is announced on the button itself, before writing a message.
        $intervenedisabled = $showintervene && $nextallowed > time();
        // The button is short ("Send a message (3 students)"); the full sentence travels as its
        // accessible name, so a screen reader still hears who receives it.
        $intervenetext = null;
        $intervenelabel = null;
        // With access restrictions the count of students who have not opened the activity can be
        // larger than the students who may see it: the panel asks for the real list instead.
        $intervenecheck = $showintervene && !$intervenedisabled
            && intervention::has_access_restrictions($this->course, $cmid);
        if ($intervenedisabled) {
            $intervenetext = get_string('intervention:waitbutton', 'local_datacurso_heatmap', self::short_datetime($nextallowed));
        } else if ($intervenecheck) {
            $intervenetext = get_string('intervention:sendbuttonplain', 'local_datacurso_heatmap');
        } else if ($showintervene) {
            $one = $notyet === 1;
            $intervenetext = get_string(
                $one ? 'intervention:sendbuttonone' : 'intervention:sendbutton',
                'local_datacurso_heatmap',
                $notyet
            );
            $intervenelabel = get_string(
                $one ? 'intervention:sendbuttonlabelone' : 'intervention:sendbuttonlabel',
                'local_datacurso_heatmap',
                $notyet
            );
        }
        $interventionhistory = array_map(
            fn(array $entry): string => get_string(
                !empty($entry['open']) ? 'intervention:historyopen' : 'intervention:history',
                'local_datacurso_heatmap',
                (object) [
                    'contacted' => self::counted('intervention:contacted', (int) $entry['recipientcount']),
                    'returned' => self::counted('intervention:returned', (int) $entry['returnedcount']),
                    'date' => self::short_datetime((int) ($entry['timecreated'] ?? 0)),
                ]
            ),
            array_slice($history, 0, 3)
        );

        // The card counts the students who actually showed frustration, and its average is spread
        // over those students only (never over everyone who opened the activity).
        $frustrationtext = null;
        $frustrationcount = 0;
        if ($hasfrustration && $row !== null) {
            $frustrated = (int) ($row['frustrated'] ?? 0);
            if ($frustrated > 0) {
                $avgfrustration = (float) ($row['frustration'] ?? 0) / $frustrated;
                $frustrationcount = $frustrated;
                $frustrationtext = get_string(
                    'detail:frustration',
                    'local_datacurso_heatmap',
                    format_float($avgfrustration, 1)
                );
            }
        }

        // A cm this specific grade cohort never touched (no row in {@see report::matrix()}'s
        // per-cmid `metrics`) is a real, meaningful data point -- "0% of that cohort opened it" --
        // NOT the same thing as the comparison itself being unavailable (which is only true when
        // $cohortcompareavailable is false, i.e. no usable course grade item or one of the two
        // cohorts as a WHOLE is under the k-anonymity floor). Requiring BOTH rows to be non-null
        // before showing anything would silently hide the entire "Notas altas vs. En riesgo"
        // section for any activity most of one cohort had not opened yet. A missing row is
        // therefore treated as a zero-reach/zero-seconds row here, never as "no comparison".
        $cohorttext = null;
        $cohorthiddentext = null;
        $highreachpct = null;
        $riskreachpct = null;
        $hightimetext = null;
        $risktimetext = null;
        if ($cohortcompareavailable) {
            $zerorow = ['reach' => 0, 'timereach' => 0, 'seconds' => 0.0];
            $highrow = $highmatrix['metrics'][$cmid] ?? $zerorow;
            $riskrow = $riskmatrix['metrics'][$cmid] ?? $zerorow;
            $highreachpct = $highmatrix['population'] > 0
                ? (int) round(min(100, ($highrow['reach'] ?? 0) / $highmatrix['population'] * 100)) : 0;
            $riskreachpct = $riskmatrix['population'] > 0
                ? (int) round(min(100, ($riskrow['reach'] ?? 0) / $riskmatrix['population'] * 100)) : 0;
            [, $hightimetext] = self::metric_value('tiempo', $highrow, $highmatrix['population']);
            [, $risktimetext] = self::metric_value('tiempo', $riskrow, $riskmatrix['population']);
            // A group nobody measured time for has no average at all: say "no data", never "0 mins".
            $highmeasured = (int) ($highrow['timereach'] ?? 0) > 0;
            $riskmeasured = (int) ($riskrow['timereach'] ?? 0) > 0;
            if (!$highmeasured && !$riskmeasured) {
                $cohorttext = get_string('detail:gradecomparenotime', 'local_datacurso_heatmap');
            } else {
                $nodata = get_string('detail:gradegroupnotime', 'local_datacurso_heatmap');
                $cohorttext = get_string('detail:cohortcompare', 'local_datacurso_heatmap', (object) [
                    'high' => $highmeasured ? $hightimetext : $nodata,
                    'risk' => $riskmeasured ? $risktimetext : $nodata,
                ]);
            }
        } else if (!$cohortavailable) {
            // No course total: there are no levels to compare, which has nothing to do with privacy.
            $cohorthiddentext = get_string('detail:cohortnototal', 'local_datacurso_heatmap');
        } else {
            $cohorthiddentext = get_string('detail:cohorthidden', 'local_datacurso_heatmap');
        }

        $trend = self::detail_trend($comparerow, $bothperiods);

        // Note: "reach > 0" is NOT a valid "has scroll data" signal -- an activity can be opened by
        // everyone and still carry zero real scroll samples (a quiz page, or any view too short to
        // cross the tracker's depth>0 threshold). Per the same reasoning already applied in
        // {@see \local_datacurso_heatmap\local\findings::shallow_read()}:
        // amd/src/tracker.js's sample() only ever enqueues a 'scroll' event once peakdepth > 0, so
        // the tracker can NEVER report a genuine depth of exactly 0 -- a stored aggregate of exactly
        // 0.0 here is always daily_merge::apply()'s SQL default for "no scroll event at all", never a real
        // reading. "Has data" therefore means "a real, positive scroll sample exists", not merely
        // "someone opened it".
        $hasscrolldata = $row !== null && (int) ($row['scrollreach'] ?? 0) > 0;
        $scrollpct = $hasscrolldata ? (int) max(0, min(100, round((float) ($row['scroll'] ?? 0)))) : 0;

        return [
            'reachtext' => $reachtext,
            'avgtimetext' => $avgtimetext,
            'hasavgtimetext' => $avgtimetext !== null,
            // The metric card's headline value -- duration only, no sentence. Same nullability as
            // avgtimetext/hasavgtimetext above.
            'avgtimeduration' => $avgtimeduration,
            'notyettext' => $notyettext,
            'hasnotyettext' => $notyettext !== null,
            'frustrationtext' => $frustrationtext,
            'hasfrustrationtext' => $frustrationtext !== null,
            'cohorttext' => $cohorttext,
            'hascohorttext' => $cohorttext !== null,
            'cohorthiddentext' => $cohorthiddentext,
            'hascohorthiddentext' => $cohorthiddentext !== null,
            'trendtext' => $trend['trendtext'],
            'hastrendtext' => $trend['hastrendtext'],
            'trendnodatatext' => $trend['trendnodatatext'],
            'hastrendnodatatext' => $trend['hastrendnodatatext'],
            'findings' => array_values($relatedfindings),
            'hasfindings' => (bool) $relatedfindings,

            // Structured fields: pre-digested numbers/flags for the metric-card grid, cohort bars
            // and trend arrow amd/src/detail_panel.js builds, alongside (never instead of) the
            // plain-text fields above.
            'reachpct' => $pct,
            'reachcount' => $reach,
            'reachpopulation' => $population,
            'notyetcount' => $notyet,
            'hasscrolldata' => $hasscrolldata,
            'scrollpct' => $scrollpct,
            'frustrationcount' => $frustrationcount,
            'cohortcompareavailable' => $cohortcompareavailable,
            'cohortminsize' => config::min_cohort_size(),
            'highreachpct' => $highreachpct,
            'riskreachpct' => $riskreachpct,
            'hightimetext' => $hightimetext,
            'risktimetext' => $risktimetext,
            'trenddeltapp' => $trend['trenddeltapp'],
            'trendpositive' => $trend['trendpositive'],

            // Intervention action + history.
            'showintervene' => $showintervene,
            'intervenedisabled' => $intervenedisabled,
            'intervenecheck' => $intervenecheck,
            'intervenetext' => $intervenetext,
            'intervenelabel' => $intervenelabel,
            'intervenecriterion' => intervention::CRITERION_NOTVIEWED,
            'interventionhistory' => $interventionhistory,
            'hasinterventionhistory' => (bool) $interventionhistory,
        ];
    }

    /**
     * A book's chapter list for its detail panel: every visible chapter in book order (and a
     * hidden one only when it has data), each with one pre-formatted line of its own figures.
     *
     * @param int $cmid Course module id.
     * @param ?array $row This cm's {@see report::matrix()} row, or null when it has no data.
     * @return array{chapters: array, haschapters: bool} Chapters as `title` and `text`; empty for
     *      anything that is not a book.
     */
    private function export_chapters(int $cmid, ?array $row): array {
        global $DB;
        $cm = get_fast_modinfo($this->course)->cms[$cmid] ?? null;
        if (!$cm || $cm->modname !== 'book') {
            return ['chapters' => [], 'haschapters' => false];
        }
        $figures = $row['chapters'] ?? [];
        $context = \context_module::instance($cmid);
        $chapters = [];
        $records = $DB->get_records('book_chapters', ['bookid' => $cm->instance], 'pagenum ASC, id ASC', 'id, title, hidden');
        foreach ($records as $chapter) {
            $chapterfigures = $figures[(int) $chapter->id] ?? null;
            if ($chapter->hidden && !$chapterfigures) {
                continue;
            }
            $chapters[] = [
                'title' => format_string($chapter->title, true, ['context' => $context]),
                'text' => self::chapter_text($chapterfigures),
            ];
        }
        return ['chapters' => $chapters, 'haschapters' => (bool) $chapters];
    }

    /**
     * One chapter's figures as a short line: readers, average time and typical scroll depth.
     *
     * @param ?array $figures The chapter's figures from {@see report::matrix()}, null when nobody read it.
     * @return string
     */
    private static function chapter_text(?array $figures): string {
        $readers = (int) ($figures['readers'] ?? 0);
        if (!$readers) {
            return get_string('detail:chapternotread', 'local_datacurso_heatmap');
        }
        $parts = [self::counted('detail:chapterreaders', $readers)];
        if ((float) $figures['seconds'] > 0) {
            $average = report::format_duration((int) round((float) $figures['seconds'] / $readers));
            $parts[] = get_string('detail:chaptertime', 'local_datacurso_heatmap', $average);
        }
        if ((int) ($figures['scrollreach'] ?? 0) > 0) {
            $scroll = (int) max(0, min(100, round((float) $figures['scroll'])));
            $parts[] = get_string('detail:chapterscroll', 'local_datacurso_heatmap', percent::format($scroll));
        }
        return implode(' · ', $parts);
    }

    /**
     * A short, localized date and time (for the intervention wait and history).
     *
     * @param int $timestamp Unix time.
     * @return string
     */
    private static function short_datetime(int $timestamp): string {
        return userdate($timestamp, get_string('strftimedatetimeshort', 'langconfig'));
    }

    /**
     * Whether a metric was never measured for a matrix row, so it must read "no data" rather
     * than a misleading zero.
     *
     * @param string $metricname Metric name.
     * @param array $row One {@see report::matrix()} `metrics[cmid]` row.
     * @return bool True when the row carries no measurement for this metric.
     */
    private static function metric_unmeasured(string $metricname, array $row): bool {
        switch ($metricname) {
            case 'tiempo':
                // Views or a scroll reading without any active time (time capture off, or a page
                // opened without the tracker) is no data, never a measured "0 min".
                return (int) ($row['timereach'] ?? 0) === 0 || (float) ($row['seconds'] ?? 0) <= 0;
            case 'frustracion':
                // Only comes from the browser tracker: nobody measured means no data.
                return (int) ($row['timereach'] ?? 0) === 0;
            case 'scroll':
                return (int) ($row['scrollreach'] ?? 0) === 0;
            default:
                return false;
        }
    }

    /**
     * A count with its noun phrase in the right number: the `<key>one` string for exactly one,
     * the `<key>` string otherwise.
     *
     * @param string $key Base string identifier; `<key>one` holds the singular form.
     * @param int $count The count.
     * @return string
     */
    private static function counted(string $key, int $count): string {
        return get_string($count === 1 ? $key . 'one' : $key, 'local_datacurso_heatmap', $count);
    }

    /**
     * Read the raw display value for one metric out of one matrix row, formatted with its unit
     * (raw seconds/counts read as unlabelled numbers).
     *
     * `tiempo` uses core {@see format_time()} (already localized in en/es core language packs,
     * e.g. "9 mins, 46 secs") on the AVERAGE per contributing student,
     * never the raw class-wide total: `row['seconds']` from {@see report::fold_matrix_rows_multi()} is
     * a SUM across every student who touched the cm, which grows with class size and is not
     * meaningful to a teacher on its own (the same "raw total is unlabelled/misleading without
     * knowing the class size" reasoning `alcance` already applies below) — dividing by
     * `timereach` (distinct students the browser tracker actually measured) turns it into a
     * real average per measured student. `alcance` is expressed as a share of
     * the trackable population — `reach` over `$population` — since a raw logstore-view total is
     * not meaningful to a teacher without knowing the class size; its underlying DATA SOURCE is
     * still the logstore-derived `views`/`reach` signal only -- this is a formatting change, not a
     * schema/architecture one.
     *
     * @param string $metricname Metric name.
     * @param array $row One {@see report::matrix()} `metrics[cmid]` row.
     * @param int $population Trackable/cohort population size for this view.
     * @return array{0: float, 1: string} Raw numeric value (used for level normalization) and its
     *                                    formatted, unit-labelled display text.
     */
    private static function metric_value(string $metricname, array $row, int $population): array {
        switch ($metricname) {
            case 'tiempo':
                $timereach = (int) ($row['timereach'] ?? 0);
                $value = $timereach > 0 ? (float) $row['seconds'] / $timereach : 0.0;
                // Note: report::format_duration(), never raw format_time(), so a
                // genuine zero average (no reach at all, or every contributing student's time
                // rounds to 0s) never displays as core's "now" -- exactly the
                // "...versus now for at-risk students" bug this call site produced for the cohort
                // comparison text ({@see self::export_detail()}'s `cohorttext`).
                return [$value, report::format_duration((int) round($value))];
            case 'scroll':
                $value = (float) $row['scroll'];
                return [$value, percent::format($value)];
            case 'frustracion':
                // Fixed thresholds need a fixed UNIT: `row['frustration']`
                // is a raw SUM of rage/dead-clicks across every student who touched this cm
                // ({@see \local_datacurso_heatmap\local\report::fold_matrix_rows_multi()}), which grows
                // with class size and was never comparable across cms/courses -- exactly the same
                // "raw total is unlabelled/misleading without knowing the class size" problem
                // `alcance`/`tiempo` already solved. Dividing by `timereach` (students the
                // tracker measured, the only ones whose frustration could be captured) turns it
                // into a per-active-student average, matching `unitlabel:frustracion`
                // ("frustration events per active student") and the fixed per-student thresholds
                // in {@see self::METRIC_THRESHOLDS}.
                $timereach = (int) ($row['timereach'] ?? 0);
                $value = $timereach > 0 ? (float) $row['frustration'] / $timereach : 0.0;
                return [$value, format_float($value, 1)];
            case 'alcance':
            default:
                $reach = (int) ($row['reach'] ?? 0);
                $pct = round(report::reach_share($reach, $population));
                $display = get_string('alcancedisplay', 'local_datacurso_heatmap', (object) [
                    'pct' => percent::format($pct),
                    'reach' => $reach,
                    'population' => $population,
                ]);
                // The raw value driving the 0-100 colour scale is the percentage itself (see
                // metric_level()'s alcance branch), not the reach headcount.
                return [(float) $pct, $display];
        }
    }

    /**
     * Express one metric's raw value as a rough 0-100 position (informational only -- no colour in
     * this report is ever driven by this any more, {@see self::metric_fixed_bucket()} is the single
     * source of truth for that). `scroll`/`alcance` are already percentages, so
     * they are clamped as-is; `tiempo`/`frustracion` are positioned against their OWN fixed top
     * bound ({@see self::METRIC_THRESHOLDS}'s last entry) rather than the current range's observed
     * maximum (the range-relative behaviour this round replaces), so this stays consistent with
     * the same fixed scale the bucket/legend use.
     *
     * @param string $metricname Metric name.
     * @param float $value Raw value, in {@see self::metric_value()}'s own units for this metric.
     * @return int Level from 0 to 100.
     */
    private static function metric_level(string $metricname, float $value): int {
        if ($metricname === 'scroll' || $metricname === 'alcance') {
            return (int) max(0, min(100, round($value)));
        }
        $domainvalue = $metricname === 'tiempo' ? $value / 60 : $value;
        $bounds = self::METRIC_THRESHOLDS[$metricname] ?? self::METRIC_THRESHOLDS['alcance'];
        $top = end($bounds);
        return $top > 0 ? (int) max(0, min(100, round($domainvalue / $top * 100))) : 0;
    }

    /**
     * An average time per student for a card: "4 min 30 s", or "No data" when no time was measured.
     *
     * @param int $count Activities with measured time.
     * @param int $seconds Average in seconds.
     * @return string
     */
    private static function average_time_text(int $count, int $seconds): string {
        return $count ? duration::short($seconds) : get_string('nodata', 'local_datacurso_heatmap');
    }
}
