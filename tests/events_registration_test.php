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
 * Observer registration for the consent events, valid before AND after the bump window.
 *
 * Before the bump the two tool_policy observers live only in db/events.php.pending; the bump moves
 * that file over db/events.php. Exactly one of the two may hold them at any time.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class events_registration_test extends \advanced_testcase {
    /** @var string[] Event names the consent gate observes. */
    private const CONSENT_EVENTS = [
        '\\tool_policy\\event\\acceptance_created',
        '\\tool_policy\\event\\acceptance_updated',
    ];

    /**
     * Load one observers file.
     *
     * @param string $path Absolute path.
     * @return array The $observers array, or [] when the file does not exist.
     */
    private function load(string $path): array {
        if (!file_exists($path)) {
            return [];
        }
        $observers = [];
        include($path);
        return $observers;
    }

    /**
     * Only the consent entries of an observers list.
     *
     * @param array $observers Observers.
     * @return array
     */
    private function consent_entries(array $observers): array {
        return array_values(array_filter(
            $observers,
            fn($o) => in_array($o['eventname'], self::CONSENT_EVENTS, true)
        ));
    }

    /**
     * The consent observers are registered in exactly one file, callable and non-internal.
     */
    public function test_consent_observers_registered_once(): void {
        $dir = __DIR__ . '/../db/';
        $live = $this->consent_entries($this->load($dir . 'events.php'));
        $pending = $this->consent_entries($this->load($dir . 'events.php.pending'));

        $this->assertFalse($live && $pending, 'Consent observers must not be in both events.php and events.php.pending.');
        $entries = $live ?: $pending;
        $this->assertCount(2, $entries);
        foreach ($entries as $entry) {
            $this->assertTrue(is_callable($entry['callback']), $entry['callback'] . ' must be callable.');
            $this->assertArrayHasKey('internal', $entry);
            $this->assertFalse($entry['internal'], 'Consent observers must run after commit.');
        }
        $names = array_column($entries, 'eventname');
        sort($names);
        $this->assertSame(self::CONSENT_EVENTS, $names);
    }

    /**
     * The pending file, while it exists, is a full superset of the live file.
     */
    public function test_pending_file_is_full_copy(): void {
        $dir = __DIR__ . '/../db/';
        if (!file_exists($dir . 'events.php.pending')) {
            $this->assertFileDoesNotExist($dir . 'events.php.pending');
            return;
        }
        $live = $this->load($dir . 'events.php');
        $pending = $this->load($dir . 'events.php.pending');
        foreach ($live as $entry) {
            $this->assertContains($entry, $pending, 'events.php.pending must keep every live observer.');
        }
    }
}
