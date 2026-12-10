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

/**
 * Teacher heatmap report: own course map, filters, cohort/group
 * selectors, and the DataCurso IA extension point.
 *
 * Every tab (Course map, Activity per hour, Before / after, Findings) owns
 * its OWN period/cohort/group filters under its own GET param prefix (map/cal/cmp/fnd); the old
 * unprefixed from/to/groupid/cohort/metric params still work as the default for every tab.
 *
 * Report-export change: this is a thin controller. All request parsing lives in
 * {@see \local_datacurso_heatmap\local\view_state} and all tab loading in
 * {@see \local_datacurso_heatmap\local\tab_data}, the SAME code export.php uses, so a download
 * always reproduces the view on screen. A separate-groups teacher without any group fetches
 * nothing on any tab (view_state::group_empty()), never whole-course numbers.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_datacurso_heatmap\local\ai\jedomi_button;
use local_datacurso_heatmap\local\ai\report_functions;
use local_datacurso_heatmap\local\availability;
use local_datacurso_heatmap\local\course_revision;
use local_datacurso_heatmap\local\logstore;
use local_datacurso_heatmap\local\report;
use local_datacurso_heatmap\local\snapshot;
use local_datacurso_heatmap\local\tab_data;
use local_datacurso_heatmap\local\view_state;
use local_datacurso_heatmap\output\filters_context;
use local_datacurso_heatmap\output\report_page;
use local_datacurso_heatmap\output\unavailable_notice;
use local_datacurso_heatmap\reportbuilder\local\systemreports\compare_activities;
use local_datacurso_heatmap\reportbuilder\local\systemreports\course_activities;

$courseid = required_param('courseid', PARAM_INT);
$course = get_course($courseid);
require_login($course);
$context = context_course::instance($courseid);
require_capability('local/datacurso_heatmap:viewreport', $context);

if (!availability::is_enabled($courseid, (int) $course->category)) {
    $PAGE->set_url(new moodle_url('/local/datacurso_heatmap/view.php', ['courseid' => $courseid]));
    $PAGE->set_context($context);
    $PAGE->set_pagelayout('report');
    $PAGE->set_title(get_string('pluginname', 'local_datacurso_heatmap'));
    $PAGE->set_heading($course->fullname);
    echo $OUTPUT->header();
    echo $OUTPUT->render(new unavailable_notice(has_capability('moodle/site:config', context_system::instance())));
    echo $OUTPUT->footer();
    exit;
}

// Report snapshots: record the view (throttled inside course_revision) so the cron builder only
// prebuilds courses teachers actually open, and take the "since" timestamp every tab's own
// "Calculando…" poll is measured against BEFORE any fetch runs.
$snapshotsavailable = snapshot::available();
if ($snapshotsavailable) {
    course_revision::touch_viewed($courseid);
}
$pendingsince = time();

$state = view_state::from_request($course);
$map = $state->tab('map');
$cal = $state->tab('calendar');
$cmp = $state->tab('compare');
$fnd = $state->tab('findings');
$compare = $state->compare();
// The map tab's own resolved values are "the" report's primary filter set (map/detail panel/AI).
$dates = $map['dates'];
$groups = $map['group'];

// Every tab's own resolved params.
$allparams = $state->to_params();
$tabownkeys = view_state::OWNKEYS;

$url = new moodle_url('/local/datacurso_heatmap/view.php', ['courseid' => $courseid] + $allparams);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_course($course);
$PAGE->set_pagelayout('report');
$PAGE->set_title(get_string('reporttitle', 'local_datacurso_heatmap'));
$PAGE->set_heading(format_string($course->fullname));

$cmpdata = tab_data::load($state, 'compare', $pendingsince);
$fnddata = tab_data::load($state, 'findings', $pendingsince);
$caldata = tab_data::load($state, 'calendar', $pendingsince);
$findings = $fnddata['raw']['findings'];

// Shared building blocks for every tab's own tabfilters context. Each tab enforces its
// OWN max span, so presets and the "Since the start of the course" label are built per tab's own maxdays.
$formurl = (new moodle_url('/local/datacurso_heatmap/view.php'))->out(false);
$cohortlabels = [
    'all' => get_string('cohort:all', 'local_datacurso_heatmap'),
    'high' => get_string('cohort:high', 'local_datacurso_heatmap'),
    'risk' => get_string('cohort:risk', 'local_datacurso_heatmap'),
];
$shortdateformat = get_string('strftimedateshort', 'core_langconfig');
$cmpcomparesummary = '';
if ($compare['dates'] !== null) {
    $cmpcomparesummary = get_string('compare:summary', 'local_datacurso_heatmap', (object) [
        'currentfrom' => userdate($cmp['dates']['start'], $shortdateformat),
        'currentto' => userdate($cmp['dates']['end'] - DAYSECS, $shortdateformat),
        'comparefrom' => userdate($compare['dates']['start'], $shortdateformat),
        'compareto' => userdate($compare['dates']['end'] - DAYSECS, $shortdateformat),
    ]);
}
$pendingbytab = ['map' => null, 'calendar' => $caldata['pending'], 'compare' => $cmpdata['pending'],
    'findings' => $fnddata['pending']];

// The "Ask Jedomi" button: only with Jedomi available to this user here and the AI analysis allowed.
$askjedomi = jedomi_button::is_offered((int) $USER->id, $context);

$filters = [];
foreach ([$map, $cal, $cmp, $fnd] as $tab) {
    $prefix = $tab['prefix'];
    $tabname = $tab['tabname'];
    $noaccess = $state->group_empty($tabname);
    $presets = report::period_presets($course, $tab['maxdays']);
    $periodlabels = [
        '7' => get_string('period:7', 'local_datacurso_heatmap'),
        '30' => get_string('period:30', 'local_datacurso_heatmap'),
        '90' => get_string('period:90', 'local_datacurso_heatmap'),
        'all' => get_string('period:all', 'local_datacurso_heatmap'),
    ];
    $periodctx = filters_context::period_context($prefix, $tabname, $presets, $periodlabels, $tab['dates'], $allparams, $courseid);
    $groupctx = filters_context::group_options($tab['group'], $context);
    $cohortctx = null;
    if ($tab['cohort'] !== null) {
        // A no-access tab fetches nothing, not even cohort counts (cohorts::meta() at group 0 would
        // be the whole course): the selector is simply unavailable.
        $cohortsdata = $noaccess
            ? ['available' => false, 'needsupdate' => false]
            : filters_context::cohort_meta($course->id, (int) $tab['group']['groupid']);
        $cohortctx = [
            'options' => filters_context::cohort_options($prefix, $tab['cohort'], $cohortsdata['available']),
            'available' => $cohortsdata['available'],
            'needsupdate' => $cohortsdata['needsupdate'],
        ];
    }
    $summary = implode(' · ', array_values(array_filter([
        $periodctx['rangelabel'],
        $tab['cohort'] !== null ? $cohortlabels[$tab['cohort']] : null,
        ($groupctx['hasgroups'] && $tab['group']['groupid'] && $groupctx['selectedname'] !== null)
            ? $groupctx['selectedname'] : null,
    ], fn($value) => $value !== null && $value !== '')));
    $comparectx = null;
    if ($tabname === 'compare') {
        // The "Compare with" chips plus the "Comparing X with Y" sentence, both
        // read off the SAME resolved compare range.
        $comparerangectx = filters_context::comparerange_context($prefix, $tab['dates'], $compare['from'], $compare['to']);
        $comparectx = [
            'from' => $compare['from'], 'to' => $compare['to'], 'error' => $cmpdata['raw']['error'],
            'presets' => $comparerangectx['presets'], 'iscustomactive' => $comparerangectx['iscustomactive'],
            'summary' => $cmpcomparesummary,
        ];
    }
    // Student-consent change: the teacher-facing exclusion indicator for THIS tab's own group,
    // null outright on a no-access tab (population counts do not apply there either).
    $privacynote = $noaccess ? null : report_page::privacy_note($course->id, (int) $tab['group']['groupid']);

    $filters[$tabname] = filters_context::tabfilters(
        $prefix,
        $tabname,
        $formurl,
        $courseid,
        filters_context::hidden_fields($allparams, $tabownkeys, $prefix),
        $periodctx,
        $tab['dates']['from'],
        $tab['dates']['to'],
        filters_context::reset_url($courseid, $allparams, $tabownkeys, $prefix, $tabname),
        $summary,
        $cohortctx,
        ['hasgroups' => $groupctx['hasgroups'], 'options' => $groupctx['options'], 'nogroups' => $groupctx['nogroups']],
        $tabname === 'map',
        $comparectx,
        $tabname === 'calendar',
        filters_context::range_bounds($tab['dates']['to'], $tab['maxdays']),
        $privacynote,
        // Report-export: the "Descargar" card is disabled while this tab is pending or not
        // accessible. The map's own pending state is only known inside
        // report_page::map_context(), which finalises mapfilters.exportdisabled.
        $noaccess || $pendingbytab[$tabname] !== null
    );
    $filters[$tabname]['noaccess'] = $noaccess;
    if ($askjedomi && !$noaccess) {
        // The suggestion Jedomi opens with: the administrator's prompt, then this tab and its filters.
        $filters[$tabname]['askjedomi'] = ['prompt' => jedomi_button::prompt($tabname, $summary)];
    }
}

// The Summary shows the map's filters; its own Ask Jedomi button asks about the Summary with them.
$summaryask = ($askjedomi && !$filters['map']['noaccess'])
    ? jedomi_button::for_tab('summary', (string) $filters['map']['summarytext'])
    : null;

// Freshness + partial-data notices: this lastrun-based text is only the FALLBACK --
// report_page replaces it with "Datos de hace X" from the oldest snapshot actually served.
$logstoreenabled = logstore::is_enabled();
$freshnesstext = report_page::fallback_freshness_text();

$template = [
    'courseid' => $courseid,
    'formurl' => $formurl,
    // The MAP tab's own resolved dates and group (the detail panel's intervention requests use them).
    'from' => $dates['from'],
    'to' => $dates['to'],
    'groupid' => $groups['groupid'],
    'sesskey' => sesskey(),
    'freshnesstext' => $freshnesstext,
    'logstorepartial' => !$logstoreenabled,
    'start' => $dates['start'],
    'end' => $dates['end'],
    'mapfilters' => $filters['map'],
    'summaryask' => $summaryask,
    'calfilters' => $filters['calendar'],
    'cmpfilters' => $filters['compare'],
    'fndfilters' => $filters['findings'],
    // Raw data for report_page to shape (findings cards, calendar grid, compare rows).
    'rawfindings' => $findings,
    'rawtrendfindings' => $fnddata['raw']['trend'],
    'rawcalendar' => $caldata['raw']['grid'],
    'rawcalendartrend' => $caldata['raw']['trend'],
    'rawcompare' => $cmpdata['raw']['compare'],
    // Report snapshots: per-tab "Calculando…" contexts (null = not pending). The map's own is
    // decided inside report_page (its matrix is fetched there).
    'pendingsince' => $pendingsince,
    'calpending' => $caldata['pending'],
    'cmppending' => $cmpdata['pending'],
    // The compare tab says why there is no comparison (invalid or overlapping custom range).
    'cmperror' => $cmpdata['raw']['error'],
    // The parameters the Before / after table (a Report Builder system report) rebuilds its rows from.
    'cmpreportparams' => compare_activities::parameters($state),
    'mapreportparams' => course_activities::parameters($state),
    'fndpending' => $fnddata['pending'],
    // Report-export security fix: per-tab "not in any group" states (nothing was fetched).
    'mapnoaccess' => $state->group_empty('map'),
    'calnoaccess' => $caldata['noaccess'],
    'cmpnoaccess' => $cmpdata['noaccess'],
    'fndnoaccess' => $fnddata['noaccess'],
    // Why a tab has no data (the welcome of an empty tab); null when it has data.
    'calemptycause' => $caldata['emptycause'],
    'cmpemptycause' => $cmpdata['emptycause'],
    'fndemptycause' => $fnddata['emptycause'],
];

$page = new report_page($course, $state->metric(), $map['cohort'], $groups['groupid'], $template);

// The groups the tabs show: their views are rebuilt on their own, so the data token follows them.
$tokengroupids = array_values(array_filter(array_unique(array_map(
    fn(array $tab): int => (int) $tab['group']['groupid'],
    [$map, $cal, $cmp, $fnd]
))));

// Each module is a small, independent AMD unit wired through DOM custom events rather than
// RequireJS dependencies between them, so every module stays self-contained and testable.
$PAGE->requires->js_call_amd('local_datacurso_heatmap/report', 'init', [[
    'labels' => [
        'refreshqueued' => get_string('refreshqueued', 'local_datacurso_heatmap'),
        'refreshthrottled' => get_string('refreshthrottled', 'local_datacurso_heatmap', '%d'),
        'refresherror' => get_string('refresherror', 'local_datacurso_heatmap'),
        'nodata' => get_string('nodata', 'local_datacurso_heatmap'),
    ],
    // After "Refresh now", or while the data is updated in the background, the view reloads itself
    // once the data token changes.
    'token' => \local_datacurso_heatmap\local\refresh::data_token($courseid, $tokengroupids),
    'groupids' => $tokengroupids,
    'interval' => 15000,
    'maxtries' => 40,
]]);
if ($snapshotsavailable) {
    // Report snapshots: polls every per-tab "Calculando…" block and reloads once its build is
    // ready; a no-op when the page has no such block.
    $PAGE->requires->js_call_amd('local_datacurso_heatmap/report', 'initPending', [[
        'courseid' => $courseid,
        'interval' => 5000,
        'maxtries' => 36,
        'labels' => [
            'timeout' => get_string('snapshotpendingtimeout', 'local_datacurso_heatmap'),
        ],
    ]]);
}
$PAGE->requires->js_call_amd('local_datacurso_heatmap/map', 'init');
$PAGE->requires->js_call_amd('local_datacurso_heatmap/filters', 'init');
$PAGE->requires->js_call_amd('local_datacurso_heatmap/detail_panel', 'init');
$PAGE->requires->js_call_amd('local_datacurso_heatmap/intervention_modal', 'init');
$PAGE->requires->js_call_amd('local_datacurso_heatmap/findings', 'init');
$PAGE->requires->js_call_amd('local_datacurso_heatmap/compare', 'init');
$PAGE->requires->js_call_amd('local_datacurso_heatmap/calendar', 'init');
$PAGE->requires->js_call_amd('local_datacurso_heatmap/calendar_view', 'init');
$PAGE->requires->js_call_amd('local_datacurso_heatmap/charts', 'init');
$PAGE->requires->js_call_amd('local_datacurso_heatmap/summary', 'init');
$PAGE->requires->js_call_amd('local_datacurso_heatmap/tabs', 'init');
if ($askjedomi) {
    $PAGE->requires->js_call_amd('local_datacurso_heatmap/ask_jedomi', 'init');
}

/** @var \local_datacurso_heatmap\output\renderer $renderer */
$renderer = $PAGE->get_renderer('local_datacurso_heatmap');
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('reporttitle', 'local_datacurso_heatmap'));
echo $renderer->render_report_page($page);
report_functions::mark_report_page();
echo $OUTPUT->footer();
