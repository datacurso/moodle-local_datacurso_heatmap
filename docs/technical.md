# DataCurso Heatmap: technical reference

This document is for developers and system administrators. It describes version 1.0.2 (`2026102300`). The resource measurements were taken on 1.0.0 and have not been repeated on 1.0.2; see [Resource consumption](#resource-consumption). Behaviour for teachers and administrators is described in [how-it-works.md](how-it-works.md).

[Leer en español](technical.es.md)

## Contents

- [Data sources](#data-sources)
- [Data flow](#data-flow)
- [Database tables](#database-tables)
- [Scheduled and ad hoc tasks](#scheduled-and-ad-hoc-tasks)
- [Caches, events, messages, capabilities and hooks](#caches-events-messages-capabilities-and-hooks)
- [Settings that affect load](#settings-that-affect-load)
- [Resource consumption](#resource-consumption)
- [External calls](#external-calls)
- [Privacy API](#privacy-api)
- [Uninstall](#uninstall)
- [Compatibility tested](#compatibility-tested)

## Data sources

### (a) The browser tracker

**Where it is injected.** `hook_callbacks::before_standard_head_html_generation()` handles `\core\hook\output\before_standard_head_html_generation` (registered in `db/hooks.php`) and calls `local_datacurso_heatmap_inject_tracker()` in `lib.php`. The tracker is added only when all of these hold:

- the user is logged in, not a guest, and the course is not the site course,
- the session is not a "Log in as" session (someone acting as the student is never recorded as them),
- tracking is enabled and at least one event type is enabled,
- the course is available (`availability::is_enabled()`),
- the page type starts with `mod-` and the page has a course module,
- the user is not role-switched, has an active enrolment, holds `track` and does not hold `viewreport`,
- the course module is visible to the user and not being deleted,
- the consent gate allows the user (`consent::is_consented()`).

The server passes `courseid`, `cmid`, `chapterid` (on a book page, the chapter on screen: the one in the page address, or the first visible chapter the book opens on; 0 elsewhere), `userid` (only to key the browser-side copy described below), `sesskey`, `interval` (flush interval in ms), `idle` (idle timeout in ms) and `types` (`lib.php`).

**What it records** (`amd/src/tracker.js`): one summary per page visit, never a row per gesture. Clicks are not recorded.

| Field | Meaning |
|---|---|
| `visitid` | Random UUID created when the page loads |
| `seq` | Segment number within the visit, from 1 |
| `cmid` | The activity of the page, or null |
| `chapterid` | Only on a book chapter page: the chapter on screen |
| `seconds` | Whole active seconds measured in this segment. Time accrues only while the page is visible and focused, until `idle` ms after the last interaction (scroll, pointer press, key, or mouse movement, counted at most once per second), and a segment holds at most 3600 |
| `scroll` | Deepest point reached so far, as the percentage of the page that has been on screen (0 to 100), or null when it did not grow since the previous segment. A page that fits the viewport counts as 100 |
| `frustration` | Only when the `frustration` type is enabled: at most 20 readings per segment, each a `rageclick` (3 or more clicks within 1000 ms on the same non-interactive element inside `#region-main`, value = burst size up to 50) or a `deadclick` (value 1), with an `element_kind` from a closed list |

Without the `frustration` type the tracker has no click listener at all. Frustration only runs when the `element_kind` column exists (`classes/local/config.php`, `frustration_schema_ready()`).

**When it sends.** While the page stays open, a backup send runs every flush interval, only when something new was measured; it calls the web service through `core/ajax` (`amd/src/local/tracker/repository.js`). On `visibilitychange` to hidden and on `pagehide` it posts the same call to `lib/ajax/service.php` with `fetch` and `keepalive`, because `core/ajax` requests do not outlive the page; when the browser refuses the keepalive request, `navigator.sendBeacon` carries the same body. Measurements since the last send are sealed into a segment; a segment that was transmitted is never changed again and is resent unchanged until the server acknowledges it, so retries are stored once. At most 20 segments wait for acknowledgement; while the network keeps failing, new time goes into the newest untransmitted segment. Leaving the page sends every waiting segment in one request. An `invalidparameter` answer drops the segments. A login, session key, permission, availability or consent answer (`servicerequireslogin`, `requireloginerror`, `invalidsesskey`, `nopermissions`, `errornotavailable`, `errornoconsent`, `servicenotavailable`) drops them and stops the tracker for that page. Any other answer (network error, `errorbusy`, `errorratelimit`, a database error) keeps them for the next send.

**Unsent summaries in the browser.** Waiting segments are also kept in `localStorage`, under `local_datacurso_heatmap/pending/<userid>/<courseid>/<visitid>`, and removed once acknowledged. When the page is left while the browser reports being offline, no beacon is attempted and the segments stay stored. The next visit by the same user to the same course sends them right away, with their original visit id and segment number, so a beacon that did arrive is not counted twice. Entries older than 7 days, malformed entries and entries of other users or courses are never sent; storage that is blocked, full or in private mode only loses this safety net. The stored data is the summary itself: visit id, segment, activity, seconds, scroll and, if enabled, frustration readings. Time sent after a new login is still trimmed to the real time elapsed since the user's last time report, so time from a visit in an earlier session can be partly or fully dropped; its scroll is kept.

**Payload.** One call of the web service function `local_datacurso_heatmap_save_visits`, as `core/ajax` sends it: a POST of JSON to `lib/ajax/service.php?sesskey=<sesskey>&info=local_datacurso_heatmap_save_visits&nosessionupdate=true`.

```
[{"index":0,"methodname":"local_datacurso_heatmap_save_visits",
  "args":{"courseid":<int>,"visits":"[{\"visitid\":\"<uuid v4>\",\"seq\":1,\"cmid\":123,\"seconds\":42,\"scroll\":87}, ...]"}}]
```

The summaries travel as one JSON text (`visits`), so the ingestor checks the exact types the browser sent. The exit send uses the same body; with `fetch` it is sent as `application/json`, and with `sendBeacon` as plain text, which every browser accepts for a beacon (`service.php` reads the raw body either way). `nosessionupdate` keeps a background send from extending the session, and from `core/ajax` sending the page to the login screen when the session has ended. No user id is sent.

**Server checks** (`classes/external/save_visits.php`, `classes/local/visit_payload.php`, `classes/local/ingestor.php` and the classes it calls in `classes/local/ingest/`). The function is declared in `db/services.php` as an AJAX `write` function with `loginrequired` and `readonlysession`:

1. `lib/ajax/service.php` checks that the user is logged in and the session key (`external_api::call_external_function()`), and validates the parameters (`courseid` integer, `visits` text).
2. `validate_context()` on the course context runs the course login, then `ingestor::require_tracking_access()`: not the site course, logged in, not a guest, not "Log in as", not role-switched, not suspended or deleted, active enrolment, holds `track`, does not hold `viewreport`.
3. `visits` may be at most 32768 bytes and must be a JSON array (`visit_payload::decode()`), else `invalidparameter`.
4. The session lock is released (`\core\session\manager::write_close()`). With `$CFG->enable_read_only_sessions` on, `readonlysession` means the request never takes the lock.
5. At most 20 summaries (`ingestor::MAX_VISITS`). Each summary is checked (UUID visit id, positive integer segment, seconds 0 to 3600, numeric scroll or null, chapter a non-negative integer, at most 20 frustration readings, each a `rageclick` or `deadclick` with a text `element_kind`) and expanded into readings (time, scroll and frustration) of that visit and segment (`ingest\visit_summary`). If tracking is disabled the request is ignored and 0 is returned. Then course availability, then consent.
6. Each reading is validated (`ingest\reading_validator`): known type, numeric finite value, a `cmid` that is null or a visible, not-being-deleted module of the course (frustration always needs one), `element_kind` from the closed list on frustration readings (checked, not stored). Value ranges: scroll 0 to 100, time 0.01 to 3600, rageclick 3 to 50, deadclick 1. One invalid summary rejects the whole request; segments of one visit must name the same activity. A book chapter that is not a chapter of the visit's own book is stored as 0 (`ingest\chapter_resolver`).
7. Readings of a type the administrator disabled are dropped after they are validated, and the rest are added up per visit and segment; a slot repeated within the request counts once (`ingest\segment_folder`).
8. A per-user lock with a 2 second wait. The visit row is looked up by `(userid, visitid)`; segments at or below its `lastseq` are skipped, so a resent segment changes nothing (`ingest\visit_store`). Reported time is trimmed to the real time elapsed since the user's last time report (`ingest\time_budget`), and the rate limit counts the user's visit rows updated in the last 60 seconds in every course (`ingest\rate_limit`).
9. In one transaction, a new visit is inserted and an existing one is updated in place (time added, deepest scroll kept, frustration counts added, `lastseq` and `timemodified` moved). The server sets `courseid`, `userid`, `timecreated` and `timemodified`.

Response: `{"accepted":N}`, where N counts the visit rows created or updated. Errors come back as `service.php` exceptions with their error code: `invalidparameter` for a malformed list, `servicerequireslogin`, `invalidsesskey`, `requireloginerror` or `nopermissions` for access, `errornotavailable` and `errornoconsent`, `errorbusy` for a busy lock and `errorratelimit` for the rate limit.

### (b) Moodle's standard log

`aggregator::stage_log()` (`classes/local/aggregator.php`) reads `{logstore_standard_log}` only when `logstore_standard` is an enabled reader (`logstore::is_enabled()`).

- **Watermark:** ids above `wm_logid` with `timecreated <= now - 300`, ordered by id, at most `aggregatebatch` rows per batch. The watermark advances to the highest id of the batch whether or not any row matched the filters below.
- **Rows counted as views:** `contextlevel = CONTEXT_MODULE`, `crud = 'r'`, `target = 'course_module'`, `action = 'viewed'`, `anonymous = 0`, `userid > 0`, `realuserid IS NULL` (no "log in as"), `courseid > 1`, plus the availability and consent filters. Grouped per course, cmid (`contextinstanceid`), user and UTC day, counted into `daily.views`.
- The hourly stage reads the same view filter per closed hour (`aggregator::merge_hour()`), and the follow-up stage checks it for returns (`aggregator::mark_returns()`).

The report never reads the standard log directly. It reads the plugin's aggregates (test `aggregator_test::test_report_never_queries_logstore`).

### (c) Gradebook

Used for the high grades and at risk grade levels:

- `cohorts::compute()` reads the course grade item (`grade_items.itemtype = 'course'`) and `grade_grades.finalgrade`. The percentage is `(finalgrade - grademin) / (grademax - grademin) * 100`. Students with no final grade are in neither level.
- `course_revision::sync_grade_fingerprints()` stores a fingerprint of that grade item (its `timemodified` and `needsupdate`, plus `MAX(timemodified)` and `COUNT(id)` of its grades) for courses about to be prebuilt. A change marks the course's snapshots stale.

### (d) Policies tool (`tool_policy`)

Read only when the consent switch is on (`classes/local/consent.php`). The plugin reads `tool_policy.currentversionid`, `tool_policy_acceptances.status` for that version (`consent::status()`, `consent::sql_filter()`) and `tool_policy_versions.optional` for the status panel (`consent::policy_state()`). It observes `\tool_policy\event\acceptance_created` and `acceptance_updated` (`db/events.php`); a status 0 on the current version queues `consent_withdrawn_adhoc`, and a status 1 that changes who is counted (a re-acceptance after a withdrawal, or a first acceptance in required mode; a first acceptance in objection mode changes nothing) queues `consent_accepted_adhoc`, which invalidates the snapshots of the user's enrolled courses inside the consent scope (`observer::consent_acceptance_changed()`), because a snapshot never notices a change of consent by itself. The rebuild never runs in the user's request.

### (e) Quiz, lesson and H5P durations

A book keeps time and scroll per chapter. The ingestor keeps a visit's `chapterid` only when it is a chapter of that visit's own book (anything else is stored as 0, the book as a whole), and the merge writes a chapter visit to the daily row of that chapter instead of the book's `chapterid` 0 row. Adding up an activity's daily rows therefore still gives its totals, and every report that groups by activity and user reads the same figures as before. The report matrix adds, for a book, its figures per chapter (`report.php`, `compute_chapters_multi()`), which the detail panel lists.

The active time of quizzes, lessons and H5P activities comes from Moodle's own durations, not from the browser tracker (`aggregator.php`, `DURATION_MODULES` and `stage_durations()`). Each merge run adds, on the UTC day they ended, finished quiz attempts (`{quiz_attempts}`, state `finished`, `preview = 0`, `timefinish - timestart`), completed lesson timers (`{lesson_timer}`, `completed = 1`, `lessontime - starttime`) and H5P attempts (`{h5pactivity_attempts}`, `duration > 0`). One duration counts for at most one day. The browser estimate of those activities is left out, and the first run starts at the browser-log watermark, so no time is counted twice. Consent and availability apply as in the other stages.

### (f) Submissions

The "submitted without material" finding reads first submissions from `{assign_submission}` (status `submitted`, no team assignments) and `{quiz_attempts}` (state `finished`, `preview = 0`) (`findings::first_submissions()`).

## Data flow

```mermaid
flowchart TD
    B["Browser tracker<br/>amd/src/tracker.js"] -->|"core/ajax every flush interval,<br/>keepalive or beacon on leave"| S["save_visits web service<br/>ingestor"]
    S --> L[("local_datacurso_heatmap_logs<br/>one row per visit")]
    LS[("logstore_standard_log<br/>course_module viewed")] --> A
    L --> A["aggregate_task every 15 min<br/>aggregator::run<br/>watermarks, 300 s margin"]
    A --> D[("daily<br/>per user, cm, UTC day")]
    A --> H[("hourly<br/>per course, group, hour")]
    A --> R[("crev<br/>datarev, dirty")]
    A --> P["snapshot prebuild stage"]
    D --> P
    H --> P
    P --> SN[("snap<br/>prebuilt view payloads")]
    V["view.php, export.php, digest"] --> SN
    V -->|"missing view"| G["compute_guard<br/>inline build or adhoc"]
    G --> SN
    N["institutional_build_task 03:15"] --> SN
    N --> C[("catsnap<br/>per category")]
    I["institutional.php"] --> C
    PU["purge_logs 03:xx"] -->|"retention"| L
    PU --> D
    PU --> H
```

1. **Ingest.** The tracker posts batches of visit segments. Each visit is one row in `local_datacurso_heatmap_logs`, inserted with its first segment and updated in place as later segments arrive.
2. **Aggregate.** `aggregate_task` runs every 15 minutes (`db/tasks.php`) and calls `aggregator::run()` with a deadline of `aggregatetimelimit` seconds (`aggregate_task::execute()`). Under a non-blocking lock it:
   - merges raw rows above `wm_rawid` and standard log rows above `wm_logid`, both only up to `now - 300` seconds (`aggregator::SAFETY_MARGIN_SECONDS`), in batches of `aggregatebatch` rows, until nothing is left or the deadline minus a reserve is reached. The reserve is min(30 s, 25% of the budget) and is kept for the snapshot stage,
   - merges closed hours into `hourly`, at most 168 hours per run (`aggregator::HOURLY_MAX_PER_RUN`, `aggregator::stage_hourly()`),
   - marks follow-up returns and closes follow-ups older than 7 days of ingested data (`aggregator::close_interventions()`),
   - bumps `crev.datarev` for every course whose data changed, inside the same transaction as the merge (`course_revision::bump()`),
   - runs the snapshot prebuild stage with the time left (`snapshot_builder::run_stage()`).
   Every merge and its watermark move commit in one transaction, so a rerun never counts twice (test `aggregator_test::test_rerun_same_batch_no_double_count`).
3. **Snapshots.** `snapshot_builder::run_stage()` takes courses whose report was viewed within `snapshotkeepdays` and that are dirty or not built today, most dirty and most recently viewed first, syncs their grade fingerprints and builds the standard bundle for each until the deadline or until no compute slot is free. The bundle is 10 rows for group 0: `matrix` for `start180`, `last30`, `last7`, `prev30`; `findings` for `start180`, `last30`, `last7`; `calgrid`, `caltrend` and `cohortmeta` (`snapshot_builder::build_course()`).
4. **Serving.** `snapshot::fetch()` serves a row when its `datarev`, `cacherev`, `settingshash` and window match. A row that no longer matches is served with its age and a rebuild is queued, except when it was built under another minimum group size or other consent settings (`snapshot::same_privacy_floor()`): such a row is never served and is treated as missing. A missing row is computed inline through `compute_guard` when the window is 31 days or less and a slot is free, otherwise an ad hoc build is queued and the tab shows "Calculating…". The ad hoc build rebuilds the whole group 0 bundle only when the bundle contains the missing key; any other key (another group, a custom range, `last90`, `prev90`) is built on its own (`snapshot_builder::bundle_builds()`). A two-period read (`report::compare()`, `findings::trend()`) with neither period prepared queues both and answers pending when a period has more than `pairinlinemaxrows` daily rows, instead of computing two matrices in the request (`report::defer_cold_pair()`). `compute_guard` holds one of `computeslots` global locks plus a per-key lock, both with timeout 0 (`compute_guard::run()`). The poll web service `local_datacurso_heatmap_get_snapshot_status` builds at most one missing key per poll (`snapshot::status()`). Exports and the weekly summary never compute: they read in serve-only mode (`snapshot::set_serveonly()`, `classes/local/export/request.php`, `digest::fetch_snapshot()`). The report's "Data from ... ago" label uses `state::data_current_as_of()`: the older of the oldest served snapshot's `builtat` and the aggregation's `lastrun`, or no label ("unknown") when no run is recorded (`state::data_current_as_of()`, `report_page::snapshot_freshness()`). The institutional page applies the same rule to its `catsnap` build time (`institutional_page::freshness_text()`). Groups: adding or removing a group member marks that group's prepared views for rebuild (they are served stale, with their age, until rebuilt), and deleting a group deletes its prepared views (`observer::group_membership_changed()`, `observer::group_deleted()`).
5. **Institutional.** `institutional_build_task` runs at 03:15 (`db/tasks.php`). It builds per-course `inst:last30` and `inst:prev30` rows in `snap`, `institutionalbatch` courses at a time, under `institutionaltimelimit` and the shared compute slots, and continues with a deduplicated ad hoc task. When a scope is complete it folds each category into `catsnap` (`classes/local/institutional/builder.php`). The page reads `catsnap` only (`classes/output/institutional_page.php`).
6. **Retention.** `purge_logs` deletes visit rows last updated more than `retentiondays` ago, but only rows already merged (at or before the `wm_rawts`/`wm_rawid` watermark and before `wm_hour`). It deletes `daily` and `hourly` rows and follow-up messages (with their recipients) older than `aggretentiondays`, snapshots, course revisions and category rollups of deleted courses and categories, and the course revision of a course not viewed for twice the snapshot lifetime once it has no snapshot left, in batches of 1000 ids (`classes/task/purge_logs.php`).

## Database tables

All tables are created from `db/install.xml`. Only `logs`, `daily`, `intrecip` and the `senderid` column of `interventions` hold user ids.

| Table | One row is | Key columns | Retention | Written by | Read by |
|---|---|---|---|---|---|
| `local_datacurso_heatmap_logs` | One page visit, updated in place | `courseid`, `userid`, `cmid`, `chapterid` (book chapter, 0 = none), `visitid` (unique per user), `lastseq`, `seconds`, `maxscroll`, `rageclicks`, `deadclicks`, merged counters, `timecreated`, `timemodified` (server times) | `retentiondays` (default 14) after the last update, only once merged | `ingestor` | `aggregator`, privacy provider, `purge_logs` |
| `local_datacurso_heatmap_daily` | One user, one course module (0 = course page), one UTC day | `courseid`, `cmid`, `chapterid` (book chapter, 0 = the activity as a whole), `userid`, `day`, `seconds`, `maxscroll`, `views`, `rageclicks`, `deadclicks`, `clicks` (no longer filled, always 0); unique (`courseid`, `day`, `cmid`, `chapterid`, `userid`) | `aggretentiondays` (default 365) | `aggregator` | report, findings, calendar trend, institutional build, follow-ups, privacy provider |
| `local_datacurso_heatmap_hourly` | One course or group, one closed UTC hour, with activity | `courseid`, `groupid` (0 = whole course), `hourstart`, `activeusers` | `aggretentiondays` | `aggregator` | 7x24 calendar |
| `local_datacurso_heatmap_state` | One named value | `name` (unique), `value`. Names include `wm_rawid`, `wm_logid`, `wm_hour`, `wm_rawts`, `wm_logts`, `wm_durts` (watermark of the quiz, lesson and H5P durations), `aggrevision`, `lastrun`, `lastrunduration`, `lastpurge`, `lastpurgerows`, `backfilldone` | Kept | aggregator, purge, digest, institutional | Same, health panel |
| `local_datacurso_heatmap_snap` | One prebuilt view payload | `courseid`, `groupid`, `viewkey`, `variant` (timezone, or timezone and language for findings), window, `datarev`, `cacherev`, `settingshash`, `payload` (JSON, refused above 1 MB), `builtat` | Custom-range rows: 1 day. Other teacher rows: deleted when the course was not viewed for 2 x `snapshotkeepdays`. `inst:*` rows: by the institutional build | `snapshot`, `snapshot_builder`, institutional builder | Report, exports, digest, institutional build |
| `local_datacurso_heatmap_crev` | One course | `courseid` (unique), `datarev`, `dirty`, `gradefp`, `lastviewed` (written at most once per hour), `lastbuilt` | Deleted with the course, or when the course was not viewed for 2 x `snapshotkeepdays` and has no snapshot | aggregator, snapshot layer, `refresh` | Snapshot layer, prebuild stage, digest |
| `local_datacurso_heatmap_catsnap` | One category, one window id, one timezone | `categoryid`, `viewkey`, `variant`, window, `settingshash`, `payload`, `lastviewed` | Rows of deleted or long-unviewed categories are purged by the nightly build | `rollup` | Institutional page and export |
| `local_datacurso_heatmap_interventions` | One follow-up message sent | `courseid`, `cmid`, `criterion`, `criteriondata` (JSON window and group, no student ids), `senderid`, `recipientcount`, `returnedcount`, `timecreated`, `closedat` | `aggretentiondays`. `senderid` set to 0 on the sender's privacy deletion and on a privacy erasure of the whole course; a consent withdrawal keeps it | `intervention::send()`, aggregator | Report detail panel, privacy provider |
| `local_datacurso_heatmap_intrecip` | One recipient of one follow-up | `interventionid`, `userid`, `returnedat` | Deleted when the follow-up closes after 7 days | `intervention::send()`, aggregator | Aggregator, privacy provider |

Source: `db/install.xml`. Retention: `classes/task/purge_logs.php`, `snapshot_builder::cleanup()`, `aggregator::close_expired_interventions()`. Course deletion removes the course's rows from `interventions`, `intrecip`, `snap` and `crev` (`observer::course_deleted()`), and queues `course_data_purge_adhoc`, which deletes its `logs`, `daily` and `hourly` rows in batches of 5000 ids, queuing itself again after 60 seconds of work.

## Scheduled and ad hoc tasks

Scheduled (`db/tasks.php`; times use the server timezone):

| Task | Schedule | What it does | Bounds |
|---|---|---|---|
| `aggregate_task` | Every 15 minutes | Merge, hourly, follow-ups, snapshot prebuild | `aggregatetimelimit` (default 120 s, 10 to 300), checked between batches; `aggregatebatch` rows per batch (default 50000, 1000 to 200000); 168 hours per run |
| `purge_logs` | Daily, 03:xx (random minute) | Retention | Batches of 1000 ids |
| `institutional_build_task` | Daily, 03:15 | Nightly institutional build | `institutionaltimelimit` (default 60 s), `institutionalbatch` courses per page (default 50), compute slots |
| `weekly_digest_task` | Mondays, 06:xx (random minute) | Queues one send per teacher | `digesttimelimit` (default 60 s), 200 courses per page |

Ad hoc (queued, deduplicated with `queue_adhoc_task(..., true)`):

| Task | Queued by | What it does | Bounds |
|---|---|---|---|
| `aggregate_now_adhoc` | Refresh button, once per 5 minutes per course | Same as `aggregate_task` | 60 s deadline |
| `snapshot_build_adhoc` | A stale or missing view | Rebuilds the bundle or one key | One compute slot; requeued up to 5 times, 30 s x attempt later, when no slot is free |
| `institutional_build_adhoc` | First view of a category, or a build that ran out of time | Continues the institutional build | `institutionaltimelimit`; waits 60 s when slots are busy |
| `digest_collect_adhoc` | A collection that ran out of time | Continues the weekly collection | `digesttimelimit`; dropped if the week changed |
| `digest_send_adhoc` | Weekly collection | Sends one teacher's summary | At most one per ISO week per teacher |
| `consent_accepted_adhoc` | Policy acceptance that changes who is counted (re-acceptance, or first acceptance in required mode) | Invalidates the snapshots of the user's enrolled courses inside the consent scope | One user, deduplicated |
| `consent_withdrawn_adhoc` | Policy decline or revoke | With "delete": deletes the user's `logs`, `daily` and `intrecip` rows in every course where they were tracked (follow-ups they sent keep `senderid`); with "keep": only invalidates those courses' snapshots | One user |
| `consent_legacy_purge_adhoc` | Administrator's "delete" decision | Deletes data of non-consenting users, course by course | 60 s per run, continues itself |
| `course_data_purge_adhoc` | Course deletion (`observer::course_deleted()`) | Deletes the deleted course's `logs`, `daily` and `hourly` rows, one table after another | Batches of 5000 ids; after 60 s of work it queues itself again and continues on the next cron run |

## Caches, events, messages, capabilities and hooks

**Caches** (`db/caches.php`):

| Name | Mode | TTL | Use |
|---|---|---|---|
| `reportdata` | Application | 900 s | Not used since the report data function was removed; dropped with the next version |
| `refreshthrottle` | Application | 300 s | Refresh button throttle per course (`refresh::request()`) |

**Events triggered:**

| Event | CRUD | Level | Data |
|---|---|---|---|
| `\local_datacurso_heatmap\event\report_exported` | r | Teaching | Course, tab, format |
| `\local_datacurso_heatmap\event\institutional_exported` | r | Other | Category, format |
| `\local_datacurso_heatmap\event\intervention_sent` | c | Teaching | Intervention id, cmid, criterion, recipient count (no recipient ids) |

**Events observed** (`db/events.php`, `classes/observer.php`):

- `\core\event\course_deleted`: deletes the course's follow-ups, snapshots and revision, and queues `course_data_purge_adhoc`.
- `\core\event\group_member_added` and `\core\event\group_member_removed`: mark that group's prepared views for rebuild.
- `\core\event\group_deleted`: deletes that group's prepared views.
- `\tool_policy\event\acceptance_created` and `\tool_policy\event\acceptance_updated`: a status 0 on the current version of the chosen policy queues `consent_withdrawn_adhoc`; a status 1 that changes who is counted queues `consent_accepted_adhoc`.

**Message providers** (`db/messages.php`): `intervention` and `weeklydigest` (limited to `viewreport` holders). Both default to popup and email, permitted and enabled.

**Capabilities** (`db/access.php`):

| Capability | Context | Risk | Archetypes |
|---|---|---|---|
| `local/datacurso_heatmap:track` | Course | Personal | student |
| `local/datacurso_heatmap:viewreport` | Course | Personal | teacher, editingteacher, manager |
| `local/datacurso_heatmap:intervene` | Course | Personal, spam | editingteacher, manager |
| `local/datacurso_heatmap:viewinstitutional` | Category | None | manager |

**Hooks** (`db/hooks.php`): one callback on `\core\hook\output\before_standard_head_html_generation`. The legacy `before_standard_html_head` callback is not used. Navigation is added through `local_datacurso_heatmap_extend_navigation_course()` and `local_datacurso_heatmap_extend_navigation_category_settings()` in `lib.php`.

**Web service functions** (`db/services.php`, `classes/external/`): seven read-only functions for an AI assistant (Jedomi), all `type` read and `ajax` true. Each one validates its parameters and context and calls `\local_datacurso_heatmap\local\ai\report_tools`, which checks `viewreport` (or `viewinstitutional` in the category), the availability of the heatmap, the AI settings (`ai_access`) and the user's groups, and reads the same views as the screens (`snapshot::fetch()`), with the minimum group size and the consent filter. Answers carry only declared fields, no student identity, and lists of at most 50 rows by default (200 maximum).

| Function | Parameters |
|---|---|
| `local_datacurso_heatmap_get_report_overview` | `courseid`, `from`, `to`, `groupid` |
| `local_datacurso_heatmap_get_course_map` | `courseid`, `from`, `to`, `groupid`, `cohort`, `metric`, `limit` |
| `local_datacurso_heatmap_get_findings` | `courseid`, `from`, `to`, `groupid`, `cohort`, `limit` |
| `local_datacurso_heatmap_compare_periods` | `courseid`, `from`, `to`, `comparefrom`, `compareto`, `groupid`, `cohort`, `limit` |
| `local_datacurso_heatmap_get_activity_calendar` | `courseid`, `from`, `to` (31 days at most), `groupid` |
| `local_datacurso_heatmap_get_activity_detail` | `courseid`, `cmid`, `from`, `to`, `groupid` |
| `local_datacurso_heatmap_get_institutional_summary` | `categoryid` (0 = site), `status` |

Dates are `YYYY-MM-DD`; an empty date or group means the report default. Every course answer starts with a `meta` block: course, period, group, grade level, population (0 when under the minimum), `suppressed`, `minsize`, `pending` (data being prepared, never an error), `truncated`, data age, consent note, message and notice codes.

The findings for a grade level (`cohort` high or risk) count the grade level's students inside the group (`report::matrix()`), so a grade level under the minimum group size returns no finding. As in the Findings tab, the findings computed over every student of the group stay: each finding has a `scope` (`allstudents` or `gradelevel`) and the answer adds the `allstudentsfindings` notice (`findings_tool::rows()`).

**Tools for Jedomi** (`classes/local/ai/tool_catalog.php`, `db/hooks.php`): the same seven functions as AI tools named `heatmap_get_report_overview`, `heatmap_get_course_map`, `heatmap_get_findings`, `heatmap_compare_periods`, `heatmap_get_activity_calendar`, `heatmap_get_activity_detail` and `heatmap_get_institutional_summary`. Each tool takes its description and capability from `db/services.php` and its JSON Schema from the function's parameters, and running it runs the function as the current user. A tool is offered to users with `viewreport` and the course AI setting (in a course where the heatmap is available, or, outside a course, in at least one course), or with `viewinstitutional` and the institutional AI setting. They are registered through Jedomi's `\local_jedomi\hook\tool_registry` hook; until Jedomi provides that hook, Moodle keeps the callback without calling it and nothing changes.

**Course story tool** (`classes/local/ai/tool_catalog.php` `LOCAL_TOOLS`, `classes/external/get_course_story.php`, `classes/local/ai/story_tool.php`): an eighth, local tool, `heatmap_get_course_story` (read only, course scope, `viewreport`). Its class follows the external function contract (parameters `courseid`, `from`, `to`, `groupid`, `format` pdf or xlsx; validated and cleaned the same way), but it is not declared in `db/services.php`: the catalogue runs it in process, so it is not a web service and the plugin version does not change. It answers with `meta`, a `summary` (aggregates and activity names only), `downloadurl` and `filename`; with `meta.pending` true or under the minimum group size there is no link.

**Course story download** (`story.php`, `classes/local/story/`): `builder` reads the map's views (`report::matrix()` of the period and of the previous period of the same length, `findings::compute()`, `calendar::daily_trend()`) plus `active_students` (distinct trackable students with a daily row in the period); `narrative` and `activity_sentences` turn them into fixed language strings; `pdf_writer` (A4 portrait, `theme_palette` accents, module `monologo.svg` icons through TCPDF `ImageSVG()` with an initial as fallback) or `document_factory` + `export\xlsx_writer` write the file. `story.php` takes either a POST with the session key (the map card's buttons, map filters) or a plain GET link, `story.php?courseid=&from=YYYY-MM-DD&to=YYYY-MM-DD&groupid=&format=pdf|xlsx` (`link::create()`), with no token or key. `request::from_link()` treats every value as untrusted: it checks `viewreport` first, then the format whitelist, strict dates (start not after end, at most `report::MAX_STANDARD_RANGE_DAYS`; both left out means the map's default period) and the group (`report::group_filter()`, separate groups included); a value the report would never produce returns to the report with a notice. Every download checks `viewreport`, the availability and the group again, reads prepared data only and logs `report_exported` with the tab `story`. No file is stored on the site.

## Settings that affect load

Defaults come from `classes/local/config.php` and are the values `settings.php` stores on install.

| Setting | Default | Range | Effect |
|---|---|---|---|
| `flushinterval` | 60 s | 5 to 300 | How often each open activity page sends a request |
| `idletimeout` | 30 s | 5 to 600 | How long time keeps accruing after the last interaction |
| `ratelimit` | 600 | 60 to 10000 | Visit rows a user may create or update per minute |
| `tracktypes` | scroll, time (frustration off) | | Fewer types, smaller visit summaries |
| `retentiondays` | 14 | 1 to 3650 | Size of the raw table |
| `aggretentiondays` | 365 | 1 to 3650, not below `retentiondays` | Size of `daily`, `hourly` and the follow-up messages. Below 362 days, a purge that deletes daily rows marks every course's snapshots stale (`purge_logs::execute()`) |
| `aggregatebatch` | 50000 | 1000 to 200000 | Rows read per merge batch |
| `aggregatetimelimit` | 120 s | 10 to 300 | Budget of one aggregation run |
| `snapshotsenabled` | On | | Off: every page view computes from the aggregates |
| `computeslots` | 2 | 1 to 8 | Site-wide concurrent heavy computations (web, prebuild, ad hoc, institutional) |
| `pairinlinemaxrows` | 100000 | 0 to 10000000, only through `$CFG->forced_plugin_settings` | Daily rows per period above which a first comparison with no prepared period is built in the background |
| `snapshotkeepdays` | 14 | 1 to 365 | Which courses get prebuilt and summarized, and when old snapshot rows go |
| `institutionalbatch` | 50 | 1 to 1000 | Courses per institutional build page |
| `institutionaltimelimit` | 60 s | 10 to 300 | Budget of one institutional build run |
| `digesttimelimit` | 60 s | 10 to 300 | Budget of one weekly collection slice |

## Resource consumption

### Environment and method

All numbers in this section were measured on 1.0.0. They have not been measured again on 1.0.2, which changed the tracker (one summary per page visit), the raw table (one row per visit, updated in place) and the merge (Moodle's own durations for quizzes, lessons and H5P). The raw row counts and sizes below therefore describe 1.0.0; a measurement of 1.0.2 is pending.

The measurements were taken on 4 October 2026 on one isolated test stack, with the 1.0.0 release ZIP (SHA-256 `e7022b34b655434b8f95867b1fb66a722c52a2eb473038b622dff924c1a13a95`, same plugin code as `main@2e5043f`):

- Moodle 5.1.7+ (Build 20260928), PHP 8.3.35, PostgreSQL 16.15, nginx and php-fpm in Docker on WSL2, host with 12 vCPU and 32 GB RAM.
- Fresh database for each phase, plugin installed with its defaults.
- Seeded courses with 5 pages and 30 or 300 students. For each student: 80 synthetic raw rows inserted directly into the 1.0.0 logs table (60 time, 5 scroll and 15 click rows) with timestamps spread over a 2-hour window ending 1 hour before the run, and one real `\mod_page\event\course_module_viewed` event per page, written by the standard log store and then moved into the same window.
- Aggregation measured with `aggregator::run()` (the call `aggregate_task` makes) and Moodle's `$DB` read and write counters. HTTP measured with `curl` against the stack, logged in as a seeded student or teacher. Page queries and time come from Moodle's performance footer (`perfdebug = 15`).
- Table sizes from PostgreSQL `pg_relation_size` and `pg_indexes_size`, right after the inserts and the merge, without a `VACUUM`.

MariaDB and MySQL were not measured.

The request rows below name the 1.0.0 visit endpoint (`ajax/save_batch.php`) and its server method (`ingestor::save_batch()`); both were removed, and visit summaries now reach the server only through the `local_datacurso_heatmap_save_visits` web service.

### Results

| What | Measured value |
|---|---|
| `save_batch` request, 3 events, body size | 585 bytes up, 29 bytes down |
| `save_batch` request, 100 events (the maximum), body size | 18043 bytes up, 31 bytes down |
| `save_batch` time over HTTP (curl, same host) | 0.020 to 0.031 s (3 events), 0.028 s (100 events) |
| DB rows written per batch | 1 row per new event: 3 for the 3-event batch, 0 when the same batch was resent twice, 100 for the 100-event batch |
| Server cost of `ingestor::save_batch()`, 5 events, 20 batches | 6.05 DB reads and 1 DB write per batch, median 2.44 ms |
| Tracker request bodies (Node, real timers, flush interval set to 3 s) | 221 to 588 bytes for batches of 1 to 3 events |
| Aggregation, 30 students: 2400 raw rows and 150 views | 223 ms, 738 queries (411 reads, 327 writes), 16 MB peak; produced 150 daily rows and 3 hourly rows |
| Aggregation, 300 students: 24000 raw rows and 1500 views | 1984 ms, 6138 queries (3111 reads, 3027 writes), 28 MB peak; produced 1500 daily rows and 3 hourly rows |
| Aggregation with nothing new | 17 to 18 ms, 30 queries |
| `aggregate_task` through `admin/cli/scheduled_task.php`, nothing new | 22 queries, 0.024 s, 15.3 MB peak |
| Snapshot prebuild of one course (10 rows) | 30 students: 94 ms, 68 reads, 11 writes, 4644 bytes of payload. 300 students: 192 ms, 68 reads, 11 writes, 4728 bytes |
| Teacher report page, 30 students (1st, 2nd, 3rd load) | 0.187 s 116/11, 0.118 s 58/2, 0.081 s 45/0 (DB reads/writes) |
| Teacher report page, 300 students (1st, 2nd, 3rd load) | 0.345 s 116/10, 0.245 s 58/2, 0.123 s 45/1 |
| Report page HTML size | about 346 to 352 KB |
| Map export | xlsx about 8.6 KB in 0.12 to 0.15 s; PDF about 228 KB in 0.18 to 0.21 s |
| Student activity page, tracking on vs off (warm loads) | 36 vs 35 DB reads, same writes. The time difference was within the run-to-run noise |
| `logs` table size per row (24000 rows) | 417 bytes (141 heap, 275 indexes). With 2400 rows: 502 bytes |
| `daily` table size per row (1500 rows) | 513 bytes (257 heap, 240 indexes), including the row versions left by the views update |

The hourly count is 3 in both phases because the synthetic data covered 3 clock hours of one course without groups. The first report load built the missing views inline. No tab showed "Calculating…".

### Requests per active student

Derived from the code:

- With the default flush interval of 60 s, each open activity page sends **at most one backup request per minute**, and only when something new was measured, plus one on leaving or hiding the page. A visit shorter than the interval sends a single request, on leaving.
- With no interaction, time stops accruing after the idle timeout, so a page left open stops sending.
- The tests check one request per backup tick, one keepalive request (or beacon) on hide and one request carrying every pending segment on leaving (`tests/js/tracker_test.cjs`).

This was not observed in a real browser.

### Raw rows per student-hour

Derived from the 1.0.2 code: the raw table holds one row per page visit, updated in place as its segments arrive (see [Database tables](#database-tables)), so one hour of continuous activity on one page is one row, and every new page visit adds one. Clicks add no rows. The 80 rows per student-hour used in the measurements are the 1.0.0 synthetic mix, not a measurement of real students, so the storage estimate below follows the 1.0.0 row layout and may not match 1.0.2.

### Storage estimate

This is an estimate built from the measured row sizes above. Replace the inputs with your own numbers.

```
raw logs  = students x active hours per day x rows per student-hour x retention days x 417 B
          = 30 x 1 x 80 x 14 x 417 B  = 14,011,200 B  (about 14 MB, steady state)

daily     <= students x activities touched per UTC day x days kept x 513 B
          <= 30 x 5 x 365 x 513 B      = 28,086,750 B  (about 28 MB, if every student touches
                                                         every activity every day for a year)
```

`hourly` holds at most one row per course per active hour, plus one per group with active members. Its row size was not measured with enough rows to give a figure. `snap` holds 10 rows per viewed course for the default bundle, plus rows for other groups, grade levels and custom ranges that teachers open. The measured payloads were 4644 and 4728 bytes for a 5-page course; payloads carry one entry per activity, so they grow with the number of activities.

### Earlier measurement of the institutional view (0.10.0)

On 29 September 2026, version 0.10.0 was benchmarked on a different isolated stack (Moodle 4.5, MariaDB, Docker on WSL2) with 1000 courses in 10 categories and about 350000 daily rows. The nightly institutional build of all 1000 courses took 13.8 s with an 18 MB peak, and building the page context took under 5 ms at the 95th percentile with 5 queries, for any category, filter or page. In that same run, the two page controllers failed on real HTTP requests; both were fixed in 0.10.1. These are 0.10.0 numbers and were not repeated on 1.0.0.

## External calls

The plugin's PHP code makes no outbound network calls. A search of every PHP file outside `tests/` for `curl`, `download_file_content`, `file_get_contents`, `fopen`, `fsockopen`, `stream_context`, socket and HTTP client use finds only `docs::render()`, which reads a local file from the plugin's own `docs/` folder, limited to the names `consent-notice` and `dpia-template` (`docs::ALLOWED`).

The read-only web service functions can be called by the AI assistant Jedomi (`local_jedomi`), when it is installed and the AI settings allow it. Jedomi sends their answers, with the conversation, to the Datacurso AI service through `aiprovider_datacurso` and declares that external location in its own Privacy API. Heatmap does not send anything itself.

The JavaScript calls only the plugin's own server code. The report uses its web service functions through `core/ajax`: `local_datacurso_heatmap_request_refresh`, `_get_refresh_status` and `_get_snapshot_status`, and the follow-up dialog `_get_intervention_recipients` and `_send_intervention`. The tracker sends its visit summaries to the `local_datacurso_heatmap_save_visits` web service through Moodle's `lib/ajax/service.php` (the older `ajax/save_batch.php` endpoint was removed).

Follow-up messages and the weekly summary are handed to Moodle's `message_send()`. Whether they leave the server, for example by email, depends on the site's messaging configuration, not on the plugin.

## Privacy API

`classes/privacy/provider.php` implements the metadata provider, the plugin request provider, the userlist provider and the user preference provider.

**Declared** (`provider::get_metadata()`):

- `logs`: `courseid`, `userid`, `cmid`, `chapterid`, `visitid`, `seconds`, `maxscroll`, `rageclicks`, `deadclicks`, `timecreated`, `timemodified`. The internal counters `lastseq`, `mergedseconds`, `mergedrage` and `mergeddead` are not declared: they only record how much of the visit was already merged and repeat the measured values.
- `daily`: `courseid`, `cmid`, `chapterid`, `userid`, `day`, `seconds`, `maxscroll`, `views`, `rageclicks`, `deadclicks`. The table has no `timemodified`. The deprecated `clicks` column is no longer filled (always 0) and is neither declared nor exported.
- `interventions`: `courseid`, `cmid`, `criterion`, `criteriondata` (the rule's date window and group), `senderid`, `recipientcount`, `returnedcount`, `timecreated`, `closedat`.
- `intrecip`: `interventionid`, `userid`, `returnedat`.
- The `local_datacurso_heatmap_digestweek` user preference, and a link to `core_message` for the follow-up messages and the weekly summary.

**Export** (`provider::export_user_data()`), per course context: the user's visit rows and daily rows (paged, 500 rows per page, without the internal counters), the follow-ups they sent (activity, rule, `criteriondata` and counts, no recipients), and the open follow-ups they received. A course where the user only sent follow-ups is found too (`provider::get_contexts_for_userid()`). The digest preference is exported as a user preference (`provider::export_user_preferences()`).

**Delete:**

- *One user in some courses* (`provider::delete_data_for_user()`) and *some users in one course* (`provider::delete_data_for_users()`): deletes their `logs`, `daily` and `intrecip` rows, sets `senderid = 0` on their sent follow-ups, and deletes the course's snapshot rows and bumps its revision (`userdata::delete_users_in_course()`).
- *All users in a course* (`provider::delete_data_for_all_users_in_context()`): deletes the course's `logs`, `daily` and `intrecip` rows and all its snapshot and revision rows. The course's `interventions` rows are kept, because they hold counts and no message text, and their `senderid` is set to 0 (`userdata::anonymise_senders_in_course()`).
- *Consent withdrawal* (`consent_withdrawn_adhoc`) re-checks that consent is still on and that the user has not accepted again. It walks every course with tracking data about the user as a student (`userdata::tracked_courses_for_user()`). With "delete" chosen, it deletes the user's `logs`, `daily` and `intrecip` rows there and invalidates the course's snapshots (`userdata::delete_tracking_in_course()`); the follow-ups the user sent as a teacher keep their `senderid`. With "keep" chosen, it only invalidates those courses' snapshots, so the reports stop counting the user.

`hourly` (distinct active user counts per course, group and hour), `snap`, `catsnap`, `crev` and `state` hold no user ids and are not declared.

## Uninstall

`db/uninstall.php` deletes every `local_datacurso_heatmap_digestweek` user preference, which Moodle core's plugin uninstall does not remove (tests `uninstall_test`). Everything else is left to Moodle core's normal plugin uninstall. The release test on the four stacks below uninstalled the plugin and found no leftovers, user preferences included.

## Compatibility tested

Both 1.0.0 and 1.0.1 passed the release matrix on the four combinations below. Each run used the release ZIP and covered a fresh install with a clean database schema check, the Moodle plugin validator, PHPUnit, HTTP smoke tests of the report tabs, the report and institutional exports, the institutional view and the documents page, and uninstall with no leftovers. 1.0.0 (commit `963e43a`) ran 812 tests with 0 failures and 0 errors on each combination and was upgraded from 0.10.1. 1.0.1 (commit `c7a4c31`) ran 827 tests with 0 failures and 0 errors on each, was upgraded from 1.0.0 with existing data, and its freshness label was checked with the last aggregation set three days back. Two tests are skipped on every combination because they need the third-party course formats `format_onetopic` and `format_tiles`.

| Moodle | Database | PHP |
|---|---|---|
| 5.1.7+ | PostgreSQL 16 | 8.3 |
| 5.0.10+ | MySQL 8.4 | 8.2 |
| 4.5.14+ | PostgreSQL 14 | 8.1 |
| 5.1.7+ | MariaDB 10.11 | 8.4 |

No other combination has been tested. 1.0.2 has not been run through this matrix yet.
