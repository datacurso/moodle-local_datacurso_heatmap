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
 * The words of {@see period_change}: the badge of a change, what it means, the three summary
 * cards and the reading sentence.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class period_change_text {
    /** @var string Component of the strings. */
    private const COMPONENT = 'local_datacurso_heatmap';

    /**
     * The short badge of a map cell or table row: "▲ 12 pts", "▼ 9 pts", "= no change", "new".
     *
     * @param array $change {@see period_change::activity()}.
     * @return string
     */
    public static function badge(array $change): string {
        return match ($change['status']) {
            period_change::UP => get_string('change:badge:up', self::COMPONENT, $change['points']),
            period_change::DOWN => get_string('change:badge:down', self::COMPONENT, $change['points']),
            period_change::NEW => get_string('change:badge:new', self::COMPONENT),
            default => get_string('change:badge:same', self::COMPONENT),
        };
    }

    /**
     * The same as a full sentence, for screen readers.
     *
     * @param array $change {@see period_change::activity()}.
     * @return string
     */
    public static function label(array $change): string {
        return match ($change['status']) {
            period_change::UP => get_string('change:label:up', self::COMPONENT, $change['points']),
            period_change::DOWN => get_string('change:label:down', self::COMPONENT, $change['points']),
            period_change::NEW => get_string('change:label:new', self::COMPONENT),
            default => get_string('change:label:same', self::COMPONENT, (int) period_change::MIN_POINTS),
        };
    }

    /**
     * What a change means, in plain words.
     *
     * @param array $change {@see period_change::activity()}.
     * @return string
     */
    public static function meaning(array $change): string {
        $key = match ($change['status']) {
            period_change::UP => $change['big'] ? 'bigup' : 'up',
            period_change::DOWN => $change['big'] ? 'bigdown' : 'down',
            period_change::NEW => 'new',
            default => 'same',
        };
        return get_string('change:meaning:' . $key, self::COMPONENT, (int) period_change::MIN_POINTS);
    }

    /**
     * Name of the compared period by its length: "the previous 4 weeks".
     *
     * @param int $seconds Length of the current period.
     * @return string
     */
    public static function period_label(int $seconds): string {
        $days = max(1, (int) round($seconds / DAYSECS));
        if ($days % 7 === 0) {
            $weeks = intdiv($days, 7);
            return $weeks === 1
                ? get_string('change:period:week', self::COMPONENT)
                : get_string('change:period:weeks', self::COMPONENT, $weeks);
        }
        return $days === 1
            ? get_string('change:period:day', self::COMPONENT)
            : get_string('change:period:days', self::COMPONENT, $days);
    }

    /**
     * The summary of a period against the previous one: three cards, a note when no change can be
     * given and the reading sentence.
     *
     * @param array $compared {@see report::compare()} (earlier period first).
     * @param string[] $names Name of every activity that can be visited, by course module id.
     * @param int $seconds Length of the current period.
     * @return array{comparable: bool, note: string, hasnote: bool, cards: array[], sentence: string,
     *      hassentence: bool}
     */
    public static function summary(array $compared, array $names, int $seconds): array {
        $state = period_change::state($compared);
        $comparable = $state === period_change::STATE_OK;
        $cmids = array_keys($names);
        $now = period_change::figures($compared['after'], $cmids);
        $before = $comparable ? period_change::figures($compared['before'], $cmids) : null;
        $period = self::period_label($seconds);
        $note = match ($state) {
            period_change::STATE_NOTENOUGH => get_string('change:notenough', self::COMPONENT),
            period_change::STATE_NODATA => get_string('change:nodataprevious', self::COMPONENT),
            default => '',
        };
        $cards = [
            self::card('reach', $now['avgreach'] === null ? '—' : percent::format($now['avgreach']), $before === null
                ? null : self::points_delta($now['avgreach'], $before['avgreach'], $period), true),
            self::card('students', (string) $now['students'], $before === null
                ? null : self::count_delta($now['students'], $before['students']), true),
            self::card('notvisited', (string) $now['notvisited'], $before === null
                ? null : self::count_delta($now['notvisited'], $before['notvisited']), false),
        ];
        $sentence = $comparable ? self::sentence($compared, $names, $now['avgreach'], $before['avgreach']) : '';
        return [
            'comparable' => $comparable,
            'note' => $note,
            'hasnote' => $note !== '',
            'cards' => $cards,
            'sentence' => $sentence,
            'hassentence' => $sentence !== '',
        ];
    }

    /**
     * One summary card.
     *
     * @param string $key Card key.
     * @param string $value Figure shown.
     * @param ?array $delta {@see self::points_delta()} or {@see self::count_delta()}, null without change.
     * @param bool $morebetter Whether a higher figure is the better one.
     * @return array
     */
    private static function card(string $key, string $value, ?array $delta, bool $morebetter): array {
        $card = [
            'key' => $key,
            'label' => get_string('change:card:' . $key, self::COMPONENT),
            'value' => $value,
            'haschange' => $delta !== null,
            'changetext' => '',
            'arrow' => '',
            'isbetter' => false,
            'isworse' => false,
            'issame' => false,
        ];
        if ($delta === null) {
            return $card;
        }
        $card['changetext'] = $delta['text'];
        $card['arrow'] = $delta['sign'] > 0 ? '▲' : ($delta['sign'] < 0 ? '▼' : '=');
        $card['issame'] = $delta['sign'] === 0;
        $card['isbetter'] = $delta['sign'] !== 0 && ($delta['sign'] > 0) === $morebetter;
        $card['isworse'] = $delta['sign'] !== 0 && !$card['isbetter'];
        return $card;
    }

    /**
     * The change of the average reach, in points.
     *
     * @param ?int $now Current average, null without figures.
     * @param ?int $before Earlier average.
     * @param string $period Name of the compared period.
     * @return ?array{sign: int, text: string} Null when either average is unknown.
     */
    private static function points_delta(?int $now, ?int $before, string $period): ?array {
        if ($now === null || $before === null) {
            return null;
        }
        $points = $now - $before;
        if ($points === 0) {
            return ['sign' => 0, 'text' => get_string('change:card:same', self::COMPONENT)];
        }
        $key = abs($points) === 1 ? 'change:card:point' : 'change:card:points';
        return [
            'sign' => $points <=> 0,
            'text' => get_string($key, self::COMPONENT, (object) ['points' => abs($points), 'period' => $period]),
        ];
    }

    /**
     * The change of a count.
     *
     * @param int $now Current count.
     * @param int $before Earlier count.
     * @return array{sign: int, text: string}
     */
    private static function count_delta(int $now, int $before): array {
        $difference = $now - $before;
        if ($difference === 0) {
            return ['sign' => 0, 'text' => get_string('change:card:same', self::COMPONENT)];
        }
        $key = $difference > 0 ? 'change:card:more' : 'change:card:fewer';
        return ['sign' => $difference <=> 0, 'text' => get_string($key, self::COMPONENT, abs($difference))];
    }

    /**
     * The reading sentence generated from the figures.
     *
     * @param array $compared {@see report::compare()}.
     * @param string[] $names Activity names by course module id.
     * @param ?int $now Current average reach.
     * @param ?int $before Earlier average reach.
     * @return string Empty without average figures.
     */
    private static function sentence(array $compared, array $names, ?int $now, ?int $before): string {
        if ($now === null || $before === null) {
            return '';
        }
        $a = (object) ['now' => percent::format($now), 'before' => percent::format($before)];
        $key = $now > $before ? 'change:sentence:more' : ($now < $before ? 'change:sentence:fewer' : 'change:sentence:same');
        $text = get_string($key, self::COMPONENT, $a);
        $movers = period_change::movers(period_change::activities($compared));
        $riser = $movers['riser'] !== null ? ($names[$movers['riser']] ?? null) : null;
        $faller = $movers['faller'] !== null ? ($names[$movers['faller']] ?? null) : null;
        if ($riser !== null && $faller !== null) {
            return $text . ' ' . get_string('change:sentence:both', self::COMPONENT, (object) ['up' => $riser, 'down' => $faller]);
        }
        if ($riser !== null) {
            return $text . ' ' . get_string('change:sentence:risen', self::COMPONENT, $riser);
        }
        if ($faller !== null) {
            return $text . ' ' . get_string('change:sentence:fallen', self::COMPONENT, $faller);
        }
        return $text;
    }
}
