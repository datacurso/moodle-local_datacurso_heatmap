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
 * Test lock factory that throws for one named lock and behaves like the DB record factory otherwise.
 *
 * It gives the builder tests a course whose build throws, deterministically and without touching
 * any production code.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class failing_lock_factory extends \core\lock\db_record_lock_factory {
    /**
     * @var string Name of the lock whose acquisition throws.
     */
    public static string $failon = '';

    /**
     * Get a lock, throwing for the configured resource.
     *
     * @param string $resource Lock name.
     * @param int $timeout Seconds to wait.
     * @param int $maxlifetime Unused.
     * @return \core\lock\lock|false
     * @throws \RuntimeException For the configured resource.
     */
    public function get_lock($resource, $timeout, $maxlifetime = 86400) {
        if ($resource === self::$failon) {
            throw new \RuntimeException('simulated build failure');
        }
        return parent::get_lock($resource, $timeout, $maxlifetime);
    }
}
