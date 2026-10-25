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

namespace local_datacurso_heatmap;

/**
 * Registration ritual for db files changed by a release (valid before AND after the bump window).
 *
 * Before a release commit a new entry lives only in the db/*.pending full copy; the release
 * commit moves that file over the live one. A not-yet-released entry is in exactly one of the two.
 * The weekly digest (0.9.0) is released, so its entries must be live (a pending copy repeats them).
 *
 * The institutional view (0.10.0) follows the same ritual for its capability (db/access.php),
 * its nightly task (db/tasks.php) and the catsnap table (db/install.xml).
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
        $capabilities = [];
        include($path);
        return ['messageproviders' => $messageproviders, 'tasks' => $tasks, 'capabilities' => $capabilities][$var];
    }

    /**
     * Table names declared by an XMLDB file.
     *
     * @param string $path Absolute path.
     * @return string[] Table names, or [] when the file does not exist.
     */
    private function tables(string $path): array {
        if (!file_exists($path)) {
            return [];
        }
        $xml = simplexml_load_file($path);
        $names = [];
        foreach ($xml->TABLES->TABLE as $table) {
            $names[] = (string) $table['NAME'];
        }
        return $names;
    }

    /**
     * Institutional view: the capability is registered in exactly one file, at category level,
     * read-only and granted to the manager archetype only.
     *
     * Case: MDL-INT-038.
     */
    public function test_institutional_capability_registered_once(): void {
        $dir = __DIR__ . '/../db/';
        $name = 'local/datacurso_heatmap:viewinstitutional';
        $live = $this->load($dir . 'access.php', 'capabilities');
        $pending = $this->load($dir . 'access.php.pending', 'capabilities');

        $inlive = isset($live[$name]);
        $inpending = isset($pending[$name]);
        $this->assertTrue($inlive xor $inpending, "$name must be in exactly one of access.php / .pending.");
        $entry = $inlive ? $live[$name] : $pending[$name];
        $this->assertSame(CONTEXT_COURSECAT, $entry['contextlevel']);
        $this->assertSame('read', $entry['captype']);
        $this->assertSame(['manager' => CAP_ALLOW], $entry['archetypes']);
    }

    /**
     * Institutional view: the nightly task is registered in exactly one file, non-blocking.
     */
    public function test_institutional_task_registered_once(): void {
        $dir = __DIR__ . '/../db/';
        $class = '\\local_datacurso_heatmap\\task\\institutional_build_task';
        $pick = fn(array $tasks) => array_values(array_filter($tasks, fn($t) => $t['classname'] === $class));
        $live = $pick($this->load($dir . 'tasks.php', 'tasks'));
        $pending = $pick($this->load($dir . 'tasks.php.pending', 'tasks'));

        $this->assertTrue((bool) $live xor (bool) $pending, 'institutional_build_task must be in exactly one file.');
        $entries = $live ?: $pending;
        $this->assertCount(1, $entries);
        $this->assertSame('*', $entries[0]['dayofweek']);
        $this->assertSame(0, $entries[0]['blocking']);
        $this->assertTrue(is_subclass_of($class, \core\task\scheduled_task::class));
    }

    /**
     * Institutional view: the catsnap table is declared in exactly one XMLDB file, and a pending
     * install.xml keeps every live table.
     */
    public function test_catsnap_table_declared_once(): void {
        $dir = __DIR__ . '/../db/';
        $live = $this->tables($dir . 'install.xml');
        $pending = $this->tables($dir . 'install.xml.pending');
        $table = 'local_datacurso_heatmap_catsnap';

        $this->assertTrue(
            in_array($table, $live, true) xor in_array($table, $pending, true),
            "$table must be in exactly one of install.xml / .pending."
        );
        if ($pending) {
            $this->assertSame([], array_diff($live, $pending), 'install.xml.pending must keep every live table.');
        }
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
     *
     * Case: MDL-INT-029.
     */
    public function test_provider_registered_once(): void {
        $dir = __DIR__ . '/../db/';
        $live = $this->load($dir . 'messages.php', 'messageproviders');
        $pending = $this->load($dir . 'messages.php.pending', 'messageproviders');

        // Released in 0.9.0: live for good; a later pending copy may repeat it (full copies).
        $this->assertArrayHasKey('weeklydigest', $live, 'weeklydigest is released: it must be in messages.php.');
        if ($pending) {
            $this->assertSame($live['weeklydigest'], $pending['weeklydigest']);
        }
        $entry = $live['weeklydigest'];
        $this->assertSame('local/datacurso_heatmap:viewreport', $entry['capability']);
        $this->assertSame(MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED, $entry['defaults']['popup']);
        $this->assertSame(MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED, $entry['defaults']['email']);
    }

    /**
     * The scheduled task is registered in exactly one file, weekly on Monday, non-blocking.
     *
     * Case: MDL-INT-037.
     */
    public function test_task_registered_once(): void {
        $dir = __DIR__ . '/../db/';
        $live = $this->digest_tasks($this->load($dir . 'tasks.php', 'tasks'));
        $pending = $this->digest_tasks($this->load($dir . 'tasks.php.pending', 'tasks'));

        // Released in 0.9.0: live for good; a later pending copy may repeat it (full copies).
        $this->assertNotEmpty($live, 'weekly_digest_task is released: it must be in tasks.php.');
        if ($this->load($dir . 'tasks.php.pending', 'tasks')) {
            $this->assertSame($live, $pending);
        }
        $entries = $live;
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
        foreach (['messages' => 'messageproviders', 'tasks' => 'tasks', 'access' => 'capabilities'] as $file => $var) {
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
