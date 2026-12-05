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

namespace local_datacurso_heatmap\local\story;

use local_datacurso_heatmap\event\report_exported;
use local_datacurso_heatmap\local\availability;
use local_datacurso_heatmap\local\export\xlsx_writer;
use local_datacurso_heatmap\local\report;
use local_datacurso_heatmap\local\snapshot;
use local_datacurso_heatmap\local\snapshot_pending;
use local_datacurso_heatmap\local\view_state;

/**
 * One download of the course story, behind `story.php`: from the report's button (the dates and
 * group applied on the map, with the session key checked by the page) or from a plain link
 * ({@see link}). Both end in {@see self::handle()}, which checks the report access again (the
 * capability, the availability of the heatmap and the group), reads only prepared data like the
 * other downloads, builds the file and logs the export.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class request {
    /** @var string Tab name logged with the export event. */
    public const TAB = 'story';

    /** @var string[] Mime type of each format. */
    private const MIMETYPES = [
        'pdf' => 'application/pdf',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];

    /**
     * Whether the request is the report's button (a submitted form) rather than a plain link.
     *
     * The button posts a form, so it carries submitted data; a link carries only query values.
     *
     * @return bool True when form data was submitted.
     */
    public static function is_form_submission(): bool {
        return data_submitted() !== false;
    }

    /**
     * Whether the request is the confirmation form of a plain link: a POST that carries the
     * `linkconfirm` marker together with the link's own values (the report's button never sends it).
     *
     * @return bool True for the POST of the confirmation page.
     */
    public static function is_confirmed_link(): bool {
        return self::is_form_submission() && optional_param('linkconfirm', 0, PARAM_BOOL);
    }

    /**
     * What a plain link would download, for the confirmation page that a link opens with GET.
     *
     * A GET never builds the file nor logs the export (a page of another site could otherwise
     * trigger it in the user's name): it only runs the same checks as the download and describes
     * the file, and the user confirms with a POST that carries the session key.
     *
     * @param \stdClass $course Course record.
     * @param string $from First day, YYYY-MM-DD, as in {@see self::from_link()}.
     * @param string $to Last day, YYYY-MM-DD.
     * @param int $groupid Group id; 0 = the user's default.
     * @param string $format 'pdf' or 'xlsx'.
     * @return array {redirect, message, level} when the link would not download (as the download
     *      would answer), or {start: int, end: int, groupid: int, format: string}.
     * @throws \required_capability_exception Without the report capability.
     * @throws \moodle_exception When the heatmap is not available in the course.
     */
    public static function preview(\stdClass $course, string $from, string $to, int $groupid, string $format): array {
        $resolved = self::resolve_link($course, $from, $to, $groupid, $format);
        if (isset($resolved['redirect'])) {
            return $resolved;
        }
        availability::require_enabled((int) $course->id, (int) $course->category);
        return $resolved + ['format' => $format];
    }

    /**
     * Template context of the confirmation page: what will be downloaded and the POST form that
     * confirms it with the session key.
     *
     * @param \stdClass $course Course record.
     * @param array $preview Result of {@see self::preview()} for a link that would download.
     * @param string $from First day of the link, YYYY-MM-DD.
     * @param string $to Last day of the link, YYYY-MM-DD.
     * @param int $groupid Group id of the link.
     * @return array Context for local_datacurso_heatmap/story_confirm.
     */
    public static function confirmation_context(\stdClass $course, array $preview, string $from, string $to, int $groupid): array {
        $fields = ['courseid' => (int) $course->id, 'from' => $from, 'to' => $to];
        if ($groupid > 0) {
            $fields['groupid'] = $groupid;
        }
        $fields += ['format' => $preview['format'], 'linkconfirm' => 1, 'sesskey' => sesskey()];
        $hidden = [];
        foreach ($fields as $name => $value) {
            $hidden[] = ['name' => $name, 'value' => (string) $value];
        }
        $dateformat = get_string('strftimedatefullshort', 'langconfig');
        return [
            'action' => (new \moodle_url('/local/datacurso_heatmap/story.php'))->out(false),
            'hidden' => $hidden,
            'coursename' => format_string($course->fullname, true, ['context' => \context_course::instance($course->id)]),
            'period' => get_string('story:confirm:period', 'local_datacurso_heatmap', (object) [
                'from' => userdate($preview['start'], $dateformat),
                'to' => userdate($preview['end'] - 1, $dateformat),
            ]),
            'format' => get_string('story:confirm:format:' . $preview['format'], 'local_datacurso_heatmap'),
            'cancelurl' => (new \moodle_url('/local/datacurso_heatmap/view.php', ['courseid' => (int) $course->id]))->out(false),
        ];
    }

    /**
     * Download from the report's button: the dates and group applied on the map tab.
     *
     * @param \stdClass $course Course record.
     * @param string $format 'pdf' or 'xlsx'.
     * @return array {@see self::handle()}.
     */
    public static function from_form(\stdClass $course, string $format): array {
        if (!in_array($format, link::FORMATS, true)) {
            return self::notice((int) $course->id, 'invalidrequest', \core\output\notification::NOTIFY_ERROR);
        }
        $state = view_state::from_request($course);
        $tab = $state->tab('map');
        if ($state->group_empty('map')) {
            return self::notice((int) $course->id, 'export:nogroupaccess', \core\output\notification::NOTIFY_WARNING);
        }
        $dates = $tab['dates'];
        return self::handle($course, (int) $dates['start'], (int) $dates['end'], (int) $tab['group']['groupid'], $format);
    }

    /**
     * Download from a plain link (`story.php?courseid=..&from=..&to=..&groupid=..&format=..`).
     *
     * Everything in the link is untrusted: the report access is checked first, then the format,
     * the dates (strict YYYY-MM-DD, start not after end, no longer than the map allows) and the
     * group (one of the user's allowed groups). Both dates left out mean the map's default period; one
     * left out takes the usual default of {@see report::date_filters()}.
     *
     * @param \stdClass $course Course record of the page.
     * @param string $from First day, YYYY-MM-DD; '' = 30 days before the last day.
     * @param string $to Last day, YYYY-MM-DD; '' = today.
     * @param int $groupid Group id; 0 = the user's default.
     * @param string $format 'pdf' or 'xlsx'.
     * @return array {@see self::handle()}; parameters the report would never produce return to the
     *      course report with a notice instead.
     */
    public static function from_link(\stdClass $course, string $from, string $to, int $groupid, string $format): array {
        $resolved = self::resolve_link($course, $from, $to, $groupid, $format);
        if (isset($resolved['redirect'])) {
            return $resolved;
        }
        return self::handle($course, $resolved['start'], $resolved['end'], $resolved['groupid'], $format);
    }

    /**
     * Check the values of a link: report access first, then format, dates and group.
     *
     * @param \stdClass $course Course record.
     * @param string $from First day, YYYY-MM-DD.
     * @param string $to Last day, YYYY-MM-DD.
     * @param int $groupid Group id.
     * @param string $format 'pdf' or 'xlsx'.
     * @return array A redirect with a notice, or {start: int, end: int, groupid: int}.
     */
    private static function resolve_link(\stdClass $course, string $from, string $to, int $groupid, string $format): array {
        $courseid = (int) $course->id;
        require_capability('local/datacurso_heatmap:viewreport', \context_course::instance($courseid));
        $error = \core\output\notification::NOTIFY_ERROR;
        if (!in_array($format, link::FORMATS, true)) {
            return self::notice($courseid, 'invalidrequest', $error);
        }
        $dates = self::link_dates($course, $from, $to);
        if ($dates === null) {
            return self::notice($courseid, 'invaliddates', $error);
        }
        try {
            $group = report::group_filter($course, $groupid);
        } catch (\moodle_exception $exception) {
            return self::notice($courseid, 'export:nogroupaccess', \core\output\notification::NOTIFY_WARNING);
        }
        if ($group['empty']) {
            return self::notice($courseid, 'export:nogroupaccess', \core\output\notification::NOTIFY_WARNING);
        }
        return ['start' => $dates['start'], 'end' => $dates['end'], 'groupid' => (int) $group['groupid']];
    }

    /**
     * Check access, build the story from prepared data and write the file.
     *
     * @param \stdClass $course Course record (already require_login()'d by the caller).
     * @param int $start Inclusive start of the period.
     * @param int $end Exclusive end of the period.
     * @param int $groupid Group id; 0 = whole course.
     * @param string $format 'pdf' or 'xlsx'.
     * @return array{redirect: \moodle_url, message: string, level: string}|array{path: string, filename: string,
     *      mimetype: string} A redirect with a notice, or a file ready to send.
     */
    public static function handle(\stdClass $course, int $start, int $end, int $groupid, string $format): array {
        $context = \context_course::instance($course->id);
        require_capability('local/datacurso_heatmap:viewreport', $context);
        availability::require_enabled((int) $course->id, (int) $course->category);
        if (!isset(self::MIMETYPES[$format])) {
            throw new \moodle_exception('invalidrequest', 'local_datacurso_heatmap');
        }
        if (!self::group_allowed($course, $groupid)) {
            return self::notice((int) $course->id, 'export:nogroupaccess', \core\output\notification::NOTIFY_WARNING);
        }
        $story = self::build($course, $start, $end, $groupid);
        if ($story === null) {
            return self::notice((int) $course->id, 'export:pending', \core\output\notification::NOTIFY_INFO);
        }
        \core\session\manager::write_close();

        $filename = self::filename($course, $story, $format);
        $path = make_request_directory() . '/' . $filename;
        self::write($story, $format, $path);
        report_exported::create([
            'context' => $context,
            'courseid' => $course->id,
            'other' => ['tab' => self::TAB, 'format' => $format],
        ])->trigger();
        return ['path' => $path, 'filename' => $filename, 'mimetype' => self::MIMETYPES[$format]];
    }

    /**
     * The period of a link, or null when it is not one the map could have applied.
     *
     * @param \stdClass $course Course record.
     * @param string $from First day, YYYY-MM-DD; '' with an empty $to = the map's default period, '' alone
     *      = the default of {@see report::date_filters()}.
     * @param string $to Last day, YYYY-MM-DD.
     * @return array{start: int, end: int}|null
     */
    private static function link_dates(\stdClass $course, string $from, string $to): ?array {
        if ($from === '' && $to === '') {
            $dates = view_state::from_array($course, [])->tab('map')['dates'];
            return ['start' => (int) $dates['start'], 'end' => (int) $dates['end']];
        }
        try {
            $dates = report::date_filters($from, $to, report::MAX_STANDARD_RANGE_DAYS);
        } catch (\moodle_exception $exception) {
            return null;
        }
        // A longer range is clamped for the map, but a link asking for it was not made by the report.
        return $dates['clamped'] ? null : ['start' => (int) $dates['start'], 'end' => (int) $dates['end']];
    }

    /**
     * Whether the user may see the group (separate groups).
     *
     * @param \stdClass $course Course record.
     * @param int $groupid Group id.
     * @return bool
     */
    private static function group_allowed(\stdClass $course, int $groupid): bool {
        try {
            report::require_group_scope($course, $groupid);
            return true;
        } catch (\moodle_exception $exception) {
            return false;
        }
    }

    /**
     * The story from prepared data only, or null while it is being prepared. Without the snapshot
     * layer the story is computed now, with the session closed first.
     *
     * @param \stdClass $course Course record.
     * @param int $start Inclusive start of the period.
     * @param int $end Exclusive end of the period.
     * @param int $groupid Group id.
     * @return array|null
     */
    private static function build(\stdClass $course, int $start, int $end, int $groupid): ?array {
        if (!snapshot::available()) {
            \core\session\manager::write_close();
            return builder::build($course, $start, $end, $groupid);
        }
        snapshot::set_serveonly(true);
        try {
            return builder::build($course, $start, $end, $groupid);
        } catch (snapshot_pending $exception) {
            return null;
        } finally {
            // The session stays open on a pending answer, so its redirect can keep the notice.
            snapshot::reset_request_state();
        }
    }

    /**
     * Write the file of one format.
     *
     * @param array $story Story.
     * @param string $format 'pdf' or 'xlsx'.
     * @param string $path Destination.
     * @return void
     */
    private static function write(array $story, string $format, string $path): void {
        if ($format === 'xlsx') {
            $document = document_factory::activities_document($story);
            xlsx_writer::write($document, $path);
            return;
        }
        $chapters = narrative::chapters($story);
        pdf_writer::write($story, $chapters, $path);
    }

    /**
     * A redirect to the course report with a notice.
     *
     * @param int $courseid Course id.
     * @param string $stringkey Language string of the notice.
     * @param string $level One of \core\output\notification::NOTIFY_*.
     * @return array{redirect: \moodle_url, message: string, level: string}
     */
    private static function notice(int $courseid, string $stringkey, string $level): array {
        $url = new \moodle_url('/local/datacurso_heatmap/view.php', ['courseid' => $courseid]);
        return ['redirect' => $url, 'message' => get_string($stringkey, 'local_datacurso_heatmap'), 'level' => $level];
    }

    /**
     * File name: `heatmap-{shortname}-story-{from}_{to}-{Ymd-Hi}.{ext}`.
     *
     * @param \stdClass $course Course record.
     * @param array $story Story.
     * @param string $format 'pdf' or 'xlsx'.
     * @return string
     */
    private static function filename(\stdClass $course, array $story, string $format): string {
        $short = \core_text::substr($course->shortname, 0, 40);
        $shortname = \core_text::strtolower($short);
        $stamp = userdate(time(), '%Y%m%d-%H%M', 99, false);
        $slug = 'heatmap-' . $shortname . '-' . self::TAB . '-' . $story['from'] . '_' . $story['to'] . '-' . $stamp;
        return clean_filename($slug) . '.' . $format;
    }
}
