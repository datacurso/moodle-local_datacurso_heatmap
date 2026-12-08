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

namespace local_datacurso_heatmap\local\export;

use local_datacurso_heatmap\local\institutional\builder;
use local_datacurso_heatmap\local\institutional\rollup;
use local_datacurso_heatmap\local\snapshot;
use local_datacurso_heatmap\local\snapshot_pending;
use local_datacurso_heatmap\output\institutional_cards;

/**
 * {@see institutional_exporter} (institutional-view spec "export (MODIFIED) / Institutional
 * export"): serve-only (R9, never computes), anti-ranking sort (R8), and per-row suppression
 * (R2/R3).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\export\institutional_exporter
 */
final class institutional_exporter_test extends \advanced_testcase {
    /** @var string Adhoc task classname, matching {@see builder::queue()}. */
    private const ADHOC = '\\local_datacurso_heatmap\\task\\institutional_build_adhoc';

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * An aggregable window payload, as {@see \local_datacurso_heatmap\local\institutional\course_stats::build()} stores it.
     *
     * @param int $pop Population.
     * @param int $active Active users.
     * @return array
     */
    private static function agg(int $pop, int $active): array {
        return [
            'status' => $active > 0 ? 'active' : 'noactivity', 'population' => $pop, 'activeusers' => $active,
            'reachpct' => round($active / $pop * 100, 1), 'trackablecms' => 4, 'coldcount' => 1,
            'cold' => [], 'bymod' => ['page' => ['cms' => 4, 'cold' => 1]],
        ];
    }

    /**
     * Insert one catsnap row the way the rollup writes it, recording the current privacy rules.
     *
     * @param int $categoryid Category id.
     * @param array $data Payload data (a {@see rollup::course_sums()} shape).
     * @return void
     */
    private function insert_catsnap(int $categoryid, array $data): void {
        global $DB;
        $tz = builder::timezone();
        $DB->insert_record('local_datacurso_heatmap_catsnap', (object) [
            'categoryid' => $categoryid, 'viewkey' => rollup::VIEWKEY, 'variant' => $tz->getName(),
            'windowstart' => 0, 'windowend' => 1, 'settingshash' => 'x',
            'payload' => snapshot::encode($data), 'builtat' => time(),
            'lastviewed' => time(),
        ]);
    }

    /**
     * Insert a course's own inst:last30 row (the "Cursos" section reads this directly).
     *
     * @param \stdClass $course Course record.
     * @param array $payload Window payload ({@see self::agg()} or a bare {status} for suppressed).
     * @return void
     */
    private function insert_course_snap(\stdClass $course, array $payload): void {
        $tz = builder::timezone();
        snapshot::persist((int) $course->id, 0, builder::KIND . ':last30', $tz->getName(), 0, 1, 0, 0, 'x', $payload);
    }

    /**
     * R9/serve-only: no catsnap row for the category yet -- build() must throw
     * {@see snapshot_pending}, never compute, and queue exactly ONE deduped adhoc.
     *
     * Case: MDL-INT-034.
     */
    public function test_build_throws_pending_and_queues_one_deduped_adhoc(): void {
        global $DB;
        $manager = $this->getDataGenerator()->create_user();
        $category = $this->getDataGenerator()->create_category();
        $this->assign_manager($manager, $category->id);

        $this->expectException(snapshot_pending::class);
        try {
            institutional_exporter::build((int) $category->id, (int) $manager->id);
        } finally {
            $this->assertSame(1, $DB->count_records('task_adhoc', ['classname' => self::ADHOC]));
        }
    }

    /**
     * A real subtree rollup builds a document whose sections are, in order: Resumen,
     * Subcategorías, Cursos, Actividades frías, Política, Filtros -- and whose footerlabel is the
     * category's own display name.
     *
     * Case: MDL-INT-034.
     * Case: MDL-E2E-010.
     */
    public function test_build_produces_the_six_sections_in_order_with_the_category_footer(): void {
        $manager = $this->getDataGenerator()->create_user();
        $category = $this->getDataGenerator()->create_category(['name' => 'Ciencias de la Salud']);
        $child = $this->getDataGenerator()->create_category(['parent' => $category->id]);
        $this->assign_manager($manager, $category->id);
        $this->insert_catsnap((int) $category->id, rollup::course_sums(self::agg(10, 8), self::agg(10, 4)));
        $this->insert_catsnap((int) $child->id, rollup::course_sums(self::agg(10, 8), self::agg(10, 4)));
        $course = $this->getDataGenerator()->create_course(['category' => $category->id]);
        $this->insert_course_snap($course, self::agg(10, 8));

        $document = institutional_exporter::build((int) $category->id, (int) $manager->id);

        $this->assertSame(
            ['summary', 'subcategories', 'courses', 'coldactivities', 'policy', 'filtros'],
            array_map(fn(section $section): string => $section->key, $document->sections)
        );
        $this->assertSame('Ciencias de la Salud', $document->footerlabel);
        $this->assertSame('courses', $document->mainkey, 'the courses table goes first in the Excel sheet');
        $this->assertTrue($document->flow, 'the PDF runs from the general to the detail without a page per section');
    }

    /**
     * A manager of a hidden category who opens its institutional view (the page shows hidden
     * categories to whoever holds the capability) can also download it, even without the
     * capability to see hidden categories elsewhere.
     */
    public function test_build_exports_a_hidden_category_its_manager_can_view(): void {
        $manager = $this->getDataGenerator()->create_user();
        $category = $this->getDataGenerator()->create_category(['name' => 'Oculta', 'visible' => 0]);
        $this->assign_manager($manager, $category->id);
        $roleid = $this->getDataGenerator()->create_role();
        $contextid = \context_coursecat::instance($category->id)->id;
        assign_capability(rollup::CAPABILITY, CAP_ALLOW, $roleid, $contextid);
        assign_capability('moodle/category:viewhiddencategories', CAP_PROHIBIT, $roleid, $contextid);
        role_assign($roleid, $manager->id, $contextid);
        $this->insert_catsnap((int) $category->id, rollup::course_sums(self::agg(10, 8), self::agg(10, 4)));
        $this->setUser($manager);

        $document = institutional_exporter::build((int) $category->id, (int) $manager->id);

        $this->assertSame('Oculta', $document->footerlabel);
    }

    /**
     * 3225: the cold activities table names each activity type in the reader's language
     * ("Page"), never the internal plugin name ("page").
     */
    public function test_cold_activities_name_the_activity_type_in_the_reader_language(): void {
        $manager = $this->getDataGenerator()->create_user();
        $category = $this->getDataGenerator()->create_category();
        $this->assign_manager($manager, $category->id);
        $this->insert_catsnap((int) $category->id, rollup::course_sums(self::agg(10, 8), self::agg(10, 4)));
        $course = $this->getDataGenerator()->create_course(['category' => $category->id]);
        $this->insert_course_snap($course, self::agg(10, 8));

        $document = institutional_exporter::build((int) $category->id, (int) $manager->id);

        $names = array_map(fn(array $row): string => $row[0]->text, $this->section($document, 'coldactivities')->rows);
        $this->assertSame([get_string('modulename', 'mod_page')], $names);
        $this->assertNotContains('page', $names);
    }

    /**
     * Task 3210: the PDF tells the institutional story first (figures, sentences, closing) and the
     * tables follow; the summary and the policy leave the PDF (their figures and sentence are in
     * the story) but stay in the Excel, which does not change.
     */
    public function test_pdf_tells_the_story_first_and_the_tables_after(): void {
        $manager = $this->getDataGenerator()->create_user();
        $category = $this->getDataGenerator()->create_category(['name' => 'Ciencias']);
        $child = $this->getDataGenerator()->create_category(['parent' => $category->id, 'name' => 'Biologia']);
        $this->assign_manager($manager, $category->id);
        $this->insert_catsnap((int) $category->id, rollup::course_sums(self::agg(10, 8), self::agg(10, 4)));
        $this->insert_catsnap((int) $child->id, rollup::course_sums(self::agg(10, 8), self::agg(10, 4)));
        $course = $this->getDataGenerator()->create_course(['category' => $category->id, 'fullname' => 'Quimica']);
        $this->insert_course_snap($course, self::agg(10, 8));

        $document = institutional_exporter::build((int) $category->id, (int) $manager->id);

        $this->assertNotNull($document->story);
        $this->assertFalse($document->story->is_empty_state());
        $this->assertCount(4, $document->story->figures);
        $this->assertSame(['summary', 'policy'], $document->storyskip);
        $keys = array_map(fn(section $section): string => $section->key, $document->sections);
        $this->assertContains('summary', $keys, 'the Excel keeps its summary');
        $this->assertContains('policy', $keys, 'the Excel keeps its policy');

        $path = make_request_directory() . '/inst.pdf';
        pdf_writer::write($document, $path);
        $bytes = file_get_contents($path);
        $text = fn(string $value): string => \core_text::convert($value, 'utf-8', 'utf-16be');
        $heading = strpos($bytes, $text($document->story->heading));
        $closing = strpos($bytes, $text(get_string('story:chapter:closing', 'local_datacurso_heatmap')));
        // The last "Courses": the story's own chapter title also starts with that word.
        $table = strrpos($bytes, $text(get_string('export:inst:sheet:courses', 'local_datacurso_heatmap')));
        $this->assertNotFalse($heading);
        $this->assertNotFalse($closing);
        $this->assertNotFalse($table);
        $this->assertLessThan($table, $closing, 'the tables follow the story');
        $this->assertFalse(
            strpos($bytes, $text(get_string('export:inst:trend:participation', 'local_datacurso_heatmap'))),
            'the summary table is not in the PDF'
        );
        $this->assertFalse(
            strpos($bytes, $text(get_string('export:inst:sheet:policy', 'local_datacurso_heatmap'))),
            'the policy table title is not in the PDF'
        );
    }

    /**
     * Task 3210: with too little data in the whole subtree the PDF story is the single "too
     * little data" sentence, and the Excel keeps its summary table (no empty-state sheet).
     */
    public function test_pdf_story_of_a_few_data_category_is_one_sentence(): void {
        $manager = $this->getDataGenerator()->create_user();
        $category = $this->getDataGenerator()->create_category();
        $this->assign_manager($manager, $category->id);
        $this->insert_catsnap((int) $category->id, rollup::course_sums(self::agg(3, 2), self::agg(3, 2)));

        $document = institutional_exporter::build((int) $category->id, (int) $manager->id);

        $this->assertFalse($document->story->is_empty_state(), 'the Excel keeps its tables');
        $this->assertSame([], $document->story->figures);
        $this->assertSame(get_string('inst:fewdatanotice', 'local_datacurso_heatmap'), $document->story->overview[0]->text);
        $this->assertSame('summary', $document->sections[0]->key);
    }

    /**
     * QA 3197: the site holds no course of its own, so its download has no empty "Courses"
     * table: the subcategories lead the Excel sheet instead.
     */
    public function test_site_wide_export_leads_with_the_subcategories(): void {
        global $USER;
        $this->setAdminUser();
        $child = $this->getDataGenerator()->create_category(['name' => 'Facultad']);
        $sums = rollup::course_sums(self::agg(10, 8), self::agg(10, 4));
        $this->insert_catsnap(0, rollup::zero());
        $this->insert_catsnap((int) $child->id, $sums);

        $document = institutional_exporter::build(0, (int) $USER->id);

        $keys = array_map(fn(section $section): string => $section->key, $document->sections);
        $this->assertNotContains('courses', $keys);
        $this->assertSame('subcategories', $document->mainkey);
        $this->assertSame('Facultad', $this->section($document, 'subcategories')->rows[0][0]->text);
    }

    /**
     * QA 3197: a category with too little data does not print empty sections ("No data" next to
     * "Too little data"): only the summary, its courses, the policy and the report data.
     */
    public function test_few_data_export_leaves_out_empty_sections(): void {
        $manager = $this->getDataGenerator()->create_user();
        $category = $this->getDataGenerator()->create_category();
        $this->assign_manager($manager, $category->id);
        $this->insert_catsnap((int) $category->id, rollup::course_sums(self::agg(3, 2), self::agg(3, 2)));
        $course = $this->getDataGenerator()->create_course(['category' => $category->id]);
        $this->insert_course_snap($course, ['status' => 'fewstudents']);

        $document = institutional_exporter::build((int) $category->id, (int) $manager->id);

        $this->assertSame(
            ['summary', 'courses', 'policy', 'filtros'],
            array_map(fn(section $section): string => $section->key, $document->sections)
        );
    }

    /**
     * Reach is the only coloured figure: a heat cell on the course map scale, in the courses and
     * the subcategories; the change rows are plain text.
     */
    public function test_reach_is_the_only_coloured_figure(): void {
        $manager = $this->getDataGenerator()->create_user();
        $category = $this->getDataGenerator()->create_category();
        $child = $this->getDataGenerator()->create_category(['parent' => $category->id]);
        $this->assign_manager($manager, $category->id);
        $this->insert_catsnap((int) $category->id, rollup::course_sums(self::agg(10, 8), self::agg(10, 4)));
        $this->insert_catsnap((int) $child->id, rollup::course_sums(self::agg(10, 3), self::agg(10, 4)));
        $course = $this->getDataGenerator()->create_course(['category' => $category->id]);
        $this->insert_course_snap($course, self::agg(10, 8));

        $document = institutional_exporter::build((int) $category->id, (int) $manager->id);

        $expected = ['courses' => [3, 80.0], 'subcategories' => [2, 30.0]];
        foreach ($expected as $key => [$column, $reach]) {
            $cell = $this->section($document, $key)->rows[0][$column];
            $this->assertSame(\local_datacurso_heatmap\local\heat_scale::bucket('alcance', $reach), $cell->level, $key);
        }
        foreach ($document->sections as $section) {
            foreach ($section->rows as $row) {
                foreach ($row as $cell) {
                    $this->assertNull($cell->positive, 'no figure is coloured as good or bad');
                }
            }
        }
    }

    /**
     * In Spanish the Excel reach cell displays like the card ("80,0 %"): a percent number format
     * with the same space before the sign (Excel shows the reader's decimal separator).
     */
    public function test_reach_excel_format_follows_the_language(): void {
        global $CFG;
        $manager = $this->getDataGenerator()->create_user();
        $category = $this->getDataGenerator()->create_category();
        $this->assign_manager($manager, $category->id);
        $this->insert_catsnap((int) $category->id, rollup::course_sums(self::agg(10, 8), self::agg(10, 4)));
        $course = $this->getDataGenerator()->create_course(['category' => $category->id]);
        $this->insert_course_snap($course, self::agg(10, 8));
        $dir = $CFG->langotherroot . '/es';
        make_writable_directory($dir);
        file_put_contents($dir . '/langconfig.php', "<?php\n\$string['thislanguage'] = 'Español';\n"
            . "\$string['thislanguageint'] = 'Spanish';\n\$string['parentlanguage'] = '';\n\$string['decsep'] = ',';\n");
        get_string_manager()->reset_caches(true);

        force_current_language('es');
        try {
            $cell = $this->section(institutional_exporter::build((int) $category->id, (int) $manager->id), 'courses')->rows[0][3];
        } finally {
            force_current_language('');
        }
        $this->assertSame('80,0 %', $cell->text);
        $this->assertSame('0.0 %', $cell->numformat);
    }

    /**
     * The reach reads the same in the card, the Excel and the PDF: one decimal with the
     * language's separator ("80.0%") and an Excel format that keeps that decimal.
     */
    public function test_reach_is_written_like_the_card(): void {
        $manager = $this->getDataGenerator()->create_user();
        $category = $this->getDataGenerator()->create_category();
        $child = $this->getDataGenerator()->create_category(['parent' => $category->id]);
        $this->assign_manager($manager, $category->id);
        $this->insert_catsnap((int) $category->id, rollup::course_sums(self::agg(10, 8), self::agg(10, 4)));
        $this->insert_catsnap((int) $child->id, rollup::course_sums(self::agg(10, 3), self::agg(10, 4)));
        $course = $this->getDataGenerator()->create_course(['category' => $category->id]);
        $this->insert_course_snap($course, self::agg(10, 8));

        $document = institutional_exporter::build((int) $category->id, (int) $manager->id);

        $label = get_string('inst:kpi:meanreach', 'local_datacurso_heatmap');
        $summary = array_values(array_filter(
            $this->section($document, 'summary')->rows,
            fn(array $row): bool => $row[0]->text === $label
        ))[0][1];
        $cells = [
            'summary' => [$summary, 55.0],
            'courses' => [$this->section($document, 'courses')->rows[0][3], 80.0],
            'subcategories' => [$this->section($document, 'subcategories')->rows[0][2], 30.0],
        ];
        foreach ($cells as $key => [$cell, $reach]) {
            $this->assertSame(institutional_cards::percent($reach), $cell->text, $key);
            $this->assertSame('0.0%', $cell->numformat, $key);
        }
    }

    /**
     * The section of a document with a key.
     *
     * @param document $document Document.
     * @param string $key Section key.
     * @return section
     */
    private function section(document $document, string $key): section {
        foreach ($document->sections as $section) {
            if ($section->key === $key) {
                return $section;
            }
        }
        $this->fail("No section $key");
    }

    /**
     * The 30-day change in the export is written like the page's card ("+40.0 percentage points
     * compared with the previous 30 days"), never "pp".
     *
     * Case: MDL-INT-034.
     */
    public function test_summary_trend_reads_in_points_like_the_page(): void {
        $manager = $this->getDataGenerator()->create_user();
        $category = $this->getDataGenerator()->create_category();
        $this->assign_manager($manager, $category->id);
        $this->insert_catsnap((int) $category->id, rollup::course_sums(self::agg(10, 8), self::agg(10, 4)));

        $document = institutional_exporter::build((int) $category->id, (int) $manager->id);

        $trendlabel = get_string('export:inst:trend:participation', 'local_datacurso_heatmap');
        $trendrows = array_values(array_filter(
            $document->sections[0]->rows,
            fn(array $row): bool => $row[0]->text === $trendlabel
        ));
        $this->assertCount(1, $trendrows);
        $this->assertStringNotContainsString('pp', $trendrows[0][1]->text);
        $points = get_string('inst:trendpoints', 'local_datacurso_heatmap', '+40.0');
        $this->assertSame(get_string('inst:trend:same', 'local_datacurso_heatmap', $points), $trendrows[0][1]->text);
    }

    /**
     * When only some courses have figures in both periods, the change in the download names its
     * base and both values, like the page.
     */
    public function test_summary_trend_names_its_base(): void {
        $manager = $this->getDataGenerator()->create_user();
        $category = $this->getDataGenerator()->create_category();
        $this->assign_manager($manager, $category->id);
        $sums = rollup::add(
            rollup::course_sums(self::agg(10, 8), self::agg(10, 4)),
            rollup::course_sums(self::agg(10, 5), ['status' => 'outofperiod'])
        );
        $this->insert_catsnap((int) $category->id, $sums);

        $document = institutional_exporter::build((int) $category->id, (int) $manager->id);

        $trendlabel = get_string('export:inst:trend:participation', 'local_datacurso_heatmap');
        $pairs = array_map(fn(array $row): array => [$row[0]->text, $row[1]->text], $document->sections[0]->rows);
        $rows = array_column($pairs, 1, 0);
        $expected = get_string('inst:trend:base', 'local_datacurso_heatmap', (object) [
            'courses' => 1, 'total' => 2, 'prev' => '40.0%', 'last' => '80.0%',
            'change' => get_string('inst:trendpoints', 'local_datacurso_heatmap', '+40.0'),
        ]);
        $this->assertSame($expected, $rows[$trendlabel]);
    }

    /**
     * R7: a category total under k shows "pocos datos" in the summary, never a number.
     *
     * Case: MDL-UNIT-037.
     */
    public function test_summary_shows_fewdata_under_k(): void {
        $manager = $this->getDataGenerator()->create_user();
        $category = $this->getDataGenerator()->create_category();
        $this->assign_manager($manager, $category->id);
        // Population 3 < the default k (5): fewdata.
        $this->insert_catsnap((int) $category->id, rollup::course_sums(self::agg(3, 2), self::agg(3, 2)));

        $document = institutional_exporter::build((int) $category->id, (int) $manager->id);

        $summary = $document->sections[0];
        $this->assertSame('summary', $summary->key);
        $this->assertSame(get_string('inst:fewdata', 'local_datacurso_heatmap'), $summary->rows[0][0]->text);
        foreach ($summary->rows as $row) {
            foreach ($row as $cell) {
                $this->assertNull($cell->number, 'no number may appear anywhere in a fewdata summary');
            }
        }
    }

    /**
     * Spec scenario "suppression in cells": a fewstudents course's OWN row in "Cursos" shows its
     * status only, with no numbers at all -- while an aggregable sibling course in the SAME
     * category keeps its real figures (triangulation: the branch really depends on the status).
     *
     * Case: MDL-INT-034.
     */
    public function test_courses_section_suppresses_a_fewstudents_course_row(): void {
        $manager = $this->getDataGenerator()->create_user();
        $category = $this->getDataGenerator()->create_category();
        $this->assign_manager($manager, $category->id);
        $this->insert_catsnap((int) $category->id, rollup::course_sums(self::agg(10, 8), self::agg(10, 4)));

        $small = $this->getDataGenerator()->create_course(['category' => $category->id, 'fullname' => 'Curso Chico']);
        $this->insert_course_snap($small, ['status' => 'fewstudents']);
        $big = $this->getDataGenerator()->create_course(['category' => $category->id, 'fullname' => 'Curso Grande']);
        $this->insert_course_snap($big, self::agg(10, 8));

        $document = institutional_exporter::build((int) $category->id, (int) $manager->id);

        $courses = $this->section($document, 'courses');
        $this->assertSame('courses', $courses->key);
        $byname = [];
        foreach ($courses->rows as $row) {
            $byname[$row[0]->text] = $row;
        }

        $smallrow = $byname['Curso Chico'];
        $this->assertSame(get_string('inst:status:fewstudents', 'local_datacurso_heatmap'), $smallrow[1]->text);
        foreach (array_slice($smallrow, 2) as $cell) {
            $this->assertTrue($cell->suppressed, 'every numeric column of a suppressed course must be a suppressed cell');
            $this->assertNull($cell->number);
        }

        $bigrow = $byname['Curso Grande'];
        $this->assertFalse($bigrow[2]->suppressed);
        $this->assertSame(10.0, $bigrow[2]->number, 'the aggregable sibling keeps its real population number');
    }

    /**
     * R8 (anti-ranking): courses are sorted by fullname ASC, never by reach/population, even
     * though the low-reach course happens to sort first alphabetically here.
     *
     * Case: MDL-INT-034.
     */
    public function test_courses_section_is_sorted_by_fullname_not_by_reach(): void {
        $manager = $this->getDataGenerator()->create_user();
        $category = $this->getDataGenerator()->create_category();
        $this->assign_manager($manager, $category->id);
        $this->insert_catsnap((int) $category->id, rollup::course_sums(self::agg(20, 10), self::agg(20, 5)));

        $zebra = $this->getDataGenerator()->create_course(['category' => $category->id, 'fullname' => 'Zebra (alto alcance)']);
        $this->insert_course_snap($zebra, self::agg(10, 10));
        $alpha = $this->getDataGenerator()->create_course(['category' => $category->id, 'fullname' => 'Alpha (bajo alcance)']);
        $this->insert_course_snap($alpha, self::agg(10, 1));

        $document = institutional_exporter::build((int) $category->id, (int) $manager->id);

        $names = array_map(fn(array $row): string => $row[0]->text, $this->section($document, 'courses')->rows);
        $this->assertSame(['Alpha (bajo alcance)', 'Zebra (alto alcance)'], $names);
    }

    /**
     * Defence in depth (QA finding, phpmd unused-parameter): a course's own population is
     * re-checked against the CURRENT k at export time, not just the status stored on it at the
     * last nightly build. A manager raising min_cohort_size after the build must not keep seeing
     * numbers for a course whose population now falls under the new k.
     *
     * Case: MDL-INT-034.
     */
    public function test_courses_section_suppresses_a_course_under_the_current_k(): void {
        $manager = $this->getDataGenerator()->create_user();
        $category = $this->getDataGenerator()->create_category();
        $this->assign_manager($manager, $category->id);
        $this->insert_catsnap((int) $category->id, rollup::course_sums(self::agg(50, 25), self::agg(50, 25)));

        // Built while k was 5 (population 7 >= 5, so status was "active" and it entered the sums).
        $course = $this->getDataGenerator()->create_course(['category' => $category->id, 'fullname' => 'Bajo cohorte']);
        $this->insert_course_snap($course, self::agg(7, 5));

        // The manager raises the floor above this course's own population.
        set_config('mincohortsize', 10, 'local_datacurso_heatmap');

        $document = institutional_exporter::build((int) $category->id, (int) $manager->id);

        $row = $this->section($document, 'courses')->rows[0];
        $this->assertSame('Bajo cohorte', $row[0]->text);
        $this->assertTrue($row[2]->suppressed, 'enrolments must be suppressed once population < current k');
        $this->assertTrue($row[3]->suppressed, 'reach must be suppressed once population < current k');
        $this->assertTrue($row[4]->suppressed, 'cold must be suppressed once population < current k');
        $this->assertNull($row[2]->number);
        $this->assertNull($row[3]->number);
        $this->assertNull($row[4]->number);
    }

    /**
     * Categoryid 0 (the whole site) resolves to a generic site-wide label, never an empty string
     * (the generic pdf footer must always have a real label to fall back on).
     *
     * Case: MDL-INT-034.
     */
    public function test_site_wide_export_uses_a_generic_footer_label(): void {
        $this->setAdminUser();
        global $USER;
        $this->insert_catsnap(0, rollup::course_sums(self::agg(10, 5), self::agg(10, 5)));

        $document = institutional_exporter::build(0, (int) $USER->id);

        $this->assertSame(get_string('inst:site', 'local_datacurso_heatmap'), $document->footerlabel);
        $this->assertNotSame('', $document->footerlabel);
    }

    /**
     * handle() enforces the R1 capability check before anything else: a user without
     * `viewinstitutional` at the category gets a required_capability_exception, never a document.
     *
     * Case: MDL-INT-034.
     * Case: MDL-E2E-010.
     */
    public function test_handle_denies_a_user_without_the_capability(): void {
        $teacher = $this->getDataGenerator()->create_user();
        $category = $this->getDataGenerator()->create_category();
        $this->setUser($teacher);

        $this->expectException(\required_capability_exception::class);
        institutional_exporter::handle((int) $category->id, 'pdf');
    }

    /**
     * The kill switch (institutionalenabled = 0) redirects with the disabled notice instead of
     * ever building or streaming a file.
     *
     * Case: MDL-INT-033.
     */
    public function test_handle_redirects_when_the_kill_switch_is_off(): void {
        set_config('institutionalenabled', 0, 'local_datacurso_heatmap');
        $manager = $this->getDataGenerator()->create_user();
        $category = $this->getDataGenerator()->create_category();
        $this->assign_manager($manager, $category->id);
        $this->setUser($manager);

        $result = institutional_exporter::handle((int) $category->id, 'pdf');

        $this->assertArrayHasKey('redirect', $result);
        $this->assertSame(get_string('inst:disabled', 'local_datacurso_heatmap'), $result['message']);
    }

    /**
     * Every sentence of a story (overview, bars title, details and closing).
     *
     * @param story $story Story.
     * @return string
     */
    private static function story_text(story $story): string {
        $points = array_merge($story->overview, $story->details);
        $lines = array_map(fn(story_point $point): string => trim($point->figure . ' ' . $point->text), $points);
        $lines[] = $story->barstitle;
        foreach ($story->closing as $card) {
            $lines[] = $card->caption;
        }
        return implode("\n", $lines);
    }

    /**
     * 3210 review: the site holds no course of its own, yet its story names the highlighted
     * courses and the courses that need attention of its subcategories (with the reason in plain
     * words), and never a course under the privacy minimum.
     */
    public function test_site_story_names_courses_of_its_subcategories(): void {
        global $USER;
        $this->setAdminUser();
        $child = $this->getDataGenerator()->create_category(['name' => 'Facultad']);
        $this->insert_catsnap(0, rollup::zero());
        $this->insert_catsnap((int) $child->id, rollup::course_sums(self::agg(30, 18), self::agg(30, 18)));
        $bright = $this->getDataGenerator()->create_course(['category' => $child->id, 'fullname' => 'Bright course']);
        $quiet = $this->getDataGenerator()->create_course(['category' => $child->id, 'fullname' => 'Quiet course']);
        $tiny = $this->getDataGenerator()->create_course(['category' => $child->id, 'fullname' => 'Tiny course']);
        $this->insert_course_snap($bright, self::agg(10, 9));
        $this->insert_course_snap($quiet, self::agg(10, 0));
        $this->insert_course_snap($tiny, ['status' => 'fewstudents']);

        $document = institutional_exporter::build(0, (int) $USER->id);
        $text = self::story_text($document->story);

        $this->assertStringContainsString(get_string('inststory:highlights', 'local_datacurso_heatmap'), $text);
        $this->assertStringContainsString('Bright course', $text);
        $this->assertStringContainsString(get_string('inststory:attention', 'local_datacurso_heatmap'), $text);
        $this->assertStringContainsString(
            get_string('inststory:attention:noactivity', 'local_datacurso_heatmap', 'Quiet course'),
            $text
        );
        $this->assertStringNotContainsString('Tiny course', $text);
    }

    /**
     * 3210 review: a course of a subcategory the viewer may not see in the institutional view is
     * never named in the story, even with figures above the privacy minimum.
     */
    public function test_story_never_names_a_course_of_a_category_the_viewer_cannot_see(): void {
        global $DB;
        $manager = $this->getDataGenerator()->create_user();
        $parent = $this->getDataGenerator()->create_category(['name' => 'Parent']);
        $open = $this->getDataGenerator()->create_category(['parent' => $parent->id, 'name' => 'Open']);
        $closed = $this->getDataGenerator()->create_category(['parent' => $parent->id, 'name' => 'Closed']);
        $this->assign_manager($manager, $parent->id);
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'manager']);
        assign_capability(rollup::CAPABILITY, CAP_PROHIBIT, $roleid, \context_coursecat::instance($closed->id)->id, true);
        accesslib_clear_all_caches_for_unit_testing();
        $sums = rollup::course_sums(self::agg(10, 8), self::agg(10, 8));
        foreach ([$parent, $open, $closed] as $category) {
            $this->insert_catsnap((int) $category->id, $sums);
        }
        $seen = $this->getDataGenerator()->create_course(['category' => $open->id, 'fullname' => 'Seen course']);
        $hidden = $this->getDataGenerator()->create_course(['category' => $closed->id, 'fullname' => 'Forbidden course']);
        $this->insert_course_snap($seen, self::agg(10, 9));
        $this->insert_course_snap($hidden, self::agg(10, 10));

        $document = institutional_exporter::build((int) $parent->id, (int) $manager->id);
        $text = self::story_text($document->story);

        $this->assertStringContainsString('Seen course', $text);
        $this->assertStringNotContainsString('Forbidden course', $text);
    }

    /**
     * 3210 review: the institutional PDF leads from one chapter to the next with a bridge sentence
     * (subcategories, courses and closing).
     */
    public function test_pdf_has_a_bridge_before_each_chapter_after_the_first(): void {
        $manager = $this->getDataGenerator()->create_user();
        $category = $this->getDataGenerator()->create_category(['name' => 'Ciencias']);
        $child = $this->getDataGenerator()->create_category(['parent' => $category->id, 'name' => 'Biologia']);
        $this->assign_manager($manager, $category->id);
        $this->insert_catsnap((int) $category->id, rollup::course_sums(self::agg(10, 8), self::agg(10, 4)));
        $this->insert_catsnap((int) $child->id, rollup::course_sums(self::agg(10, 8), self::agg(10, 4)));
        $course = $this->getDataGenerator()->create_course(['category' => $category->id, 'fullname' => 'Quimica']);
        $this->insert_course_snap($course, self::agg(10, 8));

        $document = institutional_exporter::build((int) $category->id, (int) $manager->id);
        $bytes = $this->write_pdf($document);

        $positions = [];
        foreach (['subcategories', 'courses', 'closing'] as $chapter) {
            $bridge = get_string('inststory:bridge:' . $chapter, 'local_datacurso_heatmap');
            $position = strpos($bytes, self::pdf_text($bridge));
            $this->assertNotFalse($position, "the $chapter bridge is in the PDF");
            $positions[] = $position;
        }
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions, 'the bridges follow the order of the chapters');
    }

    /**
     * 3210 review: a short table that does not fit under the one before it starts on the next page
     * whole, with its title, instead of leaving a few rows alone on the last page.
     */
    public function test_pdf_short_table_is_never_split_away_from_its_title(): void {
        for ($first = 14; $first <= 34; $first++) {
            $short = $this->table('coldactivities', 'Cold table', 'Cold', 7);
            $bytes = $this->write_pdf($this->flow_document([$this->table('subcategories', 'Sub table', 'Sub', $first), $short]));

            $pages = array_values(array_filter(
                self::pages($bytes),
                fn(string $page): bool => str_contains($page, self::pdf_text('Cold-0'))
            ));
            $this->assertCount(1, $pages, "with $first rows above, the 7 short rows stay on one page");
            $this->assertStringContainsString(self::pdf_text('Cold table'), $pages[0], 'with their title');
            $this->assertSame(7, substr_count($pages[0], self::pdf_text('Cold-0')));
        }
    }

    /**
     * 3210 review: a table longer than a page repeats its title as "(continued)" on every page it
     * runs onto, and never leaves fewer than three rows alone on a page.
     */
    public function test_pdf_long_table_repeats_its_title_and_keeps_its_tail(): void {
        $continued = get_string('inststory:continued', 'local_datacurso_heatmap', 'Long table');
        for ($count = 26; $count <= 64; $count += 3) {
            $long = $this->table('subcategories', 'Long table', 'Long', $count);
            $bytes = $this->write_pdf($this->flow_document([$long]));

            $pages = array_values(array_filter(
                self::pages($bytes),
                fn(string $page): bool => str_contains($page, self::pdf_text('Long-'))
            ));
            $rows = 0;
            foreach ($pages as $index => $page) {
                $onpage = substr_count($page, self::pdf_text('Long-'));
                $rows += $onpage;
                $this->assertGreaterThanOrEqual(3, $onpage, "$count rows: page $index keeps at least three rows");
                if ($index > 0) {
                    $this->assertStringContainsString(self::pdf_text($continued), $page, "$count rows: page $index");
                }
            }
            $this->assertSame($count, $rows);
        }
    }

    /**
     * A flowing (institutional) document told as a short story, with the given tables.
     *
     * @param section[] $sections Tables.
     * @return document
     */
    private function flow_document(array $sections): document {
        $story = new story('Story', [new story_point('One sentence.')]);
        $lines = [['label' => 'Category', 'value' => 'Site']];
        return new document('Export', $lines, $sections, 'Site', $sections[0]->key, true, $story, []);
    }

    /**
     * A one-column table whose rows read "{prefix}-001", "{prefix}-002"...
     *
     * @param string $key Section key.
     * @param string $title Title.
     * @param string $prefix Row prefix.
     * @param int $count Rows.
     * @return section
     */
    private function table(string $key, string $title, string $prefix, int $count): section {
        $columns = [['label' => 'Name', 'width' => 40.0, 'weight' => 1.0]];
        $rows = [];
        for ($i = 1; $i <= $count; $i++) {
            $rows[] = [cell::text(sprintf('%s-%03d', $prefix, $i))];
        }
        return new section($key, $title, $columns, $rows);
    }

    /**
     * Write a document as an uncompressed PDF and return its bytes.
     *
     * @param document $document Document.
     * @return string
     */
    private function write_pdf(document $document): string {
        $path = make_request_directory() . '/inst.pdf';
        pdf_writer::write($document, $path);
        return file_get_contents($path);
    }

    /**
     * A text as the PDF writes it.
     *
     * @param string $text Text.
     * @return string
     */
    private static function pdf_text(string $text): string {
        // TCPDF escapes the backslash and the parentheses of every string it writes.
        $utf16 = \core_text::convert($text, 'utf-8', 'utf-16be');
        return strtr($utf16, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']);
    }

    /**
     * The content of each page of an uncompressed PDF, in page order.
     *
     * @param string $bytes PDF bytes.
     * @return string[]
     */
    private static function pages(string $bytes): array {
        $parts = preg_split('/\/Type \/Page\b(?!s)/', $bytes);
        array_shift($parts);
        return $parts;
    }

    /**
     * Assign the manager archetype role (which carries viewinstitutional)
     * to $user at $categoryid's context.
     *
     * @param \stdClass $user User record.
     * @param int $categoryid Category id.
     * @return void
     */
    private function assign_manager(\stdClass $user, int $categoryid): void {
        global $DB;
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'manager']);
        role_assign($roleid, $user->id, \context_coursecat::instance($categoryid));
    }

    /**
     * The file name carries a zero-padded date and time (day 1 to 9 included).
     */
    public function test_filename_timestamp_is_zero_padded(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $method = new \ReflectionMethod(institutional_exporter::class, 'filename');
        $method->setAccessible(true);
        $time = make_timestamp(2026, 12, 5, 0, 21, 0, 99, false);

        $this->assertSame('heatmap-institucional-0-20261205-0021.pdf', $method->invoke(null, 0, 'pdf', $time));
    }
}
