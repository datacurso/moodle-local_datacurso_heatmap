This is a general template, not legal advice. Your institution's legal team or data protection officer must review and adapt it before use.

# Data Protection Impact Assessment (DPIA)

## Plugin `local_datacurso_heatmap`: tracking of student interaction in courses

The structure follows article 35(7) of the GDPR. Sections marked **[FILL IN]** need a decision by the institution. The rest describes how the plugin works, checked against its source code.

---

## 1. Description of the processing and its purposes

### 1.1 Nature of the processing

A script in the student's browser (`amd/src/tracker.js`) keeps one summary per visit to an activity's own page. It does not run on the course page. The summary holds:

- **scroll**: the maximum scroll depth reached, as a percentage of the page;
- **time**: estimated active seconds with the page visible and focused. Time stops accruing after the idle time set by the institution without interaction (`idletimeout`, 5 to 600 seconds, 30 by default) and is capped at one hour per sending;
- **rage click** and **dead click** (off by default, enabled by the administrator): a dead click is a click on an element that looks clickable but does not respond, such as a link without a destination, a disabled button or an element the page shows with the pointer cursor; clicks on plain text or on an image without a link are not counted. Three or more clicks on the same non-interactive element within one second are one rage click, and the clicks of that burst are not also counted as dead clicks. Each reading carries only a category from a closed list (`link`, `button`, `image`, `media`, `heading`, `text`, `formfield`, `embed`, `other`).

The browser sends the summary of the visit (every 60 seconds by default, and when the page is left) to the plugin's `local_datacurso_heatmap_save_visits` web service, through Moodle's `lib/ajax/service.php`. The server checks the session, the course, the enrolment, the capabilities and the summary format again, and stores one row per visit in `local_datacurso_heatmap_logs`, updated as the visit goes on. The server, not the browser, sets the user and the time, and it checks that the activity belongs to the course and is visible to the student.

The plugin also reads activity views from Moodle's standard log (`logstore_standard`) and, for quizzes, lessons and H5P activities, the durations Moodle already records (finished quiz attempts, completed lessons, H5P attempts) instead of the browser estimate. It does not create these records. Moodle already keeps them.

A scheduled task (`classes/local/aggregator.php`) merges both sources into:

- a daily table per student, activity and day (`local_datacurso_heatmap_daily`);
- an hourly table per course and group, without user identifiers (`local_datacurso_heatmap_hourly`).

These tables feed the teacher report, the rule-based findings (`classes/local/findings.php`), the weekly summary for teachers and the institutional view per category. Precomputed report views (`local_datacurso_heatmap_snap`, `local_datacurso_heatmap_catsnap`) hold aggregates only, never user identifiers.

### 1.2 Messaging

The plugin sends two kinds of message through Moodle's messaging subsystem (`core_message`):

- **Follow-up messages** (`intervention` provider). A teacher with `local/datacurso_heatmap:intervene` writes a message to the students who have not opened an activity yet. The teacher sees the list of those students, can remove names and edits the text before sending. The plugin records the send (`local_datacurso_heatmap_interventions`) and, for 7 days, each recipient and whether they came back to the activity (`local_datacurso_heatmap_intrecip`). When the 7 days are over, the per-recipient rows are deleted and only the counts remain.
- **Weekly summary** (`weeklydigest` provider). Teachers who can view the report receive, at most once a week, the main findings of the courses whose report they opened recently. It contains aggregate figures and activity names, never student names. The plugin stores the last week sent as a user preference so it is not sent twice.

Moodle stores and delivers these messages (popup notification and email by default, subject to each user's notification preferences). The message content is therefore also held in Moodle's own message tables and covered by Moodle's own privacy provider for messaging.

### 1.3 Categories of data

- User, course and activity identifiers.
- Per visit: active seconds, deepest scroll percentage, the number of rage and dead clicks, and the times the server received the summary.
- For frustration clicks, the element category from the closed list.
- A random visit identifier used to discard duplicate network retries.
- Views taken from Moodle's standard log, and the durations of quiz attempts, lessons and H5P attempts.
- For follow-up messages: the sender, the recipients for 7 days, the counts, and the message itself in Moodle's messaging tables.
- **Not processed**: screen or mouse coordinates, keystrokes, typed text, page content, CSS selectors, or any special category of data under article 9 of the GDPR.

### 1.4 Purposes

1. Improve the instructional design of the course: which activities are used, where students drop off or get stuck.
2. Help teachers notice students who may need support, through aggregate findings and follow-up messages that a teacher writes and sends.

### 1.5 Legal basis

**[FILL IN]** The institution must choose and document its legal basis: consent, legitimate interest or public task, or an enrolment agreement that already covers learning analytics, depending on the jurisdiction. The plugin supports two modes, based on an optional policy of Moodle's Policies tool (`tool_policy`):

- **Requires authorization**: only users who accepted the chosen policy are tracked. Intended for frameworks that require prior, express and informed authorization.
- **Notice + objection**: every user is tracked unless they declined the policy, and they can object at any time. Intended for legitimate interest or public task frameworks, or where the enrolment agreement already covers learning analytics.

A master switch (`consentenabled`) is off by default. While it is off, consent is not checked and every enrolled student who holds `local/datacurso_heatmap:track` is tracked.

### 1.6 Controller and contact

**[FILL IN]** Name of the data controller (the institution) and of the data protection officer or contact point, if there is one.

### 1.7 Optional AI assistant

This section applies only when the site uses the AI assistant Jedomi (`local_jedomi`) and the administrator turned on one of the switches of the plugin's **AI analysis** tab (both are off by default; site administrators can always use it).

- **What the plugin does**: it offers seven read-only web service functions (`db/services.php`, `classes/external/`) that return the same aggregated figures as the report: reach, views, average active time, scroll depth, frustration and findings per activity, active students per hour and per day, the comparison of two periods and the institutional figures per category. The plugin itself makes no network call.
- **What leaves the site**: Jedomi runs these functions as the user who is chatting and sends their results, together with the conversation, to the Datacurso AI service through the `aiprovider_datacurso` provider. The results contain course, section, activity, category and group names with their internal ids, counts and percentages. They never contain a student's name, email, user name, identifier or any figure about one student, and never the list of students who did not open an activity (only how many). Jedomi adds its system message (site name and URL, the user's chat role, course name and id, page title) and the conversation, and the provider adds the site identifier, the site URL, the language and a pseudonymous user id (a keyed hash, not the Moodle user id). Only Jedomi's web chat offers these functions; its Telegram channel and scheduled agents do not.
- **Recipient**: the Datacurso AI service, through Jedomi. Jedomi declares this external location in its own Privacy API (`jedomi_ai_service`). In Moodle, Jedomi keeps the web chat only in the user's session cache and logs the SQL queries of its own tools for 30 days by default (`profiler_retention_days`). **[FILL IN]** Role of the provider (processor), location of its servers, retention of the conversations and results on its side, the models and subprocessors it uses, international transfers, and the contract or data processing agreement that covers it.
- **Measures**:
  - The same rules as the report: minimum group size (no figure under it, "fewer than N students" instead), the consent filter and separate groups. Known exception: the findings function ignores the grade level filter and does not hide a grade level under the minimum group size (it returns the findings of the whole group or course); the course map and the activity detail do hide it. Each function checks on its own the report capability (`viewreport`, or `viewinstitutional` per category), the availability of the heatmap in the course, the AI setting and the user's groups, without trusting the assistant.
  - Only aggregated data: the answers are tested so that they never carry a key or value that identifies a student.
  - Lists are cut to 50 rows by default (200 at most).
  - The institutional figures are not ordered by number and the function tells the assistant not to rank teachers.
  - Jedomi masks emails and name fields in every result before sending it (`anonymization_level`, basic by default), and at its strictest level also user names, other identifiers and long free text. Numeric ids are never masked.
- **The AI suggests, it does not act**: the functions only read. The assistant cannot send follow-up messages, change the course or change settings. Any decision about a course or a student stays with a person.
- **Residual risk**: the AI service receives course, section, activity and group names, which may describe the content of the course or, in a group name, a person. If a user asks for it, the assistant could still order courses by the figures it received; the institutional view and this DPIA say that this must not be used to evaluate teachers. Jedomi's own tools are outside this plugin's rules: for a site administrator, Jedomi's SQL tool can read user tables, and in a test it returned student names and a teacher ranking to an administrator (for a teacher, Jedomi's SQL guard blocked it). Jedomi's system message carries no current date, so relative periods can be misread.

---

## 2. Necessity and proportionality

### 2.1 Data minimisation

- Only the measures listed in 1.1 exist. The administrator can switch each one off, and the server drops a disabled type even if an old browser session still sends it.
- The element categories are a closed list. The server rejects any value outside it.
- The tracker uses no cookies. It keeps the visit summaries not yet confirmed by the server in the browser's `localStorage`, keyed by user, course and visit, so they can be sent on a later visit; a summary is removed once the server stores it, and anything older than 7 days is discarded.
- Teachers are never tracked: anyone who can view the report is excluded, as are guests, users who are not actively enrolled and users who switched role.
- Tracking can be turned off per course and per category.

### 2.2 Retention

- Visit summaries: 14 days by default (`retentiondays`, 1 to 3650). They are deleted only after they have been merged into the aggregates.
- Daily and hourly aggregates: 365 days by default (`aggretentiondays`). They can never be kept for less time than the visit summaries.
- Per-recipient follow-up rows: 7 days.
- A scheduled task (`classes/task/purge_logs.php`) deletes expired rows every day.
- Views in Moodle's standard log follow Moodle's own log retention, not the plugin's.

### 2.3 Necessity compared with less invasive options

**[FILL IN]** Explain why activity-level tracking is needed for the stated purposes, rather than only the completion and log reports Moodle already provides.

---

## 3. Risks to the rights and freedoms of data subjects

| Risk | Description | Level |
|---|---|---|
| Profiling of learning behaviour | Aggregates and findings could be used to label students beyond the stated teaching purpose. | **[FILL IN]** |
| Minors | Minor students can be tracked like anyone else. Acceptance or objection on their behalf uses Moodle's standard option in `tool_policy`. The plugin does not check age. | **[FILL IN]** |
| Chilling effect | Knowing that activity is observed, even in aggregate, could make students explore the material less freely. | **[FILL IN]** |
| Re-identification in small groups | A figure about a very small group could reveal what one person did. | Reduced by the minimum group size (see 4.1). Not removed in every case, for example when the teacher knows exactly who is in a group. |
| Identification of non-openers | A teacher sending a follow-up message sees which students have not opened an activity. | Limited to `local/datacurso_heatmap:intervene` (editing teachers and managers by default) and to that one fact. **[FILL IN]** |
| Unwanted or excessive messages | Follow-up messages could be sent too often. | Reduced by per-send and per-day limits (see 4.1). Recipients can manage the notification in their preferences. |
| Evaluation of staff | Aggregates could be used to compare or rank teachers by their courses' activity. | Reduced by design (see 4.1). The plugin produces no teacher ranking. |
| Analysis by an external AI service | With the optional AI analysis on, aggregated figures and course, section and activity names reach the Datacurso AI service through Jedomi (see 1.7). | Reduced by the measures in 1.7. **[FILL IN]** |
| Personal data through the assistant's own tools | For a site administrator, Jedomi's own SQL tool can return student names or a teacher ranking, outside this plugin's functions and rules (see 1.7). | Not reduced by this plugin. Depends on Jedomi's settings and on who can use it. **[FILL IN]** |
| Automated decisions (GDPR article 22) | A finding could lead to an academic or disciplinary consequence without a person involved. | Reduced by design (see 4.1). No such automation exists. |

---

## 4. Measures to address the risks

### 4.1 Measures built into the plugin

- **Minimum group size**: no figure or finding is shown for a group, cohort or course with fewer students than `mincohortsize` (5 by default). The screen then shows "fewer than N students" instead of a number. This applies to the course report, the calendar, the before/after comparison, the cohort comparison and the institutional view.
- **No coordinates, text or selectors**: see 1.1 and 2.1.
- **No cookies, minimal storage on the device**: the tracker uses no cookies. It only keeps, temporarily, the visit summaries the server has not confirmed yet in the browser's `localStorage`, for at most 7 days (see 2.1).
- **No automated decisions**: findings are suggestions shown to the teacher. Every follow-up message is written and sent by a teacher (the `local_datacurso_heatmap_send_intervention` web service function, protected by session key and capability checks). The server rebuilds the recipient list itself and never trusts a list sent by the browser. Limits apply. Their defaults are 200 recipients per send, one send per activity and criterion per day, and 10 sends per teacher per course in any 24 hours. The administrator can change them in the General tab of the plugin settings: 1 to 5000 recipients, a wait of 5 minutes to 30 days before the same activity and criterion, and 1 to 500 sends per day.
- **No ranking in the institutional view**: courses are listed by name only, can only be filtered by status, and a course below the minimum size shows its status without numbers. The view is restricted to `local/datacurso_heatmap:viewinstitutional` (managers by default).
- **Availability controls**: the administrator can turn tracking off per course and per category (`classes/local/availability.php`), for example for courses with minors or for a faculty that does not take part.
- **Data subject rights**: `classes/privacy/provider.php` implements Moodle's Privacy API. Export and deletion work through Moodle's standard data requests. When a teacher's data is deleted, the sender of their follow-up messages is anonymised. The README section "Export and deletion" lists what is exported and deleted in each case.
- **Consent modes**: see 1.5. When a user declines or withdraws, a background task deletes the tracking data recorded about them as a student (`consentdeleteonwithdrawal`, on by default): visit summaries, daily totals and follow-up recipient rows; follow-up messages they sent as a teacher are kept. If the administrator chose to keep the data, it stays, but the user is no longer counted in the reports. In both cases no new activity is recorded.
- **Data collected before consent was enabled**: the administrator has to choose explicitly whether to keep it or to delete the data of users who have not consented. Nothing is deleted or kept silently.

### 4.2 Measures that need an institutional decision

**[FILL IN]**

- Data controller and contact (section 1.6).
- Legal basis and its justification (section 1.5).
- Retention periods actually used, if different from the defaults (14 and 365 days).
- Whether prior consultation with the supervisory authority is needed because residual risk is high (GDPR article 36): YES/NO and why.
- Final text of the student notice (see `docs/consent-notice.en.md`), approved by the legal team.
- Who handles data subject requests and how (a real contact, not the placeholder in the notice).
- Whether the AI analysis is turned on, for whom, and the contract with the AI service provider (section 1.7).

---

## Annex: reference notes by jurisdiction

These notes are for orientation only and do not replace the institution's own legal analysis.

### Colombia: Ley 1581 de 2012 and Decreto 1377 de 2013

- Ley 1581/2012 requires prior, express and informed authorization from the data subject, with the exceptions the law itself sets out. The **Requires authorization** mode is meant to fit this requirement: only users who accepted the policy are tracked.
- For minors, the law requires their rights and best interest to prevail. Acceptance on their behalf goes through the institution's Moodle process (see 1.5), not through the plugin.
- Data subjects can know, update, correct and delete their data, and revoke an authorization. The Privacy API and the option to withdraw policy acceptance support this (see 4.1).
- The supervisory authority is the Superintendencia de Industria y Comercio (SIC). Decreto 1377/2013 covers authorization, privacy notices and transfers. **[FILL IN: check with the legal team whether registration in the RNBD applies.]**

### Brazil: LGPD (Lei 13.709/2018)

- The LGPD accepts several legal bases besides consent, including legitimate interest. That could fit the **Notice + objection** mode, subject to the balancing test the LGPD requires for that basis.
- It grants similar rights (access, correction, deletion, objection, portability), supported by the same mechanisms in 4.1.
- Processing of children's and adolescents' data has stricter rules and generally needs specific consent from at least one parent or guardian. **[FILL IN: confirm with the legal team how this applies to minor students.]**
- The supervisory authority is the ANPD (Autoridade Nacional de Proteção de Dados). **[FILL IN: check whether any report or registration with the ANPD is needed.]**

---

Template provided with local_datacurso_heatmap. Every section marked [FILL IN] needs a decision by the institution before this DPIA can be considered final.
