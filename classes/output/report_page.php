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

namespace local_datcursoheatmap\output;

use local_datcursoheatmap\local\config;
use local_datcursoheatmap\local\cohorts;
use local_datcursoheatmap\local\course_map;
use local_datcursoheatmap\local\intervention;
use local_datcursoheatmap\local\report;

/**
 * Assembles the B8 report page: the report's own course map (no iframe, DD7/DD13) with heat
 * values attached per metric, plus the cohort selector state. All narrowing (group, cohort) is a
 * page reload via GET (spec only requires the METRIC switch to avoid a reload); the JSON data
 * island therefore only ever needs to carry every metric's values for the CURRENT group/cohort
 * selection, never every combination at once.
 *
 * @package local_datcursoheatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class report_page implements \renderable, \templatable {
    /** @var string[] Metrics always offered, in display order. */
    private const CORE_METRICS = ['alcance', 'tiempo', 'scroll'];

    /** @var int Number of discrete colour-scale buckets (ColorBrewer YlOrRd, 5-class). */
    private const LEVEL_BUCKETS = 5;

    /** @var \stdClass Course record. */
    private \stdClass $course;

    /** @var string Selected metric. */
    private string $metric;

    /** @var string Selected cohort: all|high|risk. */
    private string $cohort;

    /** @var int Selected group id. */
    private int $groupid;

    /** @var array Extra template values (dates, groups, sesskey, urls, ai analysis, ...). */
    private array $extra;

    /**
     * @param \stdClass $course Course record.
     * @param string $metric Selected metric (validated/normalized by the caller).
     * @param string $cohort Selected cohort: all|high|risk.
     * @param int $groupid Resolved group id.
     * @param array $extra Extra values merged verbatim into the template context.
     */
    public function __construct(\stdClass $course, string $metric, string $cohort, int $groupid, array $extra) {
        $this->course = $course;
        $this->metric = in_array($metric, self::CORE_METRICS, true) ? $metric : self::CORE_METRICS[0];
        $this->cohort = in_array($cohort, ['all', 'high', 'risk'], true) ? $cohort : 'all';
        $this->groupid = $groupid;
        $this->extra = $extra;
    }

    /**
     * Build the template context, including the `dchm-data` JSON island payload (DD7).
     *
     * @param \renderer_base $output Renderer requesting this export.
     * @return array Template context for templates/report.mustache.
     */
    public function export_for_template(\renderer_base $output): array {
        $map = course_map::build($this->course);
        $start = $this->extra['start'];
        $end = $this->extra['end'];

        // DD14: one matrix query already carries every metric's columns per cmid, so a single
        // call (itself cached by report::matrix()) is enough for every offered metric, not one
        // call per metric name.
        $matrix = report::matrix($this->course, $start, $end, $this->groupid, $this->cohort);
        $population = $matrix['population'];
        $suppressed = $matrix['suppressed'];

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

        // Detail-panel extras (spec P4/Detail Panel content, item 4): a "Notas altas vs En riesgo"
        // comparison needs BOTH grade cohorts' own matrices regardless of which cohort filter is
        // currently selected, so this always asks for 'high' and 'risk' directly (never derives
        // them from $this->cohort). report::matrix() already re-derives cohorts::compute() and
        // caches its result, so this costs at most two extra (cached) queries per page view, and
        // it enforces the exact same k-anonymity gate ({@see \local_datcursoheatmap\local\config
        // ::min_cohort_size()}) the rest of this report already relies on -- a suppressed bucket
        // here means "hidden to protect privacy", never a partial/inferred number.
        $highmatrix = report::matrix($this->course, $start, $end, $this->groupid, 'high');
        $riskmatrix = report::matrix($this->course, $start, $end, $this->groupid, 'risk');
        // Polish round 2 / item 4 root-cause fix: this used to read `!$highmatrix['suppressed'] &&
        // !$riskmatrix['suppressed']`, but matrix() returns its own zero-valued, suppressed=FALSE
        // `$empty` shape both when a cohort is genuinely disabled (no course grade item at all,
        // {@see cohorts::compute()}'s own 'available' false) AND when there is simply no trackable
        // population -- neither case means "available", it just happens to share the same
        // suppressed=false shape as a real, unsuppressed 0-population result. Asking
        // {@see cohorts::compute()} directly for 'available' plus each bucket's own 'suppressed'
        // flag is the actual, non-conflated signal spec item 4 wants: available means "there IS a
        // usable course grade item AND both grade cohorts individually clear k-anonymity", exactly
        // matching {@see \local_datcursoheatmap\output\report_page_test}'s own
        // "no course grade item -> hascohorthiddentext" expectation.
        $cohortbuckets = cohorts::compute($this->course->id, $this->groupid);
        $cohortcompareavailable = $cohortbuckets['available']
            && !$cohortbuckets['high']['suppressed']
            && !$cohortbuckets['risk']['suppressed'];

        // Before/after trend per cm (only present when a comparison was actually requested,
        // {@see \local_datcursoheatmap\local\report::compare()}'s own `rows` are keyed by cmid).
        $rawcompare = $this->extra['rawcompare'] ?? null;
        $comparerows = ($rawcompare !== null && !$rawcompare['before']['suppressed'] && !$rawcompare['after']['suppressed'])
            ? $rawcompare['rows']
            : [];

        // Related findings per cm (raw structs, not yet localized-and-shaped by
        // {@see self::export_findings()} below -- `text` is already plain, localized output either
        // way, spec P2/Non-Accusatory Wording).
        // Intervention extras (spec P4): computed once per page view, never per-cm, so N cms cost
        // exactly one extra capability check and one extra (table_exists-guarded) query, not N of
        // each. `canintervene` gates the button only; `history_for_course()` is aggregate-only
        // (recipientcount/returnedcount, spec P4/Aggregate-Only Reporting) and is shown alongside
        // it rather than to every viewreport holder, the same conservative "only the people who can
        // act on it see it" choice this report already makes for the refresh control (D7).
        $canintervene = has_capability(
            'local/datcursoheatmap:intervene', \context_course::instance($this->course->id)
        );
        $interventionhistorybycmid = $canintervene ? intervention::history_for_course($this->course->id) : [];

        $rawfindings = $this->extra['rawfindings'] ?? [];
        $findingsbycmid = [];
        foreach ($rawfindings as $finding) {
            // Tech debt fix: a section-level finding (e.g. TYPE_SECTION_DROP) now carries `cmid` =>
            // 0 (see {@see \local_datcursoheatmap\local\findings::build()}'s own docblock for why),
            // never null, but it is still not about the course page -- its own `sectionid` key
            // says so -- and must not leak into the course page's own detail-panel findings list.
            if ($finding['cmid'] !== null && ($finding['sectionid'] ?? null) === null) {
                $findingsbycmid[$finding['cmid']][] = $finding['text'];
            }
        }

        $cms = [];
        if (!$suppressed) {
            foreach ($map['cms'] as $cmid => $cm) {
                $exported = $this->export_cm($cm, $cmid, $matrix['metrics'], $metricoptions, $population);
                // Mustache cannot index `metrics` by the dynamic `$this->metric` key, so the
                // server-rendered (no-JS / first-paint) markup also gets a flattened "current"
                // triple; map.js overwrites these on a client-side metric switch (spec P1/Metric
                // Selector) using the full per-metric data already in the JSON island below.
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
                    $comparerows[$cmid] ?? null,
                    $findingsbycmid[$cmid] ?? [],
                    // Intervention fields only ever apply to a real activity (spec P4 scope, B15):
                    // never the course page or a section-level rollup, see export_detail()'s own
                    // docblock for why $allowintervene gates this.
                    $canintervene,
                    $interventionhistorybycmid[$cmid] ?? []
                );
                $cms[$cmid] = $exported;
            }
        }

        // The course page itself (cmid 0) is not part of course_map's cms tree (it has no view
        // page/name of its own) but can carry its own aggregate (D1/DD1). Item 3 (finding-card
        // consistency): a course-page finding needs a detail panel of its own, "Página del curso",
        // and this is the SAME shape {@see self::export_detail()} already builds for a real cm --
        // amd/src/detail_panel.js reuses its own, single `open()` renderer for both, keyed off the
        // `type: 'coursepage'` the `dchm:select` event now carries (never a real map cell, since
        // course_map's own tree has no cmid-0 entry to click).
        $coursepagedetail = $suppressed ? null : $this->export_detail(
            0,
            $matrix['metrics'][0] ?? null,
            $population,
            $hasfrustration,
            $highmatrix,
            $riskmatrix,
            $cohortcompareavailable,
            $comparerows[0] ?? null,
            $findingsbycmid[0] ?? [],
            // The course page (cmid 0) is not a valid intervention target this batch
            // ({@see \local_datcursoheatmap\local\intervention::candidates()} requires a real cm).
            false,
            []
        );

        // B11 fix: an empty section (or one holding only non-trackable cms, e.g. labels, which
        // have no view page and so can never carry heat data -- course_map::add_cm()'s own
        // 'trackable' flag already says so) carries no heat signal at all and is hidden entirely,
        // rather than rendering an empty-looking block.
        $trackablesections = self::filter_untrackable_sections($map['sections'], $map['cms']);
        $exportedsections = $suppressed ? [] : $this->export_sections($trackablesections, $cms);
        $singlecm = (!$suppressed && $map['singlecmid'] !== null) ? ($cms[$map['singlecmid']] ?? null) : null;

        $cohortsdata = cohorts::compute($this->course->id, $this->groupid);

        $context = [
            'courseid' => $this->course->id,
            'legendmin' => 0,
            'legendmax' => 100,
            'legendswatches' => self::legend_swatches(),
            'population' => $population,
            'suppressed' => $suppressed,
            'issections' => $map['mode'] === 'sections',
            'issingle' => $map['mode'] === 'single',
            'sections' => $exportedsections,
            'singlecm' => $singlecm,
            'currentmetric' => $this->metric,
            'metricoptions' => array_map(fn($name) => [
                'value' => $name,
                'label' => get_string('metric:' . $name, 'local_datcursoheatmap'),
                'selected' => $name === $this->metric,
            ], $metricoptions),
            'cohortoptions' => [
                [
                    'value' => 'all',
                    'label' => get_string('cohort:all', 'local_datcursoheatmap'),
                    'selected' => $this->cohort === 'all',
                ],
                [
                    'value' => 'high',
                    'label' => get_string('cohort:high', 'local_datcursoheatmap'),
                    'selected' => $this->cohort === 'high',
                    'disabled' => !$cohortsdata['available'],
                ],
                [
                    'value' => 'risk',
                    'label' => get_string('cohort:risk', 'local_datcursoheatmap'),
                    'selected' => $this->cohort === 'risk',
                    'disabled' => !$cohortsdata['available'],
                ],
            ],
            'cohortunavailable' => !$cohortsdata['available'],
            'cohortneedsupdate' => $cohortsdata['needsupdate'],
            'suppressedmessage' => get_string('suppressedcohort', 'local_datcursoheatmap', config::min_cohort_size()),
            'legendunit' => get_string('unitlabel:' . $this->metric, 'local_datcursoheatmap'),
            'datajson' => json_encode([
                'mode' => $map['mode'],
                'sections' => $exportedsections,
                'cms' => array_values($cms),
                'singlecmid' => $map['singlecmid'],
                'metric' => $this->metric,
                'metricoptions' => $metricoptions,
                'population' => $population,
                'suppressed' => $suppressed,
                'labels' => ['nodata' => get_string('nodata', 'local_datcursoheatmap')],
                'metriclabels' => array_combine($metricoptions, array_map(
                    fn($name) => get_string('metric:' . $name, 'local_datcursoheatmap'),
                    $metricoptions
                )),
                'metricunits' => array_combine($metricoptions, array_map(
                    fn($name) => get_string('unitlabel:' . $name, 'local_datcursoheatmap'),
                    $metricoptions
                )),
                // Item 3 (detail-panel redesign): localized labels amd/src/detail_panel.js needs
                // to build the metric-card grid and cohort bars client-side, without embedding raw
                // string ids into the JS module itself. `reachsub` carries literal `{reach}`/
                // `{population}` placeholders the JS replaces itself (this island already goes
                // through get_string() server-side; a real Moodle $a object cannot cross into a
                // pre-built client-side template the same way, so simple placeholders are used
                // here instead).
                'detailstrings' => [
                    'reachlabel' => get_string('detail:reachlabel', 'local_datcursoheatmap'),
                    'reachsub' => get_string('detail:reachsub', 'local_datcursoheatmap', (object) [
                        'reach' => '{reach}', 'population' => '{population}',
                    ]),
                    'avgtimelabel' => get_string('detail:avgtimelabel', 'local_datcursoheatmap'),
                    'avgtimesub' => get_string('detail:avgtimesub', 'local_datcursoheatmap'),
                    'scrolllabel' => get_string('detail:scrolllabel', 'local_datcursoheatmap'),
                    'scrollnodata' => get_string('detail:scrollnodata', 'local_datcursoheatmap'),
                    'frustrationlabel' => get_string('detail:frustrationlabel', 'local_datcursoheatmap'),
                    'cohortreachlabel' => get_string('detail:cohortreachlabel', 'local_datcursoheatmap'),
                    'cohorthigh' => get_string('cohort:high', 'local_datcursoheatmap'),
                    'cohortrisk' => get_string('cohort:risk', 'local_datcursoheatmap'),
                    // Item 3: the "N activities not yet visited" callout a SECTION's own detail
                    // view shows (amd/src/detail_panel.js's `openSection()`), parallel to the
                    // per-cm `notyettext`/`hasnotyettext` pair above but counted across a whole
                    // section's activities instead of one activity's own population.
                    'sectionnotyet' => get_string('detail:sectionnotyet', 'local_datcursoheatmap', '{count}'),
                    'sectionactivitiesheading' => get_string('detail:sectionactivitiesheading', 'local_datcursoheatmap'),
                ],
                // Item 3 (finding-card consistency): the course page's own detail-panel payload,
                // same shape {@see self::export_detail()} builds for a real cm -- null when the
                // whole map is suppressed, same as `cms` above being empty in that case.
                'coursepage' => $suppressed ? null : [
                    'name' => get_string('coursepage', 'local_datcursoheatmap'),
                    'detail' => $coursepagedetail,
                ],
                // Request context for the intervention modal (spec P4): the map tab's OWN
                // group/date selection -- view.php's own `$template['from']`/`['to']` ARE the map
                // tab's resolved dates (its own comment: "the sidebar's own AI-analysis mini-form
                // still posts the MAP tab's own from/to/groupid"); `mapfrom`/`mapto` are a
                // DIFFERENT, per-tab-filter-form concept nested inside `$mapfilters`, not a
                // top-level key on $this->extra (confirmed via the required live render_view.php
                // smoke test -- the first version of this code silently read an undefined key).
                // `canintervene` mirrors `$canintervene` above so the JS module never has to infer
                // capability from whether any cm happens to carry `showintervene` (a suppressed/
                // empty map would otherwise look identical to "no capability").
                'reqcontext' => [
                    'courseid' => $this->course->id,
                    'groupid' => $this->groupid,
                    'from' => $this->extra['from'] ?? '',
                    'to' => $this->extra['to'] ?? '',
                    'sesskey' => sesskey(),
                    'canintervene' => $canintervene,
                    'getrecipientsurl' => (new \moodle_url('/local/datcursoheatmap/ajax/get_recipients.php'))->out(false),
                    'sendinterventionurl' => (new \moodle_url('/local/datcursoheatmap/ajax/send_intervention.php'))->out(false),
                ],
                // Localized strings for amd/src/intervention_modal.js (never computed when the
                // viewer cannot intervene at all -- same "empty when not applicable" convention as
                // `detailstrings` above, kept small here since the modal is the only consumer).
                'interventionstrings' => $canintervene ? [
                    'modaltitle' => get_string('intervention:modaltitle', 'local_datcursoheatmap'),
                    'recipientsheading' => get_string('intervention:recipientsheading', 'local_datcursoheatmap'),
                    'selectall' => get_string('intervention:selectall', 'local_datcursoheatmap'),
                    'subjectlabel' => get_string('intervention:subjectlabel', 'local_datcursoheatmap'),
                    'bodylabel' => get_string('intervention:bodylabel', 'local_datcursoheatmap'),
                    'sendaction' => get_string('intervention:sendaction', 'local_datcursoheatmap'),
                    'loading' => get_string('intervention:loading', 'local_datcursoheatmap'),
                    'loaderror' => get_string('intervention:loaderror', 'local_datcursoheatmap'),
                    'norecipients' => get_string('intervention:norecipients', 'local_datcursoheatmap'),
                    'sending' => get_string('intervention:sending', 'local_datcursoheatmap'),
                    'sentsuccess' => get_string('intervention:sentsuccess', 'local_datcursoheatmap', '{count}'),
                    'senderror' => get_string('intervention:senderror', 'local_datcursoheatmap'),
                    'interventioncooldown' => get_string('intervention:errorcooldown', 'local_datcursoheatmap'),
                    'toomanyinterventionstoday' => get_string('intervention:errortoomanytoday', 'local_datcursoheatmap'),
                    'toomanyinterventionrecipients' => get_string(
                        'intervention:errortoomanyrecipients', 'local_datcursoheatmap', config::intervention_max_recipients()
                    ),
                    'nointerventionrecipients' => get_string('intervention:errornorecipients', 'local_datcursoheatmap'),
                ] : [],
                // Deliberately WITHOUT JSON_UNESCAPED_SLASHES: this island is embedded inside a
                // literal <script> tag (DD7), and an unescaped "</script>" inside a teacher-chosen
                // activity/section name would terminate the tag early regardless of its `type`
                // attribute. The default escaped "\/" keeps the payload script-tag-safe.
            ], JSON_UNESCAPED_UNICODE),
        ];

        // B11 fix: without a resolved activity/section name, two findings of the same type and
        // similar values (e.g. two cold activities) were visually indistinguishable cards -- the
        // only thing that told them apart was the invisible `data-cmid` attribute. Resolved here
        // (never baked into the {@see \local_datcursoheatmap\local\findings} struct itself),
        // mirroring how {@see self::export_compare()} already resolves cm names from modinfo.
        $findingsmodinfo = get_fast_modinfo($this->course);
        // Tech debt fix: a section-drop finding now carries its own `sectionid`
        // ({@see \local_datcursoheatmap\local\findings::build()}), so the fragile regex-over-
        // localized-text resolution this method used to need (matching `text`'s leading quoted
        // section name back to $exportedsections) is gone -- {@see self::export_findings()} reads
        // the id straight off the struct.
        $context['findings'] = $this->export_findings($this->extra['rawfindings'] ?? [], $findingsmodinfo);
        $context['hasfindings'] = (bool) $context['findings'];
        $context['findingscount'] = count($context['findings']);
        $context['trendfindings'] = $this->export_findings($this->extra['rawtrendfindings'] ?? [], $findingsmodinfo);
        $context['hastrendfindings'] = (bool) $context['trendfindings'];
        // Round-5 UX rescope (binding, de-crowd the Findings tab): cards grouped by severity into
        // three named sections plus a fourth for the before/after trend cards, each rendered with
        // the SAME card markup (templates/findings.mustache now has one loop, not two near-
        // duplicate `<ul>` blocks). A group with zero cards is simply never added here (never
        // rendered-but-empty in the template): findings.mustache's own `hasfindingsgroups` mirrors
        // `hasfindings` for the whole-tab empty state. `findings`/`trendfindings`/`hasfindings`/
        // `findingscount` above are kept unchanged for report.mustache's own sidebar tab-count
        // badge, which reads them directly.
        $findingsgroups = [];
        foreach (['high' => 'finding:group:high', 'warn' => 'finding:group:warn', 'info' => 'finding:group:info'] as $severity => $stringkey) {
            $groupfindings = array_values(array_filter(
                $context['findings'],
                fn(array $finding): bool => $finding['severity'] === $severity
            ));
            if ($groupfindings) {
                $findingsgroups[] = [
                    'key' => $severity,
                    'heading' => get_string($stringkey, 'local_datcursoheatmap'),
                    'count' => count($groupfindings),
                    'findings' => $groupfindings,
                ];
            }
        }
        if ($context['trendfindings']) {
            $findingsgroups[] = [
                'key' => 'trend',
                'heading' => get_string('finding:trendheading', 'local_datcursoheatmap'),
                'count' => count($context['trendfindings']),
                'findings' => $context['trendfindings'],
            ];
        }
        $context['findingsgroups'] = $findingsgroups;
        $context['hasfindingsgroups'] = (bool) $findingsgroups;
        // Round-4 UX rescope (binding): the calendar tab owns its own filters row
        // (view.php's `calfilters`), independent of every other tab -- nested INSIDE this
        // template's own `calendar` sub-object (never at this method's own top level) for the
        // exact same reason `legendunit`/`legendswatches` already are, per this class's own
        // {@see self::export_calendar()} docblock and calendar.mustache's own note: this whole
        // partial is only ever included scoped as `{{#calendar}}...{{/calendar}}`, so a key meant
        // for it must live inside that same sub-object, never rely on a cross-scope Mustache
        // fallback.
        $context['calendar'] = $this->export_calendar($this->extra['rawcalendar'] ?? null)
            + ['filters' => $this->extra['calfilters'] ?? null];
        $context['compare'] = $this->export_compare($this->extra['rawcompare'] ?? null);
        $context['hascompare'] = $context['compare'] !== null;

        // Sidebar compact summary (item 2): the top 3 findings by severity (high, then warning,
        // then info), so a teacher scrolling the map still sees the headline signal without
        // opening the Hallazgos tab.
        $severityrank = ['high' => 0, 'warn' => 1, 'info' => 2];

        unset($this->extra['rawfindings'], $this->extra['rawtrendfindings'],
            $this->extra['rawcalendar'], $this->extra['rawcompare'], $this->extra['calfilters']);

        // `mapfilters`/`cmpfilters`/`fndfilters` (view.php) stay in `$this->extra` and merge in
        // via the `+` below, unchanged -- report.mustache/compare.mustache/findings.mustache are
        // all included UNSCOPED (this class's own top level IS their own template's root context),
        // unlike calendar.mustache above.
        return $context + $this->extra;
    }

    /**
     * Turn deterministic finding structs ({@see \local_datcursoheatmap\local\findings::build()})
     * into template-ready cards: the possible-cause ids are resolved to localized, non-accusatory
     * hint text here (spec P2/Non-Accusatory Wording), never baked into the struct itself, so a
     * future caller (e.g. the AI narrator) can still work with the raw ids. The activity name is
     * resolved the same way (B11 fix): a per-cm finding with no name shown was indistinguishable
     * from any other finding of the same type, so every card that carries a `cmid` also carries
     * the cm's own formatted name here, resolved from modinfo (never stored on the raw struct,
     * mirroring {@see self::export_compare()}'s own cm-name resolution).
     *
     * @param array $rawfindings Finding structs.
     * @param \course_modinfo $modinfo This course's modinfo, for resolving `cmid` to a name.
     * @return array Template-ready finding cards.
     */
    private function export_findings(array $rawfindings, \course_modinfo $modinfo): array {
        return array_map(function (array $finding) use ($modinfo): array {
            $cmid = $finding['cmid'];
            // Tech debt fix: a section-level finding (e.g. TYPE_SECTION_DROP) now carries its own
            // `sectionid` (see {@see \local_datcursoheatmap\local\findings::build()}), and its
            // `cmid` is 0 by that same struct's convention ("not tied to a single activity") --
            // NOT the course-page sentinel cmid 0 means for every other finding type. A non-null
            // sectionid is therefore checked FIRST, before cmid is ever read as "course page".
            $sectionid = $finding['sectionid'] ?? null;

            // Orchestrator polish item b: cmid 0 is the course page itself (D1/DD1) for every
            // finding type EXCEPT a section-level one (see above) -- that is the only remaining
            // "no cm to resolve a name from" case, alongside a genuinely null cmid (a course-wide
            // finding with no section id either). Without this branch, a trend finding about the
            // course page fell through to isset($modinfo->cms[0]) (always false, cmid 0 is never a
            // real course module) and silently rendered with no name at all, same B11 problem this
            // method's own docblock already fixed for two indistinguishable per-cm cards.
            if ($sectionid !== null) {
                $name = null;
            } else if ($cmid === null) {
                $name = null;
            } else if ($cmid === 0) {
                $name = get_string('coursepage', 'local_datcursoheatmap');
            } else {
                $name = isset($modinfo->cms[$cmid]) ? $modinfo->cms[$cmid]->get_formatted_name() : null;
            }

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
                // own target, {@see amd/src/findings.js}'s `activate()`) instead of a section one.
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
                    fn(string $id): string => get_string('finding:cause:' . $id, 'local_datcursoheatmap'),
                    $finding['suggestedcauses']
                ),
            ];
        }, $rawfindings);
    }

    /**
     * Turn {@see \local_datcursoheatmap\local\calendar::build()}'s raw grid into a template-ready
     * 7x24 table: day names and the per-cell accessible label are resolved here (never in the
     * calendar class itself, which stays pure data), so the same raw grid could back a future
     * non-HTML consumer unchanged.
     *
     * @param ?array $raw {@see \local_datcursoheatmap\local\calendar::build()} result, or null.
     * @return array{available: bool, suppressed: bool, rows: array, hours: array, timezone: string, population: int}
     *              Note: the caller ({@see self::export_for_template()}) always adds its own
     *              `filters` key (round-4 UX rescope: the calendar tab's own filters row) on top
     *              of whatever this method returns; it is never built in here.
     */
    private function export_calendar(?array $raw): array {
        $empty = ['available' => false, 'suppressed' => false, 'rows' => [], 'hours' => [],
            'timezone' => '', 'population' => 0];
        if ($raw === null || !$raw['available']) {
            return $empty;
        }
        if ($raw['suppressed']) {
            return ['available' => true, 'suppressed' => true, 'rows' => [], 'hours' => [],
                'timezone' => '', 'population' => $raw['population']];
        }

        $daynames = [
            get_string('day:0', 'local_datcursoheatmap'),
            get_string('day:1', 'local_datcursoheatmap'),
            get_string('day:2', 'local_datcursoheatmap'),
            get_string('day:3', 'local_datcursoheatmap'),
            get_string('day:4', 'local_datcursoheatmap'),
            get_string('day:5', 'local_datcursoheatmap'),
            get_string('day:6', 'local_datcursoheatmap'),
        ];

        $rows = [];
        foreach ($raw['grid'] as $row) {
            $cells = array_map(function (array $cell) use ($daynames, $row): array {
                $display = $cell['nodata']
                    ? get_string('nodata', 'local_datcursoheatmap')
                    : format_float($cell['avg'], 1);
                return [
                    'hour' => $cell['hour'],
                    'nodata' => $cell['nodata'],
                    'level' => $cell['level'],
                    'bucket' => $cell['nodata'] ? 0 : self::metric_level_bucket($cell['level']),
                    'display' => $display,
                    'label' => get_string('calendar:cellaria', 'local_datcursoheatmap', (object) [
                        'day' => $daynames[$row['dow']], 'hour' => $cell['hour'], 'value' => $display,
                    ]),
                ];
            }, $row['cells']);
            $rows[] = ['dow' => $row['dow'], 'dayname' => $daynames[$row['dow']], 'cells' => $cells];
        }

        $hours = [];
        for ($hour = 0; $hour < 24; $hour++) {
            $hours[] = ['hour' => sprintf('%02d', $hour)];
        }

        return [
            'available' => true,
            'suppressed' => false,
            'rows' => $rows,
            'hours' => $hours,
            // Orchestrator polish item c: calendar.mustache is its own scoped sub-context (see the
            // template's own note on why it must not read the top-level `legendswatches`), so the
            // same 5 palette swatches {@see self::legend_swatches()} already builds for the course
            // map/sidebar legend are duplicated into this sub-object rather than shared by
            // reference -- there is no cross-partial variable scoping in Mustache.
            'legendswatches' => self::legend_swatches(),
            // Item 2 (round-3 UX redesign): the calendar toolbar reuses the SAME legend partial as
            // the course map toolbar (templates/legend.mustache), which reads a generic
            // `legendunit` key -- this is the calendar's own short unit phrase, parallel to the map
            // toolbar's per-metric `unitlabel:<metric>` strings, not the longer
            // `calendar:legendcaption` sentence the old, calendar-only legend markup used.
            'legendunit' => get_string('unitlabel:calendar', 'local_datcursoheatmap'),
            'timezone' => $raw['timezone'],
            'population' => $raw['population'],
        ];
    }

    /**
     * Turn {@see \local_datcursoheatmap\local\report::compare()}'s raw before/after result into
     * template-ready rows, one per cm with any data on either side, resolving cm names from
     * modinfo (never stored on the raw struct, which stays cmid-keyed), plus a small KPI summary
     * (round-5 UX rescope) the compare tab's KPI strip renders above the table.
     *
     * Design decision (documented per the round-5 brief): a cm's SECTION is exposed as its own
     * plain `sectionname` COLUMN rather than grouping rows under section header rows. A column
     * keeps every row a uniform, independently sortable unit -- amd/src/compare.js's client-side
     * sort-by-delta only ever has to reorder a flat list of `<tr>` elements, never worry about
     * moving/skipping interleaved, non-sortable group-header rows or re-deciding whether to sort
     * only within a group. Group headers would have required either disabling sort entirely or a
     * meaningfully more complex "sort within group" implementation for very little extra clarity.
     *
     * @param ?array $raw {@see \local_datcursoheatmap\local\report::compare()} result, or null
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
        if (!$suppressed) {
            $modinfo = get_fast_modinfo($this->course);
            foreach ($raw['rows'] as $cmid => $row) {
                $name = ($cmid && isset($modinfo->cms[$cmid]))
                    ? $modinfo->cms[$cmid]->get_formatted_name()
                    : get_string('coursepage', 'local_datcursoheatmap');

                // A real cm's own section name (course page/an unresolvable cm just gets none,
                // never a crash -- {@see \core_course\cm_info::get_section_info()} can return null
                // for an orphaned cm on a badly-restored course).
                $sectionname = null;
                if ($cmid && isset($modinfo->cms[$cmid])) {
                    $sectioninfo = $modinfo->cms[$cmid]->get_section_info();
                    if ($sectioninfo) {
                        $sectionname = \get_section_name($this->course, $sectioninfo);
                    }
                }

                $beforereach = (int) ($row['before']['reach'] ?? 0);
                $afterreach = (int) ($row['after']['reach'] ?? 0);
                $beforereachpct = $beforepopulation > 0 ? (int) round($beforereach / $beforepopulation * 100) : 0;
                $afterreachpct = $afterpopulation > 0 ? (int) round($afterreach / $afterpopulation * 100) : 0;
                $reachbeforesum += $beforereachpct;
                $reachaftersum += $afterreachpct;

                $beforeseconds = (float) ($row['before']['seconds'] ?? 0);
                $afterseconds = (float) ($row['after']['seconds'] ?? 0);
                if ($beforereach > 0) {
                    $timebeforesum += $beforeseconds / $beforereach;
                    $timebeforecount++;
                }
                if ($afterreach > 0) {
                    $timeaftersum += $afterseconds / $afterreach;
                    $timeaftercount++;
                }

                $deltapp = round($row['deltareachpp'], 1);
                if ($deltapp <= -20) {
                    $bigdropcount++;
                }

                $rows[] = [
                    'cmid' => $cmid,
                    'name' => $name,
                    'sectionname' => $sectionname,
                    'hassectionname' => $sectionname !== null && $sectionname !== '',
                    'beforeviews' => (int) ($row['before']['views'] ?? 0),
                    'afterviews' => (int) ($row['after']['views'] ?? 0),
                    'beforeseconds' => report::format_duration((int) round($row['before']['seconds'] ?? 0)),
                    'afterseconds' => report::format_duration((int) round($row['after']['seconds'] ?? 0)),
                    'deltareachpp' => $deltapp,
                    'deltapositive' => $deltapp >= 0,
                    'deltadisplay' => ($deltapp >= 0 ? '+' : '') . $deltapp . 'pp',
                ];
            }
        }

        $rowcount = count($rows);
        $avgreachbefore = $rowcount ? (int) round($reachbeforesum / $rowcount) : 0;
        $avgreachafter = $rowcount ? (int) round($reachaftersum / $rowcount) : 0;
        $avgreachdeltapp = $avgreachafter - $avgreachbefore;
        $avgtimebefore = $timebeforecount ? (int) round($timebeforesum / $timebeforecount) : 0;
        $avgtimeafter = $timeaftercount ? (int) round($timeaftersum / $timeaftercount) : 0;

        return [
            'suppressed' => $suppressed,
            'rows' => $rows,
            'hasrows' => (bool) $rows,
            'beforepopulation' => $beforepopulation,
            'afterpopulation' => $afterpopulation,
            'kpi' => [
                'avgreachbefore' => $avgreachbefore,
                'avgreachafter' => $avgreachafter,
                'avgreachdeltapositive' => $avgreachdeltapp >= 0,
                'avgreachdeltadisplay' => ($avgreachdeltapp >= 0 ? '+' : '') . $avgreachdeltapp . 'pp',
                'avgtimebefore' => report::format_duration($avgtimebefore),
                'avgtimeafter' => report::format_duration($avgtimeafter),
                'bigdropcount' => $bigdropcount,
            ],
        ];
    }

    /**
     * Drop a section (or nested subsection) that has no trackable activity anywhere inside it
     * (B11 fix): a section that is genuinely empty, or holds only cms with no view page (e.g.
     * labels, {@see course_map::add_cm()}'s own 'trackable' flag), can never carry heat data and
     * previously rendered as a visually empty block with no signal for the teacher. Runs over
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
     * Build one cm's template + JSON-island entry: identity fields plus, per offered metric, a
     * `{value, level, nodata}` triple. `nodata` is true only when the cm has no rows at all for
     * that metric's underlying matrix (never merely a recorded zero, DD21).
     *
     * @param array $cm Course-map cm entry (name, modname, iconurl, visible, restricted, trackable).
     * @param int $cmid Course module id.
     * @param array $matrixrows Every cm's row from {@see report::matrix()}'s `metrics` (all metrics).
     * @param string[] $metricoptions Offered metric names.
     * @param int $population Trackable (and, if a cohort is selected, cohort-filtered) population
     *                        size, used to express "alcance" as a share of students rather than a
     *                        raw logstore-view count (coordinator finding #2).
     * @return array Cm entry merged with a `metrics` map keyed by metric name.
     */
    private function export_cm(array $cm, int $cmid, array $matrixrows, array $metricoptions, int $population): array {
        $metrics = [];
        $row = $matrixrows[$cmid] ?? null;
        foreach ($metricoptions as $metricname) {
            if ($row === null) {
                $metrics[$metricname] = ['nodata' => true, 'value' => 0, 'level' => 0, 'levelbucket' => 0, 'display' => '—'];
                continue;
            }
            [$value, $display] = self::metric_value($metricname, $row, $population);
            $max = self::metric_max($metricname, $matrixrows, $population);
            $level = self::metric_level($metricname, $value, $max);
            $metrics[$metricname] = [
                'nodata' => false,
                'value' => $value,
                'level' => $level,
                'levelbucket' => self::metric_level_bucket($level),
                'display' => $display,
            ];
        }
        $cm['cmid'] = $cmid;
        $cm['metrics'] = $metrics;
        return $cm;
    }

    /**
     * Quantize a 0-100 normalized level into one of {@see self::LEVEL_BUCKETS} discrete colour-scale
     * buckets (item 3: a sequential multi-hue ColorBrewer YlOrRd 5-class scale replacing the old
     * single-hue continuous one), so every consumer (server-rendered markup here, the JSON island
     * for map.js's client-side recolor, and the calendar) shares one bucketing rule rather than
     * each re-deriving it (and risking drift) from the raw level.
     *
     * @param int $level Normalized level, 0-100.
     * @return int Bucket, 1 (lightest/coolest) to {@see self::LEVEL_BUCKETS} (darkest/warmest = red).
     */
    private static function metric_level_bucket(int $level): int {
        $level = max(0, min(100, $level));
        $bucket = (int) floor($level / (100 / self::LEVEL_BUCKETS)) + 1;
        return max(1, min(self::LEVEL_BUCKETS, $bucket));
    }

    /**
     * The 5 legend swatches (item 3), one per colour-scale bucket, each carrying its own numeric
     * range of the metric's NORMALIZED level (always 0-100, regardless of which metric is
     * selected) -- never a per-metric raw-value range, since the same 5-class scale is reused
     * as-is for every metric and for the 7x24 calendar.
     *
     * @return array{bucket: int, rangelabel: string}[]
     */
    private static function legend_swatches(): array {
        $swatches = [];
        $step = (int) (100 / self::LEVEL_BUCKETS);
        for ($bucket = 1; $bucket <= self::LEVEL_BUCKETS; $bucket++) {
            $min = ($bucket - 1) * $step;
            $max = $bucket === self::LEVEL_BUCKETS ? 100 : $bucket * $step;
            $swatches[] = [
                'bucket' => $bucket,
                'rangelabel' => get_string('legend:range', 'local_datcursoheatmap', (object) ['min' => $min, 'max' => $max]),
            ];
        }
        return $swatches;
    }

    /**
     * Build one cm's detail-panel payload (spec item 4): extended, plain-language, k-anonymity-safe
     * facts already resolved server-side (never baked into the raw matrix/finding structs
     * themselves), so amd/src/detail_panel.js only ever has to render pre-formatted strings from
     * data already in the page's own JSON island -- no extra request, and nothing here ever links
     * to or acts on the course (spec P1/Report Never Navigates). Every optional field is `null`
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
     * @param ?array $comparerow This cm's {@see report::compare()} `rows[cmid]` entry, or null
     *                           when no before/after comparison was requested (or it is suppressed).
     * @param string[] $relatedfindings Already-localized finding texts naming this cm.
     * @param bool $allowintervene Whether the "Enviar mensaje" action may show for this cm at all
     *      (spec P4, B15): false for the course page/section rollups (never a valid intervention
     *      target) or when the viewing user lacks `local/datcursoheatmap:intervene`, regardless of
     *      whether $notyet turns out to be > 0.
     * @param array{recipientcount:int,returnedcount:int,closedat:int}[] $history Past CLOSED
     *      interventions for this cm, most recent first (spec P4/Aggregate-Only Reporting).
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
        ?array $comparerow,
        array $relatedfindings,
        bool $allowintervene = false,
        array $history = []
    ): array {
        $reach = (int) ($row['reach'] ?? 0);
        $pct = $population > 0 ? (int) round(min(100, $reach / $population * 100)) : 0;
        $reachtext = get_string('detail:reach', 'local_datcursoheatmap', (object) [
            'pct' => $pct, 'reach' => $reach, 'population' => $population,
        ]);

        // Round-2 bugfix (item 2 in the coordinator's feedback): the metric-card grid's headline
        // value must be JUST the formatted duration ("23 mins 2 secs"), never the full sentence
        // ("Average active time per student who opened it: 23 mins 2 secs.") -- that full sentence
        // stays available as `avgtimetext` for other consumers, but the card reads `avgtimeduration`
        // instead. Uses {@see report::format_duration()} (not raw format_time()) so a genuine
        // zero-length average (reach > 0 but every contributing student's time rounds to 0s) never
        // reads as core's "now" (item 3 bugfix).
        $avgtimetext = null;
        $avgtimeduration = null;
        if ($reach > 0) {
            $avgseconds = (int) round((float) ($row['seconds'] ?? 0) / $reach);
            $avgtimeduration = report::format_duration($avgseconds);
            $avgtimetext = get_string('detail:avgtime', 'local_datcursoheatmap', $avgtimeduration);
        }

        $notyet = max(0, $population - $reach);
        $notyettext = $notyet > 0 ? get_string('detail:notyet', 'local_datcursoheatmap', $notyet) : null;

        // Intervention action (spec P4, B15 scope: only the "has not opened this activity yet"
        // criterion, the one explicitly requested action already anchored to this exact callout).
        $showintervene = $allowintervene && $notyet > 0;
        $intervenetext = $showintervene
            ? get_string('intervention:sendbutton', 'local_datcursoheatmap', $notyet)
            : null;
        $interventionhistory = array_map(
            fn(array $entry): string => get_string('intervention:history', 'local_datcursoheatmap', (object) [
                'recipientcount' => $entry['recipientcount'], 'returnedcount' => $entry['returnedcount'],
            ]),
            array_slice($history, 0, 3)
        );

        $frustrationtext = null;
        $frustrationcount = 0;
        if ($hasfrustration && $row !== null) {
            $frustrationreach = (int) ($row['frustrationreach'] ?? 0);
            if ($frustrationreach > 0) {
                $avgfrustration = (float) ($row['frustration'] ?? 0) / $frustrationreach;
                $frustrationcount = $frustrationreach;
                $frustrationtext = get_string(
                    'detail:frustration',
                    'local_datcursoheatmap',
                    format_float($avgfrustration, 1)
                );
            }
        }

        // Item 3/root-cause fix (polish round 2): a cm this specific grade cohort never touched
        // (no row in {@see report::matrix()}'s per-cmid `metrics`) is a real, meaningful data point
        // -- "0% of that cohort opened it" -- NOT the same thing as the comparison itself being
        // unavailable (which is only true when $cohortcompareavailable is false, i.e. no usable
        // course grade item or one of the two cohorts as a WHOLE is under the k-anonymity floor).
        // The previous code required BOTH rows to be non-null before showing anything, which
        // silently hid the entire "Notas altas vs. En riesgo" section for any activity most of one
        // cohort had not opened yet -- exactly the course-15 symptom this fix addresses. A missing
        // row is therefore treated as a zero-reach/zero-seconds row here, never as "no comparison".
        $cohorttext = null;
        $cohorthiddentext = null;
        $highreachpct = null;
        $riskreachpct = null;
        $hightimetext = null;
        $risktimetext = null;
        if ($cohortcompareavailable) {
            $zerorow = ['reach' => 0, 'seconds' => 0.0];
            $highrow = $highmatrix['metrics'][$cmid] ?? $zerorow;
            $riskrow = $riskmatrix['metrics'][$cmid] ?? $zerorow;
            $highreachpct = $highmatrix['population'] > 0
                ? (int) round(min(100, ($highrow['reach'] ?? 0) / $highmatrix['population'] * 100)) : 0;
            $riskreachpct = $riskmatrix['population'] > 0
                ? (int) round(min(100, ($riskrow['reach'] ?? 0) / $riskmatrix['population'] * 100)) : 0;
            [, $hightimetext] = self::metric_value('tiempo', $highrow, $highmatrix['population']);
            [, $risktimetext] = self::metric_value('tiempo', $riskrow, $riskmatrix['population']);
            $cohorttext = get_string('detail:cohortcompare', 'local_datcursoheatmap', (object) [
                'high' => $hightimetext, 'risk' => $risktimetext,
            ]);
        } else {
            $cohorthiddentext = get_string('detail:cohorthidden', 'local_datcursoheatmap');
        }

        $trenddeltapp = null;
        $trendtext = null;
        if ($comparerow !== null) {
            $deltapp = round($comparerow['deltareachpp'], 1);
            $trenddeltapp = $deltapp;
            if ($deltapp > 0) {
                $trendtext = get_string('detail:trendup', 'local_datcursoheatmap', $deltapp);
            } else if ($deltapp < 0) {
                $trendtext = get_string('detail:trenddown', 'local_datcursoheatmap', abs($deltapp));
            }
        }

        // Round-2 bugfix (coordinator item 2): "reach > 0" is NOT a valid "has scroll data" signal --
        // an activity can be opened by everyone and still carry zero real scroll samples (a quiz
        // page, or any view too short to cross the tracker's depth>0 threshold). Per the same B11
        // reasoning already applied in {@see \local_datcursoheatmap\local\findings::shallow_read()}:
        // amd/src/tracker.js's sample() only ever enqueues a 'scroll' event once peakdepth > 0, so
        // the tracker can NEVER report a genuine depth of exactly 0 -- a stored aggregate of exactly
        // 0.0 here is always merge_daily()'s SQL default for "no scroll event at all", never a real
        // reading. "Has data" therefore means "a real, positive scroll sample exists", not merely
        // "someone opened it".
        $hasscrolldata = $row !== null && (float) ($row['scroll'] ?? 0) > 0.0;
        $scrollpct = $hasscrolldata ? (int) max(0, min(100, round((float) ($row['scroll'] ?? 0)))) : 0;

        return [
            'reachtext' => $reachtext,
            'avgtimetext' => $avgtimetext,
            'hasavgtimetext' => $avgtimetext !== null,
            // Round-2 bugfix (item 2): the metric card's headline value -- duration only, no
            // sentence. Same nullability as avgtimetext/hasavgtimetext above.
            'avgtimeduration' => $avgtimeduration,
            'notyettext' => $notyettext,
            'hasnotyettext' => $notyettext !== null,
            'frustrationtext' => $frustrationtext,
            'hasfrustrationtext' => $frustrationtext !== null,
            'cohorttext' => $cohorttext,
            'hascohorttext' => $cohorttext !== null,
            'cohorthiddentext' => $cohorthiddentext,
            'hascohorthiddentext' => $cohorthiddentext !== null,
            'trendtext' => $trendtext,
            'hastrendtext' => $trendtext !== null,
            'findings' => array_values($relatedfindings),
            'hasfindings' => (bool) $relatedfindings,

            // New structured fields (item 3 detail-panel redesign): pre-digested numbers/flags for
            // the metric-card grid, cohort bars and trend arrow amd/src/detail_panel.js now builds,
            // alongside (never instead of) the plain-text fields above.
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
            'trenddeltapp' => $trenddeltapp,
            'trendpositive' => $trenddeltapp !== null ? $trenddeltapp >= 0 : null,

            // Intervention action + history (spec P4).
            'showintervene' => $showintervene,
            'intervenetext' => $intervenetext,
            'intervenecriterion' => intervention::CRITERION_NOTVIEWED,
            'interventionhistory' => $interventionhistory,
            'hasinterventionhistory' => (bool) $interventionhistory,
        ];
    }

    /**
     * Read the raw display value for one metric out of one matrix row, formatted with its unit
     * (coordinator finding #2: raw seconds/counts read as unlabelled numbers).
     *
     * `tiempo` uses core {@see format_time()} (already localized in en/es core language packs,
     * e.g. "9 mins, 46 secs") on the AVERAGE per contributing student (spec #913/design #915),
     * never the raw class-wide total: `row['seconds']` from {@see report::fold_matrix_rows()} is
     * a SUM across every student who touched the cm, which grows with class size and is not
     * meaningful to a teacher on its own (the same "raw total is unlabelled/misleading without
     * knowing the class size" reasoning `alcance` already applies below) — dividing by `reach`
     * (distinct students who touched the cm at all) turns it into the same per-(cmid,userid)
     * average the matrix query itself already carries. `alcance` is expressed as a share of
     * the trackable population — `reach` over `$population` — since a raw logstore-view total is
     * not meaningful to a teacher without knowing the class size; its underlying DATA SOURCE is
     * still the logstore-derived `views`/`reach` signal only (DD21 is about the data source, not
     * the display), so this is a formatting change, not a schema/architecture one.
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
                $reach = (int) ($row['reach'] ?? 0);
                $value = $reach > 0 ? (float) $row['seconds'] / $reach : 0.0;
                // Round-2 bugfix (item 3): report::format_duration(), never raw format_time(), so a
                // genuine zero average (no reach at all, or every contributing student's time
                // rounds to 0s) never displays as core's "now" -- exactly the
                // "...versus now for at-risk students" bug this call site produced for the cohort
                // comparison text ({@see self::export_detail()}'s `cohorttext`).
                return [$value, report::format_duration((int) round($value))];
            case 'scroll':
                $value = (float) $row['scroll'];
                return [$value, format_float($value, 0) . '%'];
            case 'frustracion':
                $value = (float) $row['frustration'];
                return [$value, format_float($value, 0)];
            case 'alcance':
            default:
                $reach = (int) ($row['reach'] ?? 0);
                $pct = $population > 0 ? round(min(100, $reach / $population * 100)) : 0;
                $display = get_string('alcancedisplay', 'local_datcursoheatmap', (object) [
                    'pct' => $pct,
                    'reach' => $reach,
                    'population' => $population,
                ]);
                // The raw value driving the 0-100 colour scale is the percentage itself (see
                // metric_level()'s alcance branch), not the reach headcount.
                return [(float) $pct, $display];
        }
    }

    /**
     * The maximum raw value for one metric across every cm with data, at least 1 (avoids
     * division by zero when normalizing a lone data point to the 0-100 scale).
     *
     * @param string $metricname Metric name.
     * @param array $metricsrows Every cm's row for this metric.
     * @param int $population Trackable/cohort population size for this view.
     * @return float Maximum raw value, at least 1.0.
     */
    private static function metric_max(string $metricname, array $metricsrows, int $population): float {
        $max = 0.0;
        foreach ($metricsrows as $row) {
            [$value] = self::metric_value($metricname, $row, $population);
            $max = max($max, $value);
        }
        return max($max, 1.0);
    }

    /**
     * Normalize one metric's raw value to the report's single-hue 0-100 scale (DD24). `scroll`
     * and `alcance` (a population percentage as of coordinator finding #2) are already
     * percentages, so they are clamped rather than normalized against the course maximum: a 100%
     * scroll/reach on one activity should not make a 40% one on another look emptier than it is.
     *
     * @param string $metricname Metric name.
     * @param float $value Raw value.
     * @param float $max Maximum raw value across cms with data for this metric.
     * @return int Level from 0 to 100.
     */
    private static function metric_level(string $metricname, float $value, float $max): int {
        if ($metricname === 'scroll' || $metricname === 'alcance') {
            return (int) max(0, min(100, round($value)));
        }
        return (int) max(0, min(100, round($value / $max * 100)));
    }
}
