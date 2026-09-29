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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace local_datacurso_heatmap;

/**
 * Registration ritual for the weekly digest (valid before AND after the bump window).
 *
 * Before the release commit the `weeklydigest` provider and the scheduled task live only in
 * db/messages.php.pending and db/tasks.php.pending; the release commit moves those files over the
 * live ones. Exactly one of the two may hold each entry at any time.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class registration_pending_test extends \advanced_testcase {
    /** @var string Scheduled task class name as registered. */
    private const TASK = '\\local_datacurso_heatmap\\task\\weekly_digest_task';

    /**
     * Load one db file and return the named variable it defines.
     *
     * @param string $path Absolute path.
     * @param string $var Variable name defined by the file.
     * @return array The array, or [] when the file does not exist.
     */
    private function load(string $path, string $var): array {
        if (!file_exists($path)) {
            return [];
        }
        $messageproviders = [];
        $tasks = [];
        include($path);
        return $var === 'messageproviders' ? $messageproviders : $tasks;
    }

    /**
     * The digest task entries of a tasks list.
     *
     * @param array $tasks Tasks.
     * @return array
     */
    private function digest_tasks(array $tasks): array {
        return array_values(array_filter($tasks, fn($t) => $t['classname'] === self::TASK));
    }

    /**
     * The provider is registered in exactly one file, with viewreport and permitted defaults.
     */
    public function test_provider_registered_once(): void {
        $dir = __DIR__ . '/../db/';
        $live = $this->load($dir . 'messages.php', 'messageproviders');
        $pending = $this->load($dir . 'messages.php.pending', 'messageproviders');

        $inlive = isset($live['weeklydigest']);
        $inpending = isset($pending['weeklydigest']);
        $this->assertTrue($inlive xor $inpending, 'weeklydigest must be in exactly one of messages.php / .pending.');
        $entry = $inlive ? $live['weeklydigest'] : $pending['weeklydigest'];
        $this->assertSame('local/datacurso_heatmap:viewreport', $entry['capability']);
        $this->assertSame(MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED, $entry['defaults']['popup']);
        $this->assertSame(MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED, $entry['defaults']['email']);
    }

    /**
     * The scheduled task is registered in exactly one file, weekly on Monday, non-blocking.
     */
    public function test_task_registered_once(): void {
        $dir = __DIR__ . '/../db/';
        $live = $this->digest_tasks($this->load($dir . 'tasks.php', 'tasks'));
        $pending = $this->digest_tasks($this->load($dir . 'tasks.php.pending', 'tasks'));

        $this->assertTrue((bool) $live xor (bool) $pending, 'weekly_digest_task must be in exactly one of tasks.php / .pending.');
        $entries = $live ?: $pending;
        $this->assertCount(1, $entries);
        $this->assertSame('1', $entries[0]['dayofweek']);
        $this->assertSame(0, $entries[0]['blocking']);
        $this->assertTrue(is_subclass_of(self::TASK, \core\task\scheduled_task::class));
    }

    /**
     * While a pending file exists it is a full superset of the live one.
     */
    public function test_pending_files_are_full_copies(): void {
        $dir = __DIR__ . '/../db/';
        foreach (['messages' => 'messageproviders', 'tasks' => 'tasks'] as $file => $var) {
            if (!file_exists($dir . $file . '.php.pending')) {
                $this->assertFileDoesNotExist($dir . $file . '.php.pending');
                continue;
            }
            $live = $this->load($dir . $file . '.php', $var);
            $pending = $this->load($dir . $file . '.php.pending', $var);
            foreach ($live as $key => $entry) {
                $this->assertContains($entry, $pending, "$file.php.pending must keep every live entry.");
                if (is_string($key)) {
                    $this->assertArrayHasKey($key, $pending);
                }
            }
        }
    }
}
