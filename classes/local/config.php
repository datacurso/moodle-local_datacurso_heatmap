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
 * Single source of truth for admin-configurable heatmap behaviour.
 *
 * Every getter is defensive: an unset, blank or out-of-range stored value falls back to a safe
 * default instead of propagating configuration errors into the tracker or the ingestor.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class config {
    /** @var string Frankenstyle component used for every get_config() lookup. */
    private const COMPONENT = 'local_datacurso_heatmap';

    /**
     * @var int Default retention window in days, for raw event logs.
     *
     * Was 90 before P0 aggregation landed; a raw-log-only report needed a long raw retention.
     * Now that {@see \local_datacurso_heatmap\local\state} tables hold durable daily/hourly
     * aggregates, raw logs only need to survive long enough to be merged, so new installs
     * default to a much shorter window.
     */
    public const DEFAULT_RETENTION_DAYS = 14;

    /** @var int Minimum retention window in days. */
    private const MIN_RETENTION_DAYS = 1;

    /** @var int Maximum retention window in days. */
    private const MAX_RETENTION_DAYS = 3650;

    /** @var int Default aggregate (daily/hourly) retention window in days. */
    public const DEFAULT_AGGREGATE_RETENTION_DAYS = 365;

    /** @var int Minimum aggregate retention window in days. */
    private const MIN_AGGREGATE_RETENTION_DAYS = 1;

    /** @var int Maximum aggregate retention window in days. */
    private const MAX_AGGREGATE_RETENTION_DAYS = 3650;

    /** @var int Default time budget of one purge task run, in seconds. */
    public const DEFAULT_PURGE_TIMELIMIT = 300;

    /** @var int Shortest purge time budget an admin may set, in seconds. */
    private const MIN_PURGE_TIMELIMIT = 60;

    /** @var int Longest purge time budget an admin may set, in seconds. */
    private const MAX_PURGE_TIMELIMIT = 3600;

    /**
     * @var int Default number of raw/logstore ids the aggregation task merges per batch.
     *
     * Was 20000. Raised alongside {@see self::DEFAULT_AGGREGATE_TIMELIMIT} so a large amount of
     * unmerged work (e.g. a first-time backfill on a site with weeks of unmerged raw logs, or a
     * multi-million-row seed) clears in far fewer scheduled-task/cron runs. This alone does
     * not change the per-row cost of {@see \local_datacurso_heatmap\local\daily_merge::apply()}'s
     * select-then-update-or-insert loop (still one to two round trips per distinct
     * (courseid, cmid, userid, day) key in the batch, since Moodle's DML layer has no portable
     * cross-DB upsert primitive) -- it only changes how many keys one run is willing to attempt
     * before {@see aggregator::run()}'s own deadline check between batches, still safely bounded on
     * the low end (1000) for a small/shared host where a single batch must stay affordable.
     */
    public const DEFAULT_AGGREGATE_BATCH = 50000;

    /** @var int Minimum ids per batch. */
    private const MIN_AGGREGATE_BATCH = 1000;

    /** @var int Maximum ids per batch. */
    private const MAX_AGGREGATE_BATCH = 200000;

    /**
     * @var int Default wall-clock time budget, in seconds, for one aggregation task run.
     *
     * Was 60. {@see \local_datacurso_heatmap\local\aggregator::run()} only
     * checks this deadline BETWEEN whole batches (a single {@see aggregator::stage_raw()}/
     * {@see aggregator::stage_log()} batch is never interrupted mid-merge), so at the old 60-second
     * default a bigger {@see self::DEFAULT_AGGREGATE_BATCH} could routinely overrun its own budget
     * by a wide margin before the loop's next deadline check ever ran, defeating the point of a
     * time limit. 120 seconds gives a batch of 50000 realistic headroom to finish a pass under
     * typical single-vCPU load without the scheduled task perpetually running over budget, while
     * staying well under the 300-second ceiling most shared-hosting cron/task-runner setups treat
     * as a reasonable single-task allowance.
     */
    public const DEFAULT_AGGREGATE_TIMELIMIT = 120;

    /** @var int Minimum time budget in seconds. */
    private const MIN_AGGREGATE_TIMELIMIT = 10;

    /** @var int Maximum time budget in seconds. */
    private const MAX_AGGREGATE_TIMELIMIT = 300;

    /**
     * @var int Default client flush interval in seconds.
     *
     * Was 20 before the tracker started accumulating time per activity client-side; one
     * 'time' row per activity per flush no longer needs a short interval to bound row growth, so
     * new installs default to a longer one.
     */
    public const DEFAULT_FLUSH_INTERVAL = 60;

    /** @var int Minimum client flush interval in seconds. */
    private const MIN_FLUSH_INTERVAL = 5;

    /** @var int Maximum client flush interval in seconds. */
    private const MAX_FLUSH_INTERVAL = 300;

    /** @var int Default client idle timeout in seconds. */
    public const DEFAULT_IDLE_TIMEOUT = 30;

    /** @var int Minimum client idle timeout in seconds. */
    private const MIN_IDLE_TIMEOUT = 5;

    /** @var int Maximum client idle timeout in seconds. */
    private const MAX_IDLE_TIMEOUT = 600;

    /** @var int Default rate limit, in events per user per minute. */
    public const DEFAULT_RATE_LIMIT = 600;

    /** @var int Minimum rate limit, in events per user per minute. */
    private const MIN_RATE_LIMIT = 60;

    /** @var int Maximum rate limit, in events per user per minute. */
    private const MAX_RATE_LIMIT = 10000;

    /**
     * @var string[] Event types the ingestor and tracker are allowed to record.
     *
     * 'frustration' is a category, not a single event_type value: it covers both
     * 'rageclick' and 'deadclick' readings (see {@see \local_datacurso_heatmap\local\ingest\reading_validator}).
     */
    public const VALID_TRACK_TYPES = ['scroll', 'time', 'frustration'];

    /** @var string[] Types enabled while the setting was never stored: frustration is opt-in. */
    public const DEFAULT_TRACK_TYPES = ['scroll', 'time'];

    /**
     * @var string[] Closed vocabulary of coarse DOM element categories a frustration event may
     * report.
     *
     * Deliberately coarse and never derived 1:1 from a CSS selector, DOM path or element text --
     * only this category plus the cmid ever leaves the browser or gets persisted.
     */
    public const VALID_ELEMENT_KINDS = [
        'link', 'button', 'image', 'media', 'heading', 'text', 'formfield', 'embed', 'other',
    ];

    /** @var int Default "high" cohort threshold, as a percentage of the course grade range. */
    public const DEFAULT_COHORT_HIGH_PCT = 80;

    /** @var int Minimum allowed value for the "high" cohort threshold. */
    private const MIN_COHORT_PCT = 0;

    /** @var int Maximum allowed value for a cohort threshold. */
    private const MAX_COHORT_PCT = 100;

    /** @var int Default "at risk" cohort threshold, as a percentage of the course grade range. */
    public const DEFAULT_COHORT_RISK_PCT = 60;

    /** @var int Default minimum number of contributing students before a cohort/group is shown. */
    public const DEFAULT_MIN_COHORT_SIZE = 5;

    /** @var int Minimum allowed value for the k-anonymity floor. */
    private const MIN_COHORT_SIZE = 1;

    /** @var int Maximum allowed value for the k-anonymity floor. */
    private const MAX_COHORT_SIZE = 1000;

    /**
     * @var int Default maximum number of recipients a single intervention send may target
     * (General settings tab, clamped by {@see self::intervention_max_recipients()}).
     */
    public const DEFAULT_INTERVENTION_MAX_RECIPIENTS = 200;

    /** @var int Minimum allowed value for the per-send recipient cap. */
    private const MIN_INTERVENTION_MAX_RECIPIENTS = 1;

    /** @var int Maximum allowed value for the per-send recipient cap. */
    private const MAX_INTERVENTION_MAX_RECIPIENTS = 5000;

    /**
     * @var int Default cooldown, in seconds, before the SAME (course, cmid, criterion) triple can
     * be sent again. One day is long enough
     * to stop an accidental double-click/double-submit storm and a same-morning repeat send,
     * without blocking a teacher who genuinely wants to follow up again a few days later.
     */
    public const DEFAULT_INTERVENTION_COOLDOWN_SECONDS = DAYSECS;

    /** @var int Minimum allowed cooldown in seconds. */
    private const MIN_INTERVENTION_COOLDOWN_SECONDS = 300;

    /** @var int Maximum allowed cooldown in seconds. */
    private const MAX_INTERVENTION_COOLDOWN_SECONDS = 30 * DAYSECS;

    /**
     * @var int Default maximum number of interventions one teacher may send in one course per
     * calendar day, across every criterion/activity.
     */
    public const DEFAULT_INTERVENTION_MAX_PER_DAY = 10;

    /** @var int Minimum allowed value for the per-day send cap. */
    private const MIN_INTERVENTION_MAX_PER_DAY = 1;

    /** @var int Maximum allowed value for the per-day send cap. */
    private const MAX_INTERVENTION_MAX_PER_DAY = 500;

    /** @var int Default number of global compute slots for {@see \local_datacurso_heatmap\local\compute_guard}. */
    public const DEFAULT_COMPUTE_SLOTS = 2;

    /** @var int Minimum allowed compute slots. */
    private const MIN_COMPUTE_SLOTS = 1;

    /** @var int Maximum allowed compute slots. */
    private const MAX_COMPUTE_SLOTS = 8;

    /** @var int Default number of days a snapshot row is kept once its course stops being viewed. */
    public const DEFAULT_SNAPSHOT_KEEPDAYS = 14;

    /** @var int Minimum allowed snapshot keepdays. */
    private const MIN_SNAPSHOT_KEEPDAYS = 1;

    /** @var int Maximum allowed snapshot keepdays. */
    private const MAX_SNAPSHOT_KEEPDAYS = 365;

    /**
     * @var int Default largest number of daily rows a period of a two-period read may have for both
     *      periods to be computed in the request when neither is prepared yet (about 0.3 s each).
     */
    public const DEFAULT_PAIR_INLINE_MAX_ROWS = 100000;

    /** @var int Minimum allowed pair inline row limit. */
    private const MIN_PAIR_INLINE_MAX_ROWS = 0;

    /** @var int Maximum allowed pair inline row limit. */
    private const MAX_PAIR_INLINE_MAX_ROWS = 10000000;

    /** @var int Default time budget, in seconds, of one weekly digest collection slice. */
    public const DEFAULT_DIGEST_TIMELIMIT = 60;

    /** @var int Minimum digest collection time budget in seconds. */
    private const MIN_DIGEST_TIMELIMIT = 10;

    /** @var int Maximum digest collection time budget in seconds. */
    private const MAX_DIGEST_TIMELIMIT = 300;

    /** @var int Default number of courses one institutional build page reads. */
    public const DEFAULT_INSTITUTIONAL_BATCH = 50;

    /** @var int Minimum institutional batch. */
    private const MIN_INSTITUTIONAL_BATCH = 1;

    /** @var int Maximum institutional batch. */
    private const MAX_INSTITUTIONAL_BATCH = 1000;

    /** @var int Default time budget, in seconds, of one institutional build run. */
    public const DEFAULT_INSTITUTIONAL_TIMELIMIT = 60;

    /** @var int Minimum institutional build time budget in seconds. */
    private const MIN_INSTITUTIONAL_TIMELIMIT = 10;

    /** @var int Maximum institutional build time budget in seconds. */
    private const MAX_INSTITUTIONAL_TIMELIMIT = 300;

    /**
     * @var array<string,string> Maps an availability "kind" to its two stored setting names
     * (design: setting_availability's `{kind}mode`/`{kind}ids` keys).
     */
    private const AVAILABILITY_KINDS = ['course' => 'course', 'category' => 'category'];

    /**
     * Whether the plugin is currently allowed to track or accept new events.
     *
     * @return bool True unless an administrator has explicitly disabled the plugin.
     */
    public static function is_enabled(): bool {
        $stored = get_config(self::COMPONENT, 'enabled');
        if ($stored === false) {
            return true;
        }
        return (bool) $stored;
    }

    /**
     * Number of days interaction logs are retained before automatic purge.
     *
     * @return int Clamped retention window in days.
     */
    public static function retention_days(): int {
        return self::clamped_int(
            'retentiondays',
            self::DEFAULT_RETENTION_DAYS,
            self::MIN_RETENTION_DAYS,
            self::MAX_RETENTION_DAYS
        );
    }

    /**
     * Time budget of one purge task run: once spent, the run stops between batches and the next
     * run continues. A value never saved, or outside 1 minute to 1 hour, gives the default.
     *
     * @return int Seconds.
     */
    public static function purge_timelimit(): int {
        $stored = get_config(self::COMPONENT, 'purgetimelimit');
        if ($stored === false || $stored === '' || !is_numeric($stored)) {
            return self::DEFAULT_PURGE_TIMELIMIT;
        }
        $value = (int) $stored;
        if ($value < self::MIN_PURGE_TIMELIMIT || $value > self::MAX_PURGE_TIMELIMIT) {
            return self::DEFAULT_PURGE_TIMELIMIT;
        }
        return $value;
    }

    /**
     * How often, in seconds, the client tracker flushes its queue.
     *
     * @return int Clamped flush interval in seconds.
     */
    public static function flush_interval(): int {
        return self::clamped_int(
            'flushinterval',
            self::DEFAULT_FLUSH_INTERVAL,
            self::MIN_FLUSH_INTERVAL,
            self::MAX_FLUSH_INTERVAL
        );
    }

    /**
     * Inactivity threshold, in seconds, after which active time stops accruing.
     *
     * @return int Clamped idle timeout in seconds.
     */
    public static function idle_timeout(): int {
        return self::clamped_int(
            'idletimeout',
            self::DEFAULT_IDLE_TIMEOUT,
            self::MIN_IDLE_TIMEOUT,
            self::MAX_IDLE_TIMEOUT
        );
    }

    /**
     * Maximum accepted events per user per minute, enforced server-side.
     *
     * @return int Clamped rate limit.
     */
    public static function rate_limit(): int {
        return self::clamped_int('ratelimit', self::DEFAULT_RATE_LIMIT, self::MIN_RATE_LIMIT, self::MAX_RATE_LIMIT);
    }

    /**
     * Event types currently enabled for tracking and ingestion.
     *
     * An unset setting means {@see self::DEFAULT_TRACK_TYPES}, the same as the setting's own
     * default: frustration stays off until an administrator turns it on. A setting explicitly saved with no
     * checkbox selected means no type is enabled, which is not the same as unset.
     *
     * @return string[] Subset of {@see self::VALID_TRACK_TYPES}, in no particular order.
     */
    public static function track_types(): array {
        $stored = get_config(self::COMPONENT, 'tracktypes');
        if ($stored === false) {
            $types = self::DEFAULT_TRACK_TYPES;
        } else if ($stored === '') {
            $types = [];
        } else {
            $types = array_values(array_intersect(explode(',', $stored), self::VALID_TRACK_TYPES));
        }
        return $types;
    }

    /**
     * Number of days daily/hourly aggregates are retained before the purge task deletes them.
     *
     * Always at least {@see self::retention_days()}: aggregates summarize raw events, so keeping
     * them for a shorter window than the raw data they were built from would make no sense. This
     * is a defensive floor in addition to the save-time validator in
     * {@see self::validate_aggretentiondays()} — it protects against a value that predates that
     * validator or was written directly.
     *
     * @return int Clamped aggregate retention window in days.
     */
    public static function aggretentiondays(): int {
        $value = self::clamped_int(
            'aggretentiondays',
            self::DEFAULT_AGGREGATE_RETENTION_DAYS,
            self::MIN_AGGREGATE_RETENTION_DAYS,
            self::MAX_AGGREGATE_RETENTION_DAYS
        );
        return max($value, self::retention_days());
    }

    /**
     * Maximum number of raw/logstore ids the aggregation task merges in a single batch.
     *
     * @return int Clamped batch size.
     */
    public static function aggregate_batch(): int {
        return self::clamped_int(
            'aggregatebatch',
            self::DEFAULT_AGGREGATE_BATCH,
            self::MIN_AGGREGATE_BATCH,
            self::MAX_AGGREGATE_BATCH
        );
    }

    /**
     * Wall-clock time budget, in seconds, for a single aggregation task run.
     *
     * @return int Clamped time limit in seconds.
     */
    public static function aggregate_timelimit(): int {
        return self::clamped_int(
            'aggregatetimelimit',
            self::DEFAULT_AGGREGATE_TIMELIMIT,
            self::MIN_AGGREGATE_TIMELIMIT,
            self::MAX_AGGREGATE_TIMELIMIT
        );
    }

    /**
     * Percentage of the course grade range at or above which a student falls in the "high" cohort.
     * A student's percentage below this and at/above {@see self::cohort_risk_pct()}
     * falls in neither bucket (a "mid" band, never shown as its own cohort).
     *
     * @return int Clamped percentage (0-100).
     */
    public static function cohort_high_pct(): int {
        return self::clamped_int(
            'cohorthighpct',
            self::DEFAULT_COHORT_HIGH_PCT,
            self::MIN_COHORT_PCT,
            self::MAX_COHORT_PCT
        );
    }

    /**
     * Percentage of the course grade range strictly below which a student falls in the "at risk"
     * cohort.
     *
     * @return int Clamped percentage (0-100).
     */
    public static function cohort_risk_pct(): int {
        return self::clamped_int(
            'cohortriskpct',
            self::DEFAULT_COHORT_RISK_PCT,
            self::MIN_COHORT_PCT,
            self::MAX_COHORT_PCT
        );
    }

    /**
     * Minimum number of contributing students a cohort or group must have before it is shown
     * (k-anonymity floor).
     *
     * @return int Clamped minimum size.
     */
    public static function min_cohort_size(): int {
        return self::clamped_int(
            'mincohortsize',
            self::DEFAULT_MIN_COHORT_SIZE,
            self::MIN_COHORT_SIZE,
            self::MAX_COHORT_SIZE
        );
    }

    /**
     * Maximum number of recipients one intervention send may target.
     *
     * @return int Clamped recipient cap.
     */
    public static function intervention_max_recipients(): int {
        return self::clamped_int(
            'interventionmaxrecipients',
            self::DEFAULT_INTERVENTION_MAX_RECIPIENTS,
            self::MIN_INTERVENTION_MAX_RECIPIENTS,
            self::MAX_INTERVENTION_MAX_RECIPIENTS
        );
    }

    /**
     * Cooldown, in seconds, before the same (course, cmid, criterion) triple may be sent again.
     *
     * @return int Clamped cooldown in seconds.
     */
    public static function intervention_cooldown_seconds(): int {
        return self::clamped_int(
            'interventioncooldown',
            self::DEFAULT_INTERVENTION_COOLDOWN_SECONDS,
            self::MIN_INTERVENTION_COOLDOWN_SECONDS,
            self::MAX_INTERVENTION_COOLDOWN_SECONDS
        );
    }

    /**
     * Maximum number of interventions one teacher may send in one course per calendar day, across
     * every criterion/activity.
     *
     * @return int Clamped daily send cap.
     */
    public static function intervention_max_per_day(): int {
        return self::clamped_int(
            'interventionmaxperday',
            self::DEFAULT_INTERVENTION_MAX_PER_DAY,
            self::MIN_INTERVENTION_MAX_PER_DAY,
            self::MAX_INTERVENTION_MAX_PER_DAY
        );
    }

    /**
     * Whether the report-snapshot layer is enabled.
     *
     * Kill switch: when this is off (or the schema is not present yet on this site), every read
     * path falls back to the pre-snapshot MUC+compute behaviour, unchanged.
     *
     * @return bool True unless an administrator has explicitly disabled it.
     */
    public static function snapshots_enabled(): bool {
        $stored = get_config(self::COMPONENT, 'snapshotsenabled');
        if ($stored === false) {
            return true;
        }
        return (bool) $stored;
    }

    /**
     * Global number of concurrent on-demand {@see \local_datacurso_heatmap\local\compute_guard} slots.
     *
     * @return int Clamped slot count (1-8).
     */
    public static function compute_slots(): int {
        return self::clamped_int(
            'computeslots',
            self::DEFAULT_COMPUTE_SLOTS,
            self::MIN_COMPUTE_SLOTS,
            self::MAX_COMPUTE_SLOTS
        );
    }

    /**
     * Number of days a course's snapshot rows are kept prebuilt after it was last viewed:
     * {@see \local_datacurso_heatmap\local\snapshot_builder::run_stage()} only ever prebuilds
     * courses viewed within this window.
     *
     * @return int Clamped keepdays.
     */
    public static function snapshot_keepdays(): int {
        return self::clamped_int(
            'snapshotkeepdays',
            self::DEFAULT_SNAPSHOT_KEEPDAYS,
            self::MIN_SNAPSHOT_KEEPDAYS,
            self::MAX_SNAPSHOT_KEEPDAYS
        );
    }

    /**
     * Largest number of daily rows a period of a two-period read (the before/after comparison and
     * its trend findings) may have for both periods to be computed in the request when neither is
     * prepared yet. Over it, both are prepared in the background and the read answers "pending".
     * Not on the settings page: an administrator can force it with `$CFG->forced_plugin_settings`.
     *
     * @return int Clamped row limit.
     */
    public static function pair_inline_max_rows(): int {
        return self::clamped_int(
            'pairinlinemaxrows',
            self::DEFAULT_PAIR_INLINE_MAX_ROWS,
            self::MIN_PAIR_INLINE_MAX_ROWS,
            self::MAX_PAIR_INLINE_MAX_ROWS
        );
    }

    /**
     * Whether the weekly teacher digest runs at all. On by default: it only reaches
     * teachers of courses whose report was opened recently, at most once a week, never on an
     * empty week, and each teacher can still opt out through core notification preferences.
     * Turning it off also stops the collection work, which core's provider switch does not.
     *
     * @return bool
     */
    public static function digest_enabled(): bool {
        $stored = get_config(self::COMPONENT, 'digestenabled');
        if ($stored === false || $stored === '') {
            return true;
        }
        return (bool) $stored;
    }

    /**
     * Wall-clock budget, in seconds, of one weekly digest collection slice.
     *
     * @return int Clamped seconds (10-300).
     */
    public static function digest_timelimit(): int {
        return self::clamped_int(
            'digesttimelimit',
            self::DEFAULT_DIGEST_TIMELIMIT,
            self::MIN_DIGEST_TIMELIMIT,
            self::MAX_DIGEST_TIMELIMIT
        );
    }

    /**
     * Whether the institutional view is on: its page, navigation node and build tasks.
     * On by default; turning it off makes all three inert (kill switch).
     *
     * @return bool
     */
    public static function institutional_enabled(): bool {
        $stored = get_config(self::COMPONENT, 'institutionalenabled');
        if ($stored === false || $stored === '') {
            return true;
        }
        return (bool) $stored;
    }

    /**
     * Number of courses one institutional build page reads before it checks for more.
     *
     * @return int Clamped batch (1-1000).
     */
    public static function institutional_batch(): int {
        return self::clamped_int(
            'institutionalbatch',
            self::DEFAULT_INSTITUTIONAL_BATCH,
            self::MIN_INSTITUTIONAL_BATCH,
            self::MAX_INSTITUTIONAL_BATCH
        );
    }

    /**
     * Wall-clock budget, in seconds, of one institutional build run (task or continuation).
     *
     * @return int Clamped seconds (10-300).
     */
    public static function institutional_timelimit(): int {
        return self::clamped_int(
            'institutionaltimelimit',
            self::DEFAULT_INSTITUTIONAL_TIMELIMIT,
            self::MIN_INSTITUTIONAL_TIMELIMIT,
            self::MAX_INSTITUTIONAL_TIMELIMIT
        );
    }

    /**
     * Whether the tool_policy consent gate is on (student-consent master switch, default off).
     *
     * @return bool
     */
    public static function consent_enabled(): bool {
        return (bool) get_config(self::COMPONENT, 'consentenabled');
    }

    /**
     * Consent legal-basis mode.
     *
     * @return string One of {@see \local_datacurso_heatmap\local\consent::MODES}, 'required' by default.
     */
    public static function consent_mode(): string {
        $stored = get_config(self::COMPONENT, 'consentmode');
        if (!is_string($stored) || !in_array($stored, \local_datacurso_heatmap\local\consent::MODES, true)) {
            return 'required';
        }
        return $stored;
    }

    /**
     * The tool_policy policy id (not version id) consent is read from.
     *
     * @return int Positive id, or 0 when none is picked.
     */
    public static function consent_policyid(): int {
        return max(0, (int) get_config(self::COMPONENT, 'consentpolicyid'));
    }

    /**
     * Whether a withdrawal deletes the user's collected data (default on).
     *
     * @return bool
     */
    public static function consent_deleteonwithdrawal(): bool {
        $stored = get_config(self::COMPONENT, 'consentdeleteonwithdrawal');
        if ($stored === false || $stored === '') {
            return true;
        }
        return (bool) $stored;
    }

    /**
     * The admin's one-time decision on data collected before the gate was turned on.
     *
     * @return string 'pending' until the admin explicitly picks 'keep' or 'delete'.
     */
    public static function consent_legacy(): string {
        $stored = get_config(self::COMPONENT, 'consentlegacy');
        return in_array($stored, ['keep', 'delete'], true) ? $stored : 'pending';
    }

    /**
     * When the legacy purge finished.
     *
     * @return int Unix timestamp, or 0 when it has not run to completion.
     */
    public static function consent_legacy_done(): int {
        return max(0, (int) get_config(self::COMPONENT, 'consentlegacydone'));
    }

    /**
     * Where the consent gate applies, as stored.
     *
     * @return string 'selected' when the admin limited it to some courses and categories,
     *      otherwise 'site'. See {@see \local_datacurso_heatmap\local\consent::scope()} for the
     *      effective value.
     */
    public static function consent_scope(): string {
        return get_config(self::COMPONENT, 'consentscope') === 'selected' ? 'selected' : 'site';
    }

    /**
     * Course ids selected for the consent scope.
     *
     * @return int[] Positive, unique, sorted ids.
     */
    public static function consent_course_ids(): array {
        $stored = get_config(self::COMPONENT, 'consentcourseids');
        return is_string($stored) && $stored !== '' ? self::parse_ids($stored) : [];
    }

    /**
     * Category ids selected for the consent scope (their subcategories are included).
     *
     * @return int[] Positive, unique, sorted ids.
     */
    public static function consent_category_ids(): array {
        $stored = get_config(self::COMPONENT, 'consentcategoryids');
        return is_string($stored) && $stored !== '' ? self::parse_ids($stored) : [];
    }

    /**
     * Effective availability mode for a course or category card.
     *
     * @param string $kind 'course' or 'category'.
     * @return string One of {@see \local_datacurso_heatmap\local\availability::MODES}, defaulting to
     *      'all' when unset, blank, or not a recognised mode.
     */
    public static function availability_mode(string $kind): string {
        if (!isset(self::AVAILABILITY_KINDS[$kind])) {
            return 'all';
        }
        $stored = get_config(self::COMPONENT, $kind . 'mode');
        if (!is_string($stored) || !in_array($stored, \local_datacurso_heatmap\local\availability::MODES, true)) {
            return 'all';
        }
        return $stored;
    }

    /**
     * Stored id list for a course or category availability card.
     *
     * @param string $kind 'course' or 'category'.
     * @return int[] Positive, unique, sorted ids, capped at
     *      {@see \local_datacurso_heatmap\local\availability::MAX_IDS}.
     */
    public static function availability_ids(string $kind): array {
        if (!isset(self::AVAILABILITY_KINDS[$kind])) {
            return [];
        }
        $stored = get_config(self::COMPONENT, $kind . 'ids');
        if (!is_string($stored) || $stored === '') {
            return [];
        }
        return self::parse_ids($stored);
    }

    /**
     * Parse a stored CSV id list into positive, unique, sorted, capped integers.
     *
     * @param string $csv Raw stored value.
     * @return int[] Parsed ids.
     */
    public static function parse_ids(string $csv): array {
        $ids = [];
        foreach (explode(',', $csv) as $piece) {
            $piece = trim($piece);
            if ($piece === '' || !ctype_digit($piece)) {
                continue;
            }
            $id = (int) $piece;
            if ($id > 0) {
                $ids[$id] = true;
            }
        }
        $ids = array_keys($ids);
        sort($ids, SORT_NUMERIC);
        $limit = \local_datacurso_heatmap\local\availability::MAX_IDS;
        return array_slice($ids, 0, $limit);
    }

    /**
     * Format a list of ids back into the stored CSV form.
     *
     * @param int[] $ids Ids to format.
     * @return string Comma-separated, sorted, unique, positive ids.
     */
    public static function format_ids(array $ids): string {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($id) => $id > 0)));
        sort($ids, SORT_NUMERIC);
        return implode(',', $ids);
    }

    /**
     * Settings callback of `retentiondays`: a stored aggregate retention lower than the new
     * retention period is raised to it, so the page never keeps a pair the plugin would not apply.
     *
     * @param string $fullname Full name of the setting that changed (unused).
     * @return void
     */
    public static function align_aggregate_retention(string $fullname = ''): void {
        $stored = get_config(self::COMPONENT, 'aggretentiondays');
        if ($stored !== false && $stored !== '' && (int) $stored < self::retention_days()) {
            set_config('aggretentiondays', self::retention_days(), self::COMPONENT);
        }
    }

    /**
     * Admin settings validator: reject an `aggretentiondays` value lower than `retentiondays`.
     *
     * Matches the {@see \admin_setting::set_validate_function()} contract: an empty string means
     * the value is accepted, any other string is shown to the admin as the rejection reason.
     *
     * @param string $data The raw value the admin is trying to save.
     * @return string Empty string if valid, otherwise a localized error message.
     */
    public static function validate_aggretentiondays(string $data): string {
        $error = self::validate_int_setting('aggretentiondays', $data);
        if ($error !== '') {
            return $error;
        }
        if ((int) $data < self::retention_days()) {
            return get_string('error:aggretentiondaystoolow', self::COMPONENT, self::retention_days());
        }
        return '';
    }

    /**
     * Bounds of the numeric settings, the same ones their getters clamp to: the settings page
     * rejects a value outside them on save, so the stored value is the one the plugin applies.
     * Durations are in seconds.
     *
     * @return array<string,int[]> Setting name => [min, max], both inclusive.
     */
    public static function int_setting_bounds(): array {
        return [
            'flushinterval' => [self::MIN_FLUSH_INTERVAL, self::MAX_FLUSH_INTERVAL],
            'idletimeout' => [self::MIN_IDLE_TIMEOUT, self::MAX_IDLE_TIMEOUT],
            'ratelimit' => [self::MIN_RATE_LIMIT, self::MAX_RATE_LIMIT],
            'digesttimelimit' => [self::MIN_DIGEST_TIMELIMIT, self::MAX_DIGEST_TIMELIMIT],
            'interventionmaxrecipients' => [self::MIN_INTERVENTION_MAX_RECIPIENTS, self::MAX_INTERVENTION_MAX_RECIPIENTS],
            'interventioncooldown' => [self::MIN_INTERVENTION_COOLDOWN_SECONDS, self::MAX_INTERVENTION_COOLDOWN_SECONDS],
            'interventionmaxperday' => [self::MIN_INTERVENTION_MAX_PER_DAY, self::MAX_INTERVENTION_MAX_PER_DAY],
            'institutionalbatch' => [self::MIN_INSTITUTIONAL_BATCH, self::MAX_INSTITUTIONAL_BATCH],
            'institutionaltimelimit' => [self::MIN_INSTITUTIONAL_TIMELIMIT, self::MAX_INSTITUTIONAL_TIMELIMIT],
            'retentiondays' => [self::MIN_RETENTION_DAYS, self::MAX_RETENTION_DAYS],
            'aggretentiondays' => [self::MIN_AGGREGATE_RETENTION_DAYS, self::MAX_AGGREGATE_RETENTION_DAYS],
            'purgetimelimit' => [self::MIN_PURGE_TIMELIMIT, self::MAX_PURGE_TIMELIMIT],
            'aggregatebatch' => [self::MIN_AGGREGATE_BATCH, self::MAX_AGGREGATE_BATCH],
            'aggregatetimelimit' => [self::MIN_AGGREGATE_TIMELIMIT, self::MAX_AGGREGATE_TIMELIMIT],
            'computeslots' => [self::MIN_COMPUTE_SLOTS, self::MAX_COMPUTE_SLOTS],
            'snapshotkeepdays' => [self::MIN_SNAPSHOT_KEEPDAYS, self::MAX_SNAPSHOT_KEEPDAYS],
            'cohorthighpct' => [self::MIN_COHORT_PCT, self::MAX_COHORT_PCT],
            'cohortriskpct' => [self::MIN_COHORT_PCT, self::MAX_COHORT_PCT],
            'mincohortsize' => [self::MIN_COHORT_SIZE, self::MAX_COHORT_SIZE],
        ];
    }

    /**
     * Admin settings validator: a whole number within {@see self::int_setting_bounds()}.
     *
     * @param string $name Setting name, a key of {@see self::int_setting_bounds()}.
     * @param string $data The raw value the admin is trying to save.
     * @return string Empty string if valid, otherwise a localized error message.
     */
    public static function validate_int_setting(string $name, string $data): string {
        [$min, $max] = self::int_setting_bounds()[$name];
        $value = trim($data);
        if (!preg_match('/^-?\d+$/', $value) || (int) $value < $min || (int) $value > $max) {
            return get_string('error:outofrange', self::COMPONENT, (object) ['min' => $min, 'max' => $max]);
        }
        return '';
    }

    /**
     * Admin settings validator for a duration setting, in seconds, within {@see self::int_setting_bounds()}.
     *
     * @param string $name Setting name, a key of {@see self::int_setting_bounds()}.
     * @param int $seconds The duration the admin is trying to save.
     * @return string Empty string if valid, otherwise a localized error message.
     */
    public static function validate_duration_setting(string $name, int $seconds): string {
        [$min, $max] = self::int_setting_bounds()[$name];
        if ($seconds < $min || $seconds > $max) {
            return get_string('error:durationoutofrange', self::COMPONENT, (object) [
                'min' => duration::format($min),
                'max' => duration::format($max),
            ]);
        }
        return '';
    }

    /**
     * Read a stored integer setting, falling back to a default and clamping to bounds.
     *
     * @param string $name Setting name within this plugin's configuration.
     * @param int $default Value used when the setting is unset or blank.
     * @param int $min Lower bound, inclusive.
     * @param int $max Upper bound, inclusive.
     * @return int Clamped value.
     */
    private static function clamped_int(string $name, int $default, int $min, int $max): int {
        $stored = get_config(self::COMPONENT, $name);
        $value = ($stored === false || $stored === '') ? $default : (int) $stored;
        return max($min, min($max, $value));
    }
}
