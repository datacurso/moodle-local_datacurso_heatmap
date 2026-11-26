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

namespace local_datacurso_heatmap\admin;

use local_datacurso_heatmap\local\config;

/**
 * Tests for {@see setting_availability} (design: Course/category availability).
 *
 * Convention (see {@see \local_datacurso_heatmap\admin\admin_setting_health_test}):
 * `\admin_setting` is only defined once `lib/adminlib.php` is included, which is NOT part of
 * Moodle's normal PHPUnit bootstrap.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\admin\setting_availability
 */
final class admin_setting_availability_test extends \advanced_testcase {
    public static function setUpBeforeClass(): void {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        parent::setUpBeforeClass();
    }

    /**
     * construct() and is_related() never touch the database.
     */
    public function test_construct_and_is_related_are_db_free(): void {
        global $DB;
        $this->resetAfterTest();
        $dbman = $DB->get_manager();
        $dbman->drop_table(new \xmldb_table('local_datacurso_heatmap_state'));

        try {
            $setting = $this->make_setting('course');

            $this->assertTrue($setting->is_related('courseavailability'));
            // The interface language during PHPUnit is English (the ES string, e.g. "Disponibilidad
            // por curso", is only what an es-locale admin would actually search for); match against
            // the real loaded visiblename/description instead of hardcoding a language.
            $this->assertTrue($setting->is_related('availability by course'));
            $this->assertFalse($setting->is_related('some unrelated search term'));
        } finally {
            $this->restore_table_from_install_xml('local_datacurso_heatmap_state');
        }
    }

    /**
     * is_related() never matches the stored id CSV (design: "never the id CSV").
     */
    public function test_is_related_never_matches_the_id_list(): void {
        $this->resetAfterTest();
        set_config('courseids', '5,9', 'local_datacurso_heatmap');
        $setting = $this->make_setting('course');

        $this->assertFalse($setting->is_related('5,9'));
        $this->assertFalse($setting->is_related('9'));
    }

    /**
     * get_setting() returns null before the setting is ever written (design: get_setting()).
     */
    public function test_get_setting_returns_null_before_any_write(): void {
        $this->resetAfterTest();
        // A fresh PHPUnit site install already runs admin_apply_default_settings() for every
        // settings.php-declared setting (unlike an existing site gaining a new setting later, which
        // shows the upgradesettings.php prompt instead), so 'coursemode'/'courseids' are NOT truly
        // unset by the time this test runs. Force the pre-feature state explicitly.
        unset_config('coursemode', 'local_datacurso_heatmap');
        unset_config('courseids', 'local_datacurso_heatmap');
        $setting = $this->make_setting('course');

        $this->assertNull($setting->get_setting());
    }

    /**
     * get_defaultsetting() is 'all' with no ids, matching availability::rules()'s own fallback.
     */
    public function test_get_defaultsetting(): void {
        $this->resetAfterTest();
        $setting = $this->make_setting('category');

        $this->assertSame(['mode' => 'all', 'ids' => []], $setting->get_defaultsetting());
    }

    /**
     * An invalid mode is rejected and nothing is written.
     */
    public function test_write_setting_rejects_an_invalid_mode(): void {
        $this->resetAfterTest();
        $setting = $this->make_setting('course');
        // A fresh PHPUnit site already has the installed default ('all') applied; assert the
        // rejected write leaves it UNCHANGED, rather than assuming a false/unset baseline.
        $before = get_config('local_datacurso_heatmap', 'coursemode');

        $error = $setting->write_setting(['mode' => 'bogus', 'ids' => []]);

        $this->assertNotSame('', $error);
        $this->assertSame($before, get_config('local_datacurso_heatmap', 'coursemode'));
    }

    /**
     * "only" mode with an empty id list is rejected (spec: "Empty only-list rejected").
     *
     * Case: MDL-INT-048.
     * Case: MDL-E2E-003.
     */
    public function test_write_setting_rejects_only_mode_with_no_ids(): void {
        $this->resetAfterTest();
        $setting = $this->make_setting('course');
        $before = get_config('local_datacurso_heatmap', 'coursemode');

        $error = $setting->write_setting(['mode' => 'only', 'ids' => []]);

        $this->assertNotSame('', $error);
        $this->assertSame($before, get_config('local_datacurso_heatmap', 'coursemode'));
    }

    /**
     * More than MAX_IDS ids is rejected.
     *
     * Case: MDL-INT-048.
     */
    public function test_write_setting_rejects_too_many_ids(): void {
        $this->generate_courses(2);
        $this->resetAfterTest();
        $setting = $this->make_setting('course');
        // Well clear of SITEID (1): write_setting() drops SITEID from the list BEFORE checking the
        // count, so a range starting at 1 silently loses one id and lands exactly AT the cap, not
        // over it.
        $toomany = range(1000, 1500);

        $error = $setting->write_setting(['mode' => 'hide', 'ids' => $toomany]);

        $this->assertNotSame('', $error);
    }

    /**
     * SITEID and a deleted/nonexistent course id are both silently dropped on save.
     *
     * Case: MDL-INT-048.
     */
    public function test_write_setting_drops_siteid_and_nonexistent_ids(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $setting = $this->make_setting('course');

        $error = $setting->write_setting(['mode' => 'hide', 'ids' => [SITEID, $course->id, 999999]]);

        $this->assertSame('', $error);
        // Note: parse_ids() always returns ints; the generator's course id is not guaranteed to already
        // be one.
        $this->assertSame([(int) $course->id], config::parse_ids((string) get_config('local_datacurso_heatmap', 'courseids')));
    }

    /**
     * A valid save writes both keys and each write leaves its own config_log row.
     *
     * Case: MDL-INT-048.
     */
    public function test_write_setting_persists_mode_and_ids_with_config_log_rows(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $setting = $this->make_setting('course');

        $error = $setting->write_setting(['mode' => 'only', 'ids' => [$course->id]]);

        $this->assertSame('', $error);
        $this->assertSame('only', get_config('local_datacurso_heatmap', 'coursemode'));
        // Note: parse_ids() always returns ints; the generator's course id is not guaranteed to already
        // be one.
        $this->assertSame([(int) $course->id], config::parse_ids((string) get_config('local_datacurso_heatmap', 'courseids')));

        $logged = $DB->get_records('config_log', ['plugin' => 'local_datacurso_heatmap', 'name' => 'coursemode']);
        $this->assertNotEmpty($logged);
        $logged = $DB->get_records('config_log', ['plugin' => 'local_datacurso_heatmap', 'name' => 'courseids']);
        $this->assertNotEmpty($logged);
    }

    /**
     * Ids are kept in storage even when the mode is 'all' (design: "The ids are kept even when the mode is all").
     */
    public function test_write_setting_keeps_ids_under_all_mode(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $setting = $this->make_setting('course');

        $error = $setting->write_setting(['mode' => 'all', 'ids' => [$course->id]]);

        $this->assertSame('', $error);
        // Note: parse_ids() always returns ints; the generator's course id is not guaranteed to already
        // be one.
        $this->assertSame([(int) $course->id], config::parse_ids((string) get_config('local_datacurso_heatmap', 'courseids')));
    }

    /**
     * output_html() renders the mode select with the stored mode selected and hides the picker under 'all'.
     */
    public function test_output_html_renders_the_mode_select_and_hidden_picker(): void {
        $this->resetAfterTest();
        $setting = $this->make_setting('course');

        $html = $setting->output_html(['mode' => 'all', 'ids' => []]);

        $this->assertStringContainsString('data-region="dchm-availability-card"', $html);
        $this->assertSame(3, preg_match_all('/<option value="(all|hide|only)"/', $html));
        $this->assertMatchesRegularExpression('/value="all"\s+selected/', $html);
        $this->assertMatchesRegularExpression('/data-region="dchm-availability-picker"[^>]*hidden/', $html);
    }

    /**
     * output_html() shows the error in the row when admin_get_root() has an error for this setting.
     */
    public function test_output_html_shows_the_error(): void {
        $this->resetAfterTest();
        $setting = $this->make_setting('course');
        $message = get_string('setting:availability:error:mode', 'local_datacurso_heatmap');
        admin_get_root(true)->errors[$setting->get_full_name()] = (object) ['error' => $message];

        $html = $setting->output_html(['mode' => 'bogus', 'ids' => []]);

        $this->assertStringContainsString('<span class="error">' . s($message), $html);
        admin_get_root(true);
    }

    /**
     * output_html() lists the category picker options with the stored ones marked selected.
     */
    public function test_output_html_marks_selected_categories(): void {
        $this->resetAfterTest();
        $category = \core_course_category::create(['name' => 'Test category']);
        $setting = $this->make_setting('category');

        $html = $setting->output_html(['mode' => 'hide', 'ids' => [$category->id]]);

        $this->assertStringContainsString('Test category', $html);
        $this->assertMatchesRegularExpression(
            '/value="' . $category->id . '"\s+selected/',
            $html
        );
    }

    /**
     * Build the setting under test.
     *
     * @param string $kind 'course' or 'category'.
     * @return setting_availability A fresh instance, as settings.php constructs it.
     */
    private function make_setting(string $kind): setting_availability {
        return new setting_availability(
            "local_datacurso_heatmap/{$kind}availability",
            get_string("setting:{$kind}availability", 'local_datacurso_heatmap'),
            get_string("setting:{$kind}availability_desc", 'local_datacurso_heatmap'),
            $kind
        );
    }

    /**
     * Create throwaway courses.
     *
     * @param int $count Number of throwaway courses to create (forces the course table to exist).
     */
    private function generate_courses(int $count): void {
        for ($i = 0; $i < $count; $i++) {
            $this->getDataGenerator()->create_course();
        }
    }

    /**
     * Recreate a plugin table from db/install.xml after a test intentionally dropped it.
     *
     * @param string $tablename Table name, without prefix.
     */
    private function restore_table_from_install_xml(string $tablename): void {
        global $DB;
        $dbman = $DB->get_manager();
        $table = new \xmldb_table($tablename);
        if ($dbman->table_exists($table)) {
            return;
        }
        $xmldbfile = new \xmldb_file(\core_component::get_component_directory('local_datacurso_heatmap') . '/db/install.xml');
        $xmldbfile->loadXMLStructure();
        $dbman->create_table($xmldbfile->getStructure()->getTable($tablename));
    }

    /**
     * Each card accepts up to 500 elements; one more is refused with the documented message.
     *
     * Case: MDL-INT-048.
     */
    public function test_write_setting_accepts_exactly_five_hundred_ids_and_names_the_cap(): void {
        $this->resetAfterTest();
        $setting = $this->make_setting('course');

        $this->assertSame('', $setting->write_setting(['mode' => 'hide', 'ids' => range(1000, 1499)]));
        $this->assertSame(
            get_string('setting:availability:error:toomany', 'local_datacurso_heatmap', 500),
            $setting->write_setting(['mode' => 'hide', 'ids' => range(1000, 1500)])
        );
    }

    /**
     * "Show only in selected" with an empty list shows the documented message, also when the only
     * listed elements no longer exist; "Hide in selected" with an empty list is saved and behaves
     * like "All".
     *
     * Case: MDL-INT-048.
     * Case: MDL-E2E-003.
     */
    public function test_empty_lists_follow_the_documented_rules(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $setting = $this->make_setting('course');
        $emptyonly = get_string('setting:availability:error:emptyonly', 'local_datacurso_heatmap');

        $this->assertSame($emptyonly, $setting->write_setting(['mode' => 'only', 'ids' => []]));
        $this->assertSame($emptyonly, $setting->write_setting(['mode' => 'only', 'ids' => [999998, 999999]]));

        $this->assertSame('', $setting->write_setting(['mode' => 'hide', 'ids' => []]));
        $this->assertSame('hide', get_config('local_datacurso_heatmap', 'coursemode'));
        \local_datacurso_heatmap\local\availability::reset_cache();
        $this->assertTrue(\local_datacurso_heatmap\local\availability::is_enabled((int) $course->id, (int) $course->category));
        $this->assertFalse(\local_datacurso_heatmap\local\availability::is_restricted());
    }
}
