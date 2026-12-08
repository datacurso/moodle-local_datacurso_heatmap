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

use local_datacurso_heatmap\local\config;
use local_datacurso_heatmap\output\report_page;

/**
 * The `meta` part every course answer for the AI carries: which course, period, group and level
 * the figures are about, how many students they count (the population, which is NOT the number of students
 * who took part), and why some figures may be missing.
 *
 * Never an identity: the population is a count, and it is 0 whenever it is under the minimum
 * group size (`suppressed` is then true and `minsize` says the floor, so the answer reads
 * "fewer than N students"). `notices` are short stable codes, documented in each function:
 * pending, suppressed, nodata, noaccess, consentexcluded, invaliddates, invalidgroup, rangeclamped,
 * logstorepartial, truncated, invalidcomparerange, previouspending, allstudentsfindings, nostudents, emptycohort,
 * calendarpartial, compareemptyside.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class response {
    /** @var array Fields of the meta structure. */
    private array $meta = [
        'courseid' => 0,
        'coursename' => '',
        'from' => '',
        'to' => '',
        'groupid' => 0,
        'groupname' => '',
        'cohort' => 'all',
        'population' => 0,
        'activestudents' => null,
        'suppressed' => false,
        'minsize' => 0,
        'pending' => false,
        'truncated' => false,
        'nodata' => false,
        'freshness' => '',
        'privacynote' => '',
        'message' => '',
    ];

    /** @var string[] Notice codes, in the order they were added. */
    private array $notices = [];

    /**
     * Start an empty response.
     */
    public function __construct() {
        $this->meta['minsize'] = config::min_cohort_size();
    }

    /**
     * Set the course.
     *
     * @param int $courseid Course id.
     * @param string $name Plain-text course name.
     * @return void
     */
    public function set_course(int $courseid, string $name): void {
        $this->meta['courseid'] = $courseid;
        $this->meta['coursename'] = $name;
    }

    /**
     * Set the period from a {@see \local_datacurso_heatmap\local\report::date_filters()} result.
     *
     * @param array $dates Resolved dates with `from` and `to`.
     * @return void
     */
    public function set_period(array $dates): void {
        $this->meta['from'] = (string) $dates['from'];
        $this->meta['to'] = (string) $dates['to'];
    }

    /**
     * Set the group from a {@see \local_datacurso_heatmap\local\report::group_filter()} result.
     *
     * @param array $group Resolved group with `groupid` and `groups`.
     * @return void
     */
    public function set_group(array $group): void {
        $groupid = (int) $group['groupid'];
        $this->meta['groupid'] = $groupid;
        if ($groupid > 0 && isset($group['groups'][$groupid])) {
            $this->meta['groupname'] = format_string($group['groups'][$groupid]->name, true, ['escape' => false]);
        }
    }

    /**
     * Set the grade level.
     *
     * @param string $cohort all, high or risk.
     * @return void
     */
    public function set_cohort(string $cohort): void {
        $this->meta['cohort'] = $cohort;
    }

    /**
     * Set the population the figures count. Under the minimum group size it is hidden.
     *
     * @param int $population Number of students.
     * @param bool $suppressed Whether the figures are suppressed under the minimum group size.
     * @return void
     */
    public function set_population(int $population, bool $suppressed): void {
        $hidden = $suppressed || $population < $this->meta['minsize'];
        if ($hidden && $population > 0) {
            $this->meta['population'] = 0;
            $this->meta['suppressed'] = true;
            $this->add_notice('suppressed');
            $this->set_message(get_string('ai:suppressed', 'local_datacurso_heatmap', $this->meta['minsize']));
            return;
        }
        $this->meta['population'] = $population;
    }

    /**
     * Whether the figures are suppressed under the minimum group size.
     *
     * @return bool
     */
    public function suppressed(): bool {
        return $this->meta['suppressed'];
    }

    /**
     * Mark that the viewer has no group access: no figure is returned at all.
     *
     * @return void
     */
    public function mark_noaccess(): void {
        $this->add_notice('noaccess');
        $this->set_message(get_string('errornogroupaccess', 'local_datacurso_heatmap'));
    }

    /**
     * Mark that some data is still being prepared: the answer says so instead of failing.
     *
     * @return void
     */
    public function mark_pending(): void {
        $this->meta['pending'] = true;
        $this->add_notice('pending');
        $this->set_message(get_string('ai:pending', 'local_datacurso_heatmap'));
    }

    /**
     * Whether some data is still being prepared.
     *
     * @return bool
     */
    public function pending(): bool {
        return $this->meta['pending'];
    }

    /**
     * Mark that the period has no student activity at all: the answer says so instead of listing 0 % for everything.
     *
     * Besides the flag, the answer states explicitly that no student was active (`activestudents` is 0), so the
     * population (the students the report counts) is never read as the students who took part.
     *
     * @return void
     */
    public function mark_nodata(): void {
        $this->meta['nodata'] = true;
        $this->meta['activestudents'] = 0;
        $this->add_notice('nodata');
        $this->set_message(get_string('ai:nodata', 'local_datacurso_heatmap'));
    }

    /**
     * Mark that one of the two compared periods has no students or no data: the change would only be growth
     * from (or a fall to) 0%, so the answer carries no activities or deltas.
     *
     * @return void
     */
    public function mark_compareemptyside(): void {
        $this->add_notice('compareemptyside');
        $this->set_message(get_string('ai:compareemptyside', 'local_datacurso_heatmap'));
    }

    /**
     * Mark that part of the calendar period was never measured: those hours and days are not "0 students".
     *
     * @return void
     */
    public function mark_calendar_partial(): void {
        $this->add_notice('calendarpartial');
        $this->set_message(get_string('ai:calendarpartial', 'local_datacurso_heatmap'));
    }

    /**
     * Mark that the course or group has no students to count: there are no figures, and nothing is said about activity.
     *
     * Not the same as {@see self::mark_nodata()}: there nobody took part, here nobody could.
     *
     * @return void
     */
    public function mark_nostudents(): void {
        $this->meta['activestudents'] = null;
        $this->add_notice('nostudents');
        $this->set_message(get_string('ai:nostudents', 'local_datacurso_heatmap'));
    }

    /**
     * Mark that the grade level asked for has nobody in it, although the course may have students and activity.
     *
     * @return void
     */
    public function mark_emptycohort(): void {
        $this->meta['activestudents'] = null;
        $this->add_notice('emptycohort');
        $this->set_message(get_string('ai:emptycohort', 'local_datacurso_heatmap'));
    }

    /**
     * Explain a population of 0 that is not hidden by the minimum group size: no students, or an empty grade level.
     *
     * Call it after {@see self::set_population()}, before looking at the activity.
     *
     * @return bool Whether the selection was empty and a notice was added.
     */
    public function mark_empty_population(): bool {
        if ($this->meta['suppressed'] || $this->meta['population'] > 0) {
            return false;
        }
        if ($this->meta['cohort'] === 'all') {
            $this->mark_nostudents();
        } else {
            $this->mark_emptycohort();
        }
        return true;
    }

    /**
     * Mark that the group asked for is not available, so the figures are not the figures of that group.
     *
     * @return void
     */
    public function mark_invalid_group(): void {
        $this->add_notice('invalidgroup');
        $name = $this->meta['groupname'];
        if ($name === '') {
            $name = get_string('ai:wholecourse', 'local_datacurso_heatmap');
        }
        $this->set_message(get_string('ai:invalidgroup', 'local_datacurso_heatmap', $name));
    }

    /**
     * Mark that a list was cut to its size limit.
     *
     * @return void
     */
    public function mark_truncated(): void {
        $this->meta['truncated'] = true;
        $this->add_notice('truncated');
    }

    /**
     * Cut a list to a size limit, marking the response as truncated when something was left out.
     *
     * @param array $items List.
     * @param int $limit Maximum number of items.
     * @return array
     */
    public function limit(array $items, int $limit): array {
        $list = array_values($items);
        if (count($list) <= $limit) {
            return $list;
        }
        $this->mark_truncated();
        return array_slice($list, 0, $limit);
    }

    /**
     * Set the consent note the teacher sees.
     *
     * @param string $text Note text.
     * @return void
     */
    public function set_privacy_note(string $text): void {
        $this->meta['privacynote'] = $text;
    }

    /**
     * Add a notice code once.
     *
     * @param string $code Notice code.
     * @return void
     */
    public function add_notice(string $code): void {
        if (!in_array($code, $this->notices, true)) {
            $this->notices[] = $code;
        }
    }

    /**
     * Notice codes added so far.
     *
     * @return string[]
     */
    public function notices(): array {
        return $this->notices;
    }

    /**
     * Set the short explanation of missing figures, keeping the first one set.
     *
     * @param string $message Message.
     * @return void
     */
    private function set_message(string $message): void {
        if ($this->meta['message'] === '') {
            $this->meta['message'] = $message;
        }
    }

    /**
     * The finished meta structure, with the data age of the views served in this request.
     *
     * @return array
     */
    public function export(): array {
        $meta = $this->meta;
        $meta['freshness'] = report_page::freshness_text();
        $meta['notices'] = $this->notices;
        return $meta;
    }
}
