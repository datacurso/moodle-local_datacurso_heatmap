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
 * The change of a period against the previous one: thresholds, the 3-point rule, the privacy
 * floor, new activities, the summary cards and the reading sentence.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_datacurso_heatmap\local\period_change
 * @covers \local_datacurso_heatmap\local\period_change_text
 */
final class period_change_test extends \advanced_testcase {
    /**
     * One side of a report::compare() result.
     *
     * @param int $population Students counted.
     * @param array $reach Students reached, by cmid.
     * @param bool $suppressed Whether the side is hidden for privacy.
     * @return array
     */
    private function side(int $population, array $reach, bool $suppressed = false): array {
        $metrics = [];
        foreach ($reach as $cmid => $count) {
            $metrics[$cmid] = ['views' => $count, 'seconds' => 0.0, 'reach' => $count, 'timereach' => 0];
        }
        return ['population' => $population, 'suppressed' => $suppressed, 'metrics' => $suppressed ? [] : $metrics];
    }

    /**
     * A report::compare() result built from the two sides.
     *
     * @param array $before Earlier side.
     * @param array $after Later side.
     * @return array
     */
    private function compared(array $before, array $after): array {
        $rows = [];
        if (!$before['suppressed'] && !$after['suppressed']) {
            foreach (array_unique(array_merge(array_keys($before['metrics']), array_keys($after['metrics']))) as $cmid) {
                $rows[$cmid] = [
                    'before' => $before['metrics'][$cmid] ?? null,
                    'after' => $after['metrics'][$cmid] ?? null,
                ];
            }
        }
        return ['before' => $before, 'after' => $after, 'rows' => $rows];
    }

    /**
     * Status and points of one activity for a given pair of reach counts over 100 students.
     *
     * @param int $before Reached before.
     * @param int $after Reached after.
     * @return array
     */
    private function change_of(int $before, int $after): array {
        $compared = $this->compared($this->side(100, [7 => $before]), $this->side(100, [7 => $after]));
        return period_change::activity($compared['rows'][7], 100, 100);
    }

    /**
     * Less than 3 points reads as no change; exactly 3 points is a change, up or down.
     */
    public function test_the_three_point_rule(): void {
        $this->assertSame(period_change::SAME, $this->change_of(40, 42)['status']);
        $this->assertSame(period_change::SAME, $this->change_of(40, 38)['status']);
        $this->assertSame(period_change::SAME, $this->change_of(40, 40)['status']);
        $up = $this->change_of(40, 43);
        $this->assertSame(period_change::UP, $up['status']);
        $this->assertSame(3, $up['points']);
        $down = $this->change_of(40, 37);
        $this->assertSame(period_change::DOWN, $down['status']);
        $this->assertSame(3, $down['points']);
    }

    /**
     * Points are the difference of two percentages, each over its own population.
     */
    public function test_points_are_a_difference_of_percentages_of_each_period(): void {
        $row = ['before' => ['reach' => 10], 'after' => ['reach' => 30]];
        // 10 of 20 = 50 %; 30 of 40 = 75 %: 25 points, not the 20 more students.
        $change = period_change::activity($row, 20, 40);
        $this->assertSame(period_change::UP, $change['status']);
        $this->assertSame(25, $change['points']);
        $this->assertTrue($change['big']);
    }

    /**
     * A rise or a fall of 10 points or more is a big one.
     */
    public function test_big_changes_start_at_ten_points(): void {
        $this->assertFalse($this->change_of(40, 49)['big']);
        $this->assertTrue($this->change_of(40, 50)['big']);
        $this->assertTrue($this->change_of(40, 20)['big']);
    }

    /**
     * An activity with no figures before is new, with no points; one that lost every student
     * counts as a fall to 0 %.
     */
    public function test_new_activity_and_an_activity_that_lost_everyone(): void {
        $new = period_change::activity(['before' => null, 'after' => ['reach' => 5]], 10, 10);
        $this->assertSame(period_change::NEW, $new['status']);
        $this->assertSame(0, $new['points']);
        $gone = period_change::activity(['before' => ['reach' => 5], 'after' => null], 10, 10);
        $this->assertSame(period_change::DOWN, $gone['status']);
        $this->assertSame(50, $gone['points']);
    }

    /**
     * The change is only given when both periods meet the minimum group size and have data.
     */
    public function test_privacy_floor_and_empty_periods(): void {
        $ok = $this->compared($this->side(10, [1 => 5]), $this->side(10, [1 => 6]));
        $this->assertSame(period_change::STATE_OK, period_change::state($ok));
        $this->assertCount(1, period_change::activities($ok));

        $hiddenbefore = $this->compared($this->side(3, [], true), $this->side(10, [1 => 6]));
        $this->assertSame(period_change::STATE_NOTENOUGH, period_change::state($hiddenbefore));
        $this->assertSame([], period_change::activities($hiddenbefore));
        $hiddenafter = $this->compared($this->side(10, [1 => 6]), $this->side(4, [], true));
        $this->assertSame(period_change::STATE_NOTENOUGH, period_change::state($hiddenafter));

        $emptybefore = $this->compared($this->side(10, []), $this->side(10, [1 => 6]));
        $this->assertSame(period_change::STATE_NODATA, period_change::state($emptybefore));
        $this->assertSame([], period_change::activities($emptybefore));
    }

    /**
     * The figures of a period: average reach over the activities with data, students counted and
     * the course's activities nobody visited (those without figures included).
     */
    public function test_figures_of_a_period(): void {
        $side = $this->side(10, [1 => 5, 2 => 0, 3 => 10]);
        $figures = period_change::figures($side, [1, 2, 3, 4]);
        $this->assertSame(50, $figures['avgreach']);
        $this->assertSame(10, $figures['students']);
        $this->assertSame(2, $figures['notvisited']);
        $this->assertNull(period_change::figures($this->side(10, []), [1])['avgreach']);
    }

    /**
     * The summary: three cards with their direction, better green, worse red, equal neutral.
     */
    public function test_cards_directions(): void {
        $before = $this->side(20, [1 => 7, 2 => 8, 3 => 0, 4 => 0]);
        $after = $this->side(20, [1 => 8, 2 => 9, 3 => 0, 4 => 4]);
        $summary = period_change_text::summary(
            $this->compared($before, $after),
            [1 => 'Task 1', 2 => 'Forum', 3 => 'Quiz', 4 => 'Video'],
            14 * DAYSECS
        );
        $this->assertTrue($summary['comparable']);
        [$reach, $students, $notvisited] = $summary['cards'];
        $this->assertSame('reach', $reach['key']);
        $this->assertSame('26%', $reach['value']);
        $this->assertTrue($reach['isbetter']);
        $this->assertStringContainsString('7 points', $reach['changetext']);
        $this->assertStringContainsString('previous 2 weeks', $reach['changetext']);
        $this->assertTrue($students['issame']);
        $this->assertStringContainsString('same as the previous period', $students['changetext']);
        $this->assertSame('1', $notvisited['value']);
        $this->assertTrue($notvisited['isbetter'], 'one activity fewer unvisited is better');
        $this->assertStringContainsString('1 fewer than the previous period', $notvisited['changetext']);
    }

    /**
     * More activities left unvisited is worse (red).
     */
    public function test_more_unvisited_activities_is_worse(): void {
        $before = $this->side(20, [1 => 5, 2 => 5]);
        $after = $this->side(20, [1 => 5, 2 => 0]);
        $summary = period_change_text::summary($this->compared($before, $after), [1 => 'A', 2 => 'B'], 7 * DAYSECS);
        $notvisited = $summary['cards'][2];
        $this->assertTrue($notvisited['isworse']);
        $this->assertStringContainsString('1 more than the previous period', $notvisited['changetext']);
        $this->assertStringContainsString('previous week', $summary['cards'][0]['changetext']);
    }

    /**
     * The reading sentence names the biggest riser and the biggest faller, only changes of 3
     * points or more, and says what happened to the average.
     */
    public function test_reading_sentence(): void {
        $before = $this->side(100, [1 => 35, 2 => 40, 3 => 30, 4 => 20]);
        $after = $this->side(100, [1 => 60, 2 => 30, 3 => 31, 4 => 22]);
        $names = [1 => 'Task 1', 2 => 'Questions forum', 3 => 'Page', 4 => 'Video'];
        $summary = period_change_text::summary($this->compared($before, $after), $names, 28 * DAYSECS);
        $this->assertSame(
            'This period more students reached the activities than in the previous one (36% vs 31%). '
                . 'It rose mostly in Task 1; it fell in Questions forum.',
            $summary['sentence']
        );
        $this->assertStringContainsString('previous 4 weeks', $summary['cards'][0]['changetext']);
    }

    /**
     * Without a change of 3 points or more the sentence names no activity; a fall says "fewer".
     */
    public function test_reading_sentence_without_movers_and_with_a_fall(): void {
        $before = $this->side(100, [1 => 40, 2 => 40]);
        $after = $this->side(100, [1 => 41, 2 => 39]);
        $summary = period_change_text::summary($this->compared($before, $after), [1 => 'A', 2 => 'B'], 7 * DAYSECS);
        $this->assertSame('The reach of the activities stayed the same as in the previous period (40%).', $summary['sentence']);

        $fall = period_change_text::summary(
            $this->compared($this->side(100, [1 => 50, 2 => 40]), $this->side(100, [1 => 40, 2 => 40])),
            [1 => 'A', 2 => 'B'],
            7 * DAYSECS
        );
        $this->assertSame(
            'This period fewer students reached the activities than in the previous one (40% vs 45%). It fell mostly in A.',
            $fall['sentence']
        );
    }

    /**
     * With a period under the minimum group size no change, no sentence and the plain note.
     */
    public function test_not_enough_students_gives_no_change(): void {
        $compared = $this->compared($this->side(3, [], true), $this->side(10, [1 => 6]));
        $summary = period_change_text::summary($compared, [1 => 'A'], 7 * DAYSECS);
        $this->assertFalse($summary['comparable']);
        $this->assertSame('Not enough students in one of the periods to compare', $summary['note']);
        $this->assertSame('', $summary['sentence']);
        foreach ($summary['cards'] as $card) {
            $this->assertFalse($card['haschange']);
        }
        $this->assertSame('60%', $summary['cards'][0]['value']);
    }

    /**
     * A previous period with students but no data gets its own note.
     */
    public function test_previous_period_without_data_has_its_own_note(): void {
        $compared = $this->compared($this->side(10, []), $this->side(10, [1 => 6]));
        $summary = period_change_text::summary($compared, [1 => 'A'], 7 * DAYSECS);
        $this->assertFalse($summary['comparable']);
        $this->assertSame('The previous period has no data to compare with.', $summary['note']);
    }

    /**
     * Badge, accessible label and meaning of each status.
     */
    public function test_badge_label_and_meaning(): void {
        $up = ['status' => period_change::UP, 'points' => 12, 'big' => true];
        $this->assertSame('up 12 points', period_change_text::badge($up));
        $this->assertSame('Many more students reached this activity', period_change_text::meaning($up));
        $down = ['status' => period_change::DOWN, 'points' => 9, 'big' => false];
        $this->assertSame('down 9 points', period_change_text::badge($down));
        $this->assertSame(
            'Fewer students entered; check whether it is still visible or useful',
            period_change_text::meaning($down)
        );
        $same = ['status' => period_change::SAME, 'points' => 1, 'big' => false];
        $this->assertSame('no change', period_change_text::badge($same));
        $this->assertSame('No significant change (less than 3 points)', period_change_text::meaning($same));
        $new = ['status' => period_change::NEW, 'points' => 0, 'big' => false];
        $this->assertSame('new', period_change_text::badge($new));
        $this->assertStringContainsString('9 points', period_change_text::label($down));
    }

    /**
     * The compared period is named in weeks when the length is a whole number of them.
     */
    public function test_period_labels(): void {
        $this->assertSame('the previous day', period_change_text::period_label(DAYSECS));
        $this->assertSame('the previous 10 days', period_change_text::period_label(10 * DAYSECS));
        $this->assertSame('the previous week', period_change_text::period_label(7 * DAYSECS));
        $this->assertSame('the previous 4 weeks', period_change_text::period_label(28 * DAYSECS));
    }
}
