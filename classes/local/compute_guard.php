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

defined('MOODLE_INTERNAL') || die();

/**
 * Stampede protection for on-demand snapshot computation (spec/compute_guard stampede protection).
 *
 * A global pool of {@see config::compute_slots()} slots bounds how many expensive computations may
 * run concurrently across the WHOLE site; a per-key lock additionally ensures at most one caller
 * ever computes the exact same (course, viewkey) at once, so two teachers opening the same course
 * in the same second do not both pay the cost.
 *
 * Every lock is acquired with a timeout of 0 (never blocks): a caller that cannot get a slot, or
 * loses the per-key race, gets `null` back immediately and is expected to fall back to serving a
 * stale snapshot or queuing an adhoc build (see {@see snapshot::fetch()}) -- this class never makes
 * a web request wait on a lock.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class compute_guard {
    /** @var string Lock factory resource shared with {@see snapshot_builder}'s own `snapc_` lock. */
    private const LOCK_RESOURCE = 'local_datacurso_heatmap';

    /** @var string Prefix for a per-(course, viewkey) single-flight lock. */
    private const KEY_PREFIX = 'snapk_';

    /** @var string Prefix for a global compute-slot lock. */
    private const SLOT_PREFIX = 'computeslot_';

    /**
     * Run $fn under a free global slot AND the per-key single-flight lock, or return null when
     * either is unavailable. Both locks are released in `finally`, including when $fn throws (the
     * exception itself still propagates to the caller).
     *
     * @param string $key A key that uniquely identifies what is being computed (e.g.
     *      "{$courseid}:{$groupid}:{$viewkey}"); hashed internally, never used verbatim as the lock
     *      resource name.
     * @param callable $fn Zero-argument callable that performs the actual (expensive) computation.
     * @return mixed The callable's return value, or null if no slot/key-lock was available.
     */
    public static function run(string $key, callable $fn) {
        $factory = \core\lock\lock_config::get_lock_factory(self::LOCK_RESOURCE);

        $slotlock = self::acquire_slot();
        if (!$slotlock) {
            return null;
        }

        try {
            $keylock = $factory->get_lock(self::KEY_PREFIX . sha1($key), 0);
            if (!$keylock) {
                return null;
            }
            try {
                return $fn();
            } finally {
                $keylock->release();
            }
        } finally {
            $slotlock->release();
        }
    }

    /**
     * Try to take one global compute slot without blocking (timeout 0). Used directly by
     * {@see snapshot_builder::build_course()}, which holds one slot for a whole bundle build. The
     * caller MUST release the returned lock in a `finally`.
     *
     * @return \core\lock\lock|null The slot lock, or null when every slot is busy.
     */
    public static function acquire_slot(): ?\core\lock\lock {
        $factory = \core\lock\lock_config::get_lock_factory(self::LOCK_RESOURCE);
        $slots = config::compute_slots();
        for ($i = 0; $i < $slots; $i++) {
            $lock = $factory->get_lock(self::SLOT_PREFIX . $i, 0);
            if ($lock) {
                return $lock;
            }
        }
        return null;
    }

    /**
     * Whether at least one compute slot is free right now (probe: take one and release it
     * immediately). Racy by nature; only used to stop a bounded cron stage early.
     *
     * @return bool
     */
    public static function has_free_slot(): bool {
        $lock = self::acquire_slot();
        if (!$lock) {
            return false;
        }
        $lock->release();
        return true;
    }
}
