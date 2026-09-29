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
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle. If not, see <http://www.gnu.org/licenses/>.

namespace local_datacurso_heatmap\local;

defined('MOODLE_INTERNAL') || die();

/**
 * Snapshot window identity (design/Window identity): a viewkey is either a relative id
 * (`last7`, `last30`, `last90`, `prev7`, `prev30`, `prev90`, `start180`) or a custom
 * `c:YYYYMMDD-YYYYMMDD` range, always resolved against an EXPLICIT {@see \DateTimeZone}, never the
 * ambient user timezone -- this is what makes {@see \local_datacurso_heatmap\local\snapshot_builder}
 * deterministic for a course viewed in several timezones and for a CLI/adhoc build with no logged
 * in user at all.
 *
 * A relative id's window is recomputed from "today" every call, so the SAME key survives a
 * midnight rollover: `last30`'s window simply shifts by one day, and a snapshot row built
 * yesterday for `last30` is treated as STALE (its `windowstart`/`windowend` no longer match), not
 * missing -- {@see snapshot::fetch()} serves it labelled with its age while a rebuild is queued.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class viewkey {
    /** @var int[] Relative "last N days" / "previous N days" window lengths this class knows. */
    private const STANDARD_DAYS = [7, 30, 90];

    /** @var string Relative id for the course's own start, capped, standard-tab window. */
    public const START_ID = 'start180';

    /** @var int Cap (inclusive days) for {@see self::START_ID}. */
    private const START_MAXDAYS = 180;

    /** @var string Prefix for a "previous equal-length period" relative id. */
    private const PREV_PREFIX = 'prev';

    /** @var string Prefix for a "last N days" relative id. */
    private const LAST_PREFIX = 'last';

    /** @var string Custom-range viewkey prefix. */
    private const CUSTOM_PREFIX = 'c:';

    /** @var string Regex matching a custom-range viewkey's two YYYYMMDD dates. */
    private const CUSTOM_PATTERN = '/^c:(\d{8})-(\d{8})$/';

    /**
     * Classify an actual [start, end) window into its viewkey id, recomputing every known relative
     * window fresh (so a midnight rollover is transparently absorbed) and falling back to a custom
     * `c:YYYYMMDD-YYYYMMDD` id, dated in the given timezone, when nothing matches.
     *
     * @param \stdClass $course Course record (only `startdate` is read, for {@see self::START_ID}).
     * @param string $kind Unused by the matching itself, kept for callers that want a symmetrical
     *      `classify($course, $kind, ...)`/`window($course, $viewkey, ...)` pair; every relative id
     *      resolves identically regardless of kind.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param \DateTimeZone $tz Explicit timezone (never the ambient user one).
     * @return string A relative id, or a custom `c:YYYYMMDD-YYYYMMDD` id.
     */
    public static function classify(\stdClass $course, string $kind, int $start, int $end, \DateTimeZone $tz): string {
        foreach (self::relative_ids() as $id) {
            $window = self::window($course, $id, $tz);
            if ($window['start'] === $start && $window['end'] === $end) {
                return $id;
            }
        }
        $startdate = (new \DateTimeImmutable('@' . $start))->setTimezone($tz)->format('Ymd');
        $enddateinclusive = (new \DateTimeImmutable('@' . ($end - 1)))->setTimezone($tz)->format('Ymd');
        return self::CUSTOM_PREFIX . $startdate . '-' . $enddateinclusive;
    }

    /**
     * Resolve a viewkey id into a concrete [start, end) window, in the given explicit timezone.
     *
     * @param \stdClass $course Course record (only `startdate` is read, for {@see self::START_ID}).
     * @param string $viewkeyid A relative id (from {@see self::relative_ids()} or
     *      {@see self::START_ID}), or a custom `c:YYYYMMDD-YYYYMMDD` id.
     * @param \DateTimeZone $tz Explicit timezone (never the ambient user one).
     * @return array{start: int, end: int} Half-open Unix timestamp window.
     * @throws \moodle_exception If $viewkeyid matches none of the known shapes.
     */
    public static function window(\stdClass $course, string $viewkeyid, \DateTimeZone $tz): array {
        if (preg_match(self::CUSTOM_PATTERN, $viewkeyid, $matches)) {
            $start = \DateTimeImmutable::createFromFormat('!Ymd', $matches[1], $tz);
            $end = \DateTimeImmutable::createFromFormat('!Ymd', $matches[2], $tz)->modify('+1 day');
            return ['start' => $start->getTimestamp(), 'end' => $end->getTimestamp()];
        }
        if ($viewkeyid === self::START_ID) {
            return self::course_default_window($course, self::START_MAXDAYS, $tz);
        }
        if (str_starts_with($viewkeyid, self::PREV_PREFIX)) {
            $days = (int) substr($viewkeyid, strlen(self::PREV_PREFIX));
            if ($days > 0 && in_array($days, self::STANDARD_DAYS, true)) {
                $last = self::last_n_window($days, $tz);
                $end = $last['start'];
                return ['start' => $end - $days * DAYSECS, 'end' => $end];
            }
        }
        if (str_starts_with($viewkeyid, self::LAST_PREFIX)) {
            $days = (int) substr($viewkeyid, strlen(self::LAST_PREFIX));
            if ($days > 0 && in_array($days, self::STANDARD_DAYS, true)) {
                return self::last_n_window($days, $tz);
            }
        }
        throw new \moodle_exception('invalidrequest', 'local_datacurso_heatmap');
    }

    /**
     * Every known relative id, `start180` last so an ordinary `last7`/`last30`/`last90` window
     * (much more common) is never mismatched against it first.
     *
     * @return string[] Relative viewkey ids.
     */
    private static function relative_ids(): array {
        $ids = [];
        foreach (self::STANDARD_DAYS as $days) {
            $ids[] = self::LAST_PREFIX . $days;
        }
        foreach (self::STANDARD_DAYS as $days) {
            $ids[] = self::PREV_PREFIX . $days;
        }
        $ids[] = self::START_ID;
        return $ids;
    }

    /**
     * "Last N days ending today", inclusive, in the given timezone.
     *
     * @param int $days Window length in days.
     * @param \DateTimeZone $tz Explicit timezone.
     * @return array{start: int, end: int} Half-open Unix timestamp window.
     */
    private static function last_n_window(int $days, \DateTimeZone $tz): array {
        $today = new \DateTimeImmutable('today', $tz);
        $start = $today->modify('-' . ($days - 1) . ' days');
        return ['start' => $start->getTimestamp(), 'end' => $today->modify('+1 day')->getTimestamp()];
    }

    /**
     * The course's own "since it started" window, capped at $maxdays (mirrors view.php's
     * `local_datacurso_heatmap_view_course_default()`, but timestamp-based and against an explicit
     * timezone rather than the ambient user one, so a snapshot build is deterministic).
     *
     * @param \stdClass $course Course record.
     * @param int $maxdays Longest span (inclusive days) this window may keep.
     * @param \DateTimeZone $tz Explicit timezone.
     * @return array{start: int, end: int} Half-open Unix timestamp window.
     */
    private static function course_default_window(\stdClass $course, int $maxdays, \DateTimeZone $tz): array {
        $today = new \DateTimeImmutable('today', $tz);
        $earliest = $today->modify('-' . ($maxdays - 1) . ' days');
        $end = $today->modify('+1 day');
        $coursestart = (int) $course->startdate;
        if ($coursestart <= 0) {
            return ['start' => $earliest->getTimestamp(), 'end' => $end->getTimestamp()];
        }
        $start = (new \DateTimeImmutable('@' . $coursestart))->setTimezone($tz)->setTime(0, 0);
        if ($start > $today) {
            $start = $today;
        }
        if ($start < $earliest) {
            $start = $earliest;
        }
        return ['start' => $start->getTimestamp(), 'end' => $end->getTimestamp()];
    }
}
