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

use local_datacurso_heatmap\task\digest_collect_adhoc;
use local_datacurso_heatmap\task\digest_send_adhoc;

/**
 * Weekly teacher digest: one aggregated notification per teacher per ISO week.
 *
 * - Collection ({@see self::collect()}) walks the courses whose report was opened within
 *   {@see config::snapshot_keepdays()} (crev.lastviewed), by courseid cursor and under a deadline,
 *   and queues one deduped {@see digest_send_adhoc} per viewreport holder. It computes nothing.
 * - Sending ({@see self::send_for()}) re-derives the teacher's own courses, reads the site-tz
 *   `findings:last7` snapshot of each one in serve-only mode (a missing row is skipped, never
 *   computed), keeps the top {@see self::TOP} findings per course, and renders every line again
 *   in the recipient's language and timezone from the findings' numeric fields (never from their
 *   stored `text`). Lines carry aggregates only: percentages, counts, activity or section names.
 * - A week marker user preference ({@see self::PREF}) makes a re-queued send a no-op.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class digest {
    /** @var string Plugin component. */
    public const COMPONENT = 'local_datacurso_heatmap';

    /** @var string[] Finding types whose value is a percentage. */
    private const PERCENT_VALUE_TYPES = [findings::TYPE_COLD_ACTIVITY, findings::TYPE_MATERIAL_SKIPPED,
        findings::TYPE_SECTION_DROP, findings::TYPE_SHALLOW_READ, findings::TYPE_TREND];

    /** @var string[] Finding types whose baseline is a percentage. */
    private const PERCENT_BASELINE_TYPES = [findings::TYPE_SECTION_DROP, findings::TYPE_TREND];

    /** @var string Message provider name (db/messages.php). */
    public const PROVIDER = 'weeklydigest';

    /** @var string User preference holding the last ISO week a digest was sent for. */
    public const PREF = 'local_datacurso_heatmap_digestweek';

    /** @var string {@see state} name holding the last ISO week (as YYYYWW) fully collected. */
    public const STATE_WEEK = 'digestweek';

    /** @var int Findings kept per course. */
    public const TOP = 3;

    /** @var int Courses shown per digest; the rest are summarized in one "+N more" line. */
    public const MAX_COURSES = 20;

    /** @var string[] Tie-break order between finding types of the same severity. */
    public const TYPE_PRIORITY = [
        findings::TYPE_MATERIAL_SKIPPED,
        findings::TYPE_SECTION_DROP,
        findings::TYPE_COLD_ACTIVITY,
        findings::TYPE_COHORT_GAP,
        findings::TYPE_SHALLOW_READ,
        findings::TYPE_HIGH_FRUSTRATION,
        findings::TYPE_TREND,
    ];

    /** @var array<string,int> Severity rank, most severe first. */
    private const SEVERITY_RANK = ['high' => 0, 'warn' => 1, 'info' => 2];

    /** @var int crev rows read per collection page. */
    private const PAGE = 200;

    /** @var string Capability a recipient needs in each course. */
    private const VIEWREPORT = 'local/datacurso_heatmap:viewreport';

    /** @var array<string,array> Per-process memo of last7 findings, keyed by "courseid:windowstart". */
    private static array $findingsmemo = [];

    /**
     * Clear the per-process findings memo (tests, and one cron process per week in production).
     *
     * @return void
     */
    public static function reset_cache(): void {
        self::$findingsmemo = [];
    }

    /**
     * The ISO week key, in the server timezone.
     *
     * @param ?int $now Timestamp, defaults to now.
     * @return string E.g. '2026-W40'.
     */
    public static function week_key(?int $now = null): string {
        $date = (new \DateTimeImmutable('@' . ($now ?? time())))->setTimezone(\core_date::get_server_timezone_object());
        return $date->format('o-\WW');
    }

    /**
     * A week key as the integer stored in {@see state} (e.g. '2026-W40' becomes 202640).
     *
     * @param string $week Week key.
     * @return int
     */
    public static function week_number(string $week): int {
        return (int) str_replace('-W', '', $week);
    }

    /**
     * Collect one bounded slice and either finish the week or queue its continuation.
     *
     * @param string $week Week key being collected.
     * @param int $after Courseid cursor: only courses with a greater id are read.
     * @param int $deadline Unix time after which collection stops.
     * @return void
     */
    public static function advance(string $week, int $after, int $deadline): void {
        $cursor = self::collect($week, $after, $deadline);
        if ($cursor === null) {
            state::set(self::STATE_WEEK, self::week_number($week));
            return;
        }
        $task = new digest_collect_adhoc();
        $task->set_custom_data(['week' => $week, 'after' => $cursor]);
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * Queue one deduped send task per recipient of every active, available course after $after.
     * At least one course is always processed per call, so a continuation always makes progress.
     *
     * @param string $week Week key.
     * @param int $after Courseid cursor.
     * @param int $deadline Unix time after which collection stops.
     * @return ?int Null when every course was processed, otherwise the cursor to continue from.
     */
    public static function collect(string $week, int $after, int $deadline): ?int {
        while (true) {
            $page = self::active_page($after);
            if (!$page) {
                return null;
            }
            $available = availability::filter_courseids($page);
            sort($available);
            foreach ($available as $courseid) {
                self::queue_recipients($courseid, $week);
                if (time() >= $deadline) {
                    return $courseid;
                }
            }
            $after = max($page);
        }
    }

    /**
     * One page of course ids whose report was opened within the keepdays window.
     *
     * @param int $after Courseid cursor.
     * @return int[] Ascending course ids.
     */
    private static function active_page(int $after): array {
        global $DB;
        $sql = 'SELECT courseid FROM {local_datacurso_heatmap_crev}
                 WHERE lastviewed >= :since AND courseid > :after
              ORDER BY courseid';
        $params = ['since' => self::active_since(), 'after' => $after];
        return array_map('intval', $DB->get_fieldset_sql($sql, $params, 0, self::PAGE));
    }

    /**
     * Oldest lastviewed that still counts as an active course.
     *
     * @return int Unix time.
     */
    private static function active_since(): int {
        return time() - config::snapshot_keepdays() * DAYSECS;
    }

    /**
     * Queue a send task for every active, non-suspended viewreport holder of one course.
     *
     * @param int $courseid Course id.
     * @param string $week Week key.
     * @return void
     */
    private static function queue_recipients(int $courseid, string $week): void {
        global $DB;
        $context = \context_course::instance($courseid, IGNORE_MISSING);
        if (!$context) {
            return;
        }
        [$enrolsql, $params] = get_enrolled_sql($context, self::VIEWREPORT, 0, true);
        $sql = "SELECT u.id FROM {user} u JOIN ($enrolsql) je ON je.id = u.id
                 WHERE u.deleted = 0 AND u.suspended = 0";
        foreach ($DB->get_fieldset_sql($sql, $params) as $recipient) {
            $task = new digest_send_adhoc();
            $task->set_custom_data(['userid' => (int) $recipient, 'week' => $week]);
            \core\task\manager::queue_adhoc_task($task, true);
        }
    }

    /**
     * The courses one teacher's digest covers: actively enrolled, active in crev, available, with
     * viewreport, and accessallgroups in a separate-groups course. Most recently viewed first.
     *
     * @param \stdClass $user Recipient.
     * @return \stdClass[] Full course records, each with an int `lastviewed`.
     */
    public static function courses_for(\stdClass $user): array {
        $enrolled = enrol_get_users_courses((int) $user->id, true, 'id');
        $lastviewed = self::active_lastviewed(array_keys($enrolled));
        $available = availability::filter_courseids(array_keys($lastviewed));
        $out = [];
        foreach ($available as $courseid) {
            $course = get_course($courseid);
            if (self::recipient_may_view($course, (int) $user->id)) {
                $course->lastviewed = $lastviewed[$courseid];
                $out[] = $course;
            }
        }
        usort($out, fn($a, $b) => [$b->lastviewed, $a->id] <=> [$a->lastviewed, $b->id]);
        return $out;
    }

    /**
     * lastviewed of those of the given courses that are still active.
     *
     * @param int[] $courseids The recipient's own enrolled course ids (a short list).
     * @return array<int,int> Course id => lastviewed.
     */
    private static function active_lastviewed(array $courseids): array {
        global $DB;
        if (!$courseids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'dgc');
        $params['since'] = self::active_since();
        $rows = $DB->get_records_sql_menu("SELECT courseid, lastviewed FROM {local_datacurso_heatmap_crev}
                                            WHERE courseid $insql AND lastviewed >= :since", $params);
        return array_map('intval', $rows);
    }

    /**
     * Whether a user may see a course's whole-course report.
     *
     * @param \stdClass $course Course record.
     * @param int $userid Recipient id.
     * @return bool
     */
    private static function recipient_may_view(\stdClass $course, int $userid): bool {
        $context = \context_course::instance((int) $course->id);
        if (!has_capability(self::VIEWREPORT, $context, $userid)) {
            return false;
        }
        return groups_get_course_groupmode($course) != SEPARATEGROUPS
            || has_capability('moodle/site:accessallgroups', $context, $userid);
    }

    /**
     * The most relevant findings: severity, then {@see self::TYPE_PRIORITY}, then target id.
     *
     * @param array $findings Finding structs.
     * @return array At most {@see self::TOP} findings.
     */
    public static function top(array $findings): array {
        usort($findings, fn(array $a, array $b) => self::rank_key($a) <=> self::rank_key($b));
        return array_slice($findings, 0, self::TOP);
    }

    /**
     * The findings whose target section or activity still exists (those without a target stay).
     *
     * @param array $findings Finding structs.
     * @param \stdClass $course Course record.
     * @return array The kept findings, in input order.
     */
    public static function present(array $findings, \stdClass $course): array {
        if (!$findings) {
            return [];
        }
        $modinfo = get_fast_modinfo($course);
        return array_values(array_filter($findings, fn(array $f) => self::target_exists($f, $modinfo)));
    }

    /**
     * Whether the section or activity a finding is about still exists.
     *
     * @param array $finding Finding struct.
     * @param \course_modinfo $modinfo Course modinfo.
     * @return bool
     */
    private static function target_exists(array $finding, \course_modinfo $modinfo): bool {
        if (!empty($finding['sectionid'])) {
            return $modinfo->get_section_info_by_id((int) $finding['sectionid']) !== null;
        }
        $cmid = (int) ($finding['cmid'] ?? 0);
        return !$cmid || isset($modinfo->cms[$cmid]);
    }

    /**
     * Sort key of one finding.
     *
     * @param array $finding Finding struct.
     * @return int[]
     */
    private static function rank_key(array $finding): array {
        $priority = array_search($finding['type'], self::TYPE_PRIORITY, true);
        return [
            self::SEVERITY_RANK[$finding['severity']] ?? count(self::SEVERITY_RANK),
            $priority === false ? count(self::TYPE_PRIORITY) : $priority,
            (int) ($finding['cmid'] ?? 0),
            (int) ($finding['sectionid'] ?? 0),
        ];
    }

    /**
     * Send one teacher's digest for a week, at most once.
     *
     * @param int $userid Recipient id.
     * @param string $week Week key.
     * @return bool True when a message was sent.
     */
    public static function send_for(int $userid, string $week): bool {
        $user = \core_user::get_user($userid);
        if (!$user || $user->deleted || $user->suspended || get_user_preferences(self::PREF, null, $user) === $week) {
            return false;
        }
        // Up to MAX_COURSES of the most recently opened courses that DO have findings, so findings
        // in older courses are never dropped behind recent courses without any.
        $withfindings = self::courses_with_findings(self::courses_for($user));
        $more = max(0, count($withfindings) - self::MAX_COURSES);
        $withfindings = array_slice($withfindings, 0, self::MAX_COURSES, true);
        if (!$withfindings) {
            return false;
        }
        $message = self::in_language($user, fn() => self::compose($user, $withfindings, $more));
        if (message_send($message) === false) {
            return false;
        }
        set_user_preference(self::PREF, $week, $user);
        return true;
    }

    /**
     * Each course's top findings, skipping courses with none or with no snapshot yet.
     *
     * @param \stdClass[] $courses Courses.
     * @return array<int,array{course:\stdClass,top:array}> Keyed by course id, in input order.
     */
    private static function courses_with_findings(array $courses): array {
        $out = [];
        foreach ($courses as $course) {
            $top = self::top(self::present(self::last7_findings($course), $course));
            if ($top) {
                $out[(int) $course->id] = ['course' => $course, 'top' => $top];
            }
        }
        return $out;
    }

    /**
     * The course's site-tz last7 findings from its snapshot, never computed inline here: a
     * missing row queues its own build and the course is skipped this week.
     *
     * @param \stdClass $course Course record.
     * @return array Finding structs, [] when no snapshot can be served.
     */
    private static function last7_findings(\stdClass $course): array {
        $window = viewkey::window($course, 'last7', \core_date::get_user_timezone_object());
        $key = $course->id . ':' . $window['start'];
        if (!array_key_exists($key, self::$findingsmemo)) {
            self::$findingsmemo[$key] = self::fetch_snapshot($course, $window);
        }
        return self::$findingsmemo[$key];
    }

    /**
     * Serve-only read of the last7 findings snapshot.
     *
     * @param \stdClass $course Course record.
     * @param array $window The last7 window {start, end}.
     * @return array Finding structs.
     */
    private static function fetch_snapshot(\stdClass $course, array $window): array {
        if (!snapshot::available()) {
            return [];
        }
        $previous = snapshot::serveonly();
        snapshot::set_serveonly(true);
        try {
            return findings::compute($course, $window['start'], $window['end'], 0);
        } catch (snapshot_pending $pending) {
            return [];
        } finally {
            snapshot::set_serveonly($previous);
        }
    }

    /**
     * Run a callable with the recipient's language forced, always restoring the previous one.
     *
     * @param \stdClass $user Recipient.
     * @param callable $callback Work to run.
     * @return mixed The callable's result.
     */
    private static function in_language(\stdClass $user, callable $callback) {
        $previous = force_current_language((string) ($user->lang ?? ''));
        try {
            return $callback();
        } finally {
            force_current_language($previous);
        }
    }

    /**
     * Build the localized message (runs with the recipient's language forced).
     *
     * @param \stdClass $user Recipient.
     * @param array $withfindings {@see self::courses_with_findings()} result.
     * @param int $more Courses with findings left out by {@see self::MAX_COURSES}.
     * @return \core\message\message
     */
    private static function compose(\stdClass $user, array $withfindings, int $more): \core\message\message {
        $blocks = [];
        foreach ($withfindings as $entry) {
            $blocks[] = self::course_block($entry['course'], $entry['top'], $user);
        }
        $first = reset($withfindings)['course'];
        return self::build_message($user, $blocks, $more, self::window_text($first, $user));
    }

    /**
     * The last7 window, rendered in the recipient's timezone.
     *
     * @param \stdClass $course Any covered course (every last7 window is the same site-tz one).
     * @param \stdClass $user Recipient.
     * @return string
     */
    private static function window_text(\stdClass $course, \stdClass $user): string {
        $window = viewkey::window($course, 'last7', \core_date::get_user_timezone_object());
        $format = get_string('strftimedate', 'langconfig');
        $timezone = \core_date::get_user_timezone($user);
        return get_string('digest:window', self::COMPONENT, (object) [
            'from' => userdate($window['start'], $format, $timezone),
            'to' => userdate($window['end'] - 1, $format, $timezone),
        ]);
    }

    /**
     * One course's localized block.
     *
     * @param \stdClass $course Course record.
     * @param array $top Its top findings.
     * @param \stdClass $user Recipient (the language is already forced).
     * @return array{name:string,url:string,linktext:string,heading:string,lines:array}
     */
    public static function course_block(\stdClass $course, array $top, \stdClass $user): array {
        $modinfo = get_fast_modinfo($course, (int) $user->id);
        $name = names::course($course);
        $lines = [];
        foreach ($top as $finding) {
            if (!self::target_exists($finding, $modinfo)) {
                continue;
            }
            $lines[] = [
                'text' => get_string('digest:line:' . $finding['type'], self::COMPONENT, self::line_args($finding, $modinfo)),
                'severity' => get_string('finding:severity:' . $finding['severity'], self::COMPONENT),
            ];
        }
        return [
            'name' => $name,
            'url' => view_state::from_array($course, [])->url('findings')->out(false),
            'linktext' => get_string('digest:link', self::COMPONENT),
            'heading' => get_string('digest:course', self::COMPONENT, $name),
            'lines' => $lines,
        ];
    }

    /**
     * Placeholders of one line, from the finding's numeric fields and modinfo names only.
     *
     * @param array $finding Finding struct.
     * @param \course_modinfo $modinfo Course modinfo.
     * @return \stdClass {name, value, baseline}
     */
    private static function line_args(array $finding, \course_modinfo $modinfo): \stdClass {
        $duration = $finding['type'] === findings::TYPE_COHORT_GAP;
        $value = self::format_number((float) $finding['value'], $duration);
        $baseline = self::format_number((float) $finding['baseline'], $duration);
        if (in_array($finding['type'], self::PERCENT_VALUE_TYPES, true)) {
            $value = percent::format((float) $finding['value']);
        }
        if (in_array($finding['type'], self::PERCENT_BASELINE_TYPES, true)) {
            $baseline = percent::format((float) $finding['baseline']);
        }
        return (object) ['name' => self::target_name($finding, $modinfo), 'value' => $value, 'baseline' => $baseline];
    }

    /**
     * A number in the current language, or a duration for time-based findings.
     *
     * @param float $value Value.
     * @param bool $duration Whether it is a number of seconds.
     * @return string
     */
    private static function format_number(float $value, bool $duration): string {
        if ($duration) {
            return report::format_duration((int) round($value));
        }
        return format_float($value, 1, true, true);
    }

    /**
     * The activity or section a finding is about, or the course name when it has no target.
     *
     * @param array $finding Finding struct.
     * @param \course_modinfo $modinfo Course modinfo.
     * @return string
     */
    private static function target_name(array $finding, \course_modinfo $modinfo): string {
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');
        $course = $modinfo->get_course();
        if (!empty($finding['sectionid'])) {
            $section = $modinfo->get_section_info_by_id((int) $finding['sectionid']);
            return $section ? names::section($course, $section) : '';
        }
        $cmid = (int) ($finding['cmid'] ?? 0);
        if ($cmid && isset($modinfo->cms[$cmid])) {
            return names::cm($modinfo->cms[$cmid]);
        }
        return names::course($course);
    }

    /**
     * Build the digest message from already localized blocks.
     *
     * @param \stdClass $user Recipient.
     * @param array $blocks {@see self::course_block()} results, at least one.
     * @param int $more Courses left out by the cap.
     * @param string $window Localized window text.
     * @return \core\message\message
     */
    public static function build_message(\stdClass $user, array $blocks, int $more, string $window): \core\message\message {
        global $OUTPUT;
        $context = [
            'intro' => get_string('digest:intro', self::COMPONENT, $window),
            'courses' => $blocks,
            'more' => $more > 0 ? get_string('digest:more', self::COMPONENT, $more) : '',
            'footer' => get_string('digest:footer', self::COMPONENT),
        ];
        $subject = get_string('digest:subject', self::COMPONENT, count($blocks));

        $message = new \core\message\message();
        $message->component = self::COMPONENT;
        $message->name = self::PROVIDER;
        $message->userfrom = \core_user::get_noreply_user();
        $message->userto = $user;
        $message->subject = $subject;
        $message->fullmessage = trim($OUTPUT->render_from_template('local_datacurso_heatmap/digest_plain', $context));
        $message->fullmessageformat = FORMAT_PLAIN;
        $message->fullmessagehtml = $OUTPUT->render_from_template('local_datacurso_heatmap/digest_email', $context);
        $message->smallmessage = $subject;
        $message->notification = 1;
        $message->contexturl = $blocks[0]['url'];
        $message->contexturlname = $blocks[0]['name'];
        return $message;
    }
}
