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

namespace local_datacurso_heatmap\local\ai;

use local_datacurso_heatmap\local\availability;
use local_datacurso_heatmap\local\logstore;
use local_datacurso_heatmap\local\view_state;
use local_datacurso_heatmap\local\names;
use local_datacurso_heatmap\output\report_page;

/**
 * One AI request on a course report: the access checks and the filters, read exactly like the
 * report page reads them.
 *
 * Opening a request checks, on its own and without trusting the caller: the course exists, the
 * current user holds `local/datacurso_heatmap:viewreport` in it, the heatmap is available for the
 * course and the administrator allowed the AI analysis ({@see ai_access}). The filters go through
 * {@see view_state::from_array()}, the same normalisation the screen uses: an invalid range or
 * group falls back to the tab's default and is reported as a notice, and a separate-groups viewer
 * without any group gets no data at all.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class course_request {
    /** @var view_state Resolved filters. */
    private view_state $state;

    /** @var string Report tab whose filters this request uses. */
    private string $tab;

    /** @var response Response being built. */
    private response $response;

    /**
     * Use {@see self::open()}.
     *
     * @param view_state $state Resolved filters.
     * @param string $tab Report tab.
     * @param response $response Response being built.
     */
    private function __construct(view_state $state, string $tab, response $response) {
        $this->state = $state;
        $this->tab = $tab;
        $this->response = $response;
    }

    /**
     * Check access and resolve the filters of one report tab.
     *
     * @param int $courseid Course id.
     * @param string $tab Report tab ({@see view_state::TABS} key) whose filters are used.
     * @param array $filters Filters without the tab prefix: from, to, groupid, cohort, metric,
     *      comparefrom, compareto. Absent or empty means the tab's default.
     * @return self
     * @throws \moodle_exception When the user may not see the report or use the AI analysis.
     */
    public static function open(int $courseid, string $tab, array $filters): self {
        $course = get_course($courseid);
        $context = \context_course::instance($courseid);
        require_capability('local/datacurso_heatmap:viewreport', $context);
        availability::require_enabled($courseid, (int) $course->category);
        ai_access::require_course();

        $raw = self::raw_params($tab, $filters);
        $state = view_state::from_array($course, $raw);
        $resolved = $state->tab($tab);
        $response = new response();
        $response->set_course($courseid, names::course($course));
        $response->set_period($resolved['dates']);
        $response->set_group($resolved['group']);
        $cohort = $resolved['cohort'];
        if ($cohort !== null) {
            $response->set_cohort($cohort);
        }
        self::add_filter_notices($response, $resolved);
        if (!logstore::is_enabled()) {
            $response->add_notice('logstorepartial');
        }
        $request = new self($state, $tab, $response);
        $request->add_privacy_note();
        if ($state->group_empty($tab)) {
            $response->mark_noaccess();
        }
        return $request;
    }

    /**
     * The view_state params of one tab from unprefixed filters.
     *
     * @param string $tab Report tab.
     * @param array $filters Unprefixed filters.
     * @return array Param name => raw value.
     */
    private static function raw_params(string $tab, array $filters): array {
        $prefix = view_state::TABS[$tab];
        $raw = [];
        foreach (['from', 'to', 'groupid', 'cohort'] as $name) {
            if (isset($filters[$name]) && $filters[$name] !== '') {
                $raw[$prefix . $name] = $filters[$name];
            }
        }
        foreach (['metric', 'comparefrom', 'compareto'] as $name) {
            if (isset($filters[$name]) && $filters[$name] !== '') {
                $raw[$name] = $filters[$name];
            }
        }
        return $raw;
    }

    /**
     * Notices for filters the report replaced: an invalid range or group, or a range clamped to
     * the tab's maximum.
     *
     * @param response $response Response.
     * @param array $resolved {@see view_state::tab()}.
     * @return void
     */
    private static function add_filter_notices(response $response, array $resolved): void {
        if ($resolved['dateserror'] !== '') {
            $response->add_notice('invaliddates');
        }
        if (!empty($resolved['dates']['clamped'])) {
            $response->add_notice('rangeclamped');
        }
        if ($resolved['grouperror'] !== '') {
            $response->add_notice('invalidgroup');
        }
    }

    /**
     * The consent note the teacher sees under the filters, when students are left out.
     *
     * @return void
     */
    private function add_privacy_note(): void {
        if ($this->noaccess()) {
            return;
        }
        $note = report_page::privacy_note((int) $this->course()->id, $this->groupid());
        if ($note === null) {
            return;
        }
        $this->response->add_notice('consentexcluded');
        $this->response->set_privacy_note($note['text']);
    }

    /**
     * The resolved filters.
     *
     * @return view_state
     */
    public function state(): view_state {
        return $this->state;
    }

    /**
     * The resolved filters of this request's tab.
     *
     * @return array {@see view_state::tab()}.
     */
    public function tab(): array {
        return $this->state->tab($this->tab);
    }

    /**
     * Course record.
     *
     * @return \stdClass
     */
    public function course(): \stdClass {
        return $this->state->course();
    }

    /**
     * Resolved group id (0 = whole course).
     *
     * @return int
     */
    public function groupid(): int {
        return (int) $this->tab()['group']['groupid'];
    }

    /**
     * Resolved cohort ('all' for a tab without one).
     *
     * @return string
     */
    public function cohort(): string {
        $cohort = $this->tab()['cohort'];
        if ($cohort === null) {
            return 'all';
        }
        return $cohort;
    }

    /**
     * Whether the viewer may see no data at all (separate groups without any membership).
     *
     * @return bool
     */
    public function noaccess(): bool {
        return $this->state->group_empty($this->tab);
    }

    /**
     * The response being built.
     *
     * @return response
     */
    public function response(): response {
        return $this->response;
    }
}
