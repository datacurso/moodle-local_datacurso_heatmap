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
 * Intervention candidate lists and the send/revalidation pipeline.
 *
 * Every public entry point re-checks `local/datacurso_heatmap:intervene` itself (never trusts a
 * caller to have done it) and re-derives the candidate list from the CURRENT database state, never
 * from a client-supplied list, so a manipulated payload can never widen who gets contacted.
 *
 * Only ONE criterion is implemented so far: {@see self::CRITERION_NOTVIEWED}, "N students who have
 * not opened this activity yet", already surfaced in the detail panel's own `notyettext` callout.
 * {@see self::match_criterion()} is written as a switch so a future criterion (e.g. low scroll,
 * cohort gap) is a pure addition here plus in the UI, never a redesign.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class intervention {
    /** @var string "Has not opened this activity yet" criterion id. */
    public const CRITERION_NOTVIEWED = 'notviewed';

    /** @var string[] Every criterion id implemented. */
    public const VALID_CRITERIA = [self::CRITERION_NOTVIEWED];

    /** @var int Maximum subject length, in characters. */
    public const MAX_SUBJECT_LENGTH = 255;

    /** @var int Maximum message length, in characters. */
    public const MAX_BODY_LENGTH = 4000;

    /**
     * @var string[] Error codes the send endpoint may return to the browser, each with its own
     *      message there; any other error is reported as a generic invalid request.
     */
    public const CLIENT_ERRORCODES = [
        'interventioncooldown',
        'toomanyinterventionstoday',
        'toomanyinterventionrecipients',
        'nointerventionrecipients',
        'invalidinterventionmessage',
        'interventionmessagetoolong',
    ];

    /** @var int Maximum user ids bound in one IN clause (MSSQL/Oracle parameter limits). */
    private const CHUNK = 1000;

    /** @var int Seconds a send waits for another send of the same course to finish. */
    private const LOCK_TIMEOUT = 2;

    /**
     * Fetch user records for a (possibly large) list of ids, chunking the IN clause so the
     * parameter count never approaches MSSQL's ~2100-parameter limit or Oracle's 1000-item IN
     * limit -- {@see config::intervention_max_recipients()} alone can allow up to 5000 ids here.
     *
     * @param int[] $userids User ids to fetch.
     * @return \stdClass[] Records keyed by id, deleted users excluded.
     */
    private static function get_users_chunked(array $userids): array {
        global $DB;
        $out = [];
        foreach (array_chunk(array_values(array_unique($userids)), self::CHUNK) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'ivu');
            $records = $DB->get_records_select('user', "id $insql AND deleted = 0", $params);
            $out += $records;
        }
        return $out;
    }

    /**
     * Require the intervene capability for a course, throwing the same way every other gated
     * entry point in this plugin does.
     *
     * @param int $courseid Course ID.
     * @return \context_course The course context, for callers that need it afterwards.
     */
    public static function require_intervene(int $courseid): \context_course {
        $context = \context_course::instance($courseid);
        require_capability('local/datacurso_heatmap:intervene', $context);
        availability::require_enabled($courseid);
        return $context;
    }

    /**
     * Validate a criterion id against the closed vocabulary implemented.
     *
     * @param string $criterion Criterion id.
     * @return void
     * @throws \moodle_exception If the criterion is not recognised.
     */
    public static function validate_criterion(string $criterion): void {
        if (!in_array($criterion, self::VALID_CRITERIA, true)) {
            throw new \moodle_exception('invalidinterventioncriterion', 'local_datacurso_heatmap');
        }
    }

    /**
     * Build the candidate recipient list for a course/cm/criterion, intersected with the trackable
     * population, the requested group and (for separate groups) the calling teacher's own
     * accessible groups. A population under {@see config::min_cohort_size()} yields no candidates.
     *
     * @param \stdClass $course Course record.
     * @param int $cmid Course module id the criterion is evaluated against; must be a real
     *      activity (0/course-page is not a valid intervention target).
     * @param string $criterion One of {@see self::VALID_CRITERIA}.
     * @param int $start Inclusive Unix timestamp for the criterion's own lookback window.
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Requested group id; 0 = every group the teacher can access.
     * @param string $cohort Grade level of the map ('all', 'high' or 'risk'): only its students
     *      are listed, the same ones the button counts.
     * @return array{id:int,fullname:string}[] Candidates, sorted by full name.
     */
    public static function candidates(
        \stdClass $course,
        int $cmid,
        string $criterion,
        int $start,
        int $end,
        int $groupid = 0,
        string $cohort = 'all'
    ): array {
        self::require_intervene($course->id);
        self::validate_criterion($criterion);
        if ($cmid <= 0) {
            throw new \moodle_exception('invalidinterventiontarget', 'local_datacurso_heatmap');
        }
        $modinfo = get_fast_modinfo($course);
        if (!isset($modinfo->cms[$cmid])) {
            throw new \moodle_exception('invalidinterventiontarget', 'local_datacurso_heatmap');
        }

        // Note: report::group_filter() enforces the exact same "separate groups + no accessallgroups"
        // restriction the report itself already applies, and throws on a group id the teacher
        // cannot see -- reused here rather than re-implemented.
        $filter = report::group_filter($course, $groupid);
        if ($filter['empty']) {
            return [];
        }
        // The report suppresses a population under the minimum group size (k-anonymity); naming
        // its students here would reveal exactly what the report hides.
        if (count(population::trackable_userids($course->id, $filter['groupid'])) < config::min_cohort_size()) {
            return [];
        }

        $userids = self::match_criterion($course, $cmid, $criterion, $start, $end, $filter['groupid']);
        if ($userids) {
            $userids = self::who_can_see($course, $cmid, $userids);
        }
        if ($userids && $cohort !== 'all') {
            $userids = self::in_cohort($course->id, $filter['groupid'], $cohort, $userids);
        }
        if (!$userids) {
            return [];
        }

        $users = self::get_users_chunked($userids);

        $out = [];
        foreach ($users as $user) {
            $out[] = ['id' => (int) $user->id, 'fullname' => fullname($user)];
        }
        usort($out, fn(array $left, array $right): int => strcoll($left['fullname'], $right['fullname']));
        return $out;
    }

    /**
     * Whether an activity is hidden, itself or through its section, so students cannot see it.
     *
     * The map uses it to not offer a follow-up on an activity whose recipient list is empty by
     * rule; {@see self::candidates()} applies the full visibility rules.
     *
     * @param \stdClass $course Course record.
     * @param int $cmid Course module id.
     * @return bool
     */
    public static function is_hidden_from_students(\stdClass $course, int $cmid): bool {
        $modinfo = get_fast_modinfo($course);
        if (!isset($modinfo->cms[$cmid])) {
            return false;
        }
        $cm = $modinfo->cms[$cmid];
        $section = $modinfo->get_section_info_by_id($cm->section);
        return !$cm->visible || ($section && !$section->visible);
    }

    /**
     * Whether the activity or its section has access restrictions (dates, grades, completion,
     * groups...), the case where the number of students who have not opened it can be larger than
     * the real recipient list. The map then asks the server for that list instead of showing the
     * number; activities without restrictions keep the number, which is exact for them.
     *
     * @param \stdClass $course Course record.
     * @param int $cmid Course module id.
     * @return bool
     */
    public static function has_access_restrictions(\stdClass $course, int $cmid): bool {
        $modinfo = get_fast_modinfo($course);
        if (!isset($modinfo->cms[$cmid])) {
            return false;
        }
        $cm = $modinfo->cms[$cmid];
        $section = $modinfo->get_section_info_by_id($cm->section);
        return !empty($cm->availability) || ($section && !empty($section->availability));
    }

    /**
     * Keep only the users who can actually see the activity: telling someone they have not opened an
     * activity they cannot reach would be wrong and would hint that it exists.
     *
     * A hidden activity (or one in a hidden section) stays only for users who may view hidden
     * activities. Restrictions of the activity and of its section are applied with the native
     * availability API: first the list filters (group, grouping, profile...), then the per-user
     * check for the conditions the list filters skip (dates, grades, completion). Stealth
     * activities (visible but not listed on the course page) remain valid.
     *
     * @param \stdClass $course Course record.
     * @param int $cmid Course module id.
     * @param int[] $userids Candidate user ids.
     * @return int[] The ids who can see and open the activity, in the original order.
     */
    private static function who_can_see(\stdClass $course, int $cmid, array $userids): array {
        $modinfo = get_fast_modinfo($course);
        $cm = $modinfo->get_cm($cmid);
        $section = $modinfo->get_section_info_by_id($cm->section);
        $context = \context_module::instance($cmid);

        if (!$cm->visible || ($section && !$section->visible)) {
            $viewers = get_users_by_capability($context, 'moodle/course:viewhiddenactivities', 'u.id');
            $userids = array_values(array_filter($userids, fn(int $id): bool => isset($viewers[$id])));
            if (!$userids) {
                return [];
            }
        }

        $hasmodrestriction = !empty($cm->availability);
        $hassectionrestriction = $section && !empty($section->availability);
        if (!$hasmodrestriction && !$hassectionrestriction) {
            return $userids;
        }

        $users = [];
        foreach ($userids as $id) {
            $users[$id] = (object) ['id' => $id];
        }
        $users = (new \core_availability\info_module($cm))->filter_user_list($users);
        if ($section) {
            $users = (new \core_availability\info_section($section))->filter_user_list($users);
        }
        // The list filters ignore conditions that depend on the moment or on the user's own data.
        return array_values(array_filter(
            array_keys($users),
            fn(int $id): bool => \core_availability\info_module::is_user_visible($cm, $id, false)
        ));
    }

    /**
     * Keep only the students of one grade level, exactly as the map computes it: nobody when the
     * levels are unavailable or the level is hidden under the minimum group size.
     *
     * @param int $courseid Course id.
     * @param int $groupid Resolved group id.
     * @param string $cohort 'high' or 'risk'.
     * @param int[] $userids Students matching the criterion.
     * @return int[]
     */
    private static function in_cohort(int $courseid, int $groupid, string $cohort, array $userids): array {
        if (!in_array($cohort, ['high', 'risk'], true)) {
            throw new \moodle_exception('invalidrequest', 'local_datacurso_heatmap');
        }
        $buckets = cohorts::compute($courseid, $groupid);
        if (!$buckets['available'] || $buckets[$cohort]['suppressed']) {
            return [];
        }
        return array_values(array_intersect($userids, $buckets[$cohort]['userids']));
    }

    /**
     * Default subject and body offered to the teacher, as plain text (the message is sent as
     * FORMAT_PLAIN and its HTML version is escaped once with s()).
     *
     * @param \stdClass $course Course record.
     * @param int $cmid Target course module id.
     * @return array{subject: string, body: string}
     */
    public static function default_texts(\stdClass $course, int $cmid): array {
        $modinfo = get_fast_modinfo($course);
        $activityname = isset($modinfo->cms[$cmid]) ? names::cm($modinfo->cms[$cmid]) : '';
        return [
            'subject' => get_string('intervention:defaultsubject', 'local_datacurso_heatmap', $activityname),
            'body' => get_string('intervention:defaultbody', 'local_datacurso_heatmap', (object) [
                'activity' => $activityname,
                'course' => names::course($course),
            ]),
        ];
    }

    /**
     * Dispatch to the one rule matching a criterion id (see class docblock: a pure switch so a
     * future criterion is additive).
     *
     * @param \stdClass $course Course record.
     * @param int $cmid Target course module id.
     * @param string $criterion One of {@see self::VALID_CRITERIA}.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Already-resolved, access-checked group id.
     * @return int[] Matching trackable user ids.
     */
    private static function match_criterion(
        \stdClass $course,
        int $cmid,
        string $criterion,
        int $start,
        int $end,
        int $groupid
    ): array {
        switch ($criterion) {
            case self::CRITERION_NOTVIEWED:
                return self::notviewed_userids($course, $cmid, $start, $end, $groupid);
            default:
                return [];
        }
    }

    /**
     * "Has not opened this activity yet": trackable population minus every student with any reach
     * signal (views/seconds/clicks, same signal {@see report::fold_matrix_rows_multi()} folds into
     * `reach`) on this cmid within the window. Queried directly against
     * `local_datacurso_heatmap_daily` rather than {@see report::matrix()} (whose folded output never
     * carries individual userids by design) -- the same per-user query shape
     * {@see \local_datacurso_heatmap\local\findings}'s own `low_scroll()` already uses for the same
     * reason.
     *
     * @param \stdClass $course Course record.
     * @param int $cmid Target course module id.
     * @param int $start Inclusive Unix timestamp.
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Already-resolved group id.
     * @return int[] Trackable user ids with zero reach on this cm in the window.
     */
    private static function notviewed_userids(\stdClass $course, int $cmid, int $start, int $end, int $groupid): array {
        global $DB;

        $trackable = population::trackable_userids($course->id, $groupid);
        if (!$trackable) {
            return [];
        }
        // Same pattern as report::compute_matrix_multi(): no `userid IN (...)` (an unbounded trackable
        // population would exceed MSSQL's ~2100-parameter limit and Oracle's 1000-item IN limit).
        // Filter by courseid/cmid/day range only and intersect with the trackable population in
        // PHP while reading the recordset.
        $params = ['courseid' => $course->id, 'cmid' => $cmid, 'end' => $end, 'periodstart' => $start - DAYSECS];
        $sql = "SELECT DISTINCT userid
                  FROM {local_datacurso_heatmap_daily}
                 WHERE courseid = :courseid AND cmid = :cmid AND day < :end AND day > :periodstart
                       AND (views > 0 OR seconds > 0 OR clicks > 0)";
        $trackableset = array_flip($trackable);
        $reached = [];
        $recordset = $DB->get_recordset_sql($sql, $params);
        foreach ($recordset as $record) {
            $userid = (int) $record->userid;
            if (isset($trackableset[$userid])) {
                $reached[$userid] = true;
            }
        }
        $recordset->close();
        return array_values(array_diff($trackable, array_keys($reached)));
    }

    /**
     * Revalidate, persist and send one intervention.
     *
     * The DB write (intervention + intrecip rows) happens inside ONE transaction; `message_send()`
     * and the `intervention_sent` event both fire strictly AFTER that transaction commits -- a
     * message-gateway failure can therefore never roll back the intervention record itself, and a
     * DB failure can never leave a "sent" message with no record of who it went to.
     *
     * @param \stdClass $course Course record.
     * @param int $cmid Target course module id.
     * @param string $criterion One of {@see self::VALID_CRITERIA}.
     * @param int $start Inclusive Unix timestamp (criterion window).
     * @param int $end Exclusive Unix timestamp.
     * @param int $groupid Requested group id; 0 = every group the teacher can access.
     * @param int[] $selectedids Recipient user ids the teacher left checked in the modal.
     * @param string $subject Message subject, plain text.
     * @param string $body Message body, plain text.
     * @return array{interventionid:int,sent:int,nextallowed:int} How many recipients received the message,
     *      and when the next send is possible.
     */
    public static function send(
        \stdClass $course,
        int $cmid,
        string $criterion,
        int $start,
        int $end,
        int $groupid,
        array $selectedids,
        string $subject,
        string $body
    ): array {
        global $DB, $USER;

        $context = self::require_intervene($course->id);
        self::validate_criterion($criterion);
        $subject = trim($subject);
        $body = trim($body);
        if ($subject === '' || $body === '') {
            throw new \moodle_exception('invalidinterventionmessage', 'local_datacurso_heatmap');
        }
        if (\core_text::strlen($subject) > self::MAX_SUBJECT_LENGTH || \core_text::strlen($body) > self::MAX_BODY_LENGTH) {
            throw new \moodle_exception('interventionmessagetoolong', 'local_datacurso_heatmap', '', (object) [
                'subject' => self::MAX_SUBJECT_LENGTH,
                'body' => self::MAX_BODY_LENGTH,
            ]);
        }

        // Full server-side revalidation: recompute the candidate set NOW, from scratch, and
        // intersect with what the teacher left selected -- never trust the client's own list of
        // ids for anything beyond "which of the CURRENTLY valid candidates do you still want".
        $current = self::candidates($course, $cmid, $criterion, $start, $end, $groupid);
        $currentids = array_column($current, 'id');
        $selected = array_values(array_unique(array_map('intval', $selectedids)));
        $recipientids = array_values(array_intersect($currentids, $selected));
        if (!$recipientids) {
            throw new \moodle_exception('nointerventionrecipients', 'local_datacurso_heatmap');
        }
        if (count($recipientids) > config::intervention_max_recipients()) {
            throw new \moodle_exception(
                'toomanyinterventionrecipients',
                'local_datacurso_heatmap',
                '',
                config::intervention_max_recipients()
            );
        }

        // The rate limits are checked and the send recorded under one lock per course, so two
        // concurrent sends can never both pass the checks. Per course, not per activity: the
        // daily cap counts the sender's sends across every activity of the course.
        $lock = \core\lock\lock_config::get_lock_factory('local_datacurso_heatmap')
            ->get_lock('intervention-' . $course->id, self::LOCK_TIMEOUT);
        if (!$lock) {
            // Another send of this course is in progress: the same retryable answer as a cooldown.
            throw new \moodle_exception('interventioncooldown', 'local_datacurso_heatmap');
        }
        try {
            self::check_rate_limits($course->id, $cmid, $criterion);

            $recipientusers = self::get_users_chunked($recipientids);
            // A recipient can vanish between candidates() above and here in a genuine race (extremely
            // unlikely inside one request, but cheap to guard): only send to full user records that
            // still actually exist.
            $recipientids = array_values(array_intersect($recipientids, array_keys($recipientusers)));
            if (!$recipientids) {
                throw new \moodle_exception('nointerventionrecipients', 'local_datacurso_heatmap');
            }

            $interventionid = null;
            $sentat = time();
            $transaction = $DB->start_delegated_transaction();
            try {
                $interventionid = $DB->insert_record('local_datacurso_heatmap_interventions', (object) [
                    'courseid' => $course->id,
                    'cmid' => $cmid,
                    'criterion' => $criterion,
                    'criteriondata' => json_encode(['start' => $start, 'end' => $end, 'groupid' => $groupid]),
                    'senderid' => $USER->id,
                    'recipientcount' => count($recipientids),
                    'returnedcount' => null,
                    'timecreated' => $sentat,
                    'closedat' => null,
                ]);
                foreach ($recipientids as $userid) {
                    $DB->insert_record('local_datacurso_heatmap_intrecip', (object) [
                        'interventionid' => $interventionid,
                        'userid' => $userid,
                        'returnedat' => null,
                    ], false);
                }
                $transaction->allow_commit();
            } catch (\Throwable $exception) {
                $transaction->rollback($exception);
            }
        } finally {
            $lock->release();
        }

        // Outside the transaction: a message gateway failure must never undo the intervention
        // record above.
        $sent = 0;
        foreach ($recipientids as $userid) {
            $message = new \core\message\message();
            $message->component = 'local_datacurso_heatmap';
            $message->name = 'intervention';
            $message->userfrom = $USER;
            $message->userto = $recipientusers[$userid];
            $message->subject = $subject;
            $message->fullmessage = $body;
            $message->fullmessageformat = FORMAT_PLAIN;
            $message->fullmessagehtml = nl2br(s($body));
            $message->smallmessage = $subject;
            // A REGISTERED provider (db/messages.php's own 'intervention' entry) must be sent as a
            // notification (the default, set explicitly here for clarity): message_send() only
            // ever accepts notification=0 (a legacy person-to-person conversation message) for
            // core's own 'moodle'/'instantmessage' provider -- any other component/name pair with
            // notification=0 is unconditionally rejected (silently returns false, no exception).
            $message->notification = 1;
            $message->courseid = $course->id;
            if (message_send($message) !== false) {
                $sent++;
            }
        }

        \local_datacurso_heatmap\event\intervention_sent::create([
            'context' => $context,
            'objectid' => $interventionid,
            'other' => [
                'cmid' => $cmid,
                'criterion' => $criterion,
                'recipientcount' => count($recipientids),
            ],
        ])->trigger();

        return [
            'interventionid' => (int) $interventionid,
            'sent' => $sent,
            'nextallowed' => $sentat + config::intervention_cooldown_seconds(),
        ];
    }

    /**
     * Anti-spam gate: a per-(course, cmid, criterion) cooldown, plus a per-(course, sender) daily
     * send cap across every criterion/activity.
     *
     * @param int $courseid Course id.
     * @param int $cmid Target course module id.
     * @param string $criterion Criterion id.
     * @return void
     * @throws \moodle_exception If either limit would be exceeded.
     */
    private static function check_rate_limits(int $courseid, int $cmid, string $criterion): void {
        global $DB, $USER;

        $cooldownsince = time() - config::intervention_cooldown_seconds();
        $recent = $DB->record_exists_select(
            'local_datacurso_heatmap_interventions',
            'courseid = :courseid AND cmid = :cmid AND criterion = :criterion AND timecreated >= :since',
            ['courseid' => $courseid, 'cmid' => $cmid, 'criterion' => $criterion, 'since' => $cooldownsince]
        );
        if ($recent) {
            throw new \moodle_exception('interventioncooldown', 'local_datacurso_heatmap');
        }

        $daystart = time() - DAYSECS;
        $sendstoday = $DB->count_records_select(
            'local_datacurso_heatmap_interventions',
            'courseid = :courseid AND senderid = :senderid AND timecreated >= :since',
            ['courseid' => $courseid, 'senderid' => $USER->id, 'since' => $daystart]
        );
        if ($sendstoday >= config::intervention_max_per_day()) {
            throw new \moodle_exception('toomanyinterventionstoday', 'local_datacurso_heatmap');
        }
    }

    /**
     * Every intervention of a course, grouped by cmid, most recent first: the report's own
     * "N contacted -> M came back" display. A closed one (7-day window elapsed) carries its final
     * `returnedcount`; an open one the recipients who came back so far, counted from its
     * transitory `intrecip` rows. Aggregate counts only, never a recipient identity.
     *
     * @param int $courseid Course id.
     * @return array<int,array{recipientcount:int,returnedcount:int,open:bool,timecreated:int,closedat:?int}[]>
     *      Keyed by cmid.
     */
    public static function history_for_course(int $courseid): array {
        global $DB;
        $sql = "SELECT i.id, i.cmid, i.recipientcount, i.returnedcount, i.timecreated, i.closedat,
                       (SELECT COUNT(1) FROM {local_datacurso_heatmap_intrecip} r
                         WHERE r.interventionid = i.id AND r.returnedat IS NOT NULL) AS returnedsofar
                  FROM {local_datacurso_heatmap_interventions} i
                 WHERE i.courseid = :courseid
              ORDER BY i.timecreated DESC, i.id DESC";
        $out = [];
        foreach ($DB->get_records_sql($sql, ['courseid' => $courseid]) as $record) {
            $open = $record->closedat === null;
            $out[(int) $record->cmid][] = [
                'recipientcount' => (int) $record->recipientcount,
                'returnedcount' => $open ? (int) $record->returnedsofar : (int) $record->returnedcount,
                'open' => $open,
                'timecreated' => (int) $record->timecreated,
                'closedat' => $open ? null : (int) $record->closedat,
            ];
        }
        return $out;
    }

    /**
     * When the next intervention may be sent, per activity of a course, for the activities still
     * inside the wait after their last send ({@see config::intervention_cooldown_seconds()}).
     *
     * @param int $courseid Course id.
     * @return array<int,int> Cmid => Unix time of the next allowed send.
     */
    public static function next_allowed_for_course(int $courseid): array {
        global $DB;
        $wait = config::intervention_cooldown_seconds();
        $records = $DB->get_records_sql_menu(
            "SELECT cmid, MAX(timecreated)
               FROM {local_datacurso_heatmap_interventions}
              WHERE courseid = :courseid AND criterion = :criterion AND timecreated >= :since
           GROUP BY cmid",
            ['courseid' => $courseid, 'criterion' => self::CRITERION_NOTVIEWED, 'since' => time() - $wait]
        );
        return array_map(fn($last): int => (int) $last + $wait, $records);
    }
}
