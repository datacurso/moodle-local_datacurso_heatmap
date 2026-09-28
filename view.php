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

/**
 * Teacher heatmap report: own course map (no iframe, DD7/DD13/B8), filters, cohort/group
 * selectors, and the DataCurso IA extension point.
 *
 * Round-4 UX rescope (binding, coordinator-relayed user feedback, replaces the round-3 shared
 * sidebar filters entirely): every tab (Mapa, Calendario 7x24, Antes/después, Hallazgos) now owns
 * its OWN period/cohort/group filters under its own GET param prefix (map/cal/cmp/fnd), so a
 * teacher can look at a different range per tab -- "si a veces se repite el tipo de filtro, no
 * pasa nada" (repeating the same control shape across tabs is fine). The original, unprefixed
 * from/to/groupid/cohort/metric params still work and become the DEFAULT for every tab at once,
 * so an old bookmarked link still opens on the same view it always did (backwards compatibility).
 *
 * @package local_datcursoheatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_datcursoheatmap\ai\datacurso_provider;
use local_datcursoheatmap\local\availability;
use local_datcursoheatmap\local\calendar;
use local_datcursoheatmap\local\cohorts;
use local_datcursoheatmap\local\course_revision;
use local_datcursoheatmap\local\findings;
use local_datcursoheatmap\local\logstore;
use local_datcursoheatmap\local\report;
use local_datcursoheatmap\local\snapshot;
use local_datcursoheatmap\local\snapshot_pending;
use local_datcursoheatmap\local\state;
use local_datcursoheatmap\output\report_page;
use local_datcursoheatmap\output\unavailable_notice;

/**
 * Resolve one tab's own date range from its own GET params, never letting an invalid/expired range
 * fatal the whole page (round-4 UX rescope): a secondary tab's malformed or out-of-range from/to
 * degrades to that tab's own default 30-day range, same as {@see report::date_filters('', '')}
 * would give a brand-new visit, rather than crashing pages that still use the OTHER three tabs'
 * still-valid links.
 *
 * UI round 8 (binding decision): every tab now enforces its OWN maximum span ($maxdays --
 * {@see report::MAX_CALENDAR_RANGE_DAYS}/{@see report::MAX_STANDARD_RANGE_DAYS}/
 * {@see report::MAX_COMPARE_RANGE_DAYS}), and a request past that cap is CLAMPED, never rejected
 * (report::date_filters()'s own "never throw" contract) -- the resolved result's own `clamped`/
 * `requestedfrom`/`maxdays` keys are what {@see local_datcursoheatmap_view_period_context()} turns
 * into the visible "Mostrando los últimos N días del rango elegido" notice.
 *
 * @param string $from Requested "from" date (already defaulted from the legacy param upstream).
 * @param string $to Requested "to" date (already defaulted from the legacy param upstream).
 * @param int $maxdays Longest span (inclusive days) this tab allows.
 * @return array{dates: array, error: string} {@see report::date_filters()} result plus an error
 *              string (empty when the range was valid).
 */
function local_datcursoheatmap_view_dates(string $from, string $to, int $maxdays): array {
    try {
        return ['dates' => report::date_filters($from, $to, $maxdays), 'error' => ''];
    } catch (moodle_exception $exception) {
        return [
            'dates' => report::date_filters('', '', $maxdays),
            'error' => get_string('invaliddates', 'local_datcursoheatmap'),
        ];
    }
}

/**
 * Default range for the map and findings tabs when the teacher has not chosen dates: from the
 * course start date until today, capped to $maxdays (a course open for years shows its last $maxdays
 * days). A course without a start date, or starting in the future, falls back to the last $maxdays
 * days / today respectively.
 *
 * @param \stdClass $course Course record.
 * @param int $maxdays Longest span (inclusive days) this tab allows.
 * @return array{from: string, to: string, coursestart: int, capped: bool}
 */
function local_datcursoheatmap_view_course_default(\stdClass $course, int $maxdays): array {
    $timezone = \core_date::get_user_timezone_object();
    $today = new \DateTimeImmutable('today', $timezone);
    $earliest = $today->modify('-' . ($maxdays - 1) . ' days');
    $coursestart = (int) $course->startdate;
    if ($coursestart <= 0) {
        return ['from' => $earliest->format('Y-m-d'), 'to' => $today->format('Y-m-d'), 'coursestart' => 0, 'capped' => true];
    }
    $start = (new \DateTimeImmutable('@' . $coursestart))->setTimezone($timezone)->setTime(0, 0);
    if ($start > $today) {
        $start = $today;
    }
    $capped = $start < $earliest;
    return [
        'from' => ($capped ? $earliest : $start)->format('Y-m-d'),
        'to' => $today->format('Y-m-d'),
        'coursestart' => $coursestart,
        'capped' => $capped,
    ];
}

/**
 * Resolve one tab's own group filter, same never-fatal degradation as
 * {@see local_datcursoheatmap_view_dates()} above for an invalid/inaccessible group id.
 *
 * @param \stdClass $course Course record.
 * @param int $groupid Requested group id.
 * @return array{group: array, error: string} {@see report::group_filter()} result plus an error
 *              string (empty when the group id was valid).
 */
function local_datcursoheatmap_view_group(\stdClass $course, int $groupid): array {
    try {
        return ['group' => report::group_filter($course, $groupid), 'error' => ''];
    } catch (moodle_exception $exception) {
        return ['group' => report::group_filter($course, 0), 'error' => get_string('invalidgroup', 'local_datcursoheatmap')];
    }
}

/**
 * Build one tab's own date-range href for one of the fixed period-preset LINKS (UX round 7,
 * binding decision #1: replaces the old preset radio chips with plain links that fill both date
 * inputs and submit via JS, or -- with JS disabled -- just navigate straight to this href, which
 * already carries the same dates): every OTHER tab's own currently-resolved params, plus THIS tab's
 * own from/to overridden to the preset's own dates, so following the link (or a screen reader/
 * no-JS click) reproduces exactly what submitting the form with those dates filled in would have
 * done.
 *
 * @param int $courseid Course id.
 * @param array $allparams Every tab's own currently-resolved param name => value.
 * @param string $prefix This tab's own GET-param prefix.
 * @param string $tabname This tab's own `data-tab` name (map|calendar|compare|findings).
 * @param string $from The preset's own "from" date.
 * @param string $to The preset's own "to" date.
 * @return string Absolute URL, with `#dchm-tab=<tabname>` already appended.
 */
function local_datcursoheatmap_view_preset_url(
    int $courseid, array $allparams, string $prefix, string $tabname, string $from, string $to
): string {
    $params = ['courseid' => $courseid];
    foreach ($allparams as $name => $value) {
        $params[$name] = $value;
    }
    $params[$prefix . 'from'] = $from;
    $params[$prefix . 'to'] = $to;
    return (new moodle_url('/local/datcursoheatmap/view.php', $params))->out(false) . '#dchm-tab=' . $tabname;
}

/**
 * Build one tab's own "Periodo" card context (UX round 7 rescope, binding user feedback: "if I
 * choose the last 7 days I expect to see those 7 days up to today, but it shows the same grid with
 * other colours ... dates are for showing the heatmap between given dates"): the period is now an
 * always-visible, always-editable date range (never a hidden "custom" reveal gated behind a preset
 * chip), plus a handful of small preset LINKS ("Últimos 7 días · Últimos 30 días · Todo el curso")
 * that just fill both date inputs and submit -- there is no separate "which preset is active" radio
 * state to track any more, since the two date inputs ARE the period, always.
 *
 * @param string $prefix Tab GET-param prefix (map|cal|cmp|fnd).
 * @param string $tabname Tab's own `data-tab` name (map|calendar|compare|findings).
 * @param array $presets {@see report::period_presets()} result, shared/precomputed once.
 * @param array $labels Localized labels for '7'/'30'/'all', precomputed once.
 * @param array $dates Tab's own resolved {@see report::date_filters()} result.
 * @param array $allparams Every tab's own currently-resolved param name => value.
 * @param int $courseid Course id.
 * @return array{periodpresets: array, rangelabel: string, allcapped: bool, rangeclamped: bool,
 *               clampednotice: string}
 */
function local_datcursoheatmap_view_period_context(
    string $prefix, string $tabname, array $presets, array $labels, array $dates, array $allparams, int $courseid
): array {
    $periodpresets = [];
    $presetkeys = ['7', '30', 'all'];
    foreach ($presetkeys as $index => $key) {
        $range = $presets[$key];
        $periodpresets[] = [
            'value' => $key,
            'label' => $labels[$key],
            'from' => $range['from'],
            'to' => $range['to'],
            'capped' => !empty($range['capped']),
            'href' => local_datcursoheatmap_view_preset_url(
                $courseid, $allparams, $prefix, $tabname, $range['from'], $range['to']
            ),
            // Mustache has no "is this the last item" built-in: precomputed here so the template
            // can skip the " · " separator after the final link (templates/tabfilters.mustache).
            'last' => $index === count($presetkeys) - 1,
        ];
    }
    // Exact-dates summary (binding: "the Mostrando card must state the exact dates"), e.g.
    // "Del 21 sep al 27 sep" -- day + localized abbreviated month, never a preset's own name (a
    // teacher may have arrived at these exact dates via a preset OR a hand-typed custom range;
    // either way, this reads the same).
    $shortformat = '%d %b';
    $rangelabel = get_string('period:daterangelabel', 'local_datcursoheatmap', (object) [
        'from' => userdate($dates['start'], $shortformat),
        'to' => userdate($dates['end'] - DAYSECS, $shortformat),
    ]);
    // Default "since the course started" range: say so explicitly, including the cap.
    if (!empty($dates['coursedefault'])) {
        $default = $dates['coursedefault'];
        $days = (int) round(($dates['end'] - $dates['start']) / DAYSECS);
        $a = (object) [
            'start' => $default['coursestart'] ? userdate($default['coursestart'], '%d %b %Y') : '',
            'from' => userdate($dates['start'], $shortformat),
            'days' => $days,
            'max' => $dates['maxdays'] ?? $days,
        ];
        if (!$default['capped']) {
            $rangelabel = get_string('period:sincecoursestart', 'local_datcursoheatmap', $a);
        } else if ($default['coursestart']) {
            $rangelabel = get_string('period:sincecoursestartcapped', 'local_datcursoheatmap', $a);
        } else {
            $rangelabel = get_string('period:lastmaxdays', 'local_datcursoheatmap', $a);
        }
    }
    // UI round 8 (binding decision, "never throw"): a request past this tab's own max span was
    // clamped (never rejected) by {@see report::date_filters()} -- surfaced here as a visible
    // notice in the "Mostrando" card, naming the actual span shown, rather than silently serving a
    // shorter range than the teacher asked for.
    $rangeclamped = !empty($dates['clamped']);
    $clampednotice = $rangeclamped
        ? get_string('period:rangeclamped', 'local_datcursoheatmap', $dates['maxdays'] ?? 0)
        : '';

    return [
        'periodpresets' => $periodpresets,
        'rangelabel' => $rangelabel,
        'allcapped' => !empty($presets['all']['capped']),
        'rangeclamped' => $rangeclamped,
        'clampednotice' => $clampednotice,
    ];
}

/**
 * Client-side `min`/`max` attributes for one tab's own Desde/Hasta date inputs (UI round 8: "client-
 * side date inputs also get min/max attributes"): `to` cannot be in the future, and `from` cannot
 * be earlier than $maxdays-1 days before the CURRENTLY resolved `to` value nor later than it -- a
 * light client-side nudge alongside the authoritative SERVER-side clamp in
 * {@see report::date_filters()} (which still applies regardless of whether the browser enforces
 * these attributes, e.g. an old bookmarked link or a non-conforming browser).
 *
 * @param string $tovalue Tab's own currently resolved "to" date (ISO).
 * @param int $maxdays Tab's own max span (inclusive days).
 * @return array{tomax: string, frommin: string, frommax: string}
 */
function local_datcursoheatmap_view_range_bounds(string $tovalue, int $maxdays): array {
    $timezone = \core_date::get_user_timezone_object();
    $today = (new \DateTimeImmutable('today', $timezone))->format('Y-m-d');
    $todate = \DateTimeImmutable::createFromFormat('!Y-m-d', $tovalue, $timezone) ?: new \DateTimeImmutable('today', $timezone);
    return [
        'tomax' => $today,
        'frommin' => $todate->modify('-' . ($maxdays - 1) . ' days')->format('Y-m-d'),
        'frommax' => $tovalue,
    ];
}

/**
 * Build one tab's "Estudiantes" cohort option list (all/high/risk), each option's own unique id
 * built from the tab's GET-param prefix.
 *
 * @param string $prefix Tab GET-param prefix.
 * @param string $selected Currently selected cohort for this tab.
 * @param bool $available Whether the high/risk cohorts are computable at all for this tab's group.
 * @return array Option list ready for templates/tabfilters.mustache's `cohortoptions`.
 */
function local_datcursoheatmap_view_cohort_options(string $prefix, string $selected, bool $available): array {
    $options = [];
    foreach (['all', 'high', 'risk'] as $value) {
        $options[] = [
            'value' => $value,
            'label' => get_string('cohort:' . $value, 'local_datcursoheatmap'),
            'selected' => $selected === $value,
            'disabled' => $value !== 'all' && !$available,
            'inputid' => 'dchm-' . $prefix . '-cohort-' . $value,
        ];
    }
    return $options;
}

/**
 * Build one tab's "Grupo" option list from its own resolved {@see report::group_filter()} result.
 *
 * @param array $groupfilter {@see report::group_filter()} result for this tab's own group id.
 * @param \context_course $context Course context, for formatting group names.
 * @return array{options: array, hasgroups: bool, nogroups: bool, selectedname: ?string}
 */
function local_datcursoheatmap_view_group_options(array $groupfilter, \context_course $context): array {
    $options = [];
    if (!$groupfilter['restricted']) {
        $options[] = ['value' => 0, 'label' => get_string('allparticipants'), 'selected' => !$groupfilter['groupid']];
    }
    $selectedname = null;
    foreach ($groupfilter['groups'] as $group) {
        $name = format_string($group->name, true, ['context' => $context]);
        $options[] = [
            'value' => (int) $group->id,
            'label' => $name,
            'selected' => $groupfilter['groupid'] == $group->id,
        ];
        if ($groupfilter['groupid'] == $group->id) {
            $selectedname = $name;
        }
    }
    return [
        'options' => $options,
        'hasgroups' => (bool) count($groupfilter['groups']),
        'nogroups' => $groupfilter['empty'],
        'selectedname' => $selectedname,
    ];
}

/**
 * Build the compare tab's own "Comparar con" preset chip list (round-5 UX rescope): "Período
 * anterior" ({@see report::default_compare_range()}, the same default the page already falls back
 * to when nothing was submitted) and "Personalizado". The "same period last month" preset the
 * coordinator's brief allowed as optional-if-simple was skipped -- month lengths vary (28-31 days),
 * so "the same calendar days last month" is not a trivial date-math shift of the current range the
 * way the previous-equal-length period already computed by {@see report::default_compare_range()}
 * is, and getting that subtly wrong (e.g. Jan 31 - 1 month) is worse than not offering it.
 *
 * @param string $prefix Tab GET-param prefix (only ever "cmp" today, kept generic like every other
 *                       helper in this file).
 * @param array $cmpdates This tab's own CURRENT period {@see report::date_filters()} result.
 * @param string $comparefrom Currently resolved "compare with" from date (submitted or defaulted).
 * @param string $compareto Currently resolved "compare with" to date.
 * @return array{presets: array, iscustomactive: bool}
 */
function local_datcursoheatmap_view_comparerange_context(string $prefix, array $cmpdates, string $comparefrom, string $compareto): array {
    $previous = report::default_compare_range($cmpdates['from'], $cmpdates['to']);
    $ispreviousactive = $comparefrom === $previous['from'] && $compareto === $previous['to'];
    $presets = [
        [
            'value' => 'previous',
            'label' => get_string('compare:option:previous', 'local_datcursoheatmap'),
            'from' => $previous['from'],
            'to' => $previous['to'],
            'active' => $ispreviousactive,
            'inputid' => 'dchm-' . $prefix . '-compare-previous',
        ],
        [
            'value' => 'custom',
            'label' => get_string('period:custom', 'local_datcursoheatmap'),
            'from' => '',
            'to' => '',
            'active' => !$ispreviousactive,
            'inputid' => 'dchm-' . $prefix . '-compare-custom',
        ],
    ];
    return ['presets' => $presets, 'iscustomactive' => !$ispreviousactive];
}

/**
 * Every OTHER tab's own currently-resolved params, as hidden `<input>` fields for one tab's own
 * filters form (round-4 UX rescope: "cada formulario conserva los parámetros de las OTRAS
 * pestañas"), so submitting one tab's filters never resets any other tab's own state.
 *
 * @param array $allparams Every tab's own currently-resolved param name => value.
 * @param array $tabownkeys Prefix => list of param names that prefix itself owns.
 * @param string $prefix This tab's own GET-param prefix (excluded from the result).
 * @return array List of {name, value} ready for templates/tabfilters.mustache's `hiddenfields`.
 */
function local_datcursoheatmap_view_hidden_fields(array $allparams, array $tabownkeys, string $prefix): array {
    $hidden = [];
    foreach ($allparams as $name => $value) {
        if (in_array($name, $tabownkeys[$prefix], true)) {
            continue;
        }
        $hidden[] = ['name' => $name, 'value' => $value];
    }
    return $hidden;
}

/**
 * Build one tab's own "Restablecer" URL: every OTHER tab's own currently-resolved params, plus
 * this tab's own hash, so resetting one tab's filters never touches any other tab and always
 * reopens on the SAME tab (round-4 UX rescope: "restablece solo esa pestaña").
 *
 * @param int $courseid Course id.
 * @param array $allparams Every tab's own currently-resolved param name => value.
 * @param array $tabownkeys Prefix => list of param names that prefix itself owns.
 * @param string $prefix This tab's own GET-param prefix (excluded, so it resets to its default).
 * @param string $tabname This tab's own `data-tab` name (map|calendar|compare|findings).
 * @return string Absolute reset URL, with `#dchm-tab=<tabname>` already appended.
 */
function local_datcursoheatmap_view_reset_url(int $courseid, array $allparams, array $tabownkeys, string $prefix, string $tabname): string {
    $params = ['courseid' => $courseid];
    foreach ($allparams as $name => $value) {
        if (in_array($name, $tabownkeys[$prefix], true)) {
            continue;
        }
        $params[$name] = $value;
    }
    return (new moodle_url('/local/datcursoheatmap/view.php', $params))->out(false) . '#dchm-tab=' . $tabname;
}

/**
 * Assemble one tab's complete `templates/tabfilters.mustache` context.
 *
 * @param string $prefix Tab GET-param prefix (map|cal|cmp|fnd).
 * @param string $tabname Tab's own `data-tab` name (map|calendar|compare|findings).
 * @param string $formurl view.php's own URL (shared by every tab's form).
 * @param int $courseid Course id.
 * @param array $hiddenfields {@see local_datcursoheatmap_view_hidden_fields()} result.
 * @param array $periodctx {@see local_datcursoheatmap_view_period_context()} result.
 * @param string $fromval Tab's own resolved "from" date (custom-range input default).
 * @param string $toval Tab's own resolved "to" date (custom-range input default).
 * @param string $reseturl {@see local_datcursoheatmap_view_reset_url()} result.
 * @param string $summaryjoined Already period/cohort/group-joined "Mostrando: ..." text (without
 *                              the "Mostrando: " prefix itself, added by the `filterssummary`
 *                              language string).
 * @param ?array $cohortctx {options, available, needsupdate}, or null when this tab has no cohort
 *                          control at all (the calendar tab, spec P2/Cohort filter does not apply).
 * @param ?array $groupctx {@see local_datcursoheatmap_view_group_options()} result, or null.
 * @param bool $hasmetric Whether this tab carries the metric selector (map only) -- its own
 *                        `metricoptions`/`currentmetric` are NOT built here: they depend on
 *                        {@see \local_datcursoheatmap\output\report_page}'s own frustration-aware
 *                        metric list (only known once the map's own matrix has been computed), so
 *                        this relies on the plain Mustache parent-context fallback to the SAME
 *                        root-level `metricoptions`/`currentmetric` report_page.php already builds
 *                        for the map tab specifically -- safe here because map's own tabfilters is
 *                        the only place either key is ever read.
 * @param ?array $comparectx {from, to, error, presets, iscustomactive, summary} (the last three
 *                           from {@see local_datcursoheatmap_view_comparerange_context()} plus the
 *                           "Comparando X con Y" sentence, round-5 UX rescope), or null when this
 *                           tab has no second, "compare with" range at all (every tab except
 *                           compare).
 * @param bool $calnote Whether to show the "cohort does not apply" privacy note (calendar only).
 * @param array $rangebounds {@see local_datcursoheatmap_view_range_bounds()} result for this tab.
 * @return array Context ready for templates/tabfilters.mustache.
 */
function local_datcursoheatmap_view_tabfilters(
    string $prefix,
    string $tabname,
    string $formurl,
    int $courseid,
    array $hiddenfields,
    array $periodctx,
    string $fromval,
    string $toval,
    string $reseturl,
    string $summaryjoined,
    ?array $cohortctx,
    ?array $groupctx,
    bool $hasmetric,
    ?array $comparectx,
    bool $calnote,
    array $rangebounds = []
): array {
    $context = [
        'prefix' => $prefix,
        'tabname' => $tabname,
        'formid' => 'dchm-' . $prefix . '-filters-form',
        'formurl' => $formurl,
        'courseid' => $courseid,
        'hiddenfields' => $hiddenfields,
        'periodpresets' => $periodctx['periodpresets'],
        'allcapped' => $periodctx['allcapped'],
        'rangelabel' => $periodctx['rangelabel'],
        'rangeclamped' => $periodctx['rangeclamped'] ?? false,
        'clampednotice' => $periodctx['clampednotice'] ?? '',
        'fromval' => $fromval,
        'toval' => $toval,
        'frommin' => $rangebounds['frommin'] ?? '',
        'frommax' => $rangebounds['frommax'] ?? '',
        'tomax' => $rangebounds['tomax'] ?? '',
        'periodname' => $prefix . 'periodpick',
        'summarytext' => get_string('filterssummary', 'local_datcursoheatmap', $summaryjoined),
        'reseturl' => $reseturl,
        'hascohort' => $cohortctx !== null,
        'hasgroups' => false,
        'groups' => [],
        'nogroups' => false,
        'hasmetric' => $hasmetric,
        'hascomparerange' => $comparectx !== null,
        'hascalnote' => $calnote,
    ];
    if ($cohortctx !== null) {
        $context['cohortoptions'] = $cohortctx['options'];
        $context['cohortname'] = $prefix . 'cohort';
        $context['cohortunavailable'] = !$cohortctx['available'];
        $context['cohortneedsupdate'] = $cohortctx['needsupdate'];
    }
    if ($groupctx !== null) {
        $context['hasgroups'] = $groupctx['hasgroups'];
        $context['groups'] = $groupctx['options'];
        $context['nogroups'] = $groupctx['nogroups'];
    }
    if ($comparectx !== null) {
        $context['comparefrom'] = $comparectx['from'];
        $context['compareto'] = $comparectx['to'];
        $context['compareerror'] = $comparectx['error'];
        $context['comparepresets'] = $comparectx['presets'] ?? [];
        $context['iscomparecustomactive'] = $comparectx['iscustomactive'] ?? false;
        $context['comparesummarytext'] = $comparectx['summary'] ?? '';
        $comparebounds = local_datcursoheatmap_view_range_bounds($comparectx['to'], report::MAX_COMPARE_RANGE_DAYS);
        $context['comparefrommin'] = $comparebounds['frommin'];
        $context['comparefrommax'] = $comparebounds['frommax'];
        $context['comparetomax'] = $comparebounds['tomax'];
    }
    return $context;
}

/**
 * Fold one {@see snapshot_pending} into a tab's own "Calculando…" context (report-snapshots
 * change): templates/snapshot_pending.mustache reads groupid/since/keys, and amd/src/report.js
 * initPending() polls ajax/snapshot_status.php with exactly those values. A tab can hit more than
 * one pending view (e.g. the calendar grid AND its daily trend), so keys are merged, never replaced.
 *
 * @param ?array $pending The tab's pending context so far, or null.
 * @param snapshot_pending $exception The pending exception just caught.
 * @param int $since Page-render timestamp taken BEFORE any fetch (a build "ready" for this poll
 *                   must have been persisted at or after it).
 * @param int $groupid The tab's own resolved group id.
 * @return array{groupid: int, since: int, keys: string}
 */
function local_datcursoheatmap_view_pending(?array $pending, snapshot_pending $exception, int $since, int $groupid): array {
    $keys = $pending ? explode(',', $pending['keys']) : [];
    $keys = array_values(array_unique(array_merge($keys, $exception->keys)));
    return ['groupid' => $groupid, 'since' => $since, 'keys' => implode(',', $keys)];
}

/**
 * Cohort selector metadata for one tab ({@see cohorts::meta()}: counts/flags only, never userids,
 * so it is safe to persist as a snapshot). If that view is itself still being built, the selector
 * falls back to the direct (non-persisted, grade-table-only) {@see cohorts::compute()} rather than
 * blocking the whole tab on it.
 *
 * @param int $courseid Course id.
 * @param int $groupid Tab's own resolved group id.
 * @return array{available: bool, needsupdate: bool}
 */
function local_datcursoheatmap_view_cohort_meta(int $courseid, int $groupid): array {
    try {
        return cohorts::meta($courseid, $groupid);
    } catch (snapshot_pending $exception) {
        return cohorts::compute($courseid, $groupid);
    }
}

$courseid = required_param('courseid', PARAM_INT);
$course = get_course($courseid);
require_login($course);
$context = context_course::instance($courseid);
require_capability('local/datcursoheatmap:viewreport', $context);

if (!availability::is_enabled($courseid, (int) $course->category)) {
    $PAGE->set_url(new moodle_url('/local/datcursoheatmap/view.php', ['courseid' => $courseid]));
    $PAGE->set_context($context);
    $PAGE->set_pagelayout('report');
    $PAGE->set_title(get_string('pluginname', 'local_datcursoheatmap'));
    $PAGE->set_heading($course->fullname);
    echo $OUTPUT->header();
    echo $OUTPUT->render(new unavailable_notice(has_capability('moodle/site:config', context_system::instance())));
    echo $OUTPUT->footer();
    exit;
}

// Report snapshots: record the view (throttled to one write per course per hour inside
// course_revision) so the cron builder only ever prebuilds courses teachers actually open, and
// take the "since" timestamp every tab's own "Calculando…" poll is measured against BEFORE any
// fetch runs. Both are no-ops/unused while the snapshot layer is unavailable (setting off, or its
// tables not installed yet), which keeps this page exactly as it was before.
$snapshotsavailable = snapshot::available();
if ($snapshotsavailable) {
    course_revision::touch_viewed($courseid);
}
$pendingsince = time();
$cmppending = null;
$fndpending = null;
$calpending = null;

// Legacy, unprefixed params: still read and become the DEFAULT for every tab at once, so an old
// bookmarked link (from before the round-4 UX rescope) keeps opening on the same view it always
// did.
$legacyfrom = optional_param('from', '', PARAM_RAW_TRIMMED);
$legacyto = optional_param('to', '', PARAM_RAW_TRIMMED);
$legacygroupid = optional_param('groupid', 0, PARAM_INT);
$legacycohort = optional_param('cohort', 'all', PARAM_ALPHA);
if (!in_array($legacycohort, ['all', 'high', 'risk'], true)) {
    $legacycohort = 'all';
}

$mapfromparam = optional_param('mapfrom', $legacyfrom, PARAM_RAW_TRIMMED);
$maptoparam = optional_param('mapto', $legacyto, PARAM_RAW_TRIMMED);
$mapgroupidparam = optional_param('mapgroupid', $legacygroupid, PARAM_INT);
$mapcohort = optional_param('mapcohort', $legacycohort, PARAM_ALPHA);
if (!in_array($mapcohort, ['all', 'high', 'risk'], true)) {
    $mapcohort = 'all';
}
$metric = optional_param('metric', 'alcance', PARAM_ALPHA);

$calfromparam = optional_param('calfrom', $legacyfrom, PARAM_RAW_TRIMMED);
$caltoparam = optional_param('calto', $legacyto, PARAM_RAW_TRIMMED);
$calgroupidparam = optional_param('calgroupid', $legacygroupid, PARAM_INT);

$cmpfromparam = optional_param('cmpfrom', $legacyfrom, PARAM_RAW_TRIMMED);
$cmptoparam = optional_param('cmpto', $legacyto, PARAM_RAW_TRIMMED);
$cmpgroupidparam = optional_param('cmpgroupid', $legacygroupid, PARAM_INT);
$cmpcohort = optional_param('cmpcohort', $legacycohort, PARAM_ALPHA);
if (!in_array($cmpcohort, ['all', 'high', 'risk'], true)) {
    $cmpcohort = 'all';
}

$fndfromparam = optional_param('fndfrom', $legacyfrom, PARAM_RAW_TRIMMED);
$fndtoparam = optional_param('fndto', $legacyto, PARAM_RAW_TRIMMED);
$fndgroupidparam = optional_param('fndgroupid', $legacygroupid, PARAM_INT);
$fndcohort = optional_param('fndcohort', $legacycohort, PARAM_ALPHA);
if (!in_array($fndcohort, ['all', 'high', 'risk'], true)) {
    $fndcohort = 'all';
}

// Resolve each tab's own dates/group independently (never fatally: see the two helpers' own
// docblocks above). $dates/$groups (unprefixed) are kept as the MAP tab's own resolved values,
// since the map/detail-panel/AI-analysis machinery below is all inherited unchanged from before
// this rescope and was always "the" report's primary filter set.
// Map and findings default to "since the course started" (max MAX_STANDARD_RANGE_DAYS days) when
// the teacher has not picked dates; the Mostrando card says so explicitly.
$coursedefault = local_datcursoheatmap_view_course_default($course, report::MAX_STANDARD_RANGE_DAYS);
$mapdefaulted = $mapfromparam === '' && $maptoparam === '';
$mapdatesresolved = local_datcursoheatmap_view_dates(
    $mapdefaulted ? $coursedefault['from'] : $mapfromparam,
    $mapdefaulted ? $coursedefault['to'] : $maptoparam,
    report::MAX_STANDARD_RANGE_DAYS
);
$dates = $mapdatesresolved['dates'];
if ($mapdefaulted) {
    $dates['coursedefault'] = $coursedefault;
}
$mapgroupresolved = local_datcursoheatmap_view_group($course, $mapgroupidparam);
$groups = $mapgroupresolved['group'];

$caldatesresolved = local_datcursoheatmap_view_dates($calfromparam, $caltoparam, report::MAX_CALENDAR_RANGE_DAYS);
$caldates = $caldatesresolved['dates'];
$calgroupresolved = local_datcursoheatmap_view_group($course, $calgroupidparam);
$calgroups = $calgroupresolved['group'];

$cmpdatesresolved = local_datcursoheatmap_view_dates($cmpfromparam, $cmptoparam, report::MAX_COMPARE_RANGE_DAYS);
$cmpdates = $cmpdatesresolved['dates'];
$cmpgroupresolved = local_datcursoheatmap_view_group($course, $cmpgroupidparam);
$cmpgroups = $cmpgroupresolved['group'];

$fnddefaulted = $fndfromparam === '' && $fndtoparam === '';
$finddatesresolved = local_datcursoheatmap_view_dates(
    $fnddefaulted ? $coursedefault['from'] : $fndfromparam,
    $fnddefaulted ? $coursedefault['to'] : $fndtoparam,
    report::MAX_STANDARD_RANGE_DAYS
);
$finddates = $finddatesresolved['dates'];
if ($fnddefaulted) {
    $finddates['coursedefault'] = $coursedefault;
}
$fndgroupresolved = local_datcursoheatmap_view_group($course, $fndgroupidparam);
$fndgroups = $fndgroupresolved['group'];

// Before/after comparison (spec P2, DD9): opt-in via a second date range, now relative to the
// COMPARE tab's own current period ($cmpdates), not the map tab's. Invalid or overlapping ranges
// are surfaced as a plain error message, never as a query (spec P2/Before-After Comparison --
// Invalid or Overlapping Ranges): report::compare() validates before touching the aggregate
// tables, so a bad pair of dates never reaches SQL.
$comparefrom = optional_param('comparefrom', '', PARAM_RAW_TRIMMED);
$compareto = optional_param('compareto', '', PARAM_RAW_TRIMMED);
// Item 2 (polish round 2): a teacher who has never touched the compare inputs gets the previous
// period of equal length pre-filled and rendered immediately, never just the "choose two ranges"
// validation error. That error is now reserved for a range the teacher actually SUBMITTED
// ($comparesubmitted) that is invalid or overlapping -- the default itself is built by
// report::default_compare_range() to always be valid and non-overlapping by construction, so it
// is never blamed on the user and never surfaces $compareerror.
$comparesubmitted = $comparefrom !== '' || $compareto !== '';
$comparedates = null;
$compareerror = '';
if ($comparesubmitted) {
    try {
        $comparedates = report::date_filters($comparefrom, $compareto, report::MAX_COMPARE_RANGE_DAYS);
        $compareto = $comparedates['to'];
        $comparefrom = $comparedates['from'];
    } catch (moodle_exception $exception) {
        $compareerror = get_string('invalidcomparerange', 'local_datcursoheatmap');
    }
} else {
    $comparedates = report::default_compare_range($cmpdates['from'], $cmpdates['to'], report::MAX_COMPARE_RANGE_DAYS);
    $comparefrom = $comparedates['from'];
    $compareto = $comparedates['to'];
}

$comparedata = null;
$trendfindings = [];
if ($comparedates !== null && $compareerror === '') {
    try {
        $comparedata = report::compare(
            $course,
            ['start' => $cmpdates['start'], 'end' => $cmpdates['end']],
            ['start' => $comparedates['start'], 'end' => $comparedates['end']],
            $cmpgroups['groupid'],
            $cmpcohort
        );
        // Trend (before/after) findings are displayed inside the Findings tab (findings.mustache's
        // own `hastrendfindings` block), but they inherently need TWO ranges -- only the Compare
        // tab's own filters define a second range at all, so this is driven by cmp's own
        // period/group/cohort, not the Findings tab's own ($fnd*) filters.
        $trendfindings = findings::trend(
            $course,
            ['start' => $cmpdates['start'], 'end' => $cmpdates['end']],
            ['start' => $comparedates['start'], 'end' => $comparedates['end']],
            $cmpgroups['groupid'],
            $cmpcohort
        );
    } catch (snapshot_pending $exception) {
        // Report snapshots: one of the two ranges is still being built -- the tab shows
        // "Calculando…" and polls, never the invalid-range error (the range itself is fine).
        // Caught BEFORE moodle_exception, which snapshot_pending extends.
        $cmppending = local_datcursoheatmap_view_pending($cmppending, $exception, $pendingsince, $cmpgroups['groupid']);
        $comparedata = null;
        $trendfindings = [];
    } catch (moodle_exception $exception) {
        // A user-submitted range failing here (valid individually but overlapping the main range)
        // is exactly spec item 2's "submitted an invalid/overlapping range" case. The DEFAULT range
        // is constructed to never overlap and never fail this call; if it somehow did, degrading to
        // "no comparison" is safer than surfacing an error the teacher never asked for.
        if ($comparesubmitted) {
            $compareerror = get_string('invalidcomparerange', 'local_datcursoheatmap');
        }
        $comparedata = null;
        $trendfindings = [];
    }
}

// Canonical page URL: every tab's own resolved params, so a plain reload/permalink reproduces the
// exact same 4-tabs-worth-of-filters state (round-4 UX rescope).
$url = new moodle_url('/local/datcursoheatmap/view.php', [
    'courseid' => $courseid,
    'mapfrom' => $dates['from'],
    'mapto' => $dates['to'],
    'mapgroupid' => $groups['groupid'],
    'mapcohort' => $mapcohort,
    'metric' => $metric,
    'calfrom' => $caldates['from'],
    'calto' => $caldates['to'],
    'calgroupid' => $calgroups['groupid'],
    'cmpfrom' => $cmpdates['from'],
    'cmpto' => $cmpdates['to'],
    'cmpgroupid' => $cmpgroups['groupid'],
    'cmpcohort' => $cmpcohort,
    'comparefrom' => $comparefrom,
    'compareto' => $compareto,
    'fndfrom' => $finddates['from'],
    'fndto' => $finddates['to'],
    'fndgroupid' => $fndgroups['groupid'],
    'fndcohort' => $fndcohort,
]);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_course($course);
$PAGE->set_pagelayout('report');
$PAGE->set_title(get_string('reporttitle', 'local_datcursoheatmap'));
$PAGE->set_heading(format_string($course->fullname));

$schemaready = $DB->get_manager()->table_exists('local_datcursoheatmap_state');

// Deterministic findings (spec P2, DD15/findings.php): computed for every page view, whether or
// not the teacher ever requests AI narration (spec P2/Panel Functions Without AI), using the
// FINDINGS tab's own period/group. Nothing here depends on the schema fallback path -- before the
// B1 lock window lands, findings::compute()'s own table_exists()/matrix() guards simply yield no
// findings, same as an empty period would.
$findings = [];
if ($schemaready) {
    try {
        $findings = findings::compute($course, $finddates['start'], $finddates['end'], $fndgroups['groupid']);
    } catch (snapshot_pending $exception) {
        $fndpending = local_datcursoheatmap_view_pending($fndpending, $exception, $pendingsince, $fndgroups['groupid']);
    }
}
if ($fndcohort !== 'all') {
    // Round-4 UX rescope: findings::compute() has no cohort parameter of its own (that class is
    // intentionally out of scope for this change) -- "Estudiantes" here narrows the SAME already-
    // computed finding set to the ones relevant to that cohort (a finding's own `cohort` field,
    // when set, {@see \local_datcursoheatmap\local\findings::build()}) rather than recomputing
    // anything. A cohort-agnostic finding (`cohort` null) always stays visible regardless.
    $findings = array_values(array_filter($findings, function (array $finding) use ($fndcohort): bool {
        return $finding['cohort'] === null || $finding['cohort'] === $fndcohort;
    }));
}
$calendardata = null;
try {
    $calendardata = calendar::build($course, $caldates['start'], $caldates['end'], $calgroups['groupid']);
} catch (snapshot_pending $exception) {
    $calpending = local_datcursoheatmap_view_pending($calpending, $exception, $pendingsince, $calgroups['groupid']);
}
// UI round 8: distinct-active-student daily trend chart, same range/group as the grid above.
$calendartrend = null;
if ($schemaready && $calendardata !== null) {
    try {
        $calendartrend = calendar::daily_trend($course, $caldates['start'], $caldates['end'], $calgroups['groupid']);
    } catch (snapshot_pending $exception) {
        $calpending = local_datcursoheatmap_view_pending($calpending, $exception, $pendingsince, $calgroups['groupid']);
    }
}

$analysis = '';
$analysissubmitted = optional_param('analysis', false, PARAM_BOOL);
if ($analysissubmitted) {
    if (!data_submitted()) {
        throw new moodle_exception('invalidrequest', 'local_datcursoheatmap');
    }
    require_sesskey();
    $legacydata = report::get_data($course, $dates['start'], $dates['end'], $groups['groupid']);
    $provider = new datacurso_provider();
    $analysis = $provider->get_course_analysis($courseid, $legacydata, $findings);
    if ($analysis === null || $analysis === '') {
        $analysis = get_string('ainotconfigured', 'local_datcursoheatmap');
    }
}

// Shared building blocks for every tab's own tabfilters context. UI round 8 (binding decision):
// each tab enforces its OWN max span, so "Todo el curso" is capped differently per tab -- presets
// are no longer shared across all four (report::period_presets()'s own docblock).
$formurl = (new moodle_url('/local/datcursoheatmap/view.php'))->out(false);
$mappresets = report::period_presets($course, report::MAX_STANDARD_RANGE_DAYS);
$calpresets = report::period_presets($course, report::MAX_CALENDAR_RANGE_DAYS);
$cmppresets = report::period_presets($course, report::MAX_COMPARE_RANGE_DAYS);
$fndpresets = report::period_presets($course, report::MAX_STANDARD_RANGE_DAYS);
// UI round 8: the "Todo el curso" chip's own label now names its tab's max span (binding decision:
// "'Todo el curso' preset becomes 'Desde el inicio del curso (máx. N días)'"), so it is built once
// per tab's own maxdays rather than shared.
$periodlabelsfor = fn(int $maxdays): array => [
    '7' => get_string('period:7', 'local_datcursoheatmap'),
    '30' => get_string('period:30', 'local_datcursoheatmap'),
    '90' => get_string('period:90', 'local_datcursoheatmap'),
    'all' => get_string('period:all', 'local_datcursoheatmap', $maxdays),
];
$mapperiodlabels = $periodlabelsfor(report::MAX_STANDARD_RANGE_DAYS);
$calperiodlabels = $periodlabelsfor(report::MAX_CALENDAR_RANGE_DAYS);
$cmpperiodlabels = $periodlabelsfor(report::MAX_COMPARE_RANGE_DAYS);
$fndperiodlabels = $periodlabelsfor(report::MAX_STANDARD_RANGE_DAYS);
$cohortlabels = [
    'all' => get_string('cohort:all', 'local_datcursoheatmap'),
    'high' => get_string('cohort:high', 'local_datcursoheatmap'),
    'risk' => get_string('cohort:risk', 'local_datcursoheatmap'),
];

$allparams = [
    'mapfrom' => $dates['from'], 'mapto' => $dates['to'], 'mapgroupid' => $groups['groupid'], 'mapcohort' => $mapcohort,
    'metric' => $metric,
    'calfrom' => $caldates['from'], 'calto' => $caldates['to'], 'calgroupid' => $calgroups['groupid'],
    'cmpfrom' => $cmpdates['from'], 'cmpto' => $cmpdates['to'], 'cmpgroupid' => $cmpgroups['groupid'], 'cmpcohort' => $cmpcohort,
    'comparefrom' => $comparefrom, 'compareto' => $compareto,
    'fndfrom' => $finddates['from'], 'fndto' => $finddates['to'], 'fndgroupid' => $fndgroups['groupid'], 'fndcohort' => $fndcohort,
];
$tabownkeys = [
    'map' => ['mapfrom', 'mapto', 'mapgroupid', 'mapcohort', 'metric'],
    'cal' => ['calfrom', 'calto', 'calgroupid'],
    'cmp' => ['cmpfrom', 'cmpto', 'cmpgroupid', 'cmpcohort', 'comparefrom', 'compareto'],
    'fnd' => ['fndfrom', 'fndto', 'fndgroupid', 'fndcohort'],
];

// Map tab's own filters row (period/cohort/group + the metric selector).
$mapperiodctx = local_datcursoheatmap_view_period_context('map', 'map', $mappresets, $mapperiodlabels, $dates, $allparams, $courseid);
$mapcohortsdata = local_datcursoheatmap_view_cohort_meta($course->id, $groups['groupid']);
$mapcohortoptions = local_datcursoheatmap_view_cohort_options('map', $mapcohort, $mapcohortsdata['available']);
$mapgroupctx = local_datcursoheatmap_view_group_options($groups, $context);
$mapsummary = implode(' · ', array_values(array_filter([
    $mapperiodctx['rangelabel'],
    $cohortlabels[$mapcohort],
    ($mapgroupctx['hasgroups'] && $groups['groupid'] && $mapgroupctx['selectedname'] !== null) ? $mapgroupctx['selectedname'] : null,
], fn($value) => $value !== null && $value !== '')));
$mapfilters = local_datcursoheatmap_view_tabfilters(
    'map', 'map', $formurl, $courseid,
    local_datcursoheatmap_view_hidden_fields($allparams, $tabownkeys, 'map'),
    $mapperiodctx, $dates['from'], $dates['to'],
    local_datcursoheatmap_view_reset_url($courseid, $allparams, $tabownkeys, 'map', 'map'),
    $mapsummary,
    ['options' => $mapcohortoptions, 'available' => $mapcohortsdata['available'], 'needsupdate' => $mapcohortsdata['needsupdate']],
    ['hasgroups' => $mapgroupctx['hasgroups'], 'options' => $mapgroupctx['options'], 'nogroups' => $mapgroupctx['nogroups']],
    true, null, false,
    local_datcursoheatmap_view_range_bounds($dates['to'], report::MAX_STANDARD_RANGE_DAYS)
);

// Calendar tab's own filters row (period/group only -- no cohort control, spec P2/Cohort filter
// does not apply).
$calperiodctx = local_datcursoheatmap_view_period_context('cal', 'calendar', $calpresets, $calperiodlabels, $caldates, $allparams, $courseid);
$calgroupctx = local_datcursoheatmap_view_group_options($calgroups, $context);
$calsummary = implode(' · ', array_values(array_filter([
    $calperiodctx['rangelabel'],
    ($calgroupctx['hasgroups'] && $calgroups['groupid'] && $calgroupctx['selectedname'] !== null) ? $calgroupctx['selectedname'] : null,
], fn($value) => $value !== null && $value !== '')));
$calfilters = local_datcursoheatmap_view_tabfilters(
    'cal', 'calendar', $formurl, $courseid,
    local_datcursoheatmap_view_hidden_fields($allparams, $tabownkeys, 'cal'),
    $calperiodctx, $caldates['from'], $caldates['to'],
    local_datcursoheatmap_view_reset_url($courseid, $allparams, $tabownkeys, 'cal', 'calendar'),
    $calsummary,
    null,
    ['hasgroups' => $calgroupctx['hasgroups'], 'options' => $calgroupctx['options'], 'nogroups' => $calgroupctx['nogroups']],
    false, null, true,
    local_datcursoheatmap_view_range_bounds($caldates['to'], report::MAX_CALENDAR_RANGE_DAYS)
);

// Compare tab's own filters row (current period + cohort + group, plus the second "compare with"
// range).
$cmpperiodctx = local_datcursoheatmap_view_period_context('cmp', 'compare', $cmppresets, $cmpperiodlabels, $cmpdates, $allparams, $courseid);
$cmpcohortsdata = local_datcursoheatmap_view_cohort_meta($course->id, $cmpgroups['groupid']);
$cmpcohortoptions = local_datcursoheatmap_view_cohort_options('cmp', $cmpcohort, $cmpcohortsdata['available']);
$cmpgroupctx = local_datcursoheatmap_view_group_options($cmpgroups, $context);
// Round-5 UX rescope: the "Comparar con" chip list (Período anterior/Personalizado) plus the
// "Comparando X con Y" human-readable summary sentence, built once here so both the chips' own
// active state and the sentence read off the SAME resolved $comparefrom/$compareto this page
// already computed above (never re-derived independently, which could drift out of sync).
$cmpcomparerangectx = local_datcursoheatmap_view_comparerange_context('cmp', $cmpdates, $comparefrom, $compareto);
$cmpcomparesummary = '';
if ($comparedates !== null) {
    $shortdateformat = get_string('strftimedateshort', 'core_langconfig');
    $cmpcomparesummary = get_string('compare:summary', 'local_datcursoheatmap', (object) [
        'currentfrom' => userdate($cmpdatesresolved['dates']['start'], $shortdateformat),
        'currentto' => userdate($cmpdatesresolved['dates']['end'] - DAYSECS, $shortdateformat),
        'comparefrom' => userdate($comparedates['start'], $shortdateformat),
        'compareto' => userdate($comparedates['end'] - DAYSECS, $shortdateformat),
    ]);
}
$cmpsummary = implode(' · ', array_values(array_filter([
    $cmpperiodctx['rangelabel'],
    $cohortlabels[$cmpcohort],
    ($cmpgroupctx['hasgroups'] && $cmpgroups['groupid'] && $cmpgroupctx['selectedname'] !== null) ? $cmpgroupctx['selectedname'] : null,
], fn($value) => $value !== null && $value !== '')));
$cmpfilters = local_datcursoheatmap_view_tabfilters(
    'cmp', 'compare', $formurl, $courseid,
    local_datcursoheatmap_view_hidden_fields($allparams, $tabownkeys, 'cmp'),
    $cmpperiodctx, $cmpdates['from'], $cmpdates['to'],
    local_datcursoheatmap_view_reset_url($courseid, $allparams, $tabownkeys, 'cmp', 'compare'),
    $cmpsummary,
    ['options' => $cmpcohortoptions, 'available' => $cmpcohortsdata['available'], 'needsupdate' => $cmpcohortsdata['needsupdate']],
    ['hasgroups' => $cmpgroupctx['hasgroups'], 'options' => $cmpgroupctx['options'], 'nogroups' => $cmpgroupctx['nogroups']],
    false,
    [
        'from' => $comparefrom, 'to' => $compareto, 'error' => $compareerror,
        'presets' => $cmpcomparerangectx['presets'], 'iscustomactive' => $cmpcomparerangectx['iscustomactive'],
        'summary' => $cmpcomparesummary,
    ],
    false,
    local_datcursoheatmap_view_range_bounds($cmpdates['to'], report::MAX_COMPARE_RANGE_DAYS)
);

// Findings tab's own filters row (period + cohort + group).
$fndperiodctx = local_datcursoheatmap_view_period_context('fnd', 'findings', $fndpresets, $fndperiodlabels, $finddates, $allparams, $courseid);
$fndcohortsdata = local_datcursoheatmap_view_cohort_meta($course->id, $fndgroups['groupid']);
$fndcohortoptions = local_datcursoheatmap_view_cohort_options('fnd', $fndcohort, $fndcohortsdata['available']);
$fndgroupctx = local_datcursoheatmap_view_group_options($fndgroups, $context);
$fndsummary = implode(' · ', array_values(array_filter([
    $fndperiodctx['rangelabel'],
    $cohortlabels[$fndcohort],
    ($fndgroupctx['hasgroups'] && $fndgroups['groupid'] && $fndgroupctx['selectedname'] !== null) ? $fndgroupctx['selectedname'] : null,
], fn($value) => $value !== null && $value !== '')));
$fndfilters = local_datcursoheatmap_view_tabfilters(
    'fnd', 'findings', $formurl, $courseid,
    local_datcursoheatmap_view_hidden_fields($allparams, $tabownkeys, 'fnd'),
    $fndperiodctx, $finddates['from'], $finddates['to'],
    local_datcursoheatmap_view_reset_url($courseid, $allparams, $tabownkeys, 'fnd', 'findings'),
    $fndsummary,
    ['options' => $fndcohortoptions, 'available' => $fndcohortsdata['available'], 'needsupdate' => $fndcohortsdata['needsupdate']],
    ['hasgroups' => $fndgroupctx['hasgroups'], 'options' => $fndgroupctx['options'], 'nogroups' => $fndgroupctx['nogroups']],
    false, null, false,
    local_datcursoheatmap_view_range_bounds($finddates['to'], report::MAX_STANDARD_RANGE_DAYS)
);

// Freshness + partial-data notices (D15/DD7): the report's own aggregates can lag behind live
// interactions by up to one task cycle. Report snapshots: this lastrun-based text is only the
// FALLBACK -- report_page::export_for_template() replaces it with "Datos de hace X" from the oldest
// snapshot actually served, once every tab's data has been read (the map's own matrix is only
// fetched there, at render time, so the label cannot be final here yet). Round-4 UX rescope: shown in the sidebar's own compact
// status card now (templates/sidebar.mustache), never loose above the tabs.
$lastrun = $schemaready ? state::get('lastrun', 0) : 0;
$logstoreenabled = logstore::is_enabled();
$freshnesstext = $lastrun
    ? get_string('freshnessago', 'local_datcursoheatmap', format_time(time() - $lastrun))
    : get_string('freshnessunknown', 'local_datcursoheatmap');

$refreshurl = (new moodle_url('/local/datcursoheatmap/ajax/refresh.php'))->out(false);

$template = [
    'courseid' => $courseid,
    'formurl' => $formurl,
    // The sidebar's own AI-analysis mini-form still posts the MAP tab's own from/to/groupid: the
    // AI narration is a whole-course read, not tied to any one secondary tab's own range.
    'from' => $dates['from'],
    'to' => $dates['to'],
    'groupid' => $groups['groupid'],
    'sesskey' => sesskey(),
    'analysis' => $analysis,
    'analysissubmitted' => $analysissubmitted,
    'schemaready' => $schemaready,
    'freshnesstext' => $freshnesstext,
    'refreshurl' => $refreshurl,
    'logstorepartial' => !$logstoreenabled,
    'start' => $dates['start'],
    'end' => $dates['end'],
    'mapfilters' => $mapfilters,
    'calfilters' => $calfilters,
    'cmpfilters' => $cmpfilters,
    'fndfilters' => $fndfilters,
    // Raw data for report_page::export_for_template() to shape into presentation context
    // (findings cards, calendar grid, compare rows) -- kept raw here so view.php stays a thin
    // controller, matching how course_map/matrix data already flows into report_page.
    'rawfindings' => $findings,
    'rawtrendfindings' => $trendfindings,
    'rawcalendar' => $calendardata,
    'rawcalendartrend' => $calendartrend,
    'rawcompare' => $comparedata,
    // Report snapshots: per-tab "Calculando…" contexts (null = not pending). The map tab's own is
    // decided inside report_page (its matrix is fetched there); the calendar's is nested into the
    // calendar sub-object there too, since calendar.mustache is included scoped to it.
    'pendingsince' => $pendingsince,
    'calpending' => $calpending,
    'cmppending' => $cmppending,
    'fndpending' => $fndpending,
];

$page = new report_page($course, $metric, $mapcohort, $groups['groupid'], $template);

// Each module is a small, independent AMD unit wired through DOM custom events rather than
// RequireJS dependencies between them (report.js: refresh control; map.js: selection/keyboard/
// metric recolor; filters.js: metric select -> dchm:metric, plus every tab's own auto-submitting
// filters form; detail_panel.js: dchm:select -> panel). This is deliberate, not an oversight: it
// keeps every module self-contained and testable with the plain `vm` harness this plugin's Node
// tests already use for report.js/tracker.js.
$PAGE->requires->js_call_amd('local_datcursoheatmap/report', 'init', [[
    'labels' => [
        'refreshqueued' => get_string('refreshqueued', 'local_datcursoheatmap'),
        'refreshthrottled' => get_string('refreshthrottled', 'local_datcursoheatmap', '%d'),
        'refresherror' => get_string('refresherror', 'local_datcursoheatmap'),
        'nodata' => get_string('nodata', 'local_datcursoheatmap'),
    ],
]]);
if ($snapshotsavailable) {
    // Report snapshots: polls every per-tab "Calculando…" block (templates/snapshot_pending.mustache)
    // and reloads once its build is ready; a no-op when the page has no such block.
    $PAGE->requires->js_call_amd('local_datcursoheatmap/report', 'initPending', [[
        'endpoint' => (new moodle_url('/local/datcursoheatmap/ajax/snapshot_status.php'))->out(false),
        'courseid' => $courseid,
        'sesskey' => sesskey(),
        'interval' => 5000,
        'maxtries' => 36,
        'labels' => [
            'timeout' => get_string('snapshotpendingtimeout', 'local_datcursoheatmap'),
        ],
    ]]);
}
$PAGE->requires->js_call_amd('local_datcursoheatmap/map', 'init');
$PAGE->requires->js_call_amd('local_datcursoheatmap/filters', 'init');
$PAGE->requires->js_call_amd('local_datcursoheatmap/detail_panel', 'init');
$PAGE->requires->js_call_amd('local_datcursoheatmap/intervention_modal', 'init');
$PAGE->requires->js_call_amd('local_datcursoheatmap/findings', 'init');
$PAGE->requires->js_call_amd('local_datcursoheatmap/compare', 'init');
$PAGE->requires->js_call_amd('local_datcursoheatmap/calendar', 'init');
$PAGE->requires->js_call_amd('local_datcursoheatmap/tabs', 'init');

/** @var \local_datcursoheatmap\output\renderer $renderer */
$renderer = $PAGE->get_renderer('local_datcursoheatmap');
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('reporttitle', 'local_datcursoheatmap'));
echo $renderer->render_report_page($page);
echo $OUTPUT->footer();
