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

namespace local_datacurso_heatmap\local\ai;

use local_datacurso_heatmap\local\report;
use local_datacurso_heatmap\local\snapshot_pending;
use local_datacurso_heatmap\local\story\builder;
use local_datacurso_heatmap\local\story\link;

/**
 * The course story for the AI assistant: the plugin builds the story from its fixed templates and
 * the assistant only hands the teacher a signed download link, so no figure of the file passes
 * through the model.
 *
 * The answer is the usual meta, a short summary with the same figures as the file (aggregates and
 * activity names only), the link (bound to the current user, the course, the period, the group and
 * the format, valid {@see link::LIFETIME} seconds), its file name and its expiry. While the data is
 * being prepared `meta.pending` is true and there is no link; under the minimum group size there
 * are no figures and no link either.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class story_tool {
    /**
     * Build the story answer.
     *
     * @param int $courseid Course id.
     * @param array $filters Unprefixed filters (from, to, groupid).
     * @param string $format 'pdf' or 'xlsx'.
     * @return array{meta: array, summary: array, downloadurl: string, filename: string, expires: int}
     */
    public static function run(int $courseid, array $filters, string $format): array {
        global $USER;
        $request = course_request::open($courseid, 'map', $filters);
        $response = $request->response();
        $answer = ['summary' => self::summary(null), 'downloadurl' => '', 'filename' => '', 'expires' => 0];
        $story = self::story($request);
        if ($story === null) {
            return ['meta' => $response->export()] + $answer;
        }
        $response->set_population((int) $story['population'], (bool) $story['suppressed']);
        $answer['summary'] = self::summary($story);
        if (!$story['suppressed']) {
            $url = link::create((int) $USER->id, $courseid, $story['start'], $story['end'], $story['groupid'], $format);
            $claims = link::verify((string) $url->get_param('token'), (int) $USER->id);
            $answer['downloadurl'] = $url->out(false);
            $answer['filename'] = self::filename($request->course(), $story, $format);
            $answer['expires'] = $claims['exp'];
        }
        return ['meta' => $response->export()] + $answer;
    }

    /**
     * The story of the request's period and group, or null without access or while pending.
     *
     * @param course_request $request Request.
     * @return array|null
     */
    private static function story(course_request $request): ?array {
        if ($request->noaccess()) {
            return null;
        }
        $dates = $request->tab()['dates'];
        try {
            return builder::build($request->course(), (int) $dates['start'], (int) $dates['end'], $request->groupid());
        } catch (snapshot_pending $exception) {
            $request->response()->mark_pending();
            return null;
        }
    }

    /**
     * The key figures of a story; empty without one.
     *
     * @param array|null $story Story.
     * @return array
     */
    private static function summary(?array $story): array {
        $summary = ['activestudents' => null, 'population' => 0, 'views' => 0, 'activeseconds' => 0, 'activetime' => '',
            'previousviews' => 0, 'changepct' => null, 'stars' => [], 'nudges' => []];
        if ($story === null || $story['suppressed']) {
            return $summary;
        }
        $movement = $story['movement'];
        return [
            'activestudents' => $movement['active'],
            'population' => (int) $story['population'],
            'views' => (int) $movement['views'],
            'activeseconds' => (int) $movement['seconds'],
            'activetime' => report::format_duration((int) $movement['seconds']),
            'previousviews' => (int) $story['previous']['views'],
            'changepct' => $story['previous']['change'],
            'stars' => array_column($story['stars'], 'name'),
            'nudges' => array_column($story['nudges'], 'name'),
        ];
    }

    /**
     * Name of the file the link downloads, without the generation time it gets when downloaded.
     *
     * @param \stdClass $course Course record.
     * @param array $story Story.
     * @param string $format 'pdf' or 'xlsx'.
     * @return string
     */
    private static function filename(\stdClass $course, array $story, string $format): string {
        $short = \core_text::substr($course->shortname, 0, 40);
        $shortname = \core_text::strtolower($short);
        $slug = 'heatmap-' . $shortname . '-story-' . $story['from'] . '_' . $story['to'];
        return clean_filename($slug) . '.' . $format;
    }
}
