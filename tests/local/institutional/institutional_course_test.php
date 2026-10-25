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

namespace local_datacurso_heatmap\local\institutional;

use local_datacurso_heatmap\local\availability;
use local_datacurso_heatmap\local\consent;
use local_datacurso_heatmap\local\findings;
use local_datacurso_heatmap\local\population;
use local_datacurso_heatmap\local\report;
use local_datacurso_heatmap\local\viewkey;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../../fixtures/consent_fixtures.php');

/**
 * Per-course institutional stats (institutional-view R2, R3, R5, R11): the status taxonomy, the
 * additive activity numbers and the shared cold rule, built from one 60-day scan.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\institutional\course_stats
 */
final class institutional_course_test extends \advanced_testcase {
    use \local_datacurso_heatmap\consent_fixtures;

    protected function setUp(): void {
        parent::setUp();
        population::reset_cache();
        consent::reset_cache();
        availability::reset_cache();
        report::reset_request_cache();
    }

    protected function tearDown(): void {
        population::reset_cache();
        consent::reset_cache();
        availability::reset_cache();
        parent::tearDown();
    }

    /**
     * Status cases: [tracked, inperiod, population, excluded, activeusers, expected].
     *
     * @return array
     */
    public static function status_provider(): array {
        return [
            'availability off wins over everything' => [false, false, 0, 0, 0, 'notracked'],
            'availability off with students' => [false, true, 10, 0, 5, 'notracked'],
            'out of period' => [true, false, 10, 0, 5, 'outofperiod'],
            'nobody enrolled' => [true, true, 0, 0, 0, 'nostudents'],
            'everybody declined' => [true, true, 0, 2, 0, 'privacy'],
            'consent took it under k' => [true, true, 4, 2, 3, 'privacy'],
            'small course' => [true, true, 4, 0, 3, 'fewstudents'],
            'no activity at k' => [true, true, 5, 0, 0, 'noactivity'],
            'active, excluded irrelevant at k' => [true, true, 5, 3, 1, 'active'],
        ];
    }

    /**
     * Exactly one status per course, first match wins (R2).
     *
     * Case: MDL-UNIT-036.
     *
     * @dataProvider status_provider
     * @param bool $tracked Availability on.
     * @param bool $inperiod Course in period.
     * @param int $population Trackable population.
     * @param int $excluded Consent-excluded count.
     * @param int $active Active users.
     * @param string $expected Expected status.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('status_provider')]
    public function test_status_table(
        bool $tracked,
        bool $inperiod,
        int $population,
        int $excluded,
        int $active,
        string $expected
    ): void {
        $this->assertSame($expected, course_stats::status($tracked, $inperiod, $population, $excluded, $active, 5));
        $this->assertContains($expected, course_stats::STATUSES);
    }

    /**
     * Hidden, not yet started and already ended courses are out of period.
     *
     * Case: MDL-UNIT-036.
     */
    public function test_in_period(): void {
        $window = ['start' => 1000 * DAYSECS, 'end' => 1030 * DAYSECS];
        $course = (object) ['visible' => 1, 'startdate' => 900 * DAYSECS, 'enddate' => 0];
        $this->assertTrue(course_stats::in_period($course, $window));
        $this->assertFalse(course_stats::in_period((object) (['visible' => 0] + (array) $course), $window));
        $this->assertFalse(course_stats::in_period((object) (['startdate' => 1030 * DAYSECS] + (array) $course), $window));
        $this->assertFalse(course_stats::in_period((object) (['enddate' => 999 * DAYSECS] + (array) $course), $window));
        $this->assertTrue(course_stats::in_period((object) (['enddate' => 1001 * DAYSECS] + (array) $course), $window));
    }

    /**
     * Active users are distinct trackable students with any view, time or click in the window.
     *
     * Case: MDL-UNIT-036.
     * Case: MDL-UNIT-037.
     */
    public function test_active_course_counts_active_users_and_reach(): void {
        $this->resetAfterTest();
        [$course, $cmid] = $this->course_with_page();
        $students = $this->students($course, 6);
        $today = $this->utc_day(0);
        $this->daily($course->id, $students[0], $cmid, $today, ['views' => 3]);
        $this->daily($course->id, $students[1], $cmid, $today, ['seconds' => 40]);
        $this->daily($course->id, $students[2], 0, $today, ['clicks' => 1]);
        $this->daily($course->id, $students[3], $cmid, $today, []);

        $stats = course_stats::build($course, \core_date::get_server_timezone_object());

        $last = $stats['last30'];
        $this->assertSame('active', $last['status']);
        $this->assertSame(6, $last['population']);
        $this->assertSame(3, $last['activeusers']);
        $this->assertSame(50.0, $last['reachpct']);
        $this->assertSame(1, $last['trackablecms']);
        $this->assertSame('noactivity', $stats['prev30']['status']);
        $this->assertSame(0, $stats['prev30']['activeusers']);
    }

    /**
     * One scan feeds both windows: a prev-only row never reaches last30, and vice versa.
     */
    public function test_prev_and_last_split_from_one_scan(): void {
        $this->resetAfterTest();
        [$course, $cmid] = $this->course_with_page();
        $students = $this->students($course, 5);
        $this->daily($course->id, $students[0], $cmid, $this->utc_day(45), ['views' => 2]);
        $this->daily($course->id, $students[1], $cmid, $this->utc_day(44), ['views' => 1]);
        $this->daily($course->id, $students[2], $cmid, $this->utc_day(1), ['views' => 1]);
        $this->daily($course->id, $students[3], $cmid, $this->utc_day(90), ['views' => 9]);

        $stats = course_stats::build($course, \core_date::get_server_timezone_object());

        $this->assertSame(1, $stats['last30']['activeusers']);
        $this->assertSame(20.0, $stats['last30']['reachpct']);
        $this->assertSame(2, $stats['prev30']['activeusers'], 'The 90-day-old row is outside both windows.');
    }

    /**
     * A student who is not trackable (a teacher) never counts, nor does an unknown cmid.
     *
     * Case: MDL-UNIT-036.
     */
    public function test_untrackable_users_and_stale_cms_are_ignored(): void {
        $this->resetAfterTest();
        [$course, $cmid] = $this->course_with_page();
        $students = $this->students($course, 5);
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $today = $this->utc_day(0);
        $this->daily($course->id, (int) $teacher->id, $cmid, $today, ['views' => 5]);
        $this->daily($course->id, $students[0], 999999, $today, ['views' => 5]);

        $stats = course_stats::build($course, \core_date::get_server_timezone_object());

        $this->assertSame('noactivity', $stats['last30']['status']);
        $this->assertSame(5, $stats['last30']['population']);
    }

    /**
     * Availability off: notracked in both windows, with no numbers at all.
     *
     * Case: MDL-UNIT-036.
     * Case: MDL-INT-012.
     */
    public function test_disabled_course_is_notracked_without_numbers(): void {
        $this->resetAfterTest();
        [$course] = $this->course_with_page();
        $this->students($course, 6);
        set_config('coursemode', 'hide', 'local_datacurso_heatmap');
        set_config('courseids', (string) $course->id, 'local_datacurso_heatmap');
        availability::reset_cache();

        $stats = course_stats::build($course, \core_date::get_server_timezone_object());

        $this->assertSame(['status' => 'notracked'], $stats['last30']);
        $this->assertSame(['status' => 'notracked'], $stats['prev30']);
    }

    /**
     * A hidden course is out of period, with no numbers.
     *
     * Case: MDL-UNIT-036.
     */
    public function test_hidden_course_is_out_of_period(): void {
        $this->resetAfterTest();
        [$course] = $this->course_with_page(['visible' => 0]);
        $this->students($course, 6);

        $stats = course_stats::build($course, \core_date::get_server_timezone_object());

        $this->assertSame(['status' => 'outofperiod'], $stats['last30']);
    }

    /**
     * Scenario "consent drives privacy, not noactivity": 6 enrolled, 2 declined, k=5, no views.
     *
     * Case: MDL-UNIT-036.
     */
    public function test_consent_under_k_is_privacy_not_noactivity(): void {
        $this->resetAfterTest();
        [$course] = $this->course_with_page();
        $students = $this->students($course, 6);
        $version = $this->create_consent_policy();
        $this->decline_policy($version->get('id'), $students[0]);
        $this->decline_policy($version->get('id'), $students[1]);
        $this->enable_consent('objection', (int) $version->get('policyid'));

        $stats = course_stats::build($course, \core_date::get_server_timezone_object());

        $this->assertSame(['status' => 'privacy'], $stats['last30']);
        $this->assertSame(['status' => 'privacy'], $stats['prev30']);
    }

    /**
     * A course under k keeps only its status: no population, no reach, no cold list.
     *
     * Case: MDL-UNIT-036.
     */
    public function test_few_students_payload_has_no_numbers(): void {
        $this->resetAfterTest();
        [$course, $cmid] = $this->course_with_page();
        $students = $this->students($course, 3);
        $this->daily($course->id, $students[0], $cmid, $this->utc_day(0), ['views' => 3]);

        $stats = course_stats::build($course, \core_date::get_server_timezone_object());

        $this->assertSame(['status' => 'fewstudents'], $stats['last30']);
    }

    /**
     * R11: no key anywhere in either payload names a user.
     *
     * Case: MDL-INT-039.
     * Case: MDL-INT-057.
     */
    public function test_payload_has_no_userids(): void {
        $this->resetAfterTest();
        [$course, $cms, $window] = $this->cold_fixture();

        $stats = course_stats::build($course, \core_date::get_server_timezone_object());

        $this->assertNotEmpty($stats['last30']['cold']);
        $this->assertSame([], $this->user_keys($stats));
    }

    /**
     * R5 parity: the build flags the same cmids with the same pct as the teacher findings.
     *
     * Case: MDL-UNIT-037.
     */
    public function test_cold_parity_with_findings(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$course, $cms, $window] = $this->cold_fixture();

        $stats = course_stats::build($course, \core_date::get_server_timezone_object());
        $findings = array_column(array_filter(
            findings::compute($course, $window['start'], $window['end']),
            fn(array $f): bool => $f['type'] === findings::TYPE_COLD_ACTIVITY
        ), 'value', 'cmid');

        $last = $stats['last30'];
        $this->assertSame($findings, array_column($last['cold'], 'pct', 'cmid'));
        $this->assertSame([$cms[2]], array_column($last['cold'], 'cmid'));
        $this->assertSame('page', $last['cold'][0]['modname']);
        $this->assertNotSame('', $last['cold'][0]['name']);
        $this->assertSame(1, $last['coldcount']);
        $this->assertSame(4, $last['trackablecms']);
        $this->assertSame(['page' => ['cms' => 4, 'cold' => 1]], $last['bymod']);
    }

    /**
     * Five students, four pages, all activity today: views 20 / 10 / 2 / 10, so only the third
     * page (20% of the median) is cold.
     *
     * @return array{0:\stdClass,1:int[],2:array{start:int,end:int}} Course, cmids, last30 window.
     */
    private function cold_fixture(): array {
        [$course, $first] = $this->course_with_page();
        $cms = [$first];
        foreach (range(1, 3) as $unused) {
            $cms[] = (int) $this->getDataGenerator()->create_module('page', ['course' => $course->id])->cmid;
        }
        $today = $this->utc_day(0);
        foreach ($this->students($course, 5) as $i => $userid) {
            foreach ([4, 2, $i === 0 ? 2 : 0, 2] as $n => $views) {
                $this->daily($course->id, $userid, $cms[$n], $today, ['views' => $views]);
            }
        }
        $window = viewkey::window($course, 'last30', \core_date::get_server_timezone_object());
        return [$course, $cms, $window];
    }

    /**
     * Every array key, at any depth, that mentions a user.
     *
     * @param array $data Payload.
     * @return string[]
     */
    private function user_keys(array $data): array {
        $found = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && stripos($key, 'user') !== false && $key !== 'activeusers') {
                $found[] = $key;
            }
            if (is_array($value)) {
                $found = array_merge($found, $this->user_keys($value));
            }
        }
        return $found;
    }

    /**
     * A course that started 90 days ago, with one page.
     *
     * @param array $record Extra course fields.
     * @return array{0:\stdClass,1:int} Course and the page cmid.
     */
    private function course_with_page(array $record = []): array {
        $course = $this->getDataGenerator()->create_course($record + ['startdate' => time() - 90 * DAYSECS]);
        $cmid = (int) $this->getDataGenerator()->create_module('page', ['course' => $course->id])->cmid;
        return [get_course($course->id), $cmid];
    }

    /**
     * Enrol $n students.
     *
     * @param \stdClass $course Course.
     * @param int $n How many.
     * @return int[] Their ids.
     */
    private function students(\stdClass $course, int $n): array {
        $ids = [];
        for ($i = 0; $i < $n; $i++) {
            $user = $this->getDataGenerator()->create_user();
            $this->getDataGenerator()->enrol_user($user->id, $course->id, 'student');
            $ids[] = (int) $user->id;
        }
        return $ids;
    }

    /**
     * Midnight UTC, $daysago days ago (the daily table's own day key).
     *
     * @param int $daysago Days before today.
     * @return int
     */
    private function utc_day(int $daysago): int {
        $now = time();
        return $now - ($now % DAYSECS) - $daysago * DAYSECS;
    }

    /**
     * Insert one daily row.
     *
     * @param int $courseid Course id.
     * @param int $userid User id.
     * @param int $cmid Cm id, 0 for the course page.
     * @param int $day Day key.
     * @param array $values views/seconds/clicks overrides.
     * @return void
     */
    private function daily(int $courseid, int $userid, int $cmid, int $day, array $values): void {
        global $DB;
        $DB->insert_record('local_datacurso_heatmap_daily', (object) ($values + [
            'courseid' => $courseid, 'cmid' => $cmid, 'userid' => $userid, 'day' => $day,
            'clicks' => 0, 'seconds' => 0, 'maxscroll' => 0, 'views' => 0,
            'rageclicks' => 0, 'deadclicks' => 0, 'timemodified' => time(),
        ]));
    }
}
