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

namespace local_datacurso_heatmap\local;

/**
 * The report's resolved request state: every tab's own period/group/cohort, the compare tab's
 * second range, the map metric and the compare sort (report-export design D1). Immutable, and the
 * ONE parser shared by view.php and export.php, so an export reproduces exactly the view the
 * teacher is looking at.
 *
 * Round-4 UX rescope (moved verbatim from view.php): every tab owns its own filters under its
 * own GET-param prefix (map/cal/cmp/fnd). The original unprefixed from/to/groupid/cohort params
 * still work and become the DEFAULT for every tab at once, so an old bookmarked link still opens
 * on the view it always did. Nothing here is ever fatal: an invalid range or an inaccessible
 * group degrades to that tab's own default, with an error string for the page to show.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class view_state {
    /** @var array<string,string> Tab name (`data-tab`) => its own GET-param prefix. */
    public const TABS = ['map' => 'map', 'calendar' => 'cal', 'compare' => 'cmp', 'findings' => 'fnd'];

    /** @var array<string,string[]> Prefix => the param names that prefix itself owns. */
    public const OWNKEYS = [
        'map' => ['mapfrom', 'mapto', 'mapgroupid', 'mapcohort', 'metric'],
        'cal' => ['calfrom', 'calto', 'calgroupid'],
        'cmp' => ['cmpfrom', 'cmpto', 'cmpgroupid', 'cmpcohort', 'comparefrom', 'compareto'],
        'fnd' => ['fndfrom', 'fndto', 'fndgroupid', 'fndcohort'],
    ];

    /** @var array<string,string> Every request param this state reads => its PARAM_* type. */
    private const PARAMS = [
        'from' => PARAM_RAW_TRIMMED, 'to' => PARAM_RAW_TRIMMED, 'groupid' => PARAM_INT, 'cohort' => PARAM_ALPHA,
        'mapfrom' => PARAM_RAW_TRIMMED, 'mapto' => PARAM_RAW_TRIMMED, 'mapgroupid' => PARAM_INT,
        'mapcohort' => PARAM_ALPHA, 'metric' => PARAM_ALPHA,
        'calfrom' => PARAM_RAW_TRIMMED, 'calto' => PARAM_RAW_TRIMMED, 'calgroupid' => PARAM_INT,
        'cmpfrom' => PARAM_RAW_TRIMMED, 'cmpto' => PARAM_RAW_TRIMMED, 'cmpgroupid' => PARAM_INT,
        'cmpcohort' => PARAM_ALPHA, 'comparefrom' => PARAM_RAW_TRIMMED, 'compareto' => PARAM_RAW_TRIMMED,
        'fndfrom' => PARAM_RAW_TRIMMED, 'fndto' => PARAM_RAW_TRIMMED, 'fndgroupid' => PARAM_INT,
        'fndcohort' => PARAM_ALPHA, 'cmpsort' => PARAM_ALPHA,
    ];

    /** @var string[] Valid cohort values. */
    private const COHORTS = ['all', 'high', 'risk'];

    /** @var string[] Valid compare sorts (client-side sort by delta, synced into the export form). */
    private const CMPSORTS = ['asc', 'desc'];

    /** @var \stdClass Course record. */
    private \stdClass $course;

    /** @var array<string,array> Tab name => resolved tab state (see {@see self::tab()}). */
    private array $tabs;

    /** @var array Resolved compare-with range (see {@see self::compare()}). */
    private array $compare;

    /** @var string Requested metric (report_page validates it against the offered list). */
    private string $metric;

    /** @var string ''|asc|desc. */
    private string $cmpsort;

    /**
     * Use {@see self::from_request()} or {@see self::from_array()}.
     *
     * @param \stdClass $course Course record.
     * @param array $tabs Resolved tabs.
     * @param array $compare Resolved compare range.
     * @param string $metric Metric.
     * @param string $cmpsort Compare sort.
     */
    private function __construct(\stdClass $course, array $tabs, array $compare, string $metric, string $cmpsort) {
        $this->course = $course;
        $this->tabs = $tabs;
        $this->compare = $compare;
        $this->metric = $metric;
        $this->cmpsort = $cmpsort;
    }

    /**
     * Parse the current request (GET or POST), exactly as view.php used to.
     *
     * @param \stdClass $course Course record.
     * @return self
     */
    public static function from_request(\stdClass $course): self {
        $raw = [];
        foreach (self::PARAMS as $name => $type) {
            $value = optional_param($name, null, $type);
            if ($value !== null && is_scalar($value)) {
                $raw[$name] = $value;
            }
        }
        return self::from_array($course, $raw);
    }

    /**
     * Resolve a state from raw param values (absent key = param not sent). The single
     * normalisation path: legacy defaults, cohort/cmpsort whitelists, per-tab clamp, the
     * course-start default for map/findings, and never-fatal degradation.
     *
     * @param \stdClass $course Course record.
     * @param array $raw Param name => raw value.
     * @return self
     */
    public static function from_array(\stdClass $course, array $raw): self {
        $get = function (string $name, $default) use ($raw) {
            if (!array_key_exists($name, $raw) || $raw[$name] === null) {
                return $default;
            }
            return clean_param($raw[$name], self::PARAMS[$name]);
        };
        $cohort = function (string $value): string {
            return in_array($value, self::COHORTS, true) ? $value : 'all';
        };

        // Legacy, unprefixed params: still read and become the DEFAULT for every tab at once.
        $legacyfrom = (string) $get('from', '');
        $legacyto = (string) $get('to', '');
        $legacygroupid = (int) $get('groupid', 0);
        $legacycohort = $cohort((string) $get('cohort', 'all'));

        // Map and findings default to "since the course started" (max MAX_STANDARD_RANGE_DAYS days)
        // when the teacher has not picked dates; the Mostrando card says so explicitly.
        $coursedefault = self::course_default($course, report::MAX_STANDARD_RANGE_DAYS);

        $tabs = [];
        foreach (self::TABS as $tabname => $prefix) {
            $maxdays = [
                'map' => report::MAX_STANDARD_RANGE_DAYS,
                'calendar' => report::MAX_CALENDAR_RANGE_DAYS,
                'compare' => report::MAX_COMPARE_RANGE_DAYS,
                'findings' => report::MAX_STANDARD_RANGE_DAYS,
            ][$tabname];
            $fromparam = (string) $get($prefix . 'from', $legacyfrom);
            $toparam = (string) $get($prefix . 'to', $legacyto);
            $groupidparam = (int) $get($prefix . 'groupid', $legacygroupid);

            $usecoursedefault = in_array($tabname, ['map', 'findings'], true) && $fromparam === '' && $toparam === '';
            $datesresolved = self::dates(
                $usecoursedefault ? $coursedefault['from'] : $fromparam,
                $usecoursedefault ? $coursedefault['to'] : $toparam,
                $maxdays
            );
            $dates = $datesresolved['dates'];
            if ($usecoursedefault) {
                $dates['coursedefault'] = $coursedefault;
            }
            $groupresolved = self::group($course, $groupidparam);

            $tabs[$tabname] = [
                'prefix' => $prefix,
                'tabname' => $tabname,
                'maxdays' => $maxdays,
                'dates' => $dates,
                'dateserror' => $datesresolved['error'],
                'group' => $groupresolved['group'],
                'grouperror' => $groupresolved['error'],
                // The calendar tab has no cohort control (spec P2/Cohort filter does not apply).
                'cohort' => $tabname === 'calendar' ? null : $cohort((string) $get($prefix . 'cohort', $legacycohort)),
            ];
        }

        $compare = self::compare_range(
            (string) $get('comparefrom', ''),
            (string) $get('compareto', ''),
            $tabs['compare']['dates']
        );

        $cmpsort = (string) $get('cmpsort', '');
        if (!in_array($cmpsort, self::CMPSORTS, true)) {
            $cmpsort = '';
        }

        return new self($course, $tabs, $compare, (string) $get('metric', 'alcance'), $cmpsort);
    }

    /**
     * Every tab's own resolved params, in the canonical order view.php always used for its URL,
     * hidden fields and reset links, plus `cmpsort` (last) only when a sort is active.
     *
     * @return array<string,mixed>
     */
    public function to_params(): array {
        $map = $this->tabs['map'];
        $cal = $this->tabs['calendar'];
        $cmp = $this->tabs['compare'];
        $fnd = $this->tabs['findings'];
        $params = [
            'mapfrom' => $map['dates']['from'], 'mapto' => $map['dates']['to'],
            'mapgroupid' => $map['group']['groupid'], 'mapcohort' => $map['cohort'],
            'metric' => $this->metric,
            'calfrom' => $cal['dates']['from'], 'calto' => $cal['dates']['to'], 'calgroupid' => $cal['group']['groupid'],
            'cmpfrom' => $cmp['dates']['from'], 'cmpto' => $cmp['dates']['to'],
            'cmpgroupid' => $cmp['group']['groupid'], 'cmpcohort' => $cmp['cohort'],
            'comparefrom' => $this->compare['from'], 'compareto' => $this->compare['to'],
            'fndfrom' => $fnd['dates']['from'], 'fndto' => $fnd['dates']['to'],
            'fndgroupid' => $fnd['group']['groupid'], 'fndcohort' => $fnd['cohort'],
        ];
        if ($this->cmpsort !== '') {
            $params['cmpsort'] = $this->cmpsort;
        }
        return $params;
    }

    /**
     * Canonical view.php URL for this state, optionally opening on one tab.
     *
     * @param ?string $tab Tab name to open ({@see self::TABS} key), or null for no anchor.
     * @return \moodle_url
     */
    public function url(?string $tab = null): \moodle_url {
        $url = new \moodle_url('/local/datacurso_heatmap/view.php', ['courseid' => $this->course->id] + $this->to_params());
        if ($tab !== null) {
            $this->tab($tab);
            $url->set_anchor('dchm-tab=' . $tab);
        }
        return $url;
    }

    /**
     * One tab's resolved state.
     *
     * @param string $tab Tab name ({@see self::TABS} key).
     * @return array{prefix: string, tabname: string, maxdays: int, dates: array, dateserror: string,
     *      group: array, grouperror: string, cohort: ?string}
     * @throws \coding_exception For an unknown tab.
     */
    public function tab(string $tab): array {
        if (!isset($this->tabs[$tab])) {
            throw new \coding_exception('Unknown heatmap tab: ' . $tab);
        }
        return $this->tabs[$tab];
    }

    /**
     * The compare tab's second ("compare with") range.
     *
     * @return array{dates: ?array, from: string, to: string, error: string, submitted: bool}
     */
    public function compare(): array {
        return $this->compare;
    }

    /**
     * Requested map metric (unvalidated beyond PARAM_ALPHA; report_page normalises it).
     *
     * @return string
     */
    public function metric(): string {
        return $this->metric;
    }

    /**
     * Compare-table sort.
     *
     * @return string ''|asc|desc
     */
    public function cmpsort(): string {
        return $this->cmpsort;
    }

    /**
     * Whether this tab's viewer may see NO data at all: separate groups, no accessallgroups and no
     * group membership ({@see report::group_filter()}'s `empty`). Every data path must check this
     * and fetch nothing (report-export security fix): group id 0 would otherwise mean "whole course".
     *
     * @param string $tab Tab name.
     * @return bool
     */
    public function group_empty(string $tab): bool {
        return !empty($this->tab($tab)['group']['empty']);
    }

    /**
     * Course record.
     *
     * @return \stdClass
     */
    public function course(): \stdClass {
        return $this->course;
    }

    /**
     * Resolve the compare-with range (moved verbatim from view.php). Item 2 (polish round 2): a
     * teacher who never touched the compare inputs gets the previous period of equal length,
     * never the "choose two ranges" error, which is reserved for a range they actually SUBMITTED.
     * Overlap with the current period is NOT detected here: {@see report::compare()} validates it
     * (see {@see tab_data::load()}).
     *
     * @param string $comparefrom Submitted "from" ('' when not sent).
     * @param string $compareto Submitted "to" ('' when not sent).
     * @param array $cmpdates The compare tab's own resolved current period.
     * @return array{dates: ?array, from: string, to: string, error: string, submitted: bool}
     */
    private static function compare_range(string $comparefrom, string $compareto, array $cmpdates): array {
        $comparesubmitted = $comparefrom !== '' || $compareto !== '';
        $comparedates = null;
        $compareerror = '';
        if ($comparesubmitted) {
            try {
                $comparedates = report::date_filters($comparefrom, $compareto, report::MAX_COMPARE_RANGE_DAYS);
                $compareto = $comparedates['to'];
                $comparefrom = $comparedates['from'];
            } catch (\moodle_exception $exception) {
                $compareerror = get_string('invalidcomparerange', 'local_datacurso_heatmap');
            }
        } else {
            $comparedates = report::default_compare_range($cmpdates['from'], $cmpdates['to'], report::MAX_COMPARE_RANGE_DAYS);
            $comparefrom = $comparedates['from'];
            $compareto = $comparedates['to'];
        }
        return [
            'dates' => $comparedates,
            'from' => $comparefrom,
            'to' => $compareto,
            'error' => $compareerror,
            'submitted' => $comparesubmitted,
        ];
    }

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
     * `requestedfrom`/`maxdays` keys are what
     * {@see \local_datacurso_heatmap\output\filters_context::period_context()} turns into the visible
     * "Mostrando los últimos N días del rango elegido" notice.
     *
     * @param string $from Requested "from" date (already defaulted from the legacy param upstream).
     * @param string $to Requested "to" date (already defaulted from the legacy param upstream).
     * @param int $maxdays Longest span (inclusive days) this tab allows.
     * @return array{dates: array, error: string} {@see report::date_filters()} result plus an error
     *              string (empty when the range was valid).
     */
    private static function dates(string $from, string $to, int $maxdays): array {
        try {
            return ['dates' => report::date_filters($from, $to, $maxdays), 'error' => ''];
        } catch (\moodle_exception $exception) {
            return [
                'dates' => report::date_filters('', '', $maxdays),
                'error' => get_string('invaliddates', 'local_datacurso_heatmap'),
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
    private static function course_default(\stdClass $course, int $maxdays): array {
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
     * {@see self::dates()} above for an invalid/inaccessible group id.
     *
     * @param \stdClass $course Course record.
     * @param int $groupid Requested group id.
     * @return array{group: array, error: string} {@see report::group_filter()} result plus an error
     *              string (empty when the group id was valid).
     */
    private static function group(\stdClass $course, int $groupid): array {
        try {
            return ['group' => report::group_filter($course, $groupid), 'error' => ''];
        } catch (\moodle_exception $exception) {
            return ['group' => report::group_filter($course, 0), 'error' => get_string('invalidgroup', 'local_datacurso_heatmap')];
        }
    }
}
