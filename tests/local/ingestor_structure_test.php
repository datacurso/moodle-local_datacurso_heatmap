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
 * Checks the shape of the ingestion code: one entry point, cohesive classes of bounded size.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\ingestor
 */
final class ingestor_structure_test extends \basic_testcase {
    /** @var int Line ceiling of every ingestion class file. */
    private const MAX_LINES = 400;

    /**
     * Visit summaries reach storage only through save_visits: the event-list entry point and its
     * batch limit are gone.
     */
    public function test_event_list_entry_point_is_gone(): void {
        $this->assertTrue(method_exists(ingestor::class, 'save_visits'));
        $this->assertFalse(method_exists(ingestor::class, 'save_batch'));
        $this->assertFalse(defined(ingestor::class . '::MAX_BATCH_SIZE'));
    }

    /**
     * The ingestion steps live in their own classes under classes/local/ingest.
     */
    public function test_ingestion_steps_have_their_own_classes(): void {
        $classes = [
            ingest\visit_summary::class,
            ingest\reading_validator::class,
            ingest\segment_folder::class,
            ingest\chapter_resolver::class,
            ingest\visit_store::class,
            ingest\time_budget::class,
            ingest\rate_limit::class,
        ];
        $missing = array_values(array_filter($classes, [$this, 'class_is_missing']));
        $this->assertSame([], $missing);
    }

    /**
     * Every ingestion class file stays under the line ceiling.
     */
    public function test_ingestion_files_stay_small(): void {
        $root = __DIR__ . '/../../classes/local';
        $files = glob($root . '/ingest/*.php');
        $files[] = $root . '/ingestor.php';
        $oversized = array_values(array_filter($files, [$this, 'is_oversized']));
        $this->assertCount(8, $files);
        $this->assertSame([], $oversized);
    }

    /**
     * Whether a class cannot be autoloaded.
     *
     * @param string $classname Fully qualified class name.
     * @return bool
     */
    private function class_is_missing(string $classname): bool {
        return !class_exists($classname);
    }

    /**
     * Whether a file reaches the line ceiling.
     *
     * @param string $path File path.
     * @return bool
     */
    private function is_oversized(string $path): bool {
        $lines = file($path);
        return count($lines) >= self::MAX_LINES;
    }
}
