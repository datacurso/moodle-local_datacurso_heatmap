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

namespace local_datacurso_heatmap\local;

/**
 * Loads ONE tab's raw data from a {@see view_state}: the single
 * loader view.php and export.php share, moved verbatim out of view.php. The map tab's own matrix
 * stays fetched inside {@see \local_datacurso_heatmap\output\report_page::map_context()}, so
 * load('map') carries no raw data.
 *
 * A tab whose viewer has no group access at all ({@see view_state::group_empty()}) fetches
 * NOTHING and says so via `noaccess`: group id 0 would otherwise mean "whole course".
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class tab_data {
    /**
     * Load one tab.
     *
     * Raw shapes: calendar {grid: ?array, trend: ?array}; compare {compare: ?array, error: string};
     * findings {findings: array (cohort-filtered list), trend: array}; map [].
     *
     * @param view_state $state Resolved request state.
     * @param string $tab Tab name ({@see view_state::TABS} key).
     * @param int $since Page-render timestamp taken BEFORE any fetch (the pending poll baseline).
     * @return array{raw: array, pending: ?array, noaccess: bool, emptycause: ?string} `pending` is the
     *      templates/snapshot_pending.mustache context {groupid, since, keys}, or null; `emptycause` is
     *      why the tab has no data ({@see empty_state::CAUSES}), or null when it has data, is
     *      still calculating or the viewer has no group.
     * @throws \coding_exception For an unknown tab.
     */
    public static function load(view_state $state, string $tab, int $since): array {
        $resolved = $state->tab($tab);
        $noaccess = $state->group_empty($tab);
        switch ($tab) {
            case 'calendar':
                return self::calendar($state, $resolved, $since, $noaccess);
            case 'compare':
                return self::compare($state, $resolved, $since, $noaccess);
            case 'findings':
                return self::findings($state, $resolved, $since, $noaccess);
            default:
                return ['raw' => [], 'pending' => null, 'noaccess' => $noaccess, 'emptycause' => null];
        }
    }

    /**
     * Calendar grid plus its distinct-active-student daily trend, same range/group.
     *
     * @param view_state $state State.
     * @param array $resolved {@see view_state::tab()} for the calendar.
     * @param int $since Poll baseline.
     * @param bool $noaccess Whether nothing may be fetched.
     * @return array
     */
    private static function calendar(view_state $state, array $resolved, int $since, bool $noaccess): array {
        $raw = ['grid' => null, 'trend' => null];
        if ($noaccess) {
            return ['raw' => $raw, 'pending' => null, 'noaccess' => true, 'emptycause' => null];
        }
        $course = $state->course();
        $dates = $resolved['dates'];
        $groupid = (int) $resolved['group']['groupid'];
        $pending = null;
        try {
            $raw['grid'] = calendar::build($course, $dates['start'], $dates['end'], $groupid);
        } catch (snapshot_pending $exception) {
            $pending = self::pending($pending, $exception, $since, $groupid);
        }
        if ($raw['grid'] !== null) {
            try {
                $raw['trend'] = calendar::daily_trend($course, $dates['start'], $dates['end'], $groupid);
            } catch (snapshot_pending $exception) {
                $pending = self::pending($pending, $exception, $since, $groupid);
            }
        }
        $cause = null;
        if ($pending === null) {
            $cause = empty_state::for_course(
                $course,
                $groupid,
                $dates['start'],
                $dates['end'],
                !empty($raw['grid']['suppressed'])
            );
        }
        return ['raw' => $raw, 'pending' => $pending, 'noaccess' => false, 'emptycause' => $cause];
    }

    /**
     * Before/after comparison of the compare tab's own period against its second
     * range. Invalid or overlapping ranges surface as a plain error message, never as a query:
     * report::compare() validates before touching the aggregate tables.
     *
     * @param view_state $state State.
     * @param array $resolved {@see view_state::tab()} for compare.
     * @param int $since Poll baseline.
     * @param bool $noaccess Whether nothing may be fetched.
     * @return array
     */
    private static function compare(view_state $state, array $resolved, int $since, bool $noaccess): array {
        $compare = $state->compare();
        $raw = ['compare' => null, 'error' => $compare['error']];
        if ($noaccess) {
            return ['raw' => $raw, 'pending' => null, 'noaccess' => true, 'emptycause' => null];
        }
        $pending = null;
        $groupid = (int) $resolved['group']['groupid'];
        $before = $after = null;
        if ($compare['dates'] !== null && $compare['error'] === '') {
            $dates = $resolved['dates'];
            try {
                [$before, $after] = self::chronological(
                    ['start' => $dates['start'], 'end' => $dates['end']],
                    ['start' => $compare['dates']['start'], 'end' => $compare['dates']['end']]
                );
                $raw['compare'] = report::compare($state->course(), $before, $after, $groupid, $resolved['cohort']);
            } catch (snapshot_pending $exception) {
                // One of the two ranges is still being built: "Calculando…", never the
                // invalid-range error. Caught BEFORE moodle_exception, which it extends.
                $pending = self::pending($pending, $exception, $since, $groupid);
            } catch (\moodle_exception $exception) {
                if ($exception->errorcode === 'errornogroupaccess') {
                    throw $exception;
                }
                // A user-submitted range overlapping the main range is the "submitted an
                // invalid/overlapping range" case; the DEFAULT range never overlaps, and if it
                // somehow failed, "no comparison" is safer than an error nobody asked for.
                if ($compare['submitted']) {
                    $raw['error'] = get_string('invalidcomparerange', 'local_datacurso_heatmap');
                }
            }
        }
        $cause = null;
        if ($raw['compare'] !== null && $before !== null) {
            $cause = empty_state::for_periods(
                $state->course(),
                $groupid,
                [$before, $after],
                $raw['compare']['before']['suppressed'] || $raw['compare']['after']['suppressed']
            );
        }
        return ['raw' => $raw, 'pending' => $pending, 'noaccess' => false, 'emptycause' => $cause];
    }

    /**
     * Deterministic findings for the findings tab's own period/group, narrowed to
     * its cohort, plus the before/after TREND findings, which need two ranges and so
     * are driven by the COMPARE tab's own period/group/cohort and second range. Both render in the
     * Findings tab, so both report their pending state here.
     *
     * @param view_state $state State.
     * @param array $resolved {@see view_state::tab()} for findings.
     * @param int $since Poll baseline.
     * @param bool $noaccess Whether nothing may be fetched.
     * @return array
     */
    private static function findings(view_state $state, array $resolved, int $since, bool $noaccess): array {
        $raw = ['findings' => [], 'trend' => []];
        if ($noaccess) {
            return ['raw' => $raw, 'pending' => null, 'noaccess' => true, 'emptycause' => null];
        }
        $course = $state->course();
        $dates = $resolved['dates'];
        $groupid = (int) $resolved['group']['groupid'];
        $pending = null;
        try {
            $raw['findings'] = findings::compute($course, $dates['start'], $dates['end'], $groupid);
        } catch (snapshot_pending $exception) {
            $pending = self::pending($pending, $exception, $since, $groupid);
        }
        $cohort = $resolved['cohort'];
        if ($cohort !== 'all') {
            // Note: findings::compute() has no cohort parameter: the cohort narrows the SAME computed set
            // to the findings relevant to it; a cohort-agnostic finding (null) always stays.
            $raw['findings'] = array_values(array_filter($raw['findings'], function (array $finding) use ($cohort): bool {
                return $finding['cohort'] === null || $finding['cohort'] === $cohort;
            }));
        }

        $compare = $state->compare();
        $cmp = $state->tab('compare');
        if ($compare['dates'] !== null && $compare['error'] === '' && !$state->group_empty('compare')) {
            $cmpgroupid = (int) $cmp['group']['groupid'];
            try {
                report::validate_compare_ranges(
                    ['start' => $cmp['dates']['start'], 'end' => $cmp['dates']['end']],
                    ['start' => $compare['dates']['start'], 'end' => $compare['dates']['end']]
                );
                [$before, $after] = self::chronological(
                    ['start' => $cmp['dates']['start'], 'end' => $cmp['dates']['end']],
                    ['start' => $compare['dates']['start'], 'end' => $compare['dates']['end']]
                );
                $raw['trend'] = findings::trend($course, $before, $after, $cmpgroupid, $cmp['cohort']);
            } catch (snapshot_pending $exception) {
                // The trend's keys belong to the COMPARE tab's group: the poll must ask for that
                // group, so they only merge into a pending context of the same group. When the
                // findings themselves are pending for another group, that one is polled first and
                // the reload after it surfaces this one.
                if ($pending === null || $pending['groupid'] === $cmpgroupid) {
                    $pending = self::pending($pending, $exception, $since, $cmpgroupid);
                }
            } catch (\moodle_exception $exception) {
                if ($exception->errorcode === 'errornogroupaccess') {
                    throw $exception;
                }
                $raw['trend'] = [];
            }
        }
        // Findings that exist prove there is data; only an empty list needs a reason.
        $cause = null;
        if ($pending === null && !$raw['findings']) {
            $cause = empty_state::for_course($course, $groupid, $dates['start'], $dates['end']);
        }
        return ['raw' => $raw, 'pending' => $pending, 'noaccess' => false, 'emptycause' => $cause];
    }

    /**
     * Order the compare tab's own period and its comparison range in time: the earlier one is
     * "before" and the later one "after", whichever of the two the teacher chose. The ranges never
     * overlap ({@see report::validate_compare_ranges()}), so their start dates decide.
     *
     * @param array $tabrange The compare tab's own period.
     *      Shape: array{start:int,end:int}.
     * @param array $comparerange The range it is compared with.
     *      Shape: array{start:int,end:int}.
     * @return array{0: array{start:int,end:int}, 1: array{start:int,end:int}} Earlier range, later range.
     */
    private static function chronological(array $tabrange, array $comparerange): array {
        return $comparerange['start'] < $tabrange['start'] ? [$comparerange, $tabrange] : [$tabrange, $comparerange];
    }

    /**
     * Fold one {@see snapshot_pending} into a tab's own "Calculando…" context:
     * templates/snapshot_pending.mustache reads groupid/since/keys, and amd/src/report.js
     * initPending() polls the get_snapshot_status web service with exactly those values. A tab can hit more than
     * one pending view (e.g. the calendar grid AND its daily trend), so keys are merged, never replaced.
     *
     * @param ?array $pending The tab's pending context so far, or null.
     * @param snapshot_pending $exception The pending exception just caught.
     * @param int $since Page-render timestamp taken BEFORE any fetch.
     * @param int $groupid The tab's own resolved group id.
     * @return array{groupid: int, since: int, keys: string}
     */
    private static function pending(?array $pending, snapshot_pending $exception, int $since, int $groupid): array {
        return \local_datacurso_heatmap\output\filters_context::pending($pending, $exception, $since, $groupid);
    }
}
