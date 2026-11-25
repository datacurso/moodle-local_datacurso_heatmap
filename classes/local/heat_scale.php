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
 * The heat scale shared by the course map, the institutional view and the downloads: six
 * buckets with fixed, absolute thresholds per metric, so the same value always gets the same
 * colour. Bucket 1 is an exact zero (a real value, never "no data").
 *
 * Bucketing for a value v and the metric bounds [b1, b2, b3, b4]: 1 when v is 0, 2 when
 * 0 < v < b1, 3 when b1 <= v < b2, 4 when b2 <= v < b3, 5 when b3 <= v < b4, 6 when v >= b4.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class heat_scale {
    /** @var int Number of buckets, 1 (zero) to 6. */
    public const BUCKETS = 6;

    /**
     * @var array<string, float[]> Bounds separating buckets 2 to 6, per metric, in the metric's
     * own unit: percentages for alcance and scroll, minutes for tiempo, events per contributing
     * student for frustracion.
     */
    public const THRESHOLDS = [
        'alcance' => [20.0, 40.0, 60.0, 80.0],
        'scroll' => [20.0, 40.0, 60.0, 80.0],
        'tiempo' => [5.0, 15.0, 30.0, 60.0],
        'frustracion' => [0.5, 1.0, 2.0, 4.0],
    ];

    /**
     * The bucket of one value.
     *
     * @param string $metric Metric name (an unknown metric uses the alcance bounds).
     * @param float $value Raw value: a percentage, SECONDS for tiempo, events per student for frustracion.
     * @return int Bucket, 1 to {@see self::BUCKETS}.
     */
    public static function bucket(string $metric, float $value): int {
        $domainvalue = $metric === 'tiempo' ? $value / MINSECS : $value;
        if ($domainvalue <= 0.0) {
            return 1;
        }
        $bucket = 2;
        foreach (self::THRESHOLDS[$metric] ?? self::THRESHOLDS['alcance'] as $bound) {
            if ($domainvalue < $bound) {
                break;
            }
            $bucket++;
        }
        return min(self::BUCKETS, $bucket);
    }

    /**
     * The legend swatches of one scale: each bucket with its localized range ("0%", "1–20%"...).
     *
     * @param string $type Legend scale: 'percent', 'minutes' or 'frustration'.
     * @return array{bucket: int, rangelabel: string}[]
     */
    public static function legend_swatches(string $type = 'percent'): array {
        $swatches = [];
        for ($bucket = 1; $bucket <= self::BUCKETS; $bucket++) {
            $swatches[] = [
                'bucket' => $bucket,
                'rangelabel' => get_string("legend:{$type}:{$bucket}", 'local_datacurso_heatmap'),
            ];
        }
        return $swatches;
    }
}
