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
 * A hand-made course story, shaped like {@see \local_datacurso_heatmap\local\story\builder::build()},
 * for the tests of the sentences and the files of the story.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait story_fixtures {
    /**
     * One activity of a story.
     *
     * @param int $cmid Course module id.
     * @param string $name Name.
     * @param int $reach Students reached.
     * @param int $pct Reach percent.
     * @param int|null $time Average seconds.
     * @param int|null $scroll Reading percent.
     * @param int $level Heat level.
     * @return array
     */
    protected function story_activity(int $cmid, string $name, int $reach, int $pct, ?int $time, ?int $scroll, int $level): array {
        return [
            'cmid' => $cmid, 'name' => $name, 'type' => 'page', 'section' => 'Unit 1', 'visible' => true,
            'reachcount' => $reach, 'reachpct' => $pct, 'views' => $reach * 2, 'avgtimeseconds' => $time,
            'scrollpct' => $scroll, 'level' => $level,
        ];
    }

    /**
     * A complete story with figures.
     *
     * @return array
     */
    protected function sample_story(): array {
        $star = $this->story_activity(11, 'Reading 1', 13, 93, 360, 85, 6);
        $nudge = $this->story_activity(12, 'Forum', 3, 21, 60, null, 3) + ['finding' => 'coldactivity'];
        $unopened = $this->story_activity(13, 'Quiz', 0, 0, null, null, 1) + ['finding' => null];
        return [
            'courseid' => 2, 'coursename' => 'Pilot course', 'start' => 1793509200, 'end' => 1795582800,
            'from' => '2026-11-01', 'to' => '2026-11-24', 'days' => 24, 'groupid' => 0, 'groupname' => '',
            'minsize' => 5, 'privacynote' => '', 'freshness' => 'Data updated 5 minutes ago',
            'population' => 14, 'suppressed' => false,
            'movement' => ['active' => 13, 'views' => 340, 'seconds' => 66000],
            'previous' => ['views' => 272, 'seconds' => 50000, 'change' => 25, 'from' => '2026-10-08',
                'to' => '2026-10-31', 'days' => 24],
            'trend' => ['days' => [['date' => '2026-11-18', 'count' => 9]], 'truncated' => false,
                'busiest' => ['date' => '2026-11-18', 'count' => 9], 'windowfrom' => '2026-11-18',
                'windowto' => '2026-11-18', 'quiet' => null],
            'sections' => [
                ['name' => 'Unit 1', 'reachcount' => 13, 'reachpct' => 93, 'level' => 6],
                ['name' => 'Unit 3', 'reachcount' => 5, 'reachpct' => 36, 'level' => 3],
                ['name' => 'Unit 4', 'reachcount' => 0, 'reachpct' => 0, 'level' => 1],
            ],
            'activities' => [$star, $nudge, $unopened],
            'stars' => [$star],
            'nudges' => [$unopened, $nudge],
            'suggestions' => [
                ['type' => 'coldactivity', 'name' => 'Forum', 'cmid' => 12, 'modname' => 'page', 'section' => 'Unit 1'],
                ['type' => 'shallowread', 'name' => '', 'cmid' => 0, 'modname' => '', 'section' => ''],
            ],
            'emptyreason' => '',
        ];
    }
}
