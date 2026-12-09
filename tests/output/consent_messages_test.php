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

use local_datacurso_heatmap\local\consent;
use local_datacurso_heatmap\local\population;
use local_datacurso_heatmap\local\report;
use local_datacurso_heatmap\local\userdata;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/consent_fixtures.php');

/**
 * Consent messages (H10, H22): the report says when consent leaves students out, and the
 * existing-data card counts the affected students before the gate is saved.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\output\report_page
 * @covers \local_datacurso_heatmap\local\userdata
 */
final class consent_messages_test extends \advanced_testcase {
    use \local_datacurso_heatmap\consent_fixtures;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        population::reset_cache();
        consent::reset_cache();
        report::reset_request_cache();
    }

    protected function tearDown(): void {
        population::reset_cache();
        consent::reset_cache();
        parent::tearDown();
    }

    /**
     * With "Requires authorisation" and nobody accepted yet, the note names the cause and the map
     * says it is empty because of consent, instead of an unexplained grid of dashes.
     *
     * Case: MDL-INT-013.
     * Case: MDL-INT-050.
     * Case: MDL-E2E-004.
     */
    public function test_required_mode_explains_an_empty_report(): void {
        $this->setAdminUser();
        $version = $this->create_consent_policy(true, 0);
        $this->enable_consent('required', (int) $version->get('policyid'));
        $course = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        for ($i = 0; $i < 6; $i++) {
            $this->getDataGenerator()->create_and_enrol($course, 'student');
        }

        $note = report_page::privacy_note((int) $course->id, 0);

        $this->assertNotNull($note);
        $this->assertSame(get_string('privacy:excluded:required', 'local_datacurso_heatmap', 6), $note['text']);
        $this->assertTrue($note['emptyreport']);

        $page = new report_page($course, 'alcance', 'all', 0, [
            'start' => time() - 60, 'end' => time() + 60, 'rawfindings' => [], 'rawtrendfindings' => [],
            'rawcalendar' => null, 'rawcompare' => null,
        ]);
        $map = $page->map_context($this->renderer());
        $this->assertSame(get_string('consent:emptyreport', 'local_datacurso_heatmap'), $map['consentemptytext']);
        $this->assertSame('', $map['nostudentstext'], 'only one explanation of the empty map');
    }

    /**
     * Consent limited to one course: only that course's report shows the left-out note.
     *
     * @return void
     */
    public function test_note_only_in_courses_inside_the_scope(): void {
        $this->setAdminUser();
        $version = $this->create_consent_policy(true, 0);
        $this->enable_consent('required', (int) $version->get('policyid'));
        $inside = $this->getDataGenerator()->create_course();
        $outside = $this->getDataGenerator()->create_course();
        foreach ([$inside, $outside] as $course) {
            for ($i = 0; $i < 6; $i++) {
                $this->getDataGenerator()->create_and_enrol($course, 'student');
            }
        }
        $this->set_consent_scope('selected', [(int) $inside->id]);
        population::reset_cache();

        $this->assertNotNull(report_page::privacy_note((int) $inside->id, 0));
        $this->assertNull(report_page::privacy_note((int) $outside->id, 0));
    }

    /**
     * With "Notice + objection", the note says the left-out students objected.
     *
     * Case: MDL-INT-013.
     * Case: MDL-INT-050.
     */
    public function test_objection_mode_note_names_the_objection(): void {
        $this->setAdminUser();
        $version = $this->create_consent_policy(true, 0);
        $this->enable_consent('objection', (int) $version->get('policyid'));
        $course = $this->getDataGenerator()->create_course();
        $students = [];
        for ($i = 0; $i < 8; $i++) {
            $students[] = $this->getDataGenerator()->create_and_enrol($course, 'student');
        }
        $this->decline_policy((int) $version->get('id'), (int) $students[0]->id);
        $this->decline_policy((int) $version->get('id'), (int) $students[1]->id);
        population::reset_cache();

        $note = report_page::privacy_note((int) $course->id, 0);

        $this->assertSame(get_string('privacy:excluded:objection:few', 'local_datacurso_heatmap', 5), $note['text']);
        $this->assertFalse($note['emptyreport']);
    }

    /**
     * H22: while the gate is still off, the existing-data card already counts the students the
     * configured mode would leave out, instead of 0.
     *
     * Case: MDL-INT-016.
     */
    public function test_affected_count_is_known_before_the_gate_is_saved(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        foreach ([1, 2] as $index) {
            $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
            $DB->insert_record('local_datacurso_heatmap_daily', (object) [
                'courseid' => $course->id, 'cmid' => 0, 'userid' => $student->id, 'day' => $index * DAYSECS,
                'views' => 1, 'timemodified' => time(),
            ]);
        }
        set_config('consentmode', 'required', 'local_datacurso_heatmap');
        consent::reset_cache();

        $this->assertFalse(consent::is_active());
        $this->assertSame(2, userdata::count_not_consented_users());
    }

    /**
     * A renderer.
     *
     * @return \renderer_base
     */
    private function renderer(): \renderer_base {
        global $PAGE;
        return $PAGE->get_renderer('core');
    }

    /**
     * Without the consent switch, or without anybody left out, there is no note.
     *
     * Case: MDL-INT-050.
     */
    public function test_no_note_when_consent_is_off_or_nobody_is_left_out(): void {
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $students = [];
        for ($i = 0; $i < 5; $i++) {
            $students[] = $this->getDataGenerator()->create_and_enrol($course, 'student');
        }
        $this->assertNull(report_page::privacy_note((int) $course->id, 0), 'switch off');

        $version = $this->create_consent_policy(true, 0);
        $this->enable_consent('objection', (int) $version->get('policyid'));
        population::reset_cache();
        $this->assertNull(report_page::privacy_note((int) $course->id, 0), 'nobody objected');
    }

    /**
     * When only a few students are left out the note says "Fewer than N" instead of the exact
     * number, and with enough of them it gives the number.
     *
     * Case: MDL-INT-050.
     */
    public function test_small_exclusions_read_fewer_than_the_minimum(): void {
        $this->setAdminUser();
        $version = $this->create_consent_policy(true, 0);
        $this->enable_consent('objection', (int) $version->get('policyid'));
        $course = $this->getDataGenerator()->create_course();
        $students = [];
        for ($i = 0; $i < 12; $i++) {
            $students[] = $this->getDataGenerator()->create_and_enrol($course, 'student');
        }
        foreach (array_slice($students, 0, 6) as $student) {
            $this->decline_policy((int) $version->get('id'), (int) $student->id);
        }
        population::reset_cache();

        $note = report_page::privacy_note((int) $course->id, 0);

        $this->assertSame(get_string('privacy:excluded:objection', 'local_datacurso_heatmap', 6), $note['text']);
    }

    /**
     * One excluded student reads in the singular and several in the plural, in both modes and in
     * both languages.
     *
     * Case: MDL-INT-050.
     */
    public function test_one_excluded_student_reads_in_the_singular(): void {
        $this->setAdminUser();
        // A minimum group size of 1 is the only case where an exact count of one is shown.
        set_config('mincohortsize', 1, 'local_datacurso_heatmap');
        $version = $this->create_consent_policy(true, 0);
        $course = $this->getDataGenerator()->create_course();
        $students = [];
        for ($i = 0; $i < 3; $i++) {
            $students[] = $this->getDataGenerator()->create_and_enrol($course, 'student');
        }
        $this->enable_consent('objection', (int) $version->get('policyid'));
        $this->decline_policy((int) $version->get('id'), (int) $students[0]->id);
        population::reset_cache();
        $this->assertSame(
            get_string('privacy:excluded:objection:one', 'local_datacurso_heatmap'),
            report_page::privacy_note((int) $course->id, 0)['text']
        );

        $this->decline_policy((int) $version->get('id'), (int) $students[1]->id);
        population::reset_cache();
        $this->assertSame(
            get_string('privacy:excluded:objection', 'local_datacurso_heatmap', 2),
            report_page::privacy_note((int) $course->id, 0)['text']
        );

        foreach (['en' => 'One student is not included', 'es' => 'Un estudiante no se incluye'] as $lang => $start) {
            $string = [];
            include(__DIR__ . '/../../lang/' . $lang . '/local_datacurso_heatmap.php');
            foreach (['objection', 'required'] as $mode) {
                $this->assertStringStartsWith($start, $string['privacy:excluded:' . $mode . ':one'], "$lang $mode");
            }
        }
    }

    /**
     * The explanation that the report shows no figures because very few students consented is
     * given below the filters panel of every tab, without an exact small number.
     *
     * Case: MDL-INT-050.
     */
    public function test_empty_report_explanation_on_every_tab(): void {
        global $PAGE;
        $this->setAdminUser();
        $version = $this->create_consent_policy(true, 0);
        $this->enable_consent('required', (int) $version->get('policyid'));
        $course = $this->getDataGenerator()->create_course();
        for ($i = 0; $i < 3; $i++) {
            $this->getDataGenerator()->create_and_enrol($course, 'student');
        }

        $note = report_page::privacy_note((int) $course->id, 0);
        $explanation = get_string('consent:emptyreport', 'local_datacurso_heatmap');
        $this->assertSame($explanation, $note['emptytext']);
        $this->assertSame(get_string('privacy:excluded:required:few', 'local_datacurso_heatmap', 5), $note['text']);

        // Every tab renders the same filters panel with its own note, outside the folded part.
        $html = $PAGE->get_renderer('local_datacurso_heatmap')->render_from_template(
            'local_datacurso_heatmap/filterspanel',
            ['tabname' => 'findings', 'privacynote' => $note]
        );
        $this->assertStringContainsString(s($explanation), $html);
        $this->assertStringNotContainsString('3 students', $html);
    }

    /**
     * The note also carries a short count for the one-line legend (task 3457): the exact figure
     * only when it is large enough to name, "fewer than K" otherwise, and the cause of the mode.
     */
    public function test_note_has_a_short_text_for_the_legend(): void {
        $this->setAdminUser();
        $version = $this->create_consent_policy(true, 0);
        $this->enable_consent('required', (int) $version->get('policyid'));
        $many = $this->getDataGenerator()->create_course();
        $few = $this->getDataGenerator()->create_course();
        for ($i = 0; $i < 6; $i++) {
            $this->getDataGenerator()->create_and_enrol($many, 'student');
        }
        for ($i = 0; $i < 3; $i++) {
            $this->getDataGenerator()->create_and_enrol($few, 'student');
        }

        $this->assertSame(
            get_string('privacy:short:required', 'local_datacurso_heatmap', 6),
            report_page::privacy_note((int) $many->id, 0)['shorttext']
        );
        $this->assertSame(
            get_string('privacy:short:required:few', 'local_datacurso_heatmap', 5),
            report_page::privacy_note((int) $few->id, 0)['shorttext']
        );
        $this->assertStringNotContainsString('3', report_page::privacy_note((int) $few->id, 0)['shorttext']);
    }

    /**
     * The map's legend is one line: the contributing count, the short left-out count and an info
     * block (hidden until the icon is used) with the full privacy text and the change explanation.
     */
    public function test_map_legend_info_holds_the_full_text(): void {
        global $PAGE;
        $this->setAdminUser();
        $version = $this->create_consent_policy(true, 0);
        $this->enable_consent('required', (int) $version->get('policyid'));
        $course = $this->getDataGenerator()->create_course();
        for ($i = 0; $i < 6; $i++) {
            $this->getDataGenerator()->create_and_enrol($course, 'student');
        }
        $note = report_page::privacy_note((int) $course->id, 0);

        $page = new report_page($course, 'alcance', 'all', 0, [
            'start' => time() - 60, 'end' => time() + 60, 'rawfindings' => [], 'rawtrendfindings' => [],
            'rawcalendar' => null, 'rawcompare' => null,
            'mapfilters' => ['tabname' => 'map', 'privacynote' => $note],
        ]);
        $map = $page->map_context($this->renderer());

        $this->assertTrue($map['mapfilters']['privacyinlegend']);
        $info = $map['legendinfo'];
        $this->assertSame('dchm-legend-info-map', $info['id']);
        $this->assertSame($note['shorttext'], $info['excluded']);
        $this->assertSame($note['text'], $info['privacytext']);
        $this->assertNotEmpty($info['contributing']);

        $html = $PAGE->get_renderer('local_datacurso_heatmap')->render_from_template(
            'local_datacurso_heatmap/legend',
            $map
        );
        $this->assertStringContainsString('aria-expanded="false"', $html);
        $this->assertStringContainsString('aria-controls="dchm-legend-info-map"', $html);
        $this->assertStringContainsString(s($note['shorttext']), $html);
        $this->assertStringContainsString(s($note['text']), $html);
    }

    /**
     * Where the legend carries the privacy text, the filters panel does not repeat it, but the
     * explanation of an empty report stays visible.
     */
    public function test_filters_panel_skips_the_text_the_legend_carries(): void {
        global $PAGE;
        $note = ['text' => 'Privacy text.', 'shorttext' => 'Short.', 'emptytext' => 'Empty explanation.'];
        $html = $PAGE->get_renderer('local_datacurso_heatmap')->render_from_template(
            'local_datacurso_heatmap/filterspanel',
            ['tabname' => 'map', 'privacynote' => $note, 'privacyinlegend' => true]
        );
        $this->assertStringNotContainsString('Privacy text.', $html);
        $this->assertStringContainsString('Empty explanation.', $html);

        $html = $PAGE->get_renderer('local_datacurso_heatmap')->render_from_template(
            'local_datacurso_heatmap/filterspanel',
            ['tabname' => 'findings', 'privacynote' => $note]
        );
        $this->assertStringContainsString('Privacy text.', $html);
    }
}
