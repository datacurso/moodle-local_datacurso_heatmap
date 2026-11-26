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

use local_datacurso_heatmap\local\cohorts;
use local_datacurso_heatmap\local\names;
use local_datacurso_heatmap\local\report;
use local_datacurso_heatmap\local\snapshot_pending;

/**
 * Per-tab filter-row presentation helpers: moved VERBATIM from view.php's
 * former global functions, so view.php stays a thin controller and export.php can reuse the same
 * period/summary labels. Each builds one piece of a tab's templates/tabfilters.mustache context.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class filters_context {
    /**
     * Build one tab's own date-range href for one of the fixed period-preset LINKS
     * (replaces the old preset radio chips with plain links that fill both date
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
    public static function preset_url(
        int $courseid,
        array $allparams,
        string $prefix,
        string $tabname,
        string $from,
        string $to
    ): string {
        $params = ['courseid' => $courseid];
        foreach ($allparams as $name => $value) {
            $params[$name] = $value;
        }
        $params[$prefix . 'from'] = $from;
        $params[$prefix . 'to'] = $to;
        return (new \moodle_url('/local/datacurso_heatmap/view.php', $params))->out(false) . '#dchm-tab=' . $tabname;
    }

    /**
     * Build one tab's period context: the shortcuts of the period select (last 7 days, last 30
     * days, since the start of the course), each with its dates and whether it is the applied one,
     * plus "Custom" when the applied dates match no shortcut. The From and To inputs stay the
     * period that the URL carries.
     *
     * @param string $prefix Tab GET-param prefix (map|cal|cmp|fnd).
     * @param string $tabname Tab's own `data-tab` name (map|calendar|compare|findings).
     * @param array $presets {@see report::period_presets()} result, shared/precomputed once.
     * @param array $labels Localized labels for '7'/'30'/'all', precomputed once.
     * @param array $dates Tab's own resolved {@see report::date_filters()} result.
     * @param array $allparams Every tab's own currently-resolved param name => value.
     * @param int $courseid Course id.
     * @return array{periodpresets: array, iscustomperiod: bool, rangelabel: string, maxnote: string,
     *               allcapped: bool, rangeclamped: bool, clampednotice: string}
     */
    public static function period_context(
        string $prefix,
        string $tabname,
        array $presets,
        array $labels,
        array $dates,
        array $allparams,
        int $courseid
    ): array {
        $periodpresets = [];
        $presetkeys = ['7', '30', 'all'];
        // The period select shows the shortcut whose dates are the applied ones (the first one when
        // two shortcuts cover the same dates); none matching means the dates were typed: "Custom".
        $iscustomperiod = true;
        foreach ($presetkeys as $key) {
            $range = $presets[$key];
            $selected = $iscustomperiod && ($dates['from'] ?? null) === $range['from'] && ($dates['to'] ?? null) === $range['to'];
            if ($selected) {
                $iscustomperiod = false;
            }
            $periodpresets[] = [
                'value' => $key,
                'label' => $labels[$key],
                'from' => $range['from'],
                'to' => $range['to'],
                'capped' => !empty($range['capped']),
                'href' => self::preset_url(
                    $courseid,
                    $allparams,
                    $prefix,
                    $tabname,
                    $range['from'],
                    $range['to']
                ),
                'selected' => $selected,
            ];
        }
        // Exact-dates summary, e.g.
        // "Del 21 sep al 27 sep" -- day + localized abbreviated month, never a preset's own name (a
        // teacher may have arrived at these exact dates via a preset OR a hand-typed custom range;
        // either way, this reads the same).
        $shortformat = '%d %b';
        $rangelabel = get_string('period:daterangelabel', 'local_datacurso_heatmap', (object) [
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
                // Singular/plural fix (same class of bug as the report's own freshness line):
                // a course started today (or moments ago) has $days === 1, which "... X days"
                // cannot express correctly through a single {$a->days} interpolation.
                $key = $days === 1 ? 'period:sincecoursestartone' : 'period:sincecoursestart';
                $rangelabel = get_string($key, 'local_datacurso_heatmap', $a);
            } else if ($default['coursestart']) {
                $rangelabel = get_string('period:sincecoursestartcapped', 'local_datacurso_heatmap', $a);
            } else {
                $rangelabel = get_string('period:lastmaxdays', 'local_datacurso_heatmap', $a);
            }
        }
        // A request past this tab's own max span was
        // clamped (never rejected) by {@see report::date_filters()} -- surfaced here as a visible
        // notice in the "Mostrando" card, naming the actual span shown, rather than silently serving a
        // shorter range than the teacher asked for.
        $rangeclamped = !empty($dates['clamped']);
        $clampednotice = $rangeclamped
            ? get_string('period:rangeclamped', 'local_datacurso_heatmap', $dates['maxdays'] ?? 0)
            : '';
        // An invalid request was replaced by the tab default: say so instead of changing it silently.
        if (!empty($dates['invalid'])) {
            $rangeclamped = true;
            $clampednotice = get_string('period:invaliddates', 'local_datacurso_heatmap', (object) [
                'days' => (int) round(($dates['end'] - $dates['start']) / DAYSECS),
                'max' => (int) ($dates['maxdays'] ?? 0),
            ]);
        }

        return [
            'periodpresets' => $periodpresets,
            'iscustomperiod' => $iscustomperiod,
            'rangelabel' => $rangelabel,
            // H11: each tab has its own maximum span; say it instead of changing numbers silently.
            'maxnote' => !empty($dates['maxdays'])
                ? get_string('period:tabmax', 'local_datacurso_heatmap', (int) $dates['maxdays'])
                : '',
            'allcapped' => !empty($presets['all']['capped']),
            'rangeclamped' => $rangeclamped,
            'clampednotice' => $clampednotice,
        ];
    }

    /**
     * Client-side `min`/`max` attributes for one tab's own Desde/Hasta date inputs: `to` cannot be in the future, and `from` cannot
     * be earlier than $maxdays-1 days before the CURRENTLY resolved `to` value nor later than it -- a
     * light client-side nudge alongside the authoritative SERVER-side clamp in
     * {@see report::date_filters()} (which still applies regardless of whether the browser enforces
     * these attributes, e.g. an old bookmarked link or a non-conforming browser).
     *
     * @param string $tovalue Tab's own currently resolved "to" date (ISO).
     * @param int $maxdays Tab's own max span (inclusive days).
     * @return array{tomax: string, frommin: string, frommax: string}
     */
    public static function range_bounds(string $tovalue, int $maxdays): array {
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
    public static function cohort_options(string $prefix, string $selected, bool $available): array {
        $options = [];
        foreach (['all', 'high', 'risk'] as $value) {
            $options[] = [
                'value' => $value,
                'label' => get_string('cohort:' . $value, 'local_datacurso_heatmap'),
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
    public static function group_options(array $groupfilter, \context_course $context): array {
        $options = [];
        if (!$groupfilter['restricted']) {
            $options[] = ['value' => 0, 'label' => get_string('allparticipants'), 'selected' => !$groupfilter['groupid']];
        }
        $selectedname = null;
        foreach ($groupfilter['groups'] as $group) {
            $name = names::plain((string) $group->name, $context);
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
     * Build the compare tab's own "Comparar con" preset chip list: "Período
     * anterior" ({@see report::default_compare_range()}, the same default the page already falls back
     * to when nothing was submitted) and "Personalizado". A "same period last month" preset was
     * deliberately skipped -- month lengths vary (28-31 days),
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
    public static function comparerange_context(string $prefix, array $cmpdates, string $comparefrom, string $compareto): array {
        $previous = report::default_compare_range($cmpdates['from'], $cmpdates['to']);
        $ispreviousactive = $comparefrom === $previous['from'] && $compareto === $previous['to'];
        $presets = [
            [
                'value' => 'previous',
                'label' => get_string('compare:option:previous', 'local_datacurso_heatmap'),
                'from' => $previous['from'],
                'to' => $previous['to'],
                'active' => $ispreviousactive,
                'inputid' => 'dchm-' . $prefix . '-compare-previous',
            ],
            [
                'value' => 'custom',
                'label' => get_string('period:custom', 'local_datacurso_heatmap'),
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
     * filters form (each form keeps the params of the OTHER
     * tabs), so submitting one tab's filters never resets any other tab's own state.
     *
     * @param array $allparams Every tab's own currently-resolved param name => value.
     * @param array $tabownkeys Prefix => list of param names that prefix itself owns.
     * @param string $prefix This tab's own GET-param prefix (excluded from the result).
     * @return array List of {name, value} ready for templates/tabfilters.mustache's `hiddenfields`.
     */
    public static function hidden_fields(array $allparams, array $tabownkeys, string $prefix): array {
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
     * reopens on the SAME tab.
     *
     * @param int $courseid Course id.
     * @param array $allparams Every tab's own currently-resolved param name => value.
     * @param array $tabownkeys Prefix => list of param names that prefix itself owns.
     * @param string $prefix This tab's own GET-param prefix (excluded, so it resets to its default).
     * @param string $tabname This tab's own `data-tab` name (map|calendar|compare|findings).
     * @return string Absolute reset URL, with `#dchm-tab=<tabname>` already appended.
     */
    public static function reset_url(int $courseid, array $allparams, array $tabownkeys, string $prefix, string $tabname): string {
        $params = ['courseid' => $courseid];
        foreach ($allparams as $name => $value) {
            if (in_array($name, $tabownkeys[$prefix], true)) {
                continue;
            }
            $params[$name] = $value;
        }
        return (new \moodle_url('/local/datacurso_heatmap/view.php', $params))->out(false) . '#dchm-tab=' . $tabname;
    }

    /**
     * Assemble one tab's complete `templates/tabfilters.mustache` context.
     *
     * @param string $prefix Tab GET-param prefix (map|cal|cmp|fnd).
     * @param string $tabname Tab's own `data-tab` name (map|calendar|compare|findings).
     * @param string $formurl view.php's own URL (shared by every tab's form).
     * @param int $courseid Course id.
     * @param array $hiddenfields {@see self::hidden_fields()} result.
     * @param array $periodctx {@see self::period_context()} result.
     * @param string $fromval Tab's own resolved "from" date (custom-range input default).
     * @param string $toval Tab's own resolved "to" date (custom-range input default).
     * @param string $reseturl {@see self::reset_url()} result.
     * @param string $summaryjoined Already period/cohort/group-joined summary text, shown as is under
     *                              the card's "Showing" heading (no prefix of its own).
     * @param ?array $cohortctx {options, available, needsupdate}, or null when this tab has no cohort
     *                          control at all.
     * @param ?array $groupctx {@see self::group_options()} result, or null.
     * @param bool $hasmetric Whether this tab carries the metric selector (map only) -- its own
     *                        `metricoptions`/`currentmetric` are NOT built here: they depend on
     *                        {@see \local_datacurso_heatmap\output\report_page}'s own frustration-aware
     *                        metric list (only known once the map's own matrix has been computed), so
     *                        this relies on the plain Mustache parent-context fallback to the SAME
     *                        root-level `metricoptions`/`currentmetric` report_page.php already builds
     *                        for the map tab specifically -- safe here because map's own tabfilters is
     *                        the only place either key is ever read.
     * @param ?array $comparectx {from, to, error, presets, iscustomactive, summary} (the last three
     *                           from {@see self::comparerange_context()} plus the
     *                           "Comparando X con Y" sentence), or null when this
     *                           tab has no second, "compare with" range at all (every tab except
     *                           compare).
     * @param bool $calnote Whether to show the "cohort does not apply" privacy note (calendar only).
     * @param array $rangebounds {@see self::range_bounds()} result for this tab.
     * @param ?array $privacynote Student-consent change: {@see \local_datacurso_heatmap\output\
     *                            report_page::privacy_note()} result for this tab's own group, or
     *                            null when the consent switch is off, nobody is excluded, or this
     *                            tab has no access at all (caller passes null in that case).
     * @param bool $exportdisabled Report-export change: whether this tab's own "Descargar" buttons
     *                             render server-side `disabled` (this tab is pending a snapshot
     *                             build, or -- group-scope fix -- the current user has no group
     *                             data on this tab at all). Callers pass this in once report_page
     *                             (or view_state::group_empty()) has resolved it; defaults to false
     *                             so existing callers keep working unchanged.
     * @param string $cmpsort Report-export change, compare tab only: the CURRENT client-only sort
     *                        order ('', 'asc' or 'desc') amd/src/compare.js keeps synced into the
     *                        hidden `cmpsort` input, so exporting the compare tab carries the
     *                        exact on-screen row order along (view_state's own `cmpsort()`
     *                        whitelist). Ignored (never rendered) on every other tab.
     * @return array Context ready for templates/filterspanel.mustache and templates/tabfilters.mustache.
     */
    public static function tabfilters(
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
        array $rangebounds = [],
        ?array $privacynote = null,
        bool $exportdisabled = false,
        string $cmpsort = ''
    ): array {
        $context = [
            'prefix' => $prefix,
            'tabname' => $tabname,
            'tablabel' => get_string('tab:' . $tabname, 'local_datacurso_heatmap'),
            'formid' => 'dchm-' . $prefix . '-filters-form',
            'formurl' => $formurl,
            'courseid' => $courseid,
            'hiddenfields' => $hiddenfields,
            'periodpresets' => $periodctx['periodpresets'],
            'iscustomperiod' => $periodctx['iscustomperiod'] ?? false,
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
            // The card's own "Showing" heading already introduces it: no second "Showing:" prefix.
            'summarytext' => $summaryjoined,
            'reseturl' => $reseturl,
            'hascohort' => $cohortctx !== null,
            'hasgroups' => false,
            'groups' => [],
            'nogroups' => false,
            'hasmetric' => $hasmetric,
            'hascomparerange' => $comparectx !== null,
            'hascalnote' => $calnote,
            // Student-consent change: null when the switch is off, N=0, or this tab
            // has no access at all; otherwise {text} with either an exact count or "menos de K".
            'privacynote' => $privacynote,
            // Report-export change: the "Descargar" card's own export.php target, one per tab
            // (export.php's own `tab` param mirrors this partial's `tabname`, never `prefix`).
            'exporturl' => (new \moodle_url(
                '/local/datacurso_heatmap/export.php',
                ['courseid' => $courseid, 'tab' => $tabname, 'sesskey' => sesskey()]
            ))->out(false),
            'exportdisabled' => $exportdisabled,
            'cmpsort' => $cmpsort,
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
            $comparebounds = self::range_bounds($comparectx['to'], report::MAX_COMPARE_RANGE_DAYS);
            $context['comparefrommin'] = $comparebounds['frommin'];
            $context['comparefrommax'] = $comparebounds['frommax'];
            $context['comparetomax'] = $comparebounds['tomax'];
        }
        // The folded "Filters" panel opens by itself only when it holds a notice the teacher must
        // read: a cut or invalid period, or an invalid comparison range.
        $context['openfilters'] = !empty($context['rangeclamped']) || !empty($context['compareerror']);
        return $context;
    }

    /**
     * Fold one {@see snapshot_pending} into a tab's own "Calculando…" context:
     * templates/snapshot_pending.mustache reads groupid/since/keys, and amd/src/report.js
     * initPending() polls the get_snapshot_status web service with exactly those values. A tab can hit more than
     * one pending view (e.g. the calendar grid AND its daily trend), so keys are merged, never replaced.
     *
     * @param ?array $pending The tab's pending context so far, or null.
     * @param snapshot_pending $exception The pending exception just caught.
     * @param int $since Page-render timestamp taken BEFORE any fetch (a build "ready" for this poll
     *                   must have been persisted at or after it).
     * @param int $groupid The tab's own resolved group id.
     * @return array{groupid: int, since: int, keys: string}
     */
    public static function pending(?array $pending, snapshot_pending $exception, int $since, int $groupid): array {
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
    public static function cohort_meta(int $courseid, int $groupid): array {
        try {
            return cohorts::meta($courseid, $groupid);
        } catch (snapshot_pending $exception) {
            return cohorts::compute($courseid, $groupid);
        }
    }
}
