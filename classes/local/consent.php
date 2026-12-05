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
 * Single source of truth for the optional tool_policy consent gate on interaction tracking.
 *
 * Mirrors {@see availability}: a pure truth table ({@see self::evaluate()}) feeds both the per-user
 * web check ({@see self::is_consented()}, one memoized query per user and request) and the SQL
 * fragment used by aggregation and population queries ({@see self::sql_filter()}), so both agree by
 * construction.
 *
 * "Source unavailable" (tool_policy missing, no policy picked, the policy deleted, or no current
 * version) collapses into a null status. Required mode then fails closed and objection mode fails
 * open, and the SQL subquery naturally returns an empty set for the same cases.
 *
 * While the admin master switch is off, every entry point returns before any database read.
 *
 * Scope: the gate applies to the whole site (default) or only to selected courses and categories
 * ({@see self::scope()}, matched through {@see course_selector}). Outside the scope everyone is
 * tracked without asking: {@see self::is_consented()} answers true and {@see self::sql_filter()}
 * lets those courses through. A selection left empty behaves as the whole site.
 *
 * The tool_policy tables are read directly (read-only, through the indexed
 * policyversionid/userid key) because its API cannot be used inside SQL and its own
 * current-version lookup is uncached and spans every policy.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class consent {
    /** @var string[] Supported legal-basis modes. */
    public const MODES = ['required', 'objection'];

    /** @var string[] Supported scopes: the whole site, or selected courses and categories. */
    public const SCOPES = ['site', 'selected'];

    /**
     * @var int Plugin version that registers the acceptance observers. The admin switch refuses to
     *      turn on before the site runs this version, since a withdrawal would otherwise go unseen.
     */
    public const REQUIRED_VERSION = 2026100200;

    /** @var ?string Config key the memo below was built for. */
    private static ?string $key = null;

    /** @var array<int,?int> Memoized acceptance status per user id. */
    private static array $users = [];

    /** @var bool Whether {@see self::$currentvid} has been loaded for the current key. */
    private static bool $currentloaded = false;

    /** @var ?int Memoized current version id of the configured policy. */
    private static ?int $currentvid = null;

    /** @var ?bool Memoized tool_policy presence. */
    private static ?bool $sourceready = null;

    /** @var ?string Scope key the scope memos below were built for. */
    private static ?string $scopekey = null;

    /** @var array<string,bool> Memoized applies_to() answers, keyed by "courseid:categoryid". */
    private static array $applies = [];

    /** @var array<int,int> Memoized category id per course id, for callers that do not pass it. */
    private static array $categories = [];

    /**
     * Clear every per-request memo (cron runs many tasks in one process).
     *
     * @return void
     */
    public static function reset_cache(): void {
        self::$key = null;
        self::$users = [];
        self::$currentloaded = false;
        self::$currentvid = null;
        self::$sourceready = null;
        self::$scopekey = null;
        self::$applies = [];
        self::$categories = [];
    }

    /**
     * Whether the admin turned the consent gate on. Config only, never a DB query of its own.
     *
     * @return bool
     */
    public static function is_active(): bool {
        return config::consent_enabled();
    }

    /**
     * The configured mode.
     *
     * @return string One of {@see self::MODES}.
     */
    public static function mode(): string {
        return config::consent_mode();
    }

    /**
     * The configured policy id (not version id); 0 when none is picked.
     *
     * @return int
     */
    public static function policyid(): int {
        return config::consent_policyid();
    }

    /**
     * The effective scope: 'selected' only while at least one course or category is selected,
     * otherwise the whole site (the protective side). Config only, never a DB query of its own.
     *
     * @return string One of {@see self::SCOPES}.
     */
    public static function scope(): string {
        if (config::consent_scope() !== 'selected') {
            return 'site';
        }
        return (config::consent_course_ids() || config::consent_category_ids()) ? 'selected' : 'site';
    }

    /**
     * A short key of the effective scope and its selection, for memo keys and the fingerprint.
     *
     * @return string 'site', or 'selected|' followed by a hash of the selected ids.
     */
    public static function scope_key(): string {
        if (self::scope() === 'site') {
            return 'site';
        }
        $ids = implode(',', config::consent_course_ids()) . '|' . implode(',', config::consent_category_ids());
        return 'selected|' . sha1($ids);
    }

    /**
     * Whether the gate applies to a course: always with the whole-site scope (no read), otherwise
     * when the course is selected or sits in a selected category (memoized per request).
     *
     * @param int $courseid Course id.
     * @param ?int $categoryid The course's category id; looked up when omitted.
     * @return bool
     */
    public static function applies_to(int $courseid, ?int $categoryid = null): bool {
        if (self::scope() === 'site') {
            return true;
        }
        $scopekey = self::scope_key();
        if ($scopekey !== self::$scopekey) {
            self::$scopekey = $scopekey;
            self::$applies = [];
        }
        if ($categoryid === null) {
            $categoryid = self::course_category($courseid);
        }
        $key = $courseid . ':' . $categoryid;
        if (!array_key_exists($key, self::$applies)) {
            self::$applies[$key] = course_selector::matches(
                $courseid,
                $categoryid,
                config::consent_course_ids(),
                config::consent_category_ids()
            );
        }
        return self::$applies[$key];
    }

    /**
     * A course's category id: from $COURSE when it is that course, otherwise one memoized read.
     *
     * @param int $courseid Course id.
     * @return int Category id, 0 when the course does not exist.
     */
    private static function course_category(int $courseid): int {
        global $COURSE, $DB;
        if (!empty($COURSE->id) && (int) $COURSE->id === $courseid && isset($COURSE->category)) {
            return (int) $COURSE->category;
        }
        if (!array_key_exists($courseid, self::$categories)) {
            self::$categories[$courseid] = (int) $DB->get_field('course', 'category', ['id' => $courseid]);
        }
        return self::$categories[$courseid];
    }

    /**
     * Ask the administrator again what to do with the data collected before consent applied, when
     * more courses come under the gate (it is turned on, or its scope widens). Courses that leave
     * the scope keep their data, so narrowing never calls this.
     *
     * @return void
     */
    public static function reopen_legacy_decision(): void {
        if (config::consent_legacy() === 'pending' && !config::consent_legacy_done()) {
            return;
        }
        // Stored as the card's own default rather than unset, so the admin page does not list it
        // as a new setting.
        set_config('consentlegacy', 'pending', 'local_datacurso_heatmap');
        unset_config('consentlegacydone', 'local_datacurso_heatmap');
    }

    /**
     * Whether tool_policy is installed. Uses the component registry and the config cache only.
     *
     * @return bool
     */
    public static function source_ready(): bool {
        if (self::$sourceready === null) {
            self::$sourceready = \core_component::get_component_directory('tool_policy') !== null
                && get_config('tool_policy', 'version') !== false
                && class_exists('\\tool_policy\\api');
        }
        return self::$sourceready;
    }

    /**
     * Pure truth table: required tracks only an explicit acceptance; objection tracks everyone
     * except an explicit decline. Null covers both "never answered" and "source unavailable".
     *
     * @param string $mode One of {@see self::MODES}.
     * @param ?int $status Acceptance status: 1, 0 or null.
     * @return bool True when the user may be tracked.
     */
    public static function evaluate(string $mode, ?int $status): bool {
        if ($mode === 'objection') {
            return $status !== 0;
        }
        return $status === 1;
    }

    /**
     * Current version id of the configured policy, or null when the source is unavailable.
     *
     * @return ?int
     */
    public static function current_versionid(): ?int {
        global $DB;
        self::sync_key();
        if (!self::source_ready() || self::policyid() <= 0) {
            return null;
        }
        if (!self::$currentloaded) {
            $value = $DB->get_field('tool_policy', 'currentversionid', ['id' => self::policyid()]);
            self::$currentvid = $value ? (int) $value : null;
            self::$currentloaded = true;
        }
        return self::$currentvid;
    }

    /**
     * A user's acceptance status for the configured policy's current version (memoized).
     *
     * @param int $userid User id.
     * @return ?int 1 accepted, 0 declined, null never answered or source unavailable.
     */
    public static function status(int $userid): ?int {
        global $DB;
        self::sync_key();
        if (!self::source_ready() || self::policyid() <= 0) {
            return null;
        }
        if (array_key_exists($userid, self::$users)) {
            return self::$users[$userid];
        }
        $record = $DB->get_record_sql(
            'SELECT p.currentversionid, a.status
               FROM {tool_policy} p
          LEFT JOIN {tool_policy_acceptances} a ON a.policyversionid = p.currentversionid AND a.userid = :userid
              WHERE p.id = :policyid',
            ['userid' => $userid, 'policyid' => self::policyid()]
        );
        if (!$record || empty($record->currentversionid)) {
            $status = null;
        } else {
            $status = $record->status === null ? null : (int) $record->status;
        }
        self::remember_currentvid($record ?: null);
        self::$users[$userid] = $status;
        return $status;
    }

    /**
     * Memoize the configured policy's current version id from a {@see self::status()} lookup
     * record, if it has not been loaded for the current key yet. Split out of status() to keep its
     * own cyclomatic complexity down; behaviour is otherwise identical to the inline block it
     * replaces.
     *
     * @param ?\stdClass $record The row {@see self::status()} fetched (or null when none matched).
     * @return void
     */
    private static function remember_currentvid(?\stdClass $record): void {
        if (self::$currentloaded) {
            return;
        }
        self::$currentvid = ($record && !empty($record->currentversionid)) ? (int) $record->currentversionid : null;
        self::$currentloaded = true;
    }

    /**
     * Whether a user may be tracked in a course. Always true, with zero reads, while the switch is
     * off, and true without asking in a course outside the scope.
     *
     * @param int $userid User id.
     * @param int $courseid Course id.
     * @param ?int $categoryid The course's category id, see {@see self::applies_to()}.
     * @return bool
     */
    public static function is_consented(int $userid, int $courseid, ?int $categoryid = null): bool {
        if (!self::is_active() || !self::applies_to($courseid, $categoryid)) {
            return true;
        }
        return self::evaluate(self::mode(), self::status($userid));
    }

    /**
     * Throw when a user may not be tracked in a course.
     *
     * @param int $userid User id.
     * @param int $courseid Course id.
     * @param ?int $categoryid The course's category id, see {@see self::applies_to()}.
     * @return void
     * @throws \moodle_exception errornoconsent.
     */
    public static function require_consented(int $userid, int $courseid, ?int $categoryid = null): void {
        if (!self::is_consented($userid, $courseid, $categoryid)) {
            throw new \moodle_exception('errornoconsent', 'local_datacurso_heatmap');
        }
    }

    /**
     * SQL fragment matching {@see self::is_consented()} for a userid and a course id column: the
     * course is outside the scope, or the user passes the gate. With the whole-site scope it is
     * the user filter alone and the course column is not used.
     *
     * @param string $userfield Fully-qualified userid column, e.g. 'l.userid'.
     * @param string $coursefield Fully-qualified course id column, e.g. 'l.courseid', or an integer course id cast
     *      to string. Inserted into the SQL as is: never pass user input.
     * @param string $prefix Alias and named-parameter prefix, unique per call site in one query.
     * @param bool $preview Build the filter of the configured mode, policy and scope even while
     *      the gate is off (what saving the gate would do), for counts shown before saving.
     * @return array{0:string,1:array} [SQL fragment, params].
     */
    public static function sql_filter(
        string $userfield,
        string $coursefield,
        string $prefix = 'dchmcs',
        bool $preview = false
    ): array {
        if (!$preview && !self::is_active()) {
            return ['1=1', []];
        }
        [$usersql, $userparams] = self::user_filter($userfield, $prefix);
        if ($usersql === '1=1' || self::scope() === 'site') {
            return [$usersql, $userparams];
        }
        [$insql, $inparams] = course_selector::sql_match(
            $coursefield,
            config::consent_course_ids(),
            config::consent_category_ids(),
            $prefix . 's'
        );
        if ($usersql === '1=0') {
            return ["NOT $insql", $inparams];
        }
        return ["(NOT $insql OR $usersql)", $inparams + $userparams];
    }

    /**
     * The user part of {@see self::sql_filter()}: the configured mode and policy, for every course.
     *
     * @param string $field Fully-qualified userid column.
     * @param string $prefix Alias and named-parameter prefix.
     * @return array{0:string,1:array} [SQL fragment, params].
     */
    private static function user_filter(string $field, string $prefix): array {
        $mode = self::mode();
        if (!self::source_ready() || self::policyid() <= 0) {
            return [self::evaluate($mode, null) ? '1=1' : '1=0', []];
        }
        $a = $prefix . 'a';
        $p = $prefix . 'p';
        $param = $prefix . 'pid';
        $status = $mode === 'objection' ? 0 : 1;
        $subquery = "SELECT $a.userid
                       FROM {tool_policy_acceptances} $a
                       JOIN {tool_policy} $p ON $p.currentversionid = $a.policyversionid
                      WHERE $p.id = :$param AND $a.status = $status";
        // The acceptances userid column is NOT NULL, so NOT IN is safe here.
        $operator = $mode === 'objection' ? 'NOT IN' : 'IN';
        return ["$field $operator ($subquery)", [$param => self::policyid()]];
    }

    /**
     * Snapshot fingerprint: empty while off, so the settings hash stays byte-identical. The
     * whole-site scope keeps the fingerprint it had before scopes existed; a selection adds its
     * key, so any change of scope or selection rebuilds the prepared views.
     *
     * @return string
     */
    public static function fingerprint(): string {
        if (!self::is_active()) {
            return '';
        }
        $fingerprint = 'c|' . self::mode() . '|' . self::policyid() . '|' . (self::current_versionid() ?? 0);
        $scopekey = self::scope_key();
        return $scopekey === 'site' ? $fingerprint : $fingerprint . '|' . $scopekey;
    }

    /**
     * Health of the configured source, for the admin Privacidad tab only.
     *
     * @return string One of off, nosource, nopolicy, missing, nocurrent, notoptional, nohandler, ok.
     */
    public static function policy_state(): string {
        global $CFG, $DB;
        if (!self::is_active()) {
            return 'off';
        }
        if (!self::source_ready()) {
            return 'nosource';
        }
        if (self::policyid() <= 0) {
            return 'nopolicy';
        }
        $policy = $DB->get_record('tool_policy', ['id' => self::policyid()], 'id, currentversionid');
        if (!$policy) {
            return 'missing';
        }
        if (empty($policy->currentversionid)) {
            return 'nocurrent';
        }
        $optional = $DB->get_field('tool_policy_versions', 'optional', ['id' => $policy->currentversionid]);
        if ((int) $optional !== \tool_policy\policy_version::AGREEMENT_OPTIONAL) {
            return 'notoptional';
        }
        if (($CFG->sitepolicyhandler ?? '') !== 'tool_policy') {
            return 'nohandler';
        }
        return 'ok';
    }

    /**
     * Flush the memo when the configured switch, mode or policy changed since it was built.
     *
     * @return void
     */
    private static function sync_key(): void {
        $key = (self::is_active() ? '1' : '0') . '|' . self::mode() . '|' . self::policyid();
        if ($key !== self::$key) {
            self::$key = $key;
            self::$users = [];
            self::$currentloaded = false;
            self::$currentvid = null;
        }
    }
}
