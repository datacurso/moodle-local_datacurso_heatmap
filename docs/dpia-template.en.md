This document is a general-purpose template and does NOT constitute legal advice. It must be reviewed and adapted by the institution's legal department or data protection officer before use.

# Data Protection Impact Assessment (DPIA)
## Plugin `local_datacurso_heatmap` — Student Interaction Tracking in the Course

Structure based on GDPR article 35(7). Sections marked **[FILL IN]** require an institution-specific decision; the rest are pre-filled with facts verified against the plugin's source code.

---

## 1. Systematic description of the processing and its purposes

### 1.1 Nature of the processing

The plugin records, client-side (in the browser), student interaction events with course elements: clicks and scroll depth, classified into a **closed, predefined list of element categories** (`config::VALID_ELEMENT_KINDS`, `classes/local/config.php`) — never screen coordinates (X/Y) or text content. Events are batched in the browser (`amd/src/tracker.js`) and sent to the server (`ajax/save_batch.php` → `classes/local/ingestor.php`), which inserts them into the `local_datacurso_heatmap_logs` table.

A scheduled process (`classes/local/aggregator.php`) consolidates those raw records into daily/hourly aggregates per course, element, and (where applicable) interaction category, feeding the teacher report (heatmap) and automated pattern findings (`classes/local/findings.php`).

### 1.2 Categories of data processed

- User and course identifiers (to link the event, prior to aggregation).
- Course-module identifier (`cmid`) and its closed category (`element_kind`).
- Interaction type (click, scroll depth) and timestamp.
- **Not processed**: mouse/screen coordinates, keystrokes, entered text content, or any special-category data under GDPR art. 9 (health, ethnicity, opinions, etc.).

### 1.3 Purpose(s)

1. Improve the course's instructional design (which elements drive use, drop-off, or friction).
2. Support teachers in identifying students who might benefit from a pedagogical intervention, through aggregate findings and a teacher-initiated messaging mechanism (`ajax/send_intervention.php`, gated by `sesskey` and capabilities — not an automatic send).

### 1.4 Legal basis / legitimate interest

**[FILL IN]** — The institution must choose and document the applicable legal basis (explicit consent, legitimate interest/public-task, or the "enrollment authorization already covers learning analytics" framework, depending on jurisdiction). The plugin technically supports two mutually exclusive operating modes:

- **"Requires authorization"**: processing is only active for users whose acceptance status of a specific Moodle policy (`tool_policy`) is "accepted" (`status===1`). Aligned with frameworks requiring prior, express, informed authorization.
- **"Notice + objection"**: processing is on by default (any user whose status is not explicitly "declined", `status!==0`), with notice to the student and the ability to object at any time. Intended for legitimate-interest or public-task frameworks, or where enrollment authorization already covers learning analytics.

A master switch (`consentenabled`, default `0`/off) determines whether consent-gated processing is active at all; when off, the plugin behaves exactly as it did before this feature (zero-read fast path).

### 1.5 Controller and contact

**[FILL IN]**: name of the data controller (the educational institution), and of the data protection officer (DPO) or contact point, if applicable.

---

## 2. Assessment of necessity and proportionality

### 2.1 Data minimization

- The element-category vocabulary is **closed and predefined** by the plugin (`config::VALID_ELEMENT_KINDS`); the client cannot send arbitrary categories — `classes/local/ingestor.php` validates every incoming event against that list and discards any value outside it.
- No mouse coordinates or keystrokes are captured (see 1.2).
- The system **does not use cookies or browser local storage** (`localStorage`/`sessionStorage`) for tracking — verified directly in `amd/src/tracker.js` (no references to `localStorage`, `sessionStorage`, or `document.cookie`).

### 2.2 Proportionality of retention

- Raw logs are kept for **14 days** by default (`config::DEFAULT_RETENTION_DAYS = 14`), configurable by the administrator between 1 and 3650 days (`local_datacurso_heatmap/retentiondays`).
- Aggregates (already stripped of direct individual identification at the report level) are kept for **365 days** by default, configurable (`local_datacurso_heatmap/aggretentiondays`), with validation preventing the aggregate retention from being set below the raw retention.
- A scheduled task (`classes/task/purge_logs.php`) automatically deletes expired records.

### 2.3 Necessity versus less invasive alternatives

**[FILL IN]** — The institution must document why element-level tracking (rather than, for example, only the completion statistics Moodle already provides) is necessary for the stated purpose.

---

## 3. Risks to the rights and freedoms of data subjects

| Risk | Description | Level (to be assessed) |
|---|---|---|
| Profiling of learning behaviour | Aggregates and findings (`findings.php`) could be used to classify or label students beyond the stated pedagogical purpose. | **[FILL IN]** |
| Inference about minors | Minor students may be subject to the same tracking; the plugin delegates acceptance/objection on their behalf to Moodle's standard mechanism (`tool_policy`, "accept on behalf of"), but implements no age-verification logic of its own. | **[FILL IN]** |
| Chilling effect | Knowing that course activity is observed, even in aggregate, could inhibit a student's free exploration of the material. | **[FILL IN]** |
| Re-identification of small groups | An aggregate over a very small group could allow inference about a specific individual's activity. | Mitigated technically (see 4.1), though not eliminated in every edge case (e.g. the teacher also knows the group's exact composition). |
| Misuse for staff evaluation | Aggregate data could be misused to compare or rank teachers by their courses' activity. | Mitigated by design (see 4.1) — the system does not generate any teacher ranking. |
| Automated decisions about the student (GDPR art. 22) | An automated "finding" leading to an academic or disciplinary consequence without human involvement. | Mitigated by design (see 4.1) — no such automation exists in the current code. |

---

## 4. Measures envisaged to address the risks

### 4.1 Measures already implemented in the plugin (verified in code)

- **K-anonymity**: no aggregate or finding is shown if the group of students involved is smaller than the configurable threshold `mincohortsize` (default **5**, `config::DEFAULT_MIN_COHORT_SIZE = 5`, `classes/local/config.php`). Applied consistently in `classes/local/cohorts.php`, `classes/local/findings.php`, `classes/local/report.php`, and `classes/local/calendar.php`. Below the threshold, the UI shows "fewer than N students" instead of an exact count.
- **No coordinates or text content**: confirmed in `amd/src/tracker.js` and in server-side validation in `ingestor.php` against `VALID_ELEMENT_KINDS`.
- **No on-device storage**: the tracker uses no cookies or `localStorage`/`sessionStorage` (confirmed by inspecting `amd/src/tracker.js`).
- **No automated decisions affecting the student**: "findings" (`findings.php`) are suggestions shown to the teacher; any message to a student is manually initiated and sent by the teacher through `ajax/send_intervention.php` (gated by `sesskey` and Moodle capabilities), with configurable anti-spam limits (max recipients per send, cooldown, max sends per day — `config::intervention_max_recipients()`, `intervention_cooldown_seconds()`, `intervention_max_per_day()`). There is no mechanism that sends an intervention automatically without teacher action.
- **Course/category availability controls**: `classes/local/availability.php` allows enabling or disabling tracking per course and per category (with inheritance up the category hierarchy via `category_path_ids()`), so the institution can exclude entire courses or categories (e.g. courses for minors, or a faculty that opts out).
- **Access, export, and deletion rights (Moodle privacy API)**: `classes/privacy/provider.php` implements `export_user_data()`, `delete_data_for_user()`, and `delete_data_for_users()`, integrated with Moodle's standard "Data requests" flow.
- **Consent modes (this feature)**: master switch off by default (`consentenabled=0`); when enabled, two modes ("Requires authorization" / "Notice + objection"); withdrawal of authorization triggers, depending on configuration (`consentdeleteonwithdrawal`, on by default), deletion of the user's data via a dedicated asynchronous task.
- **Pre-existing data**: when the feature is enabled, the disposition of data already collected before enabling it (keep vs. delete) requires an **explicit administrator decision** — it is never silently purged nor silently kept by default.

### 4.2 Measures pending institutional decision

**[FILL IN]**:
- Data controller and DPO/contact (section 1.5).
- Chosen legal basis and its documented justification (section 1.4).
- Retention values actually adopted, if different from the defaults (14/365 days).
- Outcome of prior consultation with the supervisory authority, if residual risk is assessed as high (GDPR art. 36) — **[FILL IN: is prior consultation required? YES/NO and why]**.
- Final text of the student notice (see `docs/consent-notice.en.md`), adapted and approved by the legal department.
- Procedure and owner for handling rights requests (a real contact, not the notice's placeholder).

---

## Annex: reference regulatory mapping

*Informational section; it does not replace the institution's own legal analysis. Mechanisms are described without assuming automatic applicability.*

### Colombia — Ley 1581 de 2012 and Decreto 1377 de 2013

- Ley 1581/2012 requires **prior, express, informed authorization** from the data subject for processing personal data, subject to the exceptions the law itself contemplates. The plugin's **"Requires authorization"** mode is designed to align with this requirement: only users who have expressly accepted the corresponding policy are tracked.
- For minors, Ley 1581/2012 requires that their rights and best interest prevail; the accept-on-behalf mechanism (see section 1.4) delegates that verification to Moodle's institutional process, not to the plugin.
- Data subjects have the right to know, update, correct, and delete their data, and to revoke a given authorization — technically supported by the privacy API (section 4.1) and by the ability to withdraw policy acceptance.
- The Superintendencia de Industria y Comercio (SIC) is Colombia's supervisory authority; Decreto 1377/2013 develops aspects of authorization, privacy notices, and data transfer. **[FILL IN: verify with the legal department whether additional registration requirements (RNBD) apply to the institution.]**

### Brazil — LGPD (Lei Geral de Proteção de Dados, Lei 13.709/2018)

- The LGPD recognizes multiple legal bases besides consent, including legitimate interest — which could align with the **"Notice + objection"** mode, subject to the balancing-of-interests assessment the LGPD itself requires to invoke that basis.
- It recognizes analogous data-subject rights (access, correction, deletion, objection, portability), supported by the same technical mechanisms in section 4.1.
- It contains reinforced provisions for processing children's and adolescents' data, generally requiring specific and prominent consent from at least one parent or legal guardian. **[FILL IN: confirm with the legal department the applicable treatment for minor students under the LGPD.]**
- The supervisory authority is the ANPD (Autoridade Nacional de Proteção de Dados). **[FILL IN: assess whether any report or registration with the ANPD is required.]**

---

*Template generated for local_datacurso_heatmap, based on the plugin's code in the `feat/student-consent` worktree. Every section marked [FILL IN] requires an institution-specific decision before this DPIA can be considered final.*
