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
 * Stampede protection (spec/compute_guard stampede protection).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\compute_guard
 */
final class compute_guard_test extends \advanced_testcase {
    /**
     * With every global slot already held, run() returns null instead of computing.
     *
     * Case: MDL-INT-011.
     */
    public function test_returns_null_when_all_slots_busy(): void {
        global $CFG;
        $this->resetAfterTest();
        set_config('computeslots', 2, 'local_datacurso_heatmap');
        // The mysql/mariadb lock factory's GET_LOCK() is reentrant for the SAME connection/session
        // (a fresh lock_factory instance, like the one compute_guard::run() creates internally, can
        // re-acquire a resourcekey THIS test already holds): force the row-based factory so "held
        // elsewhere" is a real, connection-independent mutex, the way two separate PHP-FPM workers
        // (two separate DB connections) would actually contend for it in production.
        $CFG->lock_factory = '\core\lock\db_record_lock_factory';

        $factory = \core\lock\lock_config::get_lock_factory('local_datacurso_heatmap');
        $held = [$factory->get_lock('computeslot_0', 0), $factory->get_lock('computeslot_1', 0)];
        $this->assertNotFalse($held[0]);
        $this->assertNotFalse($held[1]);

        $ran = false;
        $result = compute_guard::run('course:1:matrix:last30', function () use (&$ran) {
            $ran = true;
            return 'computed';
        });

        $this->assertNull($result);
        $this->assertFalse($ran, 'the callable must never run when no slot is free');

        foreach ($held as $lock) {
            $lock->release();
        }
    }

    /**
     * With a free slot and no competing single-flight lock, run() actually computes and returns.
     *
     * Case: MDL-INT-011.
     */
    public function test_computes_and_returns_when_slot_and_key_free(): void {
        $this->resetAfterTest();
        set_config('computeslots', 2, 'local_datacurso_heatmap');

        $result = compute_guard::run('course:1:matrix:last30', fn() => 'computed-value');

        $this->assertSame('computed-value', $result);
    }

    /**
     * Two callers racing the SAME key: only one computes, the other is turned away with null.
     */
    public function test_per_key_single_flight_turns_away_a_concurrent_same_key_caller(): void {
        global $CFG;
        $this->resetAfterTest();
        set_config('computeslots', 2, 'local_datacurso_heatmap');
        // See test_returns_null_when_all_slots_busy(): the mysql/mariadb lock factory's GET_LOCK()
        // is reentrant for the SAME connection, so a fresh factory instance (compute_guard::run()'s
        // own) would silently re-acquire a key THIS test already holds. Force the row-based factory
        // so the simulated "another caller" is a real, connection-independent mutex.
        $CFG->lock_factory = '\core\lock\db_record_lock_factory';

        $factory = \core\lock\lock_config::get_lock_factory('local_datacurso_heatmap');
        $samekey = 'course:1:matrix:last30';
        $externallock = $factory->get_lock('snapk_' . sha1($samekey), 0);
        $this->assertNotFalse($externallock);

        $ran = false;
        $result = compute_guard::run($samekey, function () use (&$ran) {
            $ran = true;
            return 'computed';
        });

        $this->assertNull($result);
        $this->assertFalse($ran, 'a concurrent caller for the SAME key must never compute twice');

        $externallock->release();
    }

    /**
     * A DIFFERENT key is unaffected by another key's lock being held.
     */
    public function test_different_keys_do_not_contend(): void {
        $this->resetAfterTest();
        set_config('computeslots', 2, 'local_datacurso_heatmap');

        $factory = \core\lock\lock_config::get_lock_factory('local_datacurso_heatmap');
        $externallock = $factory->get_lock('snapk_' . sha1('course:1:matrix:last30'), 0);
        $this->assertNotFalse($externallock);

        $result = compute_guard::run('course:2:matrix:last30', fn() => 'other-course');

        $this->assertSame('other-course', $result);
        $externallock->release();
    }

    /**
     * Both locks are released even when the callable throws, so a later call is not stuck locked.
     */
    public function test_locks_released_on_exception(): void {
        $this->resetAfterTest();
        set_config('computeslots', 2, 'local_datacurso_heatmap');
        $key = 'course:1:matrix:last30';

        try {
            compute_guard::run($key, function () {
                throw new \moodle_exception('invalidrequest', 'local_datacurso_heatmap');
            });
            $this->fail('the exception must propagate to the caller');
        } catch (\moodle_exception $exception) {
            // Expected: run() must not swallow it, and must propagate the SAME exception unchanged.
            $this->assertSame('invalidrequest', $exception->errorcode);
        }

        // If the key/slot locks were not released, this second call would itself return null.
        $result = compute_guard::run($key, fn() => 'recovered');
        $this->assertSame('recovered', $result);
    }

    /**
     * Same guarantee as {@see self::test_locks_released_on_exception()}, verified DIRECTLY on the
     * global slot pool rather than indirectly through a second run() -- this is the exact mechanism
     * an aborted browser tab relies on: the client going away mid-compute
     * never leaves a slot permanently stuck, because run()'s finally always releases it, whether $fn
     * returns normally, throws, or (as PHP does not interrupt a running script just because the
     * client disconnected, absent an explicit connection_aborted() check) simply keeps running to
     * completion after the browser gave up.
     */
    public function test_slot_is_directly_acquirable_again_after_an_aborted_compute_throws(): void {
        global $CFG;
        $this->resetAfterTest();
        set_config('computeslots', 1, 'local_datacurso_heatmap');
        $CFG->lock_factory = '\core\lock\db_record_lock_factory';

        try {
            compute_guard::run('course:1:matrix:last30', function () {
                throw new \Exception('simulated: client aborted, PHP kept computing until this failure');
            });
            $this->fail('the exception must propagate to the caller');
        } catch (\Exception $exception) {
            $this->assertSame('simulated: client aborted, PHP kept computing until this failure', $exception->getMessage());
        }

        $slot = compute_guard::acquire_slot();
        $this->assertNotNull($slot, 'the single global slot must be free again, not stuck held');
        $slot->release();
    }
}
