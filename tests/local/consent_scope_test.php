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

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/consent_fixtures.php');

/**
 * The consent gate limited to selected courses and categories.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\consent
 * @covers \local_datacurso_heatmap\local\trackable
 */
final class consent_scope_test extends \advanced_testcase {
    use \local_datacurso_heatmap\consent_fixtures;

    protected function setUp(): void {
        parent::setUp();
        consent::reset_cache();
        availability::reset_cache();
    }

    protected function tearDown(): void {
        consent::reset_cache();
        availability::reset_cache();
        parent::tearDown();
    }

    /**
     * Gate off: everyone is tracked in every course, whatever scope is stored.
     *
     * @return void
     */
    public function test_off_tracks_everyone(): void {
        $this->resetAfterTest();
        $inside = $this->getDataGenerator()->create_course();
        $outside = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $this->set_consent_scope('selected', [(int) $inside->id]);

        $this->assertTrue(consent::is_consented((int) $user->id, (int) $inside->id, (int) $inside->category));
        $this->assertTrue(consent::is_consented((int) $user->id, (int) $outside->id, (int) $outside->category));
        $this->assertSame(['1=1', []], consent::sql_filter('u.id', 'c.id'));
        $this->assertSame('', consent::fingerprint());
    }

    /**
     * Site scope (default): consent is required in every course and the SQL ignores the course.
     *
     * @return void
     */
    public function test_site_scope_same_as_before(): void {
        $this->resetAfterTest();
        $first = $this->getDataGenerator()->create_course();
        $second = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $version = $this->create_consent_policy();
        $this->enable_consent('required', (int) $version->get('policyid'));

        $this->assertSame('site', consent::scope());
        $this->assertTrue(consent::applies_to((int) $first->id, (int) $first->category));
        $this->assertFalse(consent::is_consented((int) $user->id, (int) $first->id, (int) $first->category));
        $this->assertFalse(consent::is_consented((int) $user->id, (int) $second->id));
        [$sql] = consent::sql_filter('u.id', 'c.id');
        $this->assertStringStartsWith('u.id IN (', $sql);
        $this->assertStringNotContainsString('c.id', $sql);
    }

    /**
     * A selected course requires consent inside only; other courses track without asking.
     *
     * @return void
     */
    public function test_selected_course_requires_consent_only_inside(): void {
        $this->resetAfterTest();
        $inside = $this->getDataGenerator()->create_course();
        $outside = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $version = $this->create_consent_policy();
        $this->enable_consent('required', (int) $version->get('policyid'));
        $this->set_consent_scope('selected', [(int) $inside->id]);

        $this->assertSame('selected', consent::scope());
        $this->assertFalse(consent::is_consented((int) $user->id, (int) $inside->id, (int) $inside->category));
        $this->assertTrue(consent::is_consented((int) $user->id, (int) $outside->id, (int) $outside->category));
        $this->assertTrue(trackable::is_trackable((int) $user->id, (int) $outside->id));
        $this->assertFalse(trackable::is_trackable((int) $user->id, (int) $inside->id));

        $this->accept_policy($version->get('id'), (int) $user->id);
        $this->assertTrue(consent::is_consented((int) $user->id, (int) $inside->id));
    }

    /**
     * A selected category brings in its own courses and those of its subcategories.
     *
     * @return void
     */
    public function test_selected_category_includes_subcategories(): void {
        $this->resetAfterTest();
        $parent = $this->getDataGenerator()->create_category();
        $child = $this->getDataGenerator()->create_category(['parent' => $parent->id]);
        $sibling = $this->getDataGenerator()->create_category();
        $direct = $this->getDataGenerator()->create_course(['category' => $parent->id]);
        $nested = $this->getDataGenerator()->create_course(['category' => $child->id]);
        $outside = $this->getDataGenerator()->create_course(['category' => $sibling->id]);
        $version = $this->create_consent_policy();
        $this->enable_consent('required', (int) $version->get('policyid'));
        $this->set_consent_scope('selected', [], [(int) $parent->id]);

        $this->assertTrue(consent::applies_to((int) $direct->id, (int) $direct->category));
        $this->assertTrue(consent::applies_to((int) $nested->id, (int) $nested->category));
        $this->assertFalse(consent::applies_to((int) $outside->id, (int) $outside->category));
        // Without a category the course's own category is looked up.
        $this->assertTrue(consent::applies_to((int) $nested->id, null));
        $this->assertFalse(consent::applies_to((int) $outside->id, null));
    }

    /**
     * Selected with nothing chosen behaves as the whole site (the protective side).
     *
     * @return void
     */
    public function test_empty_selection_falls_back_to_site(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $version = $this->create_consent_policy();
        $this->enable_consent('required', (int) $version->get('policyid'));
        $this->set_consent_scope('selected');

        $this->assertSame('site', consent::scope());
        $this->assertTrue(consent::applies_to((int) $course->id, (int) $course->category));
        $this->assertFalse(consent::is_consented((int) $user->id, (int) $course->id, (int) $course->category));
    }

    /**
     * is_consented() and sql_filter() agree for every mode, scope and answer, course by course.
     *
     * @dataProvider parity_provider
     * @param string $mode Consent mode.
     * @param string $scope 'site', 'course' or 'category'.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('parity_provider')]
    public function test_sql_filter_parity(string $mode, string $scope): void {
        global $DB;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $category = $generator->create_category();
        $subcategory = $generator->create_category(['parent' => $category->id]);
        $courses = [
            $generator->create_course(['category' => $subcategory->id]),
            $generator->create_course(),
            $generator->create_course(),
        ];
        $version = $this->create_consent_policy();
        $never = $generator->create_user();
        $declined = $generator->create_user();
        $accepted = $generator->create_user();
        $this->accept_policy($version->get('id'), (int) $accepted->id);
        $this->decline_policy($version->get('id'), (int) $declined->id);
        $this->enable_consent($mode, (int) $version->get('policyid'));
        if ($scope === 'course') {
            $this->set_consent_scope('selected', [(int) $courses[1]->id]);
        } else if ($scope === 'category') {
            $this->set_consent_scope('selected', [], [(int) $category->id]);
        }

        $userids = [(int) $never->id, (int) $declined->id, (int) $accepted->id];
        $courseids = array_map(fn($course) => (int) $course->id, $courses);
        $php = [];
        foreach ($courses as $course) {
            foreach ($userids as $userid) {
                if (consent::is_consented($userid, (int) $course->id, (int) $course->category)) {
                    $php[] = $course->id . ':' . $userid;
                }
            }
        }
        [$usql, $uparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'pu');
        [$csql, $cparams] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'pc');
        [$fsql, $fparams] = consent::sql_filter('u.id', 'c.id');
        $rows = $DB->get_records_sql(
            "SELECT " . $DB->sql_concat('c.id', "':'", 'u.id') . " AS pair
               FROM {course} c
               JOIN {user} u ON u.id $usql
              WHERE c.id $csql AND $fsql",
            $uparams + $cparams + $fparams
        );
        $sql = array_keys($rows);
        sort($php);
        sort($sql);

        $this->assertSame($php, $sql);
        // Out of scope everyone is tracked, so the selected scopes always track more pairs.
        $this->assertNotEmpty($php);
    }

    /**
     * Every mode x scope pair.
     *
     * @return array
     */
    public static function parity_provider(): array {
        $cases = [];
        foreach (['required', 'objection'] as $mode) {
            foreach (['site', 'course', 'category'] as $scope) {
                $cases["$mode, $scope"] = [$mode, $scope];
            }
        }
        return $cases;
    }

    /**
     * The fingerprint changes with the scope and its selection, so prepared views are rebuilt.
     *
     * @return void
     */
    public function test_fingerprint_changes_with_scope(): void {
        $this->resetAfterTest();
        $first = $this->getDataGenerator()->create_course();
        $second = $this->getDataGenerator()->create_course();
        $version = $this->create_consent_policy();
        $this->enable_consent('required', (int) $version->get('policyid'));
        $site = consent::fingerprint();

        $this->set_consent_scope('selected', [(int) $first->id]);
        $one = consent::fingerprint();
        $this->set_consent_scope('selected', [(int) $first->id, (int) $second->id]);
        $two = consent::fingerprint();
        $this->set_consent_scope('site');

        $this->assertNotSame($site, $one);
        $this->assertNotSame($one, $two);
        $this->assertSame($site, consent::fingerprint());
    }

    /**
     * Site scope decides applies_to() without any database read.
     *
     * @return void
     */
    public function test_site_scope_costs_zero_reads(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $version = $this->create_consent_policy();
        $this->enable_consent('required', (int) $version->get('policyid'));
        consent::scope();

        $reads = $DB->perf_get_reads();
        $this->assertTrue(consent::applies_to((int) $course->id, null));
        $this->assertSame($reads, $DB->perf_get_reads());
    }
}
