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

namespace local_datacurso_heatmap\event;

/**
 * {@see institutional_exported}: read-only ('r'), LEVEL_OTHER (a management action over a
 * category, never a single course's teaching/participation level), fired at the category context
 * (system context for categoryid 0). No `db/events.php` entry is needed -- verified this plugin's
 * own file only ever registers observers.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\event\institutional_exported
 */
final class institutional_exported_event_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * Create the exported event for a category.
     *
     * @param \context $context Event context.
     * @param int $categoryid Exported category id.
     * @param string $format Export format.
     * @return institutional_exported
     */
    private function create_event(\context $context, int $categoryid, string $format): institutional_exported {
        return institutional_exported::create([
            'context' => $context,
            'other' => ['categoryid' => $categoryid, 'format' => $format],
        ]);
    }

    public function test_event_is_read_only_and_edulevel_other(): void {
        $this->setAdminUser();
        $event = $this->create_event(\context_system::instance(), 0, 'pdf');

        $this->assertSame('r', $event->crud);
        $this->assertSame(\core\event\base::LEVEL_OTHER, $event->edulevel);
    }

    /**
     * Event fires at the category context with categoryid and format.
     *
     * Case: MDL-INT-034.
     */
    public function test_event_fires_at_the_category_context_with_categoryid_and_format(): void {
        $this->setAdminUser();
        $category = $this->getDataGenerator()->create_category();

        $sink = $this->redirectEvents();
        $this->create_event(\context_coursecat::instance($category->id), (int) $category->id, 'xlsx')->trigger();
        $events = $sink->get_events();
        $sink->close();

        $matches = array_values(array_filter($events, fn($event) => $event instanceof institutional_exported));
        $this->assertCount(1, $matches);
        $this->assertSame((int) $category->id, (int) $matches[0]->other['categoryid']);
        $this->assertSame('xlsx', $matches[0]->other['format']);
        $this->assertSame((int) \context_coursecat::instance($category->id)->id, (int) $matches[0]->contextid);
    }

    /**
     * Triangulation: categoryid 0 (the whole site) fires at the system context, never a
     * non-existent category-0 coursecat context.
     *
     * Case: MDL-INT-034.
     */
    public function test_site_wide_export_fires_at_the_system_context(): void {
        $this->setAdminUser();

        $sink = $this->redirectEvents();
        $this->create_event(\context_system::instance(), 0, 'pdf')->trigger();
        $events = $sink->get_events();
        $sink->close();

        $matches = array_values(array_filter($events, fn($event) => $event instanceof institutional_exported));
        $this->assertCount(1, $matches);
        $this->assertSame(0, (int) $matches[0]->other['categoryid']);
        $this->assertSame((int) \context_system::instance()->id, (int) $matches[0]->contextid);
    }

    public function test_get_name_and_description_are_non_empty(): void {
        $this->assertNotSame('', institutional_exported::get_name());

        $this->setAdminUser();
        $event = $this->create_event(\context_system::instance(), 0, 'pdf');
        $this->assertStringContainsString('pdf', $event->get_description());
        $this->assertStringContainsString('0', $event->get_description());
    }

    public function test_validate_data_requires_categoryid_and_format(): void {
        $this->setAdminUser();
        $this->expectException(\coding_exception::class);
        institutional_exported::create(['context' => \context_system::instance(), 'other' => ['format' => 'pdf']]);
    }
}
